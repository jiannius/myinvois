<?php

namespace Jiannius\Myinvois\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Enums\Status;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Models\MyinvoisDocument;

/**
 * The in-flight lock: one lock per parent model and environment, so the same document
 * cannot reach LHDN twice at once. It is a row in myinvois_submission_locks (migration
 * 005), which a cache:clear does not free; without that table it is a cache lock.
 *
 * A submission takes the locks of all its parents (all or nothing) under one owner
 * token. The token can travel in a queue payload: the worker proves ownership with
 * ensure() and frees the locks with release().
 */
class SubmissionLock
{
    public const DEFAULT_SECONDS = 300;

    /**
     * ensure() re-taking a lapsed lock waits this many times RETAKE_SLEEP_MS for a holder that
     * keeps it only for a moment (Myinvois::releasePendingAttempts()), so a queued job waiting
     * out a pending attempt is not failed as in flight by the admin action meant to unblock it.
     */
    public const RETAKE_TRIES = 10;

    public const RETAKE_SLEEP_MS = 200;

    /** Why a queued job released a mark (kept on the row, see release()). */
    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const FAILED = 'failed';

    public const AMBIGUOUS = 'ambiguous';

    public const GIVEN_UP = 'given_up';

    /** Released by the app or by hand, not by the job: a queued job then does not send. */
    public const RELEASED = 'released';

    /** On a claim's own row, never a parent's: the claim has queued (see keep()). */
    public const QUEUED = 'queued';

    /**
     * The outcomes only a job writes: a mark of its own released with anything else (or with
     * nothing) was released by somebody else, and the job must not send.
     */
    public const JOB_OUTCOMES = [self::ACCEPTED, self::REJECTED, self::FAILED, self::AMBIGUOUS, self::GIVEN_UP];

    protected static bool $warned = false;

    /**
     * Seconds a lock lives if nothing releases it.
     */
    public static function seconds() : int
    {
        $seconds = config('services.myinvois.lock_seconds');

        return is_numeric($seconds) && $seconds > 0 ? (int) $seconds : static::DEFAULT_SECONDS;
    }

    /**
     * Whether locks are kept in the table: false until migration 005 has run.
     */
    public static function durable() : bool
    {
        if (SubmissionLockTable::exists()) return true;

        if (! static::$warned) {
            static::$warned = true;

            Log::warning('MyInvois: the submission lock table is missing, so locks live in the cache and a cache clear frees them. Run php artisan migrate.');
        }

        return false;
    }

    /**
     * Forget what durable() has remembered. For tests that drop the table.
     */
    public static function forgetDurable() : void
    {
        static::$warned = false;

        SubmissionLockTable::forget();
    }

    /**
     * The name of a parent's lock in an environment: its cache key without the table, and the
     * order claims are taken in either way.
     */
    public static function key(Model|array $parent, bool $preprod) : string
    {
        $reference = static::reference($parent);

        return 'myinvois:submit:'.($preprod ? 'preprod' : 'prod').':'.$reference['type'].':'.$reference['id'];
    }

    /**
     * Take the lock of every parent, all or nothing, and return the owner token. A lock
     * nothing releases lives for $seconds (default lock_seconds).
     *
     * @param  iterable<Model>  $parents
     *
     * @throws MyinvoisInFlightException when any lock is already held
     */
    public static function acquire(iterable $parents, bool $preprod, ?int $seconds = null) : string
    {
        $owner = bin2hex(random_bytes(16));
        $seconds = $seconds > 0 ? $seconds : static::seconds();
        $parents = static::unique($parents, $preprod);
        $message = 'This document is already being submitted to MyInvois. Please wait for it to finish.';

        if (static::durable()) {
            $held = SubmissionLockTable::take(static::references($parents), $preprod, $owner, now()->addSeconds($seconds));

            if ($held !== null) throw static::inFlight($message, $parents[$held]);

            return $owner;
        }

        $taken = [];

        foreach ($parents as $key => $parent) {
            if (static::store()->lock($key, $seconds, $owner)->get()) {
                $taken[] = $key;
                continue;
            }

            static::forget($taken, $owner);

            throw static::inFlight($message, $parent);
        }

        return $owner;
    }

