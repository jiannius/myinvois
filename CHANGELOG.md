# Changelog

## Unreleased

The "send in flight" lock is now durable, and a queued send holds it until it has an outcome.

### Upgrade notes

- Run `php artisan migrate`, then `php artisan queue:restart`, in that order. The new migration adds
  the `myinvois_submission_locks` table. A worker still running the old code never frees the lock of
  a job queued by the new code, so that document stays locked until the lock expires (about 67
  minutes).
- Until the migration has run, locks stay in the cache and behave as before, and a warning is logged.

### Changed

- The submission lock lives in the database, so `cache:clear` no longer frees it while a send is in
  progress.
- The lock can have its own database connection: `services.myinvois.lock_connection`. By default it
  uses the default connection, so a lock taken inside your transaction is undone by its rollback.
- A send inside your own database transaction is refused (`MyinvoisInFlightException`) if another
  request used that document since the transaction began. Start a new transaction and try again.
- A database deadlock or lock-wait timeout inside your own transaction surfaces as the database
  error, not as `MyinvoisInFlightException`.
- A queued send (`queueSubmission()`) now blocks other sends of the same document, and
  `releasePendingAttempts()`, until it has an outcome: accepted, rejected, failed or given up,
  including while it waits to retry. That was about 5 minutes before; if the job is lost, the lock
  expires about 67 minutes after the send was queued.
- The lock of a queued send is free by the time `SubmissionAccepted` or `SubmissionFailed` fires.
- After a failure that may have reached MyInvois (a timeout or a 5xx), the lock is held for
  `services.myinvois.lock_seconds` (300 by default), as before.
- A queued job no longer sends if its lock was released, or another request used the document, after
  it was queued. It fires `SubmissionFailed` instead.
