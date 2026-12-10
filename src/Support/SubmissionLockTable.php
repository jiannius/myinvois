<?php

namespace Jiannius\Myinvois\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;

/**
 * The myinvois_submission_locks table behind SubmissionLock. Internal: use SubmissionLock.
 *
 * One row per parent and environment, never deleted. A row is held while released_at is
 * null and expires_at is in the future, otherwise it is free.
 *
 * Every locking statement is an equality on the full primary key of a row that an upsert
 * has just made sure of, so once a parent has its row MySQL takes record locks only: no
 * gap locks, and claimers that lock in the same order cannot deadlock each other.
 *
 * A claim reads each row twice, plainly before its transaction and then locked. Inside a
 * caller's MySQL transaction the plain read is the caller's old snapshot, and so are the
 * reads of the documents that follow the claim: a row that differs between the two means
 * somebody else used it since, and what the caller reads may miss their send.
 */
class SubmissionLockTable
{
    use DetectsConcurrencyErrors;

    public const TABLE = 'myinvois_submission_locks';

    /** @var array<string, true> connections known to have the table */
    protected static array $found = [];

    /**
     * `services.myinvois.lock_connection`, else the default connection (where the mark
     * rolls back with the caller's transaction, as the queued job does).
     */
    public static function connection() : Connection
    {
        return DB::connection(config('services.myinvois.lock_connection') ?: null);
    }

    public static function exists() : bool
    {
        $connection = static::connection();

        // remembered once true: the table does not go away at runtime
        if (isset(static::$found[$connection->getName()])) return true;

        if (! $connection->getSchemaBuilder()->hasTable(static::TABLE)) return false;

        return static::$found[$connection->getName()] = true;
    }

    public static function forget() : void
    {
        static::$found = [];
    }

    /**
     * Mark every parent as held by the owner until $until, all or nothing. A row the owner
     * already holds is only ever extended.
     *
     * All rows are locked, in the order given, and checked before any is written: a
     * lock-wait timeout inside a caller's transaction undoes only its own statement, so
     * writing as we go could leave the first parents taken.
     *
     * A parent already visibly held is refused by the plain read, before any row is locked:
     * a refused caller inside a transaction would otherwise keep those locks until it ends.
     *
     * @param  array<string, array{type: string, id: mixed}>  $references  lock key => reference, in lock order
     * @return string|null  the lock key of a parent someone else holds (nothing is taken then)
     *
     * @throws MyinvoisInFlightException when a caller's transaction is older than another use
     *                                   of a row, or on a lock-wait timeout or deadlock outside
     *                                   any transaction (inside one the original error is thrown:
     *                                   a deadlock has already undone the caller's writes)
     */
    public static function take(array $references, bool $preprod, string $owner, CarbonInterface $until) : ?string
    {
        $nested = static::connection()->transactionLevel() > 0;
        $current = null;
        $stale = null;

        try {
            $seen = [];

            foreach ($references as $key => $reference) {
                $current = $reference;
                $seen[$key] = static::row($reference, $preprod)->first();

                if ($seen[$key] && static::heldByAnother($seen[$key], $owner)) return $key;
            }

            $held = static::connection()->transaction(function () use ($references, $preprod, $owner, $until, $nested, $seen, &$current, &$stale) {
                $rows = [];

                foreach ($references as $key => $reference) {
                    $current = $reference;
                    $rows[$key] = static::lockRow($reference, $preprod);

                    // committed, not rolled back: only free rows were written, and rolling
                    // back a first insert makes MySQL gap-lock and deadlock those waiting on it
                    if (static::heldByAnother($rows[$key], $owner)) return $key;

                    if ($nested && $rows[$key]->owner !== $owner && static::changed($seen[$key], $rows[$key])) {
                        $stale = $reference;

                        return $key;
                    }
                }

                foreach ($references as $key => $reference) {
                    $row = $rows[$key];

                    static::row($reference, $preprod)->update(
                        static::held($row)
                            ? ['expires_at' => $until->max(Carbon::parse($row->expires_at)), 'updated_at' => now()]
                            : static::claimed($owner, $until),
                    );
                }

                return null;
            });
        }
        catch (\Throwable $e) {
            if ($nested || ! $current || ! (new static)->causedByConcurrencyError($e)) throw $e;

            throw new MyinvoisInFlightException('This document is being changed by another request. Please try again.', [$current], $e);
        }

        // thrown here, not returned as held: no retry can make the caller's snapshot newer
        if ($stale) {
            throw new MyinvoisInFlightException('Another request used this document since this database transaction began. Please try again.', [$stale]);
        }

        return $held;
    }