    /**
     * Make sure the locks are still ours (they expire after the TTL): keep the ones we
     * hold, re-take the ones that lapsed, and refuse when someone else holds one or (with the
     * table) when the app or an admin released ours.
     *
     * @param  iterable<Model>  $parents
     *
     * @throws MyinvoisInFlightException
     */
    public static function ensure(iterable $parents, bool $preprod, string $owner) : void
    {
        $parents = static::unique($parents, $preprod);
        $message = 'This document is already being submitted to MyInvois. Please wait for it to finish.';

        if (static::durable()) {
            $references = static::references($parents);

            $held = static::retry(function () use ($references, $preprod, $owner) {
                return SubmissionLockTable::take($references, $preprod, $owner, now()->addSeconds(static::seconds()));
            });

            if ($held !== null) throw static::inFlight($message, $parents[$held]);

            return;
        }

        foreach ($parents as $key => $parent) {
            if (static::store()->restoreLock($key, $owner)->isOwnedByCurrentProcess()) continue;

            $held = static::retry(fn () => static::store()->lock($key, static::seconds(), $owner)->get() ? null : $key);

            if ($held !== null) throw static::inFlight($message, $parent);
        }
    }

    /**
     * Extend the owner's marks to $seconds from now, only while it still holds every parent.
     * Nothing is taken: a lapsed or released mark is refused. A cache lock cannot be
     * extended, so there it only checks (and keeps the life it was claimed with).
     *
     * With the table it also marks the claim as queued, and refuses one already marked (until
     * unqueue()). Without it the caller has to keep that flag.
     *
     * @internal
     *
     * @param  iterable<Model>  $parents
     *
     * @throws MyinvoisInFlightException
     */
    public static function keep(iterable $parents, bool $preprod, string $owner, int $seconds) : void
    {
        $parents = static::unique($parents, $preprod);
        $held = null;

        if (static::durable()) {
            $held = SubmissionLockTable::keep(static::references($parents), $preprod, $owner, now()->addSeconds($seconds));

            if ($held === SubmissionLockTable::CLAIM_TYPE) {
                throw new MyinvoisInFlightException(
                    'This claim has already queued a submission. Claim the documents again.',
                    array_values(static::references($parents)),
                );
            }
        }
        else {
            foreach (array_keys($parents) as $key) {
                if (static::store()->restoreLock($key, $owner)->isOwnedByCurrentProcess()) continue;

                $held = $key;
                break;
            }
        }

        if ($held !== null) {
            throw static::inFlight('The submission lock of this document is no longer held by this claim. Claim it again and rebuild the documents.', $parents[$held]);
        }
    }

    /**
     * Undo the queued mark keep() left on a claim, as its job will never run. Only with the
     * table. Fails like release().
     *
     * @internal
     */
    public static function unqueue(string $owner, bool $preprod) : void
    {
        try {
            if (! static::durable()) return;

            SubmissionLockTable::unqueue($owner, $preprod);
        }
        catch (\Throwable $e) {
            if (SubmissionLockTable::connection()->transactionLevel() > 0) throw $e;

            report($e);
        }
    }

    /**
     * Whether any parent's lock is held, for a guard around an edit (see
     * SubmissionLockTable::guard()). A cache lock is only read.
     *
     * @internal
     *
     * @param  iterable<Model>  $parents
     */
    public static function guard(iterable $parents, bool $preprod) : bool
    {
        if (! static::durable()) return static::visiblyHeld($parents, $preprod);

        return SubmissionLockTable::guard(static::references(static::unique($parents, $preprod)), $preprod);
    }

    /**
     * Whether any parent's lock is held, without taking or locking anything.
     *
     * @internal
     *
     * @param  iterable<Model>  $parents
     */
    public static function visiblyHeld(iterable $parents, bool $preprod) : bool
    {
        $parents = static::unique($parents, $preprod);

        if (static::durable()) return SubmissionLockTable::visiblyHeld(static::references($parents), $preprod);

        foreach (array_keys($parents) as $key) {
            if (static::cacheHeld($key)) return true;
        }

        return false;
    }

