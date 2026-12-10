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
 *
 * A claim that has queued also has a row of its own (CLAIM_TYPE, its owner token as the id),
 * so it cannot queue twice whichever parents it names. That row is never held.
 */
class SubmissionLockTable
{
    use DetectsConcurrencyErrors;

    public const TABLE = 'myinvois_submission_locks';

    /** The parent_type of a claim's own row, and keep()'s answer when that claim has queued. */
    public const CLAIM_TYPE = 'myinvois:queued-claim';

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
     * A row this owner holds no more because the app or an admin released it (outcome
     * RELEASED) is refused too, and nothing is taken.
     *
     * @return string|null  the lock key of a parent someone else holds (nothing is taken then)
     *
     * @throws MyinvoisInFlightException when a parent's mark of this owner was released, when
     *                                   a caller's transaction is older than another use
     *                                   of a row, or on a lock-wait timeout or deadlock outside
     *                                   any transaction (inside one the original error is thrown:
     *                                   a deadlock has already undone the caller's writes)
     */
    public static function take(array $references, bool $preprod, string $owner, CarbonInterface $until) : ?string
    {
        $nested = static::connection()->transactionLevel() > 0;
        $current = null;
        $stale = null;
        $released = null;

        try {
            $seen = [];

            foreach ($references as $key => $reference) {
                $current = $reference;
                $seen[$key] = static::row($reference, $preprod)->first();

                if ($seen[$key] && static::heldByAnother($seen[$key], $owner)) return $key;
            }

            $held = static::connection()->transaction(function () use ($references, $preprod, $owner, $until, $nested, $seen, &$current, &$stale, &$released) {
                $rows = [];

                foreach ($references as $key => $reference) {
                    $current = $reference;
                    $rows[$key] = static::lockRow($reference, $preprod);

                    // committed, not rolled back: only free rows were written, and rolling
                    // back a first insert makes MySQL gap-lock and deadlock those waiting on it
                    if (static::heldByAnother($rows[$key], $owner)) return $key;

                    if (static::releasedFrom($rows[$key], $owner)) {
                        $released = $reference;

                        return $key;
                    }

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

        // thrown here, not returned as held: no retry can undo a release
        if ($released) {
            throw new MyinvoisInFlightException('The submission lock of this document was released, so it was not sent. Claim it again.', [$released]);
        }

        // thrown here, not returned as held: no retry can make the caller's snapshot newer
        if ($stale) {
            throw new MyinvoisInFlightException('Another request used this document since this database transaction began. Please try again.', [$stale]);
        }

        return $held;
    }

    /**
     * Extend the owner's marks to $until, only if it holds every one of them (unreleased,
     * unexpired). Unlike take(), a free or lapsed row is not taken. All or nothing, and
     * locking like take(): rows in the order given, none when another owner visibly holds one.
     *
     * @param  array<string, array{type: string, id: mixed}>  $references  lock key => reference, in lock order
     * The claim is marked as queued in the same transaction (see unqueue()), only once.
     *
     * @return string|null  the lock key of a parent the owner does not hold, or CLAIM_TYPE when
     *                      the claim has already queued (nothing is changed either way)
     *
     * @throws MyinvoisInFlightException on a lock-wait timeout or deadlock outside any transaction
     */
    public static function keep(array $references, bool $preprod, string $owner, CarbonInterface $until) : ?string
    {
        $nested = static::connection()->transactionLevel() > 0;
        $current = null;

        try {
            foreach ($references as $key => $reference) {
                $current = $reference;
                $row = static::row($reference, $preprod)->first();

                if ($row && static::heldByAnother($row, $owner)) return $key;
            }

            return static::connection()->transaction(function () use ($references, $preprod, $owner, $until, &$current) {
                $rows = [];

                foreach ($references as $key => $reference) {
                    $current = $reference;
                    $rows[$key] = static::lockRow($reference, $preprod);

                    if (! static::held($rows[$key]) || $rows[$key]->owner !== $owner) return $key;
                }

                $claim = static::claimReference($owner);

                if (static::lockRow($claim, $preprod)->outcome === SubmissionLock::QUEUED) return static::CLAIM_TYPE;

                foreach ($references as $key => $reference) {
                    static::row($reference, $preprod)
                        ->update(['expires_at' => $until->max(Carbon::parse($rows[$key]->expires_at)), 'updated_at' => now()]);
                }

                static::row($claim, $preprod)
                    ->update(['owner' => $owner, 'claimed_at' => now(), 'outcome' => SubmissionLock::QUEUED, 'updated_at' => now()]);

                return null;
            });
        }
        catch (\Throwable $e) {
            if ($nested || ! $current || ! (new static)->causedByConcurrencyError($e)) throw $e;

            throw new MyinvoisInFlightException('This document is being changed by another request. Please try again.', [$current], $e);
        }
    }

    /**
     * Let a claim queue again: its job will never run.
     */
    public static function unqueue(string $owner, bool $preprod) : void
    {
        $row = static::row(static::claimReference($owner), $preprod);

        // gone with a rollback: an update of a missing row would gap-lock
        if ($row->exists()) $row->update(['outcome' => null, 'updated_at' => now()]);
    }

    /**
     * Whether any parent is held, for a guard around an edit. Outside a transaction a plain
     * read. Inside one, a plain read may be an old snapshot, so a free row is also locked
     * until the transaction ends (a claim then waits for the caller's save) and read again:
     * held, or used since the plain read, counts as held. A visibly held parent is answered
     * without locking, as a locked row makes its holder's release() wait.
     *
     * @param  array<string, array{type: string, id: mixed}>  $references  lock key => reference, in lock order
     */
    public static function guard(array $references, bool $preprod) : bool
    {
        $seen = static::read($references, $preprod);

        foreach ($seen as $row) {
            if ($row && static::held($row)) return true;
        }

        if (static::connection()->transactionLevel() === 0) return false;

        foreach ($references as $key => $reference) {
            $row = static::lockRow($reference, $preprod);

            if (static::held($row) || static::changed($seen[$key], $row)) return true;
        }

        return false;
    }

    /**
     * Whether any parent is held, as a plain read sees it: no locks, no writes.
     *
     * @param  array<string, array{type: string, id: mixed}>  $references
     */
    public static function visiblyHeld(array $references, bool $preprod) : bool
    {
        foreach (static::read($references, $preprod) as $row) {
            if ($row && static::held($row)) return true;
        }

        return false;
    }

    /**
     * Release the mark whoever holds it, keeping $meta on the row. Record locks only.
     *
     * @param  array{type: string, id: mixed}  $reference
     * @return bool  false when nobody held it (nothing is written then)
     */
    public static function releaseHeld(array $reference, bool $preprod, array $meta) : bool
    {
        return static::connection()->transaction(function () use ($reference, $preprod, $meta) {
            if (! static::held(static::lockRow($reference, $preprod))) return false;

            static::row($reference, $preprod)->update([
                'released_at' => now(),
                'outcome' => SubmissionLock::RELEASED,
                'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

            return true;
        });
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
    public static function shorten(iterable $references, bool $preprod, string $owner, CarbonInterface $until, ?string $outcome = SubmissionLock::AMBIGUOUS) : void
    {
        foreach ($references as $reference) {
            static::insertIfMissing($reference, $preprod);

            static::row($reference, $preprod)
                ->where('owner', $owner)
                ->whereNull('released_at')
                ->where('expires_at', '>', $until)
                ->update(['expires_at' => $until, 'outcome' => $outcome, 'updated_at' => now()]);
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

    protected static function releasedFrom(object $row, string $owner) : bool
    {
        return $row->owner === $owner && $row->released_at !== null && $row->outcome === SubmissionLock::RELEASED;
    }

    /** The claim's own row, as a reference. */
    protected static function claimReference(string $owner) : array
    {
        return ['type' => static::CLAIM_TYPE, 'id' => $owner];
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
