# Plan: durable "send in flight" mark (#35)

Status: **approved by TJ on 2026-12-10**, with the recommended answer to all seven questions (see
[Decisions on the questions](#decisions-on-the-questions)). Built phase by phase into `dev`.

## Decisions first

1. **A new small table, `myinvois_submission_locks`, one row per parent and environment**, primary key
   `(parent_type, parent_id, is_preprod)`. Not a column on `myinvois_documents`, not a new state in
   `myinvois_submit_attempts`.
2. **The table becomes the backing store of `SubmissionLock`**, whose public static API stays as it is.
   When the table is missing (migration not run yet) `SubmissionLock` behaves exactly as today (cache
   lock). There is one lock, not two.
3. **A queued send holds the mark from `queueSubmission()` until the job records an outcome**:
   accepted, rejected, failed or given up. The job holds it across its own retries. The package
   releases it **before** it fires the outcome event.
4. **After an ambiguous failure the mark shrinks to `lock_seconds`** (today's TTL), and the pending
   submit attempt is the long-term guard, as today. The mark never holds for an hour after a timeout.
5. **Expiry is only a safety net**: a queued hold expires at its dispatch time plus the job's whole
   life (retry window 3600s + timeout 120s + 300s slack, about 67 minutes).
6. **Rows are kept, never deleted** (a released row is "free"). After a parent's first claim, every
   statement takes a record lock on an existing primary-key row, so there are no gap locks.
7. **The job's run marker stays in the cache.** It is out of scope: the pending attempt already stops a
   second blind POST after a `cache:clear`. One cheap addition: before sending, a job checks its
   own mark row, and does not send if the mark was released or another send has taken it since.
8. **Version: minor (v1.10.0).** The migration is additive and loads on its own. Signatures do not
   change, and a missing table falls back to today's behaviour.

## The problem, checked against the code

- `SubmissionLock` is a cache lock with TTL `lock_seconds`, default 300
  (`src/Support/SubmissionLock.php:37-42`, `:61-78`).
- `SubmitDocuments::retryUntil()` is dispatch + 1 hour (`src/Jobs/SubmitDocuments.php:139-142`).
  The job releases itself for token failures, 429s, throttling and pending lookups
  (`:290-298`, `:309-313`, `:372-379`). So the lock can lapse long before the job answers.
- Worse, `submitDocuments()` **frees** a passed-in lock on every definite pre-POST failure
  (`src/Myinvois.php:1105-1111`, `:1137-1141`, `:1229-1231`). The next run re-takes it with
  `ensure()` (`SubmissionLock.php:88-97`). Between two runs of a retrying job the parent is
  unlocked, so another send or an edit can get in.
- All of it lives in the cache, so `cache:clear` drops it mid-send. With the database cache store,
  reading a cache row under a locking read inside a save gap-locks the shared `cache` table. Every
  cache write then waits behind it, including the package's own rate limiter.

Host apps have built workarounds:

- An app that queues sends keeps its own long cache mark. It claims all parents or none with its
  own token before it reads the documents and builds the payload. It lifts the mark on
  `SubmissionAccepted`/`SubmissionFailed`, using a token it passes in `$context`. It sets an
  expiry of about 70 minutes, and reads the mark with a shared lock inside transactions.
- An app that submits synchronously wraps `forParents()->submitDocuments()` in its own 300s cache
  lock per parent. It takes the same lock briefly in its void path.

What both need: a mark over several parents that is claimed all-or-nothing, an owner token, release
on every outcome, an expiry as a net, and an "is it held?" check that is safe inside a transaction.

## 1. Where the mark lives

| Option | For | Against |
|---|---|---|
| Column on `myinvois_documents` | No new table | At claim time there is often **no row**: a first send has none, and a resend's latest row is invalid/cancelled. CLAUDE.md forbids fake rows. A parent has many rows, but the mark is one per parent and environment. **Rejected.** |
| New state on `myinvois_submit_attempts` (e.g. `queued`) | One table for "may be at LHDN"; it already has parent, environment, `attempts_connection` and a hand release | Attempts are **per document**, written **right before the POST** with `issued_at` and `row_numbers`. Recovery reads every pending one (`SubmitAttempts::attemptsOf()`, `src/Support/SubmitAttempts.php:791`). A queued row would need excluding everywhere, and `hasPendingAttempt()` would change meaning. Uniqueness per parent needs a partial unique index, which MySQL lacks: it would take a generated-column trick. The table keeps history (many closed rows per parent), so it cannot be keyed by parent. **Rejected**, but it stays the guard after an ambiguous POST. |
| **New table keyed by parent + environment** | Exactly one row per lock, natural primary key, so record locks only. Owner and expiry sit next to it, and it is independent of documents and attempts | One more migration and table |

**Recommendation: the new table.** Proposed columns:

- `parent_type` string, `parent_id` string, `is_preprod` boolean: the **composite primary key**.
  These are the same types as the attempts table (`database/migrations/myinvois_003_…:19-21`).
- `owner` string, nullable: the token of the current or last holder.
- `claimed_at`, `expires_at` and `released_at` timestamps, all nullable.
- `outcome` string, nullable: `accepted`, `rejected`, `failed`, `ambiguous`, `given_up` or `released`. It is
  for diagnosis only.
- `meta` json, nullable: who released it by hand, and why.
- `timestamps`.

A row is **held** when `released_at` is null and `expires_at` is in the future. Otherwise it is free.
Rows are never deleted, so the table grows to one row per parent ever sent per environment.

Why a natural primary key rather than a ULID plus a unique index: in InnoDB, `INSERT … ON DUPLICATE
KEY UPDATE` on a duplicate **primary key** takes an exclusive *record* lock. On a duplicate
**secondary unique** key it takes a *next-key* lock, which includes the gap. Phase 4 checks this on
MySQL 8.

## 2. Claim, release, ownership, recovery

### Claim (all or nothing)

`SubmissionLock::acquire($parents, $preprod, ?int $seconds = null)`:

1. Sort the parents by key, as `unique()` already does (`SubmissionLock.php:184-193`).
2. Open one transaction on the lock connection. For each key in order:
   - a no-op upsert of a free row (`INSERT … ON DUPLICATE KEY UPDATE`), which takes an exclusive
     record lock whether or not the row existed;
   - `SELECT … FOR UPDATE` of that row, to read the latest committed state;
   - if it is held by another owner, throw `MyinvoisInFlightException`. The transaction rolls back,
     so nothing is taken;
   - otherwise update it: set `owner`, `claimed_at` and `expires_at = now + seconds`, and null
     `released_at` and `outcome`.
3. Return the owner token, in the same format as today.

`$seconds` defaults to `lock_seconds`. `queueSubmission()` passes the queued hold (see Expiry).
A lock-wait timeout or deadlock during a claim becomes `MyinvoisInFlightException` ("try again").

### Ensure (a job run proves ownership)

`ensure($parents, $preprod, $owner)` keeps its signature (a new job also runs the mark row check
below first). Under a row lock, for each parent:

- held by this owner: extend `expires_at` to at least `now + lock_seconds`;
- free: take it with this owner. This covers a lapsed mark and a job queued by an older version;
- held by another owner: throw `MyinvoisInFlightException`, as today.

The re-take retry loop (`RETAKE_TRIES`, `SubmissionLock.php:148-157`) stays for the cache fallback.

### Release

`release($parents, $preprod, $owner)` sets `released_at`, `outcome` and `meta`. It only does this
where `owner` matches and `released_at` is null, so a release by a stale owner is a no-op, as today.

A new internal `shorten($parents, $preprod, $owner)` sets
`expires_at = min(expires_at, now + lock_seconds)`. It is used after an ambiguous failure.

### Expiry (the safety net)

| Hold | Expires at |
|---|---|
| `SubmissionLock::acquire()` with no seconds, and synchronous `submitDocuments()` | claim + `lock_seconds` (unchanged) |
| `queueSubmission()` | dispatch + `RETRY_WINDOW` 3600 + `$timeout` 120 + 300 slack (about 67 minutes). New constants on the job, which `retryUntil()` also uses |
| After an ambiguous failure | `min(current, now + lock_seconds)` |

A job can only start a run before dispatch + 1 hour, and a run lasts at most 120s. So a queued mark
never lapses while its job could still POST, and nothing has to sweep expired rows: expired means free.

### Every exit path

**Synchronous `submitDocuments()`** (no owner passed in). The behaviour is unchanged; only the store changes.

| Exit | Mark |
|---|---|
| Missing key or certificate, uncovered rows, description too long (`Myinvois.php:1096-1112`) | Never taken |
| Claim refused | Not ours |
| `recover()` or `assertSubmittable()` throws (`:1116-1143`) | Released |
| Build, sign, token, 429, auth or permission failure (`:1218-1231`) | Released, attempts closed `failed` |
| Accepted and rows saved, or rejected (`:1206-1216`) | Released |
| Timeout, 5xx, 408, or an unknown error after the POST started, or rows failing to save after acceptance (`:1200-1207`, `:1221-1223`) | Kept, then shortened. The pending attempt guards from here |
| Process killed | Expires at claim + `lock_seconds`. A pending attempt exists if `beforeSend` ran |

**Owner passed in (the job).** New rule: **the holder releases.** The job sets an internal flag on
the client. With it, `submitDocuments()` neither releases nor shortens, and the job does both at
the outcome. Without the flag (any app that passes its own owner to `forParents()`) the current
behaviour holds, so this is compatible.

| Job exit (`src/Jobs/SubmitDocuments.php`) | Mark |
|---|---|
| Mark row check before sending: released, or taken by another send since (new, see below) | The job is over: its own other marks are released (owner-checked). The released or taken one is left as it is |
| Run marker `done` (`:168`) | Untouched (already released) |
| Run marker `posting`, redelivered after a crash mid-POST (`:170-177`) | Shortened, then `ambiguous` announced |
| Run marker `accepted` (`:179-185`) | Released, then `SubmissionAccepted`. With no rows: shortened, then `ambiguous` |
| Parent deleted, environment changed, client fails to resolve (`:230-257`) | Released (as today) |
| Nothing left to send, all restored earlier (`:260`) | Released |
| `RunSupersededException` (`:277-284`) | **Untouched**: shared with the copy that took over |
| Pending `recovered` (`:287`) | Released |
| Pending `still_checking`/`lookup_failed` with retries left (`:290-298`) | **Kept** across the release (new: today it is freed) |
| Pending refused or retries used up (`:300`) | Released. The pending attempt stays the guard |
| `MyinvoisInFlightException` (`:304-308`) | Owner-checked release: frees ours if `assertSubmittable()` refused, no-op if another owner holds it |
| Throttled, or token/429 with retries left (`:309-313`, `:372-379`) | **Kept** across the release (new) |
| Token/429 retries used up (`:381`) | Released |
| Ambiguous POST failure (`:365-369`) | Shortened |
| Auth or permission failure (`:387`) | Released |
| Unknown exception (`:320-330`) | POST started: shortened. Otherwise released |
| Result handled: accepted and/or rejected (`:332-340`) | Released in a `finally`, before the events, so a listener already sees the parent free |
| Exception escaping `submit()`, before the queue's backoff retry (`:193-200`) | Kept (the retry runs, or `failed()` follows) |
| `failed()`: worker timeout, `retryUntil`, `$maxExceptions` (`:347-352`) | Shortened, then `ambiguous` |
| Superseded copy releasing itself (`:210-214`) | Untouched |

**`queueSubmission()`** (`Myinvois.php:275-326`):

- a claim refused throws `MyinvoisInFlightException`;
- `assertSubmittable()` or the dispatch throwing releases the mark;
- inside a caller's transaction, see §4.

**Crash, killed worker, lost job.** The mark expires at the latest about 67 minutes after dispatch.
A POST that may have left has a pending attempt, recorded in `beforeSend` before the request
(`Myinvois.php:1180-1186`), which recovery then looks up. A **lost job** (a queue backend that drops
it) is covered by expiry only. The manual release below shortens that.

**Manual release.** `releasePendingAttempts()` (`Myinvois.php:396-410`) already takes the lock for
a moment, so it is now refused while a queued job holds the mark. That is correct: the job settles
a pending attempt on its own (adopt, or `not_found` within `CHECK_MINUTES`) or ends in
`SubmissionFailed::PENDING`, which releases the mark. A new `Myinvois::releaseSubmissionLock($parent, ?$preprod, $meta)` (an
admin "unlock", stored in `meta`) frees a mark whose job is lost. It also covers mixed-version
deploys (§6). Open question Q4.

### Mark row check before sending (new)

The payload of a new job says that a mark row was written for it (a property that defaults to false,
so jobs queued by an older version skip the check). After the run marker check and before
`ensure()`, such a job reads the rows of its parents:

| Row | The job |
|---|---|
| Its own owner, still unreleased (held, or lapsed) | Carries on; `ensure()` extends or re-takes it |
| Its own owner, released with a job outcome | Finished already: stops silently, like `done`. Durable across `cache:clear` |
| Its own owner, released by hand (`released`) | Does not send. Fires `SubmissionFailed` (`error`) |
| Another owner, held or free | Does not send: someone sent or claimed since, so the payload may be stale. Fires `SubmissionFailed` (`in_flight`) |

Without the third and fourth rows, a job that was only slow, not lost, could send an old payload
after a hand unlock had let the app edit or resend the document.

### The cache run marker and `cache:clear`

The run marker (`claimed:<run id>` → `posting` → `accepted` → `done`,
`SubmitDocuments.php:580-748`), the restored-numbers list (`:511-514`) and the retry counters are
all cache. A clear during a run loses them. With this plan:

- **A second POST is still prevented.** The mark keeps other senders out. A redelivered copy of
  the *same* job passes `ensure()`, but `recover()` finds the first copy's pending attempt and looks
  it up rather than posting blind (`still_checking` → retry → adopt).
- **A finished job redelivered after a clear** would run again. The mark row check below stops it.
- **What is left, accepted, rare and documented:** a false `SubmissionFailed` (`in_flight` or
  `ambiguous`) next to a real `SubmissionAccepted`, which is already the documented overlap. Also
  extra token/429 retries, still bounded by `retryUntil`.

Moving the run marker into the table (a `run_state` column) is a possible follow-up. It is out of
scope here: the marker has to outlive the mark by 24h, and the superseded-copy logic is subtle and
well tested as it stands.

## 3. Relation to `SubmissionLock`

**Replace its store; do not run two locks.** With both a cache lock and a DB mark, one is always
redundant, and every path would need an order and a rule for which one wins. Instead:

- `SubmissionLock::acquire/ensure/release/assertSubmittable/key/seconds` keep their signatures and
  semantics. `acquire()` gains an optional `?int $seconds`.
- The backing is the table when `SubmissionLock::durable()` (has the table, remembered once true,
  like `SubmitAttempts::available()`, `SubmitAttempts.php:84-88`) and the cache otherwise.
- **`lock_seconds`** keeps its meaning: how long a lock lives if nothing releases it, for
  synchronous holds, and how long a hold lasts after an ambiguous failure. The queued hold is
  derived from the job's constants and is not configurable.
- **`lock_store`** still holds the run marker, the counters, the poll guard
  (`PollSubmission.php:171`) and the cache fallback.
- `key()` stays: it is the cache key in fallback mode, and a stable name for logs.

**Owner tokens:** the same 32-hex token, the same flow. `queueSubmission()` → job payload
(`lockOwner`) → `forParents($models, $owner)` → `ensure()`.

## 4. Concurrency (MySQL InnoDB, REPEATABLE READ)

- **All or nothing:** the claim runs in one transaction on the lock connection. A refusal rolls it
  back, so nothing is half-taken.
- **No deadlock between claimers:** keys are locked in sorted order, and each with an **exclusive**
  lock from the first statement. There is never a shared-to-exclusive upgrade, so there is no
  classic `INSERT IGNORE` deadlock.
- **No gap locks:**
  - every locking statement is an equality on the full primary key, on a row that exists by then,
    because the upsert comes first;
  - a new row takes only an insert-intention lock, and those do not block each other;
  - no package statement does a locking read of a missing key;
  - the table is separate from the cache table, so nothing here can stall cache or rate-limiter
    writes.

  To check on MySQL 8 with `performance_schema.data_locks` (phase 4).
- **"Is it held?" read** (`Myinvois::submissionHeld()`, §5):
  - outside a transaction on the lock connection: a plain read, always fresh, no locks;
  - inside one: a plain read would see the transaction's snapshot and could miss a mark claimed
    since, so it does the same no-op upsert, then reads `FOR UPDATE`. That is a record lock until
    the caller commits, so a concurrent claim waits for the save. That is the serialisation an edit
    guard wants.

  The upsert is idempotent and the row is permanent anyway. An app that checks several parents in
  one save passes them in one call, which sorts them.
- **A caller inside a transaction, same connection (the default).** The claim is a savepoint:
  - others cannot see it until commit, but a competing claim **waits** on the row lock, so it
    cannot slip past;
  - a rollback erases it together with the `afterCommit` job, which is exactly right;
  - the nested-transaction limitation in today's README goes away for the mark, because nothing
    depends on `afterRollBack` any more;
  - the cost: the row lock lasts as long as the caller's transaction.

  `submitDocuments()` inside a transaction would hold the row lock through the HTTP call. The README
  already advises against that.
- **A separate lock connection** (optional, `services.myinvois.lock_connection`, on the
  `attempts_connection` precedent, `MyinvoisSubmitAttempt.php` `getConnectionName()`):
  - the mark commits at once, and reads take no locks;
  - but a caller rollback leaves it held, so `queueSubmission()` keeps its `afterRollBack` release,
    and a nested-commit-then-outer-rollback lapses only at expiry (about 67 minutes; the hand unlock
    helps).

  The recommendation is the default connection (Q2).
- **Unchanged limit:** `assertSubmittable()` is a plain read, so a caller already in a transaction
  can still miss a document row committed after its snapshot. That is true today.
- **SQLite (tests):** `lockForUpdate()` compiles to nothing, writers serialise on the file, and the
  upsert is `ON CONFLICT … DO UPDATE`. The logic is tested there; the lock behaviour is checked on
  MySQL. **PostgreSQL:** `ON CONFLICT`, row locks only, no gap locks.

## 5. Public API

Unchanged: `queueSubmission()`, `forParents()`, `submitDocuments()`, every `SubmissionLock` method,
`hasPendingAttempt()`, `releasePendingAttempts()`, exceptions and events (the payloads do not change).

New, additive (names to settle, Q3):

- `Myinvois::claimSubmission(array $parents) : string`: the environment comes from `clientFor()`,
  as in `queueSubmission()`. For apps that must claim **before** reading the documents and building
  the payload.
- `queueSubmission(…, ?string $owner = null)`: queue under a mark the caller already holds. It
  extends the mark to the queued hold. **The caller releases** it if the call throws.
- `Myinvois::releaseSubmission(array $parents, string $owner)`: for parents the app left out after
  claiming.
- `Myinvois::submissionHeld(Model $parent, ?bool $preprod = null) : bool`: transaction-aware (§4).
  It is the mark only; `hasPendingAttempt()` stays separate, so an app can word its two messages
  differently ("queued" and "being checked").
- Trait: `$parent->isMyinvoisSubmissionHeld()`, and `$parent->isMyinvoisSendLocked()` = held **or**
  pending attempt, the single edit/void guard.
- `Myinvois::releaseSubmissionLock($parent, ?$preprod, array $meta = [])`: the admin unlock (Q4).

Behaviour changes to note in the CHANGELOG:

- a queued send now blocks another send of the same parent, and `releasePendingAttempts()`, until
  its outcome (up to about 67 minutes) instead of 5 minutes;
- the mark is released before the outcome events fire.

**`MyinvoisFake`** calls `SubmissionLock` directly (`src/Testing/MyinvoisFake.php:137-167`), so it
honours the mark with no change. Possible addition: `assertSubmissionHeld($parent)` (Q5).

## 6. Migration and upgrade

- `database/migrations/myinvois_005_myinvois_submission_locks.php`, guarded by `hasTable` like
  001-004. Migrations load through `loadMigrationsFrom()` (`src/MyinvoisServiceProvider.php:21`),
  so a host's `php artisan migrate` picks it up; nothing is published.
- **Table missing:** the cache lock exactly as today, and a single `Log::warning` per process. No
  breakage.
- **Deploy window:**
  - jobs queued by the old version carry a cache-only owner. A new worker's `ensure()` finds the row
    free and takes it, and releases it at the outcome. The old cache lock lapses at its TTL and
    nobody reads it.
  - jobs queued by the new version on an **old worker** (deploy without `queue:restart`): the old
    worker never releases the row, so the parent stays held until expiry (about 67 minutes) or a
    hand unlock.

  Upgrade note: run `migrate`, then `queue:restart`, which the README's deploy steps should say.
- `down()` drops the table, and the code falls back to the cache.

## 7. Tests

Feature tests on SQLite (testbench), extending `ParentLinkAndLockTest`, `QueuedSubmissionTest`,
`QueueRunMarkerTest`, `QueueHardeningTest`, `SubmitAttemptTest`, `MyinvoisFakeQueueTest` and
`MigrationTest`:

- Claim is all-or-nothing over overlapping parent sets; an owner-checked release; an expired mark
  is taken over; `ensure()` extends, re-takes when free and refuses another owner.
- **`Cache::flush()` between `queueSubmission()` and the job:** a second `queueSubmission()` is
  still refused, and the job still submits and then releases.
- One test per row of the job table in §2: released, kept, shortened or untouched. A listener on
  `SubmissionAccepted`/`SubmissionFailed` asserts the mark is already free.
- Held across `retryLater()`: during the release window, another `queueSubmission()` is refused.
- `failed()` and ambiguous: shortened to `lock_seconds`, with the attempt still pending.
- Mark row check: a finished job redelivered after `Cache::flush()` does nothing; after a hand
  unlock, or after another send has claimed the parent, the old job does not POST and fires
  `SubmissionFailed`; a payload from an older version skips the check.
- `queueSubmission()` inside `DB::transaction()` that rolls back leaves no held row; a nested
  commit followed by an outer rollback leaves none either. With a separate `lock_connection`, the
  `afterRollBack` release still runs.
- `releasePendingAttempts()` is refused while a job holds the mark, and allowed after its outcome.
- An old payload (owner never written to the table) takes a free row.
- Fallback: with the table dropped, the existing lock tests pass unchanged.
- `claimSubmission()` then `queueSubmission(owner:)`; `submissionHeld()` and the trait helpers;
  `releaseSubmissionLock()` stores `meta`.
- `MigrationTest`: columns, composite primary key, idempotent.
- `BoostGuidelineTest` still compiles.

**MySQL-only group** (skipped unless `DB_CONNECTION=mysql`; there is no CI workflow in the repo
today, so it is run by hand before tagging):

- `performance_schema.data_locks` shows only record locks (no `GAP`) for claim, ensure, release
  and `submissionHeld()` inside a transaction, on both new and existing rows;
- two connections, a claim waits for a guard's transaction and then refuses;
- two multi-parent claims in opposite input order do not deadlock;
- a lock-wait timeout surfaces as `MyinvoisInFlightException`.

## 8. Version

**Minor, v1.10.0** (latest tag v1.9.0):

- the migration is additive and auto-loaded;
- every signature is unchanged and the new parameters are optional;
- the behaviour without the table is identical;
- the new blocking is the feature the issue asks for.

It would be major only if `SubmissionLock`'s cache API went away, or if `submitDocuments()` stopped
releasing a caller-passed owner for everyone. The plan does neither.

## Phases

1. **Table and durable `SubmissionLock`.** Add the migration, a small internal model or query class,
   and the DB backend behind the existing methods, with the fallback. Synchronous sends become
   durable at once.
   *Verify:* the full suite stays green, plus the new lock, flush and fallback tests and `MigrationTest`.
2. **Queued hold.**
   - `queueSubmission()` claims with the queued expiry; add the job's window constants;
   - add the client flag "the holder releases" and wire the job's exit paths (§2 table);
   - release before events; shorten when ambiguous and in `failed()`; add the mark row check.

   *Verify:* the job exit-path tests, flush tests and transaction tests; existing queue tests green.
3. **App-facing API.** Add `claimSubmission()`, `queueSubmission(owner:)`, `releaseSubmission()`, the
   transaction-aware `submissionHeld()`, the trait helpers, `releaseSubmissionLock()` and the fake
   assertion.
   *Verify:* their feature tests.
4. **MySQL check and docs.**
   - run the MySQL group;
   - update the README (lock section, upgrade note, deploy order), the boost guideline, CLAUDE.md
     and `docs/` if a behaviour is LHDN-relevant (none expected);
   - CHANGELOG and tag.

   *Verify:* the MySQL group passes with no gap locks; `BoostGuidelineTest`.

## Assumptions

- The InnoDB locking claims in §1 and §4 come from the MySQL 8 reference manual ("Locks Set by
  Different SQL Statements"). They have not yet been checked on a live server here; phase 4 does that.
- Host apps run the default REPEATABLE READ isolation and a shared database for web and workers.
- Laravel stores `retryUntil` in the payload at dispatch. So a job cannot start a run after
  dispatch + 1 hour, and that bounds the queued expiry.
- No host app calls `forParents($parents, $owner)` with its own owner today: neither app reviewed
  does. The plan keeps that path compatible anyway.

## Decisions on the questions

TJ approved every recommendation below (2026-12-10): Q1 yes, Q2 default connection with an optional
`lock_connection`, Q3 names as proposed, Q4 yes, Q5 yes, Q6 shorten, Q7 no.

- **Q1. A new table `myinvois_submission_locks` (composite primary key, rows kept)?**
  Recommended: yes, as specified in §1.
  Alternatives:
  - delete rows on release: smaller, but guards and claims then gap-lock missing keys;
  - a `queued` state on the attempts table: see §1.
- **Q2. Which connection holds the mark?**
  Recommended: the default connection, with an optional `services.myinvois.lock_connection`. The
  reason is that the mark then rolls back with the caller's transaction, together with the
  discarded `afterCommit` job. A separate connection is visible at once, but can strand a mark for
  about 67 minutes after a nested rollback.
- **Q3. Names of the new API** (`claimSubmission`, `releaseSubmission`, `submissionHeld`,
  `isMyinvoisSubmissionHeld`, `isMyinvoisSendLocked`, and the `queueSubmission` `owner:` parameter).
  Recommended: as proposed, with `isMyinvoisSendLocked()` as the one guard the README shows.
- **Q4. A hand unlock `releaseSubmissionLock()` for a lost job or a mixed-version deploy?**
  Recommended: yes, admin-only by convention, with `meta` stored like `releasePendingAttempts()`.
  Without it, a lost job blocks the parent for about 67 minutes.
- **Q5. Fake additions** (`assertSubmissionHeld`)?
  Recommended: yes, small.
- **Q6. After an ambiguous failure, shorten to `lock_seconds`, or hold to expiry?**
  Recommended: shorten. The pending attempt is the durable guard, and holding for an hour would
  block the resubmit that settles it.
- **Q7. Move the run marker into the table now?**
  Recommended: no, follow-up only. The mark row check covers the realistic case.