    /**
     * Release a parent's lock whoever holds it. $meta is kept on the row; a cache lock has
     * nowhere to keep it, so it is logged.
     *
     * @internal
     *
     * @return bool  false when nobody held it
     */
    public static function releaseHeld(Model $parent, bool $preprod, array $meta) : bool
    {
        $reference = static::reference($parent);

        if (static::durable()) return SubmissionLockTable::releaseHeld($reference, $preprod, $meta);

        $key = static::key($parent, $preprod);

        if (! static::cacheHeld($key)) return false;

        static::store()->lock($key)->forceRelease();

        Log::warning('MyInvois: a submission lock held in the cache was released by hand; the release meta is not stored (run php artisan migrate).', [
            'parent_type' => $reference['type'],
            'parent_id' => (string) $reference['id'],
            'meta' => $meta,
        ]);

        return true;
    }

    /**
     * Free the locks held by the owner. Locks held by anyone else are left alone. $outcome
     * says why (a queued job's, see JOB_OUTCOMES); the cache lock has nowhere to keep it.
     *
     * A table release that fails outside a transaction is only reported, so it cannot turn a
     * submission LHDN accepted into a failure: the mark lapses at its expiry. Inside a
     * transaction it is thrown, as a deadlock there has already rolled the caller back.
     *
     * @param  iterable<Model|array{type: string, id: mixed}>  $parents  models or references
     */
    public static function release(iterable $parents, bool $preprod, string $owner, ?string $outcome = null) : void
    {
        $parents = static::unique($parents, $preprod);
        $durable = null;

        try {
            $durable = static::durable();

            if ($durable) SubmissionLockTable::release(static::references($parents), $preprod, $owner, $outcome);
            else static::forget(array_keys($parents), $owner);
        }
        catch (\Throwable $e) {
            // a cache lock fails as it always has
            if ($durable === false || SubmissionLockTable::connection()->transactionLevel() > 0) throw $e;

            report($e);
        }
    }

    /**
     * Cut the owner's marks down to lock_seconds from now, after a failure that may have
     * reached LHDN: the pending submit attempt is the guard from here, not an hour-long hold.
     * Never lengthens one. Nothing to do for a cache lock, which only ever lives that long.
     * Fails like release().
     *
     * @internal
     *
     * @param  iterable<Model|array{type: string, id: mixed}>  $parents
     */
    public static function shorten(iterable $parents, bool $preprod, string $owner, ?string $outcome = self::AMBIGUOUS) : void
    {
        try {
            if (! static::durable()) return;

            SubmissionLockTable::shorten(static::references(static::unique($parents, $preprod)), $preprod, $owner, now()->addSeconds(static::seconds()), $outcome);
        }
        catch (\Throwable $e) {
            if (SubmissionLockTable::connection()->transactionLevel() > 0) throw $e;

            report($e);
        }
    }

    /**
     * The parents' rows as they are now, keyed like the lock (null: never written). A plain
     * read: no locks. Only with the table (durable()).
     *
     * @internal
     *
     * @param  iterable<Model|array{type: string, id: mixed}>  $parents
     * @return array<string, object|null>
     */
    public static function marks(iterable $parents, bool $preprod) : array
    {
        return SubmissionLockTable::read(static::references(static::unique($parents, $preprod)), $preprod);
    }