    /**
     * Put the owner's mark back after a rollback erased it, unless someone else holds the
     * parent by now. Single statements and no transaction: it runs inside a rollback
     * callback, where committing one would fire the callbacks of the work being undone.
     *
     * @param  array{type: string, id: mixed}  $reference
     */
    public static function restore(array $reference, bool $preprod, string $owner, CarbonInterface $until) : void
    {
        static::insertIfMissing($reference, $preprod);

        static::row($reference, $preprod)
            ->where(fn ($q) => $q
                ->where('owner', $owner)
                ->orWhereNotNull('released_at')
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '<=', now()))
            ->update(static::claimed($owner, $until));
    }

    /**
     * Free the rows the owner holds. Rows held by anyone else are left alone.
     *
     * @param  iterable<array{type: string, id: mixed}>  $references
     */
    public static function release(iterable $references, bool $preprod, string $owner, ?string $outcome = null) : void
    {
        foreach ($references as $reference) {
            // an update of a missing row would gap-lock until the caller's transaction ends
            static::insertIfMissing($reference, $preprod);

            static::row($reference, $preprod)
                ->where('owner', $owner)
                ->whereNull('released_at')
                ->update(['released_at' => now(), 'outcome' => $outcome, 'updated_at' => now()]);
        }
    }

    /**
     * Move the expiry of the rows the owner holds back to $until, never forward.
     *
     * @param  iterable<array{type: string, id: mixed}>  $references
     */
    public static function shorten(iterable $references, bool $preprod, string $owner, CarbonInterface $until) : void
    {
        foreach ($references as $reference) {
            static::insertIfMissing($reference, $preprod);

            static::row($reference, $preprod)
                ->where('owner', $owner)
                ->whereNull('released_at')
                ->where('expires_at', '>', $until)
                ->update(['expires_at' => $until, 'outcome' => SubmissionLock::AMBIGUOUS, 'updated_at' => now()]);
        }
    }

    /**
     * @param  array<string, array{type: string, id: mixed}>  $references  keyed by lock key
     * @return array<string, object|null>
     */
    public static function read(array $references, bool $preprod) : array
    {
        return array_map(fn ($reference) => static::row($reference, $preprod)->first(), $references);
    }

    protected static function claimed(string $owner, CarbonInterface $until) : array
    {
        return [
            'owner' => $owner,
            'claimed_at' => now(),
            'expires_at' => $until,
            'released_at' => null,
            'outcome' => null,
            'meta' => null,
            'updated_at' => now(),
        ];
    }

    protected static function held(object $row) : bool
    {
        return $row->released_at === null && $row->expires_at !== null && Carbon::parse($row->expires_at)->isFuture();
    }

    protected static function heldByAnother(object $row, string $owner) : bool
    {
        return static::held($row) && $row->owner !== $owner;
    }

    /**
     * Whether the locked row differs from what the plain read saw. A row that read did not
     * see counts only once someone has owned it (this claim's own insert has no owner).
     */
    protected static function changed(?object $seen, object $row) : bool
    {
        if (! $seen) return $row->owner !== null;

        return [$seen->owner, $seen->claimed_at, $seen->released_at] !== [$row->owner, $row->claimed_at, $row->released_at];
    }

    protected static function lockRow(array $reference, bool $preprod) : object
    {
        static::insertIfMissing($reference, $preprod);

        return static::row($reference, $preprod)->lockForUpdate()->first();
    }

    /**
     * An upsert that changes nothing, not INSERT IGNORE: on an existing row it takes an
     * exclusive lock at once, where IGNORE takes a shared one that deadlocks on upgrade.
     */
    protected static function insertIfMissing(array $reference, bool $preprod) : void
    {
        static::connection()->table(static::TABLE)->upsert(
            [[...static::primaryKey($reference, $preprod), 'created_at' => now(), 'updated_at' => now()]],
            ['parent_type', 'parent_id', 'is_preprod'],
            ['is_preprod'],
        );
    }

    protected static function row(array $reference, bool $preprod) : Builder
    {
        // never a read replica: one that lags would refuse a free parent, or let a job send
        return static::connection()->table(static::TABLE)->useWritePdo()->where(static::primaryKey($reference, $preprod));
    }

    protected static function primaryKey(array $reference, bool $preprod) : array
    {
        // the id as a string: compared with a number, MySQL would skip the index and lock every row
        return ['parent_type' => $reference['type'], 'parent_id' => (string) $reference['id'], 'is_preprod' => $preprod];
    }
}