    /**
     * For a lock that is being KEPT (LHDN may hold the documents): a mark written inside the
     * caller's transaction would be erased by its rollback, unlike a cache lock, so put it
     * back when that happens, for lock_seconds. Never throws.
     *
     * Not covered: an inner transaction that commits before an outer one rolls back, as
     * Laravel then drops the rollback callback.
     *
     * @internal
     *
     * @param  iterable<Model|array{type: string, id: mixed}>  $parents
     */
    public static function holdThroughRollback(iterable $parents, bool $preprod, string $owner) : void
    {
        try {
            if (! static::durable()) return;

            $connection = SubmissionLockTable::connection();

            if ($connection->transactionLevel() === 0) return;

            $references = static::references(static::unique($parents, $preprod));
            $until = now()->addSeconds(static::seconds());

            $restore = function () use (&$restore, $connection, $references, $preprod, $owner, $until) {
                try {
                    foreach ($references as $reference) SubmissionLockTable::restore($reference, $preprod, $owner, $until);

                    // only an inner transaction rolled back: an outer one can still undo this
                    if ($connection->transactionLevel() > 0) $connection->afterRollBack($restore);
                }
                catch (\Throwable $e) {
                    report($e);
                }
            };

            $connection->afterRollBack($restore);
        }
        catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Refuse parents whose latest submission in this environment is SUBMITTED or VALID.
     * Call it while holding the lock, so two submitters cannot both pass the check.
     *
     * @param  iterable<Model>  $parents
     *
     * @throws MyinvoisInFlightException
     */
    public static function assertSubmittable(iterable $parents, bool $preprod) : void
    {
        $model = MyinvoisDocument::$useModel;

        foreach (static::unique($parents, $preprod) as $parent) {
            $latest = (new $model)->newQueryWithoutScopes()
                ->where('parent_type', $parent->getMorphClass())
                ->where('parent_id', $parent->getKey())
                ->when(
                    $preprod,
                    fn ($q) => $q->where('is_preprod', true),
                    fn ($q) => $q->where(fn ($q) => $q->where('is_preprod', false)->orWhereNull('is_preprod')),
                )
                ->orderByDesc('id')
                ->first();

            if ($latest?->status?->is(Status::SUBMITTED, Status::VALID)) {
                throw static::inFlight(
                    $latest->status->is(Status::VALID)
                        ? 'This document has already been submitted to MyInvois and is valid.'
                        : 'This document has already been submitted to MyInvois and is awaiting its result.',
                    $parent,
                );
            }
        }
    }

    /**
     * Run a take (null once it succeeds, else what is held), waiting briefly (a bounded
     * number of tries, not the clock, so it cannot spin under a frozen test clock) while
     * someone else holds it.
     */
    protected static function retry(\Closure $take) : ?string
    {
        for ($try = 0; ; $try++) {
            $held = $take();

            if ($held === null || $try >= static::RETAKE_TRIES) return $held;

            Sleep::usleep(static::RETAKE_SLEEP_MS * 1000);
        }
    }

    protected static function inFlight(string $message, Model|array $parent) : MyinvoisInFlightException
    {
        return new MyinvoisInFlightException($message, [static::reference($parent)]);
    }

    /**
     * @return array{type: string, id: mixed}
     */
    protected static function reference(Model|array $parent) : array
    {
        return $parent instanceof Model ? ParentReference::make($parent) : $parent;
    }

    /**
     * @param  array<string, Model|array{type: string, id: mixed}>  $parents  keyed by lock key
     * @return array<string, array{type: string, id: mixed}>
     */
    protected static function references(array $parents) : array
    {
        return array_map(static::reference(...), $parents);
    }

    protected static function store() : Repository
    {
        return Cache::store(config('services.myinvois.lock_store'));
    }

    /** Whether anybody holds the cache lock. A read: it takes nothing. */
    protected static function cacheHeld(string $key) : bool
    {
        // what Lock::isLocked() does, which not every Laravel 13 release has
        return (fn () => $this->getCurrentOwner())->call(static::store()->lock($key)) !== null;
    }

    /**
     * @param  array<int, string>  $keys
     */
    protected static function forget(array $keys, string $owner) : void
    {
        foreach ($keys as $key) static::store()->restoreLock($key, $owner)->release();
    }

    /**
     * Parents keyed by their lock key, de-duplicated and in a stable order (so two
     * submitters always take locks in the same order).
     *
     * @param  iterable<Model|array{type: string, id: mixed}>  $parents
     * @return array<string, Model|array{type: string, id: mixed}>
     */
    protected static function unique(iterable $parents, bool $preprod) : array
    {
        $keyed = [];

        foreach ($parents as $parent) $keyed[static::key($parent, $preprod)] = $parent;

        ksort($keyed);

        return $keyed;
    }
}
