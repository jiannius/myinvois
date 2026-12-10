# Jiannius MyInvois SDK

A Laravel SDK for the Malaysian LHDN MyInvois e-invoicing API. Handles authentication, UBL 2.1 document building, XAdES digital signing, submission, and lifecycle tracking against both the production and preprod (sandbox) MyInvois portals.

## Requirements

- PHP ^8.3
- Laravel ^13.0
- A MyInvois client ID, client secret, private key, and X.509 certificate registered against your company TIN on the [MyInvois portal](https://myinvois.hasil.gov.my) (or the [preprod portal](https://preprod.myinvois.hasil.gov.my))

Host apps still on Laravel 12 should pin the `^0.1` release line — the `^1.0` line is L13-only.

## Installation

```bash
composer require jiannius/myinvois
```

The package's service provider is auto-discovered via Laravel's package discovery — it also auto-loads its migrations. Just run:

```bash
php artisan migrate
```

The migrations are idempotent (each short-circuits if its table or column already exists), so it's safe even if you've already created a table by other means. Run `php artisan migrate` after every upgrade of the package too (see [Upgrading to the database lock](#upgrading-to-the-database-lock)).

## Configuration

Add a `myinvois` section to `config/services.php`:

```php
'myinvois' => [
    // Production credentials
    'client_id' => env('MYINVOIS_CLIENT_ID'),
    'client_secret' => env('MYINVOIS_CLIENT_SECRET'),

    // Preprod (sandbox) credentials — falls back to client_id / client_secret if not set
    'preprod_client_id' => env('MYINVOIS_PREPROD_CLIENT_ID'),
    'preprod_client_secret' => env('MYINVOIS_PREPROD_CLIENT_SECRET'),

    // Force preprod on/off. If not a boolean, the SDK auto-selects preprod
    // whenever app()->environment() != 'production'.
    'preprod' => env('MYINVOIS_PREPROD'),

    // PEM private key and X.509 certificate used for XAdES signing, read from files
    // (see "Private key and certificate files" below)
    'private_key_path' => env('MYINVOIS_PRIVATE_KEY_PATH'),
    'certificate_path' => env('MYINVOIS_CERTIFICATE_PATH'),

    // Or the PEM content itself; ignored when the matching path above is set
    'private_key' => env('MYINVOIS_PRIVATE_KEY'),
    'certificate' => env('MYINVOIS_CERTIFICATE'),

    // Your own company TIN. When setOnBehalfOf() is called with this TIN,
    // the SDK clears the on-behalf-of header (since you ARE this taxpayer).
    'client_tin' => env('MYINVOIS_CLIENT_TIN'),

    // Optional HTTP timeouts in seconds (token request and every API call).
    // Defaults: connect_timeout 10, timeout 60. Zero, negative and non-numeric
    // values are ignored (the default is used instead).
    'connect_timeout' => env('MYINVOIS_CONNECT_TIMEOUT', 10),
    'timeout' => env('MYINVOIS_TIMEOUT', 60),

    // Queued submission and status sync (all optional, see "Queued submission" below)
    'queue_connection' => env('MYINVOIS_QUEUE_CONNECTION'), // null = the app's default connection
    'queue' => env('MYINVOIS_QUEUE'),                       // null = the connection's default queue
    'lock_seconds' => 300,                                  // in-flight lock life when nothing releases it (see "The in-flight lock")
    'lock_connection' => env('MYINVOIS_LOCK_CONNECTION'),   // database connection of the lock table; null = default connection
    'lock_store' => env('MYINVOIS_LOCK_STORE'),             // cache store for the jobs' markers and counters (and the lock until migrated); null = default store
    'attempts_connection' => env('MYINVOIS_ATTEMPTS_CONNECTION'), // connection of the submit attempts; null = default connection
    'sync_schedule' => null,                                // null = off; 'hourly' or a cron expression to schedule myinvois:sync
    'sync_limit' => 100,                                    // max submissions checked per myinvois:sync run
    'lookup_pages' => 5,                                    // documents/recent pages (of 100) read by the recovery lookup; at most 12
],
```

## Private key and certificate files

Keep the key and certificate in files on the server, not as multi-line values in `.env`: a `grep`, a `cut` or a parse error on `.env` prints parts of the key.

```dotenv
MYINVOIS_PRIVATE_KEY_PATH=/etc/myinvois/private.key
MYINVOIS_CERTIFICATE_PATH=/etc/myinvois/certificate.pem
```

Where to keep them:

- **Outside the web root and outside git.** A folder outside the app (like `/etc/myinvois/`) also survives deploys that replace the app folder.
- **Owned by the user the app runs as, mode `600`** (`chmod 600`, and `700` on the folder). Whatever submits must be able to read them: PHP-FPM for `submitDocuments()` in a request, the queue worker for `queueSubmission()`, and any command of yours that submits.
- Use **absolute paths**: a relative path resolves differently for a web request and a worker.
- Each file holds **one PEM block**: the private key (not passphrase protected) in one, the certificate in the other. A certificate file that also contains a private key is refused, because the certificate is embedded in the document sent to LHDN.

How they are used:

- The package reads the files **when it signs**, never in config, so `php artisan config:cache` stores only the paths.
- **The path wins** when both `private_key_path` and `private_key` are configured (same for the certificate). A file that is missing, unreadable or empty throws a plain `\Exception` naming the setting, before anything is sent; there is no fallback to the value.
- A value passed to `setPrivateKey()` / `setCertificate()` still wins over the configured path, so apps that sign with per-org keys are not affected. Passing `null` falls back to config.
- The same two files serve production and preprod, like the value settings.

### Moving from the value settings

1. Add `private_key_path` and `certificate_path` to the `myinvois` section of `config/services.php` (see [Configuration](#configuration)). Without these lines the env variables do nothing.
2. On each server, copy the PEM files into place with the owner and mode above. If the only copy is in `.env`, write the files from the config as the app user, without printing them:

   ```bash
   php artisan tinker --execute='umask(0077); file_put_contents("/etc/myinvois/private.key", config("services.myinvois.private_key")); file_put_contents("/etc/myinvois/certificate.pem", config("services.myinvois.certificate"));'
   openssl pkey -in /etc/myinvois/private.key -noout            # prints nothing when the key is good
   openssl x509 -in /etc/myinvois/certificate.pem -noout -enddate
   ```

3. Set the two `*_PATH` variables and delete `MYINVOIS_PRIVATE_KEY` and `MYINVOIS_CERTIFICATE` from `.env`.
4. Run `php artisan config:cache` (a cached config still holds the old values until you do) and `php artisan queue:restart`.

Check your own code too: anything that reads `config('services.myinvois.private_key')` or `certificate` (for example to decide whether signing is set up) now gets `null`.

## Quick start

Submit the bundled sample document against preprod:

```php
$response = app('myinvois')->submitDocuments('sample');
```

That builds a fully populated test invoice from `Helpers/Sample::build()`, signs it with your configured cert, and POSTs to MyInvois. The response includes the submission UID and per-document acceptance/rejection.

## Resolving the SDK

The package binds a singleton-ish `myinvois` key to a fresh `Myinvois` instance:

```php
$myinvois = app('myinvois');
```

You can override any of the configured settings per-instance via fluent setters:

```php
$response = app('myinvois')
    ->setClientId('...')
    ->setClientSecret('...')
    ->setPrivateKey($pem)
    ->setCertificate($pem)
    ->setPreprod(true)
    ->submitDocuments($documents);
```

| Setter | Purpose |
|---|---|
| `setClientId($value)` | OAuth2 client ID |
| `setClientSecret($value)` | OAuth2 client secret |
| `setPreprod($bool)` | Force preprod (true) or production (false). Omit to auto-detect via `app()->environment()`. |
| `setOnBehalfOf($tin, $brn = null)` | For intermediaries — submit as if logged in as another taxpayer. `$brn` is only used when `$tin` matches the IG-prefix intermediary format. |
| `setPrivateKey($pem)` | PEM-encoded RSA private key, as content, not a path (only needed for `submitDocuments`). Wins over the [configured file](#private-key-and-certificate-files). |
| `setCertificate($pem)` | PEM-encoded X.509 certificate, as content, not a path (only needed for `submitDocuments`). Wins over the [configured file](#private-key-and-certificate-files). |
| `setConnectTimeout($seconds)` | Seconds to wait to establish the connection (default 10). Overrides `services.myinvois.connect_timeout`. An invalid value (zero, negative, non-numeric) is ignored. |
| `setTimeout($seconds)` | Seconds to wait for the whole request, token request included (default 60). Overrides `services.myinvois.timeout`. An invalid value (zero, negative, non-numeric) is ignored. |
| `setFailedCallback(fn)` | Closure invoked when an API call returns a non-2xx response. Receives the `Illuminate\Http\Client\Response`; whatever it returns replaces the original response. |

## Submitting documents

`submitDocuments($documents)` accepts an array of document arrays (see [Document shape](#document-shape) below) and runs the full pipeline:

1. UBL 2.1 schema build (`Helpers\UBL::build`)
2. XAdES enveloped signature (`Helpers\Signature::build`)
3. SHA-256 hash + base64 encode
4. POST to `/api/v1.0/documentsubmissions`
5. Create one `myinvois_documents` row per accepted document (or one per *line item* for consolidated submissions, see below)
6. Poll the submission up to 3 times (2s intervals) to flip `submitted` → `valid` / `invalid` immediately (skip with `withoutPolling()`, or hand the whole thing to a queue, see [Queued submission](#queued-submission))

```php
$result = app('myinvois')->submitDocuments([
    [
        'number' => 'INV-2026-0001',
        'issued_at' => now(),
        'document_type' => \Jiannius\Myinvois\Helpers\Code::documentTypes()->value('Invoice'),
        'document_version' => \Jiannius\Myinvois\Helpers\Code::documentVersions()->value('Invoice'),
        'currency' => 'MYR',
        // ... supplier, buyer, line_items, totals, etc.
    ],
]);

// $result['myinvois_documents'] is a Collection<MyinvoisDocument>
// $result['response']           is the raw MyInvois API response
```

### Consolidated submissions

When **every** line item across all submitted documents has only classification code `004`, the SDK treats it as a consolidated submission and creates one `myinvois_documents` row per **line item** (using `description` as `document_number` and the parent invoice number as `consolidate_number`), rather than one row per document.

`document_number` holds 255 characters, so a longer description is **stored cut** to its first 255 (the XML/JSON sent to MyInvois keeps the whole description). The row, `Myinvois::rowNumbers()` and the events' `documentNumbers` all carry the cut value: if you look a row up by description, use `mb_substr($description, 0, 255)`. Parent keys are still the whole description. LHDN's own limit for a line description is [300 characters](https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/) (see below).

**Line descriptions over 300 characters are refused** (since v1.9.0), on every document, consolidated or not. `submitDocuments()` and `queueSubmission()` throw `InvalidArgumentException` before anything is sent, e.g. `Line 2 of INV-0001 has a description of 301 characters. MyInvois allows at most 300.` The count is of the text as sent (trimmed, repeated spaces collapsed), and the text is never cut. `validator()` reports the same message on `line_items.{key}.description`.

To link a consolidated document's rows to a parent (`forParents()` / `queueSubmission()`), key the parent by the **document number**: that parent then owns every line's row. Keying each line by its `description` still works, but only when that description names nothing else in the batch. If two documents both have an "Audit Services" line, or a line is named like another document's number, the call throws `InvalidArgumentException` before anything is sent, instead of linking a row to the wrong parent.

### Failure handling

A non-2xx response (other than 403) from MyInvois passes through `failedCallback` if set:

```php
app('myinvois')->setFailedCallback(function ($response) {
    Log::error('MyInvois call failed', [
        'status' => $response->status(),
        'body' => $response->body(),
    ]);
    return $response;
});
```

Failures surface as typed exceptions under `Jiannius\Myinvois\Exceptions`. All extend `MyinvoisException` (a `RuntimeException`), so `catch (\RuntimeException)` / `catch (\Exception)` keep working.

| Exception | Raised for |
|---|---|
| `MyinvoisInFlightException` | A parent was refused: another submission holds its [lock](#the-in-flight-lock), its latest submission is already `submitted` / `valid` (`forParents()` / `queueSubmission()`), or a claim cannot be used. Also thrown by `claimSubmission()` and `releasePendingAttempts()`. Raised before anything is sent. |
| `MyinvoisPendingAttemptException` | A subclass of the above. An earlier submission of the parent may have reached LHDN unrecorded, and the lookup refused to resend it or restored it. See [Recovering a submission that wasn't recorded](#recovering-a-submission-that-wasnt-recorded). |
| `MyinvoisUnavailableException` | Network failure or timeout (`getReason()` holds the connection error text with URL query strings stripped; the original exception is not chained), HTTP 5xx, HTTP 429 (`getRetryAfter()`), a 408 or 429 from the token endpoint, or a 200 from the token endpoint with no token. Transient: show "try again later". |
| `MyinvoisAuthenticationException` | Any 4xx from the OAuth token endpoint except 408/429 (e.g. `invalid_client` becomes *"MyInvois rejected the API credentials…"*, and `unauthorized_client` with an on-behalf-of TIN set becomes *"…not authorised to act on behalf of taxpayer TIN … on the preprod/production environment…"*; see `getTokenErrorMessage`), or a 401 from an API call that is still a 401 after one retry with a fresh token. |
| `MyinvoisPermissionException` | HTTP 403 (`Permissions denied from MyInvois Portal`). Does not run `failedCallback`. |

Each carries `getStatus()` (HTTP status, `null` for a network failure), `getEndpoint()` (never includes a query string), `getResponseBody()` (raw, may be HTML) and `getResponseData()` (decoded JSON or `null`). The message never contains the raw body. The original Laravel/Guzzle connection exception is deliberately **not** chained (`getPrevious()` is `null`): it carries the request, including the `Authorization` header.

On a 401 from an API call the cached access token is discarded and the call is retried **once** with a freshly requested token. Only a second 401 throws `MyinvoisAuthenticationException`. A 403 is never retried.

Any other 4xx (400, 404, 422…) is an ordinary LHDN answer and is **returned**, not thrown: for example a validation rejection from `submitDocuments()` comes back as the JSON body, and `validateTaxpayerTIN()` returns `false` on a 404. `cancelDocument()` / `getDocumentDetails()` do not write a non-2xx response onto the local `myinvois_documents` row.

`failedCallback` runs once per call, on the final response (after the 401 retry, if any), for every non-403 failure; if it returns a successful response that response is used and nothing is thrown. If the response is still a 401 / 429 / 5xx afterwards, the exception is thrown. It is not used for the token request.

Every call to MyInvois (the token request and each API call) has a connect timeout and a total timeout, so a hung connection fails instead of blocking your request or queue worker. Laravel's own HTTP client defaults were already 10s connect / 30s total; the SDK now sets them explicitly to 10s / 60s and makes them configurable via `setConnectTimeout()` / `setTimeout()` or `services.myinvois.connect_timeout` / `services.myinvois.timeout` (the setter wins over config, config over the default). Invalid values, from either the setter or config (zero, negative, non-numeric), are ignored and the next source in that order is used, because 0 would mean "wait forever". A timeout throws `MyinvoisUnavailableException`. The 60s total is generous on purpose so a slow but valid `submitDocuments()` of a large batch is not cut off; raise it if your batches are bigger.

The status poll that `submitDocuments()` runs after LHDN accepts a submission uses a shorter total timeout of 15s (or your configured timeout, if that is lower), so the worst case for `submitDocuments()` stays reasonable. A direct `getSubmission()` call is not affected and uses the normal timeout.

**After an `Unavailable` error from `submitDocuments()` the submission may already have reached LHDN** (a timeout can happen after LHDN accepted the request). With parents given (`forParents()` / `queueSubmission()`) the package checks this for you before the next submission (see [Recovering a submission that wasn't recorded](#recovering-a-submission-that-wasnt-recorded)); without them, check with `getSubmission()` or `getRecentDocuments()` before resubmitting. Once LHDN has accepted a submission, the follow-up status polling never throws: if it fails, the local rows stay `submitted` and `submitDocuments()` returns normally; call `getSubmission()` later to refresh them.

Configuration errors (missing client id / secret, missing private key / certificate, missing sandbox credentials) are **not** converted: they are still thrown as a plain `\Exception`.

**Known limitation:** `MyinvoisFake` (the test double) cannot simulate these failures yet; test your error handling with `Http::fake()` against the real class.

Preprod and prod credentials never fall back to one another: requesting preprod without sandbox credentials throws `Missing MyInvois sandbox (preprod) Client ID / Client Secret` rather than silently using prod creds against the preprod endpoint.

A `failedCallback` that returns anything other than a response (for example `null`, because it only logs) no longer crashes the call: the original failed response is kept and handled as if there were no callback.

## Queued submission

`submitDocuments()` is still the plain, synchronous call: it posts, saves the rows, then waits for LHDN's verdict inline (a couple of seconds per submission). That is fine for one document, but a big batch in a web request can time out, and nothing stops two users submitting the same document at once. For those cases, queue it.

### What changes for you

1. Implement `ResolvesMyinvoisClient` on the model that owns an invoice (the "parent"). It is how the package gets the right credentials back later, on a queue worker, without any key, secret or token ever sitting in a job payload.
2. Call `Myinvois::queueSubmission($documents, $parents, $context)` instead of `submitDocuments()`.
3. Listen to the outcome events.
4. Opt in to the status sweep with `sync_schedule`.

Everything is additive: apps that keep calling `submitDocuments()` see no change.

### 1. Tell the package how to build your client

```php
use Jiannius\Myinvois\Contracts\ResolvesMyinvoisClient;
use Jiannius\Myinvois\Models\Traits\HasMyinvoisDocument;
use Jiannius\Myinvois\Myinvois;

class Invoice extends Model implements ResolvesMyinvoisClient
{
    use HasMyinvoisDocument;

    public function configureMyinvoisClient(Myinvois $client) : Myinvois
    {
        $org = $this->branch->org;                       // use loadMissing() if you want to avoid extra queries

        return $client
            ->setOnBehalfOf($org->tin, $org->brn)
            ->setClientId($org->myinvois_client_id)
            ->setClientSecret($org->myinvois_client_secret)
            ->setPrivateKey($org->myinvois_private_key)
            ->setCertificate($org->myinvois_certificate)
            ->setPreprod($org->myinvois_preprod);
    }
}
```

Set whatever differs per submitter; anything you leave out falls back to `config('services.myinvois.*')`. A parent that does not implement the contract simply uses the config cascade. `Myinvois::clientFor($model)` returns the configured client (a fresh `app('myinvois')`, so `Myinvois::fake()` applies) and is public if you need it elsewhere. `configureMyinvoisClient()` runs once per distinct parent in a call (for the single-client check, then again on the worker), so keep it cheap: no network calls, and `loadMissing()` rather than fresh queries.

### 2. Queue the submission

```php
use Jiannius\Myinvois\Myinvois;

Myinvois::queueSubmission(
    documents: [$document],                    // the flat document contract; validate it first
    parents: ['INV-2026-0001' => $invoice],    // document number => model
    context: ['batch_id' => $batch->id],       // optional, scalars/arrays; comes back in every event
);
```

- `parents` maps each **document number** to its model. For a consolidated document that parent owns every line's row; you may key each line by its `description` instead, as long as no other document of the batch uses that description (see [Consolidated submissions](#consolidated-submissions)). Every row must have a parent, otherwise `InvalidArgumentException` is thrown before anything happens.
- All documents in one call must be submitted by the same client (the same org). The call compares each parent's resolved client id, on-behalf-of and environment and throws `InvalidArgumentException` on a mismatch, before anything is locked. Queue one call per org. `forParents()` enforces the same rule.
- The call takes the [in-flight lock](#the-in-flight-lock) of every parent, dispatches `Jobs\SubmitDocuments`, and returns immediately. It never contacts LHDN. The job holds the lock until it has an outcome.
- If a parent is already being submitted, or its latest submission in that environment is `submitted` or `valid`, it throws `MyinvoisInFlightException` straight away (`getParentReferences()` says which). `invalid` and `cancelled` parents can be submitted again.

If you cannot queue but still want the parent link and the lock, use the synchronous opt-in: `app('myinvois')->forParents(['INV-1' => $invoice])->submitDocuments($docs)` stamps `parent_type` / `parent_id` when LHDN accepts and takes the same lock. Add `->withoutPolling()` to skip the inline poll (the rows stay `submitted` until the poll job or `myinvois:sync` resolves them).

### 3. Events

A failed outcome is an **event**, not a failed queue job.

| Event | When |
|---|---|
| `Events\SubmissionAccepted` | LHDN accepted the POST; the rows are saved as `submitted`. |
| `Events\SubmissionSucceeded` | LHDN validated the documents (`valid`). |
| `Events\SubmissionFailed` | The documents did not end up valid. Check `$reason`. |
| `Events\DocumentStatusChanged($row, $from, $to)` | A `myinvois_documents` row's `status` changed, from any path (job, sweep, `getSubmission()`, `cancelDocument()`). `$from` is `null` for a new row. |

The submission events carry `parents` (morph class + key, never models), `documentNumbers`, `submissionUid` and your `context`. They carry no buyer details. `SubmissionFailed` adds `errors` (LHDN's messages), `reason` and `ambiguous`:

| `reason` | Meaning |
|---|---|
| `rejected` | LHDN refused some or all documents in the POST. |
| `invalid` | LHDN accepted, then marked the documents invalid after validating. `errors` are LHDN's reasons (the row's `getErrors()`), read from the document details: an INVALID outcome costs one extra `documents/{uuid}/details` call per document (a consolidated e-invoice's rows share one). If that call fails or is rate limited the event still fires, with `errors` empty. |
| `in_flight` | Another submission holds the lock, used the document after this one was queued, or the parent is already `submitted` / `valid`. |
| `pending` | An earlier attempt may have reached LHDN unrecorded, and the lookup refused to resend: several live matches, or MyInvois still could not be checked after three retries (the job waits out "still checking" by itself). `errors` says which. Nothing was sent. See [Recovering a submission that wasn't recorded](#recovering-a-submission-that-wasnt-recorded). |
| `unavailable` | LHDN or its token endpoint stayed down through every retry. Nothing was sent. |
| `environment` | The client resolved on the worker is not the environment the job was queued for. Submit again. |
| `error` | Non-retryable: rejected credentials, a permission error, a deleted parent, a lock released by the app or by hand after the job was queued, a bug. |
| `ambiguous` | A timeout or 5xx on the POST. LHDN may or may not have the documents. See below. |

```php
Event::listen(SubmissionFailed::class, function (SubmissionFailed $event) {
    // $event->context['batch_id'], $event->documentNumbers, $event->errors
});
```

### How the jobs behave

- **Retries** happen only when LHDN definitely did not receive the request: a failed token request or a 429. The job waits `Retry-After` when LHDN gives one, otherwise 30s, 60s, 120s, up to three retries, then fires `SubmissionFailed` (`unavailable`). The job holds the parents' lock across its retries.
- **The `sync` queue driver** (and `deferred` / `background`, which run the job the same way) cannot run a released job again. A send that would retry (a token failure, a 429, the rate limiter, a pending attempt still being checked) is **dropped without an event**; its lock is freed. Use a real queue connection.
- **After an ambiguous failure** (a timeout or 5xx on the submission POST) the job does **not** retry and the lock is cut to `lock_seconds` (default 300) from then. The submit attempt stays pending, so the next submission looks the document up on LHDN first (see [Recovering a submission that wasn't recorded](#recovering-a-submission-that-wasnt-recorded)): the user simply resubmits once the lock expires.
- **Unhandled errors**: a failure while resolving the client is reported and announced as `SubmissionFailed` (`error`), with the lock freed. A listener that throws is reported (`report()`) and cannot stop the submission, the saving of rows or the poll. As a last net each job stops after three unhandled exceptions, waiting 30s, 60s, 120s between them.
- **Redelivery**: set the queue connection's `retry_after` **above** the submit job's timeout (120 seconds; Laravel's default of 90 is too low). The job keeps a run marker per submission (`claimed`, then `posting` right before the request leaves, then `accepted` once the rows are saved, then `done`). Each run writes its own id into the `claimed` marker, and right before the request leaves it checks (atomically) that the marker is still its own. A copy delivered again after a worker died *before* the request was sent takes the marker over and submits normally; if the first copy was only slow, it finds the marker is no longer its own before its request and stands down, so one submission is posted once, and releases its job (150 seconds) instead of finishing it, so the queue re-checks later in case the other copy died before it posted. (The lock check does not do this: both copies hold the same lock token.) After a worker died *while posting*, the copy does not post: it fires `SubmissionFailed` (`ambiguous`) and keeps the lock for at most `lock_seconds` more, so check LHDN before resubmitting. After it died once LHDN had accepted and the rows were saved, the copy dispatches the status poll and fires `SubmissionAccepted`. After a finished run a redelivery does nothing; with the lock table that also holds after a `cache:clear`. An exception that escapes the job before the request leaves the retry free to run. In a rare overlap (a copy that was slow, then a worker that died after LHDN accepted) the app can receive `SubmissionFailed` (`ambiguous`) and then `SubmissionAccepted` for the same documents: treat `SubmissionAccepted` and `SubmissionSucceeded` as authoritative.
- **Transactions**: both jobs run only after the open database transaction commits (`afterCommit`). If you call `queueSubmission()` inside a transaction that rolls back, the job is discarded and the lock is undone or freed, so you can queue the same documents again (see [Inside your own transaction](#inside-your-own-transaction)).
- **Rate limits**: a job never sleeps. When the package's rate limiter is capped it `release()`s itself for the time left.
- **Polling**: once LHDN accepts, `Jobs\PollSubmission` asks for the verdict after 0, 10, 20, 40, 60, 120, 300 and 600 seconds (about 19 minutes), and stops when every row is final. Anything still `submitted` after that is left to the sweep. If the poll job gave up and the sweep resolves the rows later, `DocumentStatusChanged` still fires, but `SubmissionSucceeded` / `SubmissionFailed (invalid)` do not.
- **Payload**: the flat documents, parent references, the preprod flag, the lock token (and whether the lock was written to the table) and your `context`. `SubmitDocuments` is `ShouldBeEncrypted` (so `APP_KEY` must be set on the app). No key, certificate, secret or token is ever serialised.
- Point the jobs at a specific queue with `queue_connection` / `queue`, for example the `database` connection and the `default` queue.

### The in-flight lock

One lock per parent and environment, so the same document cannot reach LHDN twice at once. A consolidated submission or a batch takes the locks of all its parents, all or nothing. No new `Status` case.

The lock is a row in `myinvois_submission_locks` (migration 005), so `cache:clear` does not free it. It uses your default database connection; set `services.myinvois.lock_connection` to put it on another connection to the same database. Rows are **never deleted**: the table holds one row per parent and environment ever locked or guarded, plus one per claim that queued.

| Who holds it | Until |
|---|---|
| `submitDocuments()` with `forParents()` | The rows are written, or a definite failure. |
| `queueSubmission()` | The job has an outcome: accepted, rejected, failed or given up, including while it waits to retry. It is free (see the next row for the exception) before `SubmissionAccepted` / `SubmissionFailed` fires. If the job is lost, it expires about 67 minutes after dispatch. |
| After a failure that may have reached LHDN (timeout, 5xx, 408, a job stopped mid-send) | `lock_seconds` from then at most. The [pending submit attempt](#recovering-a-submission-that-wasnt-recorded) is the guard after that. |
| `claimSubmission()` | `lock_seconds`, unless you queue or release it first. |

`lock_seconds` (default 300) is how long a lock lives when nothing releases it. The 67 minutes of a queued send is fixed (one hour of retries, 120 seconds of running, 5 minutes of slack).

#### Claim before you read the documents

If you read your records and build the payload first, someone can edit or send them in between. Claim first, then build:

```php
$parents = ['INV-1' => $first, 'INV-2' => $second];

$token = Myinvois::claimSubmission($parents);      // all or nothing; MyinvoisInFlightException if one is held

try {
    [$documents, $linked] = $this->buildDocuments($parents);   // read and build while nobody else can send

    // free the ones you decided to leave out
    Myinvois::releaseSubmission(array_diff_key($parents, $linked), $token);

    Myinvois::queueSubmission($documents, $linked, owner: $token);
}
catch (\Throwable $e) {
    Myinvois::releaseSubmission($parents, $token);  // nothing was queued
    throw $e;
}
```

- `queueSubmission(..., owner: $token)` throws `MyinvoisInFlightException` when the claim no longer holds every parent (lapsed, released, or not claimed). Claim again and rebuild.
- **A claim queues only one batch.** A second `queueSubmission()` with the same token is refused. Do not release the token in a handler for that second call: it would free the first job's lock, and the job would then send nothing.
- When the first `queueSubmission()` under a claim throws, nothing was queued and the claim is still yours, for `lock_seconds` at most: release it. If your transaction rolls back and takes the job with it, the claim may queue again if you claimed outside that transaction (or on a separate `services.myinvois.lock_connection`); otherwise claim again.
- `claimSubmission()` does not check what was submitted before; `queueSubmission()` does. All parents must resolve to the same client.
- `releaseSubmission($parents, $token)` only frees what that token holds. Releasing a parent already queued under it stops the job: it sends nothing of its batch and fires `SubmissionFailed`. A run already past its lock check cannot be recalled.

#### Guarding edits and voids

Use **one** check before an edit or a void, inside the transaction that saves the change:

```php
DB::transaction(function () use ($invoice) {
    abort_if($invoice->isMyinvoisSendLocked(), 409, 'This invoice is being sent to MyInvois.');

    $invoice->update([...]);
});
```

- `$model->isMyinvoisSendLocked()` is true while the lock is held **or** a submit attempt is pending. `isMyinvoisSubmissionHeld()` and `hasPendingMyinvoisAttempt()` answer them separately, if you word the two messages differently. All take `?bool $preprod`; the default is the environment of the parent's client.
- `Myinvois::submissionHeld($parent)` is the lock alone. Pass **several parents in one call** when one save touches several (`submissionHeld([$a, $b])`): true when any is held.
- Inside a transaction (on the lock connection), a `false` answer holds until it ends: the parent's row stays locked and a claim waits for it. **Keep that transaction short**; a claim waiting past the database's lock-wait timeout is refused. It also answers `true` when the lock was used since your transaction read it.
- Outside a transaction it is a plain read, which can be out of date by the time you save. With `lock_connection` set, your transaction is not on the lock connection, so it is a plain read there too and does not hold off a claim.

#### Inside your own transaction

`claimSubmission()`, `queueSubmission()` and a send with `forParents()` can run inside your database transaction. On the default connection the lock is then rolled back with it. Note:

- Other requests see the lock only after you commit; one that wants the same document waits for your transaction.
- The send is refused (`MyinvoisInFlightException`) if another request used the document since your transaction began (MySQL `REPEATABLE READ` would show you stale rows). Start a new transaction and try again.
- A deadlock or lock-wait timeout inside your transaction is thrown as the database's own error, not `MyinvoisInFlightException`.
- **A synchronous send** (`submitDocuments()`) holds the row for the whole HTTP call, so avoid it. If you must, set `services.myinvois.attempts_connection` to a second connection to the same database. Otherwise a rollback after a timeout or 5xx erases the pending attempt, the guard that stops a blind resend. The package puts the lock back after a rollback, but a request already waiting for it can get in first, and it cannot when an inner transaction committed before an outer one rolled back. `lock_connection` keeps the lock itself through a rollback, but only for `lock_seconds`, and does not keep the attempt.
- With a separate `lock_connection`, the lock commits at once. `queueSubmission()` frees it if your transaction rolls back, except when a nested transaction committed and an outer one then rolls back (Laravel drops the callback): it then stays until it expires, about 67 minutes.

#### Unlocking by hand

```php
$freed = Myinvois::releaseSubmissionLock($invoice, meta: ['user_id' => auth()->id(), 'reason' => 'Job lost']);
```

An admin action for a job that is lost. It frees the parent's lock whoever holds it, keeps `$meta` and `released_at` on the row, and returns `false` when nobody held it. A job still waiting to run, or to retry, then sends nothing. A run already past its lock check (building, signing, waiting for a token, posting) **cannot be recalled**, and one that has not reached its POST has no pending attempt to guard against a second send: unlock only a job you believe is lost. Pending submit attempts are not touched (`releasePendingAttempts()`).

#### Upgrading to the database lock

1. `php artisan migrate`
2. `php artisan queue:restart`, **after** the migration. A worker still running the old code never frees the lock of a job queued by the new code, so that document stays locked until it expires (about 67 minutes), or until you unlock it by hand.

Until the migration has run, a warning is logged and the lock lives in the cache (`lock_store`; use a shared store on a multi-server setup). That fallback is weaker: `cache:clear` frees it, a queued send is not held for its whole life (it is freed between retries, and lives `lock_seconds`), a claim cannot be extended, neither `releaseSubmission()` nor `releaseSubmissionLock()` stops a queued job, and `$meta` is only logged.

The table lock is tested on SQLite and MySQL 8. It has not been run on PostgreSQL.

### Recovering a submission that wasn't recorded

A submission can reach LHDN without anyone recording it. The POST times out after LHDN accepted it, a 5xx comes back although LHDN kept the batch, or the process dies before the rows are written. Submitting again would create a second live e-invoice: LHDN's duplicate check (DV302) only catches a copy with the same issue date and time, and apps usually rebuild `issued_at`.

With `forParents()` or `queueSubmission()`, the package records a **submit attempt** (table `myinvois_submit_attempts`, run the migrations) per document and parent right before the POST leaves.

- **Closed** once LHDN answers definitely: rows saved, `rejectedDocuments`, a whole-submission 4xx, or a token / 401 / 403 / 429 failure.
- **Left pending** after a timeout, a 5xx, a 408 or a dead process. A 408 on the submission POST is thrown as an ambiguous `MyinvoisUnavailableException` (`mayHaveReachedMyinvois()` is true), like a timeout.

The next submission of that parent looks the document up before sending anything:

1. **Local first.** An unlinked `myinvois_documents` row of that number, in that environment, saved since the attempt, is linked to the parent.
2. **Then LHDN.** It calls `documents/recent` once per document type for the whole batch (`InvoiceDirection=Sent`, a submission window from 5 minutes before the first attempt to 30 minutes after the last), reading up to 5 pages of 100 (`services.myinvois.lookup_pages`, capped at 12: LHDN allows `documents/recent` 12 requests a minute per client id). A match is the same `internalId` and the exact same `dateTimeIssued` (the number alone, for a document sent without an issue time). An entry whose status the package does not know is logged and not taken as a match. When a resend reused the issue time, the window starts at the first attempt that sent it, in case the original landed late.

Every document of the batch is decided before anything is written. If any document is refused, the whole call is refused and nothing changes.

| Lookup result | What happens |
|---|---|
| One `Submitted` / `Valid` match | Its rows are written (linked, one per line for a consolidated document, `created_at` = LHDN's received time; a row of that uuid that already exists is linked instead). That document is not sent again. The rest of the batch is sent as usual, and `recoveredSubmissions()` on the client lists what was restored (submission uid => document numbers). When nothing is left to send, `MyinvoisPendingAttemptException` (`recovered`) is thrown instead. The queued job fires `SubmissionAccepted` and polls for each restored submission. Read `recoveredSubmissions()` after any exception, not only that one: a database failure while closing attempts can follow a restore. |
| Only `Invalid` / `Cancelled` matches | The newest is recorded as a row, the attempt is closed, and the document is sent. |
| Several live matches | Refused (`multiple_matches`), naming the number. Check MyInvois and cancel the extra one; the package never cancels on its own. |
| The lookup fails (outage, error answer, more pages than it reads) | Refused (`lookup_failed`). The attempt stays pending. |
| No match, attempt under 10 minutes old | Refused (`still_checking`). Try again later. |
| No match, attempt 10 minutes old or more | The attempt is closed and the document is sent. Under 2 hours it reuses the attempt's issue time, so if the original was missed after all, DV302 marks the copy invalid instead of creating a second live e-invoice. |

Every refusal is a `MyinvoisPendingAttemptException`, a subclass of `MyinvoisInFlightException`, thrown before anything is sent. `getReason()` is one of `still_checking`, `lookup_failed`, `multiple_matches` or `recovered`; `getDocumentNumbers()` / `getParentReferences()` say which, and for `still_checking` `getRetryAfter()` gives the seconds until the lookup can decide. A rate-limit, authentication or permission failure during the lookup is thrown as itself.

If the queued job restored part of a batch and must retry the rest (a 429 on the POST, say), the retry does not send the restored documents again.

The queued job waits instead of failing: on `still_checking` it releases itself until the attempt is 10 minutes old, and on `lookup_failed` it retries after 30, 60 and 120 seconds. Only `multiple_matches`, or a lookup still failing after those retries, fires `SubmissionFailed` with reason `pending`.

**Ask before editing.** `Myinvois::hasPendingAttempt($parent)` (or `$parent->hasPendingMyinvoisAttempt()` from the trait) is `true` while an attempt is pending in the parent's environment. Lock edits and voids meanwhile: the next submission resolves it. `$parent->isMyinvoisSendLocked()` covers this and the lock together (see [Guarding edits and voids](#guarding-edits-and-voids)).

**Release by hand.** Some attempts can never settle by resubmitting: more documents in the window than the lookup reads, an attempt older than LHDN's `documents/recent` window (31 days), several live copies past the 72-hour cancel window, or a document your own validation now refuses. Offer an admin "mark as checked" action, used after a person checked the MyInvois portal:

```php
$count = Myinvois::releasePendingAttempts($parent, meta: ['user_id' => auth()->id(), 'reason' => 'Checked portal: not there']);
// or $parent->releasePendingMyinvoisAttempts(meta: [...]) from the trait
```

- Closes every pending attempt of the parent in its environment (`$preprod` defaults to the parent's client, like `hasPendingAttempt()`) with outcome `released`, and returns how many. `hasPendingAttempt()` is then false.
- `$meta` is stored with a `released_at` timestamp (a reserved key) in the attempt's `meta` column. Run migration 004: without the column the attempts are still closed, and the meta is only logged as a warning.
- It takes the parent's submission lock for the moment of the release, so a submission in flight, a queued one that has no outcome yet (including while it waits out this attempt), or the lock kept after an ambiguous failure (`lock_seconds`) refuses it with `MyinvoisInFlightException`.
- The next submission POSTs straight away, with no lookup and with the document's own issue time (a released attempt never lends its issue time the way a `not_found` one does; if you pin `issued_at` yourself, that is what is sent).
- Nothing is cancelled or asked of MyInvois, and with a fresh issue time DV302 cannot catch a copy. So release only once the portal shows the document is not there (or was cancelled): if it was accepted after all, a resend creates a second live e-invoice, and the package has no way to record the portal's copy for you.
- A submission that finds the lock taken only for the moment of a release waits up to 2 seconds for it rather than failing as in flight. A submission that outlived its lock never overwrites a release: attempts are only closed while still pending.

Notes:

- A plain `submitDocuments()` without parents records no attempt.
- Don't call `submitDocuments()` inside a database transaction you might roll back: the attempt row would roll back with it. If you must, set `services.myinvois.attempts_connection` (see [Inside your own transaction](#inside-your-own-transaction)).
- `MyinvoisFake` records no attempts (it cannot time out).
- The lookup and the DV302 safety net were confirmed on LHDN preprod on 2026-11-10; see `docs/lhdn-references.md` for what was and wasn't exercised.

## Status sync

`php artisan myinvois:sync` is the safety net. A job can die on a deploy or a worker restart, and LHDN statuses can still change after `valid` (the buyer rejects, or the issuer cancels, within 72 hours). It asks LHDN again about:

- every outbound row still `submitted`, for any parent model; and
- with `--include-valid`, each parent's latest `valid` row for its first 72 hours.

`invalid` is final (LHDN never turns an invalid document valid), so those rows are never re-checked. A row the sweep turns `invalid` gets LHDN's reasons stored too (one `documents/{uuid}/details` call per document, best effort), so `getErrors()` works on it; the sweep still fires no `SubmissionFailed`.

| Option | |
|---|---|
| `--limit=` | Maximum **submissions** to check per run (default `services.myinvois.sync_limit`, 100). Newest first, so submissions that never resolve cannot starve recent ones. |
| `--dry-run` | List what would be checked without calling LHDN. |
| `--include-valid` | Also re-check recent `valid` rows. Off by default. |

The sweep checks the newest submissions first and `--limit` counts submissions, so an old stuck submission is reached only after the newer ones have cleared. Behaviour worth knowing: only rows of the current environment are touched (outside production just `is_preprod = true`; in production `false` or `null`), inbound rows are skipped, rows without a parent are skipped and counted, and one `getSubmission()` call updates every row of a consolidated submission. Each submission is checked with the client its parent resolves to; if a client's credentials fail, the rest of that client's submissions are skipped for the run while other clients continue. Status writes go through the observer, so a superseded row never flips a resubmitted parent back, and the parent's `updated_at` is not touched. The command exits non-zero when any check failed.

The schedule is **off by default**. Opt in with `services.myinvois.sync_schedule`: `'hourly'` or any cron expression. The package then schedules `myinvois:sync` with `withoutOverlapping(30)->onOneServer()`.

## Testing

`Myinvois::fake()` swaps `app('myinvois')` for an in-memory double that never signs, calls the network or sleeps. The queue jobs resolve `app('myinvois')`, so they run against it too.

```php
$fake = Myinvois::fake()->pollResolvesTo('valid');    // submitted now, resolved when the poll job runs
// or ->resolveStatus('invalid') for the failure path, ->pollResolvesTo('invalid', ['Buyer TIN does not match'])

Queue::fake();
Event::fake([SubmissionSucceeded::class, SubmissionFailed::class]);

Myinvois::queueSubmission([$document], ['INV-1' => $invoice]);

Queue::pushed(SubmitDocuments::class)->first()->withFakeQueueInteractions()->handle();
Queue::pushed(PollSubmission::class)->first()->withFakeQueueInteractions()->handle();

Event::assertDispatched(SubmissionSucceeded::class);
```

The fake honours `forParents()` (rows are stamped and the same lock applies) and records submissions for `assertSubmitted()`, `assertDocumentSubmitted($number)` and friends. `claimSubmission()`, `queueSubmission()` and the lock checks work as they do for real, and `$fake->assertSubmissionHeld($parent)` asserts that a parent's lock is held (for example after `queueSubmission()` under `Queue::fake()`). `assertSingleClient()` cannot detect parents that resolve to different clients under the fake (every parent is configured on the one shared fake instance), so test that rule with the real class. The fake cannot simulate HTTP failures; for those use `Http::fake()` against the real class, as the package's own tests do.

Working on the package itself: `composer test` runs on SQLite and skips the `mysql` group. Run that group by hand against an **empty throwaway** MySQL 8 database, with a user that can read `performance_schema.data_locks`: `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=<throwaway> DB_USERNAME=root DB_PASSWORD= vendor/bin/phpunit --group mysql`.

## Document shape

The SDK accepts a flat array shape (translated internally to UBL). Below is the canonical structure with required fields marked. See `Helpers/Sample.php` for a full populated example.

```php
[
    'number' => 'INV-2026-0001',                                  // required
    'issued_at' => now(),                                          // required, date|Carbon|string
    'document_type' => Code::documentTypes()->value('Invoice'),    // required
    'document_version' => Code::documentVersions()->value('Invoice'), // required
    'currency' => 'MYR',                                           // required
    'currency_rate' => null,                                       // required if currency != MYR

    // Required for Credit Note / Debit Note / Self-billed variants
    'original_number' => null,
    'original_document_uuid' => null,

    'payment_mode' => Code::paymentModes()->value('Bank Transfer'),
    'payment_term' => 'Payment method is cash',

    'billing' => [
        'start_at' => now(),
        'end_at' => now()->addDays(30),
        'frequency' => 'Monthly',
        'reference' => 'E12345678912',
    ],

    'references' => [
        ['type' => 'CUSTOMS',  'value' => 'E12345678912'],
        ['type' => 'FTA',      'value' => 'AANZFTA'],
        ['type' => 'INCOTERMS','value' => 'CIF'],
    ],

    'supplier' => [
        'name' => '...',                  // required
        'tin' => 'C26561325060',          // required
        'brn' => '202101001341',          // one of brn / nric / passport / army required
        'phone' => '+60-123456789',       // required (unless TIN is a TinType special)
        'email' => 'hello@example.com',
        'msic_code' => '46510',           // required
        'msic_description' => '...',      // required
        'address_line_1' => '...',        // required
        'address_line_2' => '...',        // blank lines are skipped: the filled ones move up (also on restore); 'NA' is sent only when all are blank
        'address_line_3' => '...',
        'postcode' => '50480',
        'city' => 'Kuala Lumpur',         // required
        'state' => Code::states()->value('Wilayah Persekutuan Kuala Lumpur'),  // required
        'country' => Code::countries()->value('Malaysia'),                     // required
        'bank_account_number' => '...',
        'certex' => 'CPT-CCN-W-...',      // sustainability certificate, optional
    ],

    'buyer' => [
        // Same shape as supplier (without msic_*, certex).
        // If TIN is a TinType special (EI0000000001x), only name + tin are required.
    ],

    'shipping' => [
        'name' => '...', 'tin' => '...', 'address_line_1' => '...',
        'amount' => 25.00, 'description' => 'Lalamove', 'reference' => 'L121321',
        // ... same address fields as supplier
    ],

    'prepaid' => [
        'amount' => 50,
        'paid_at' => now()->subDays(10),
        'reference' => 'P92342394',
    ],

    'charges' => [
        ['amount' => 20, 'description' => 'Service Charge'],
    ],
    'discounts' => [
        ['amount' => 100, 'description' => 'Festival Discount'],
    ],

    'taxes' => [
        ['code' => Code::taxes()->value('Sales Tax'), 'name' => 'Sales Tax', 'amount' => 30],
    ],

    'subtotal' => 500,         // required
    'grand_total' => 530,      // required
    'payable_total' => 530,    // required
    'payable_rounding' => 0,   // optional, already rounded to 2dp, e.g. round($payable - $grand, 2); omitted from the UBL when it rounds to 0/null

    'line_items' => [          // required, min 1
        [
            'qty' => 1,
            'uom' => Code::units('outfit'),
            'description' => '...',            // required
            'unit_price' => 500.00,            // required
            'country' => null,                 // country of origin, optional
            'classifications' => [             // required, min 1
                ['code' => Code::classifications()->value('Others')],
            ],
            'tariffs' => [
                ['code' => '22223334444'],
            ],
            'taxes' => [
                ['code' => Code::taxes()->value('Sales Tax'), 'name' => 'Sales Tax',
                 'amount' => 30, 'taxable_amount' => 470],
            ],
            'subtotal' => 500.00,              // required, numeric
            'discount' => ['amount' => 0, 'description' => null, 'rate' => null],
        ],
    ],
]
```

**Rounding adjustment.** `payable_rounding` is optional. Pass it already rounded to 2 decimal places, e.g. `round($payable - $grand, 2)`: the validator rejects more than 2 decimals, scientific notation and padded strings, and the builder rounds to 2dp as a safety net. A value that rounds to `0` (or is `null`/missing) sends nothing. `payable_total` must be supplied when `payable_rounding` is non-zero; otherwise `PayableAmount` falls back to `grand_total` and won't reflect the rounding.

### Validating before submission

`validator()` returns a Laravel `Validator` instance against the document shape — handy for surfacing user-friendly errors before paying for a rejected MyInvois call:

```php
$validator = app('myinvois')->validator($document);

if ($validator->fails()) {
    return back()->withErrors($validator);
}

$response = app('myinvois')->submitDocuments([$document]);
```

Pass `'sample'` to validate (or submit) the bundled test fixture:

```php
app('myinvois')->validator('sample');
app('myinvois')->submitDocuments('sample');
```

## Retrieving documents

```php
$myinvois = app('myinvois');

// Most recent documents (12/min rate-limited)
$myinvois->getRecentDocuments(['pageNo' => 1, 'pageSize' => 100]);

// Search (12/min)
$myinvois->searchDocuments([
    'submissionDateFrom' => '2026-01-01T00:00:00Z',
    'submissionDateTo' => '2026-01-31T23:59:59Z',
    'status' => 'Valid',
]);

// Single submission with all its documents (60/min)
// Also writes back to your local myinvois_documents rows.
$myinvois->getSubmission($submissionUid);

// Raw document JSON (60/min)
$myinvois->getDocument($uid);

// Document details — includes validation results and updates local row
$myinvois->getDocumentDetails($uid);
```

All retrieval methods return the raw decoded JSON response from MyInvois. `getSubmission` and `getDocumentDetails` additionally call `updateMyinvoisDocuments` to sync the local `myinvois_documents` row's `status` and `response` columns. The submission poll's summary carries no validation results (only the document details do), so a poll that finds a row `invalid` is followed by one `getDocumentDetails()` per document, done for you by the poll job and the sweep; `getErrors()` reads the stored result.

## Cancelling and rejecting

```php
// Cancel a document you've issued (within 72 hours of submission per LHDN rules)
app('myinvois')->cancelDocument($uid, reason: 'Wrong amount');

// Reject a document issued to you as the buyer
app('myinvois')->rejectDocument($uid, reason: 'Goods not received');
```

LHDN requires a reason for both actions. `rejectDocument` throws `\InvalidArgumentException` (before any network call) if `$reason` is blank. `cancelDocument` still accepts a null reason, but LHDN requires one for cancellation too, so always pass it.

`cancelDocument` updates the local row's status to `cancelled` and stores the reason in `response`. The 72-hour window is enforced client-side via `MyinvoisDocument::isCancellable()`, counted from LHDN's `dateTimeValidated` when the stored response has it, else from the row's `created_at`.

`rejectDocument` sends a `PUT` (like `cancelDocument`) and returns LHDN's JSON response. It does not touch the local `myinvois_documents` table: a rejected document is one issued to you, so there may be no local row (or only an inbound one), and the supplier still has to act on the rejection.

## Taxpayer TIN lookup

```php
// Search for a TIN by other identifier (60/min)
$tin = app('myinvois')->searchTaxpayerTIN(
    idType: 'BRN',                   // 'BRN' | 'NRIC' | 'PASSPORT' | 'ARMY'
    idValue: '202101001341',
    taxpayerName: 'JIANNIUS TECHNOLOGIES SDN. BHD.',
);

// Validate that a TIN + identifier pair is a real taxpayer
$ok = app('myinvois')->validateTaxpayerTIN('C26561325060', brn: '202101001341');
$ok = app('myinvois')->validateTaxpayerTIN('C26561325060', nric: '900101011234');
```

## Code helper

LHDN publishes static code tables (countries, states, currencies, MSIC industry codes, units of measure, taxes, classifications, payment modes, document types/versions). The SDK ships these as JSON in `json/codes/` and exposes them via `Jiannius\Myinvois\Helpers\Code`:

```php
use Jiannius\Myinvois\Helpers\Code;

Code::countries()->value('Malaysia');             // 'MYS'
Code::countries()->label('MYS');                  // 'MALAYSIA'
Code::states()->value('Wilayah Persekutuan KL');  // '14'
Code::currencies()->value('MYR');                 // 'MYR'
Code::classifications()->value('Others');         // '022'
Code::taxes()->value('Sales Tax');                // '01'
Code::msic()->get('46510');                       // ['Code' => '46510', 'Description' => '...']

Code::countries()->all();                         // full collection
```

`get($needle)` matches by either the code value or the human-readable label. `value($needle)` returns just the code, `label($needle)` returns just the description. The countries helper auto-uppercases input; the states helper auto-prefixes `Wilayah Persekutuan ` for KL/Labuan/Putrajaya.

## Tracking documents in your host app

The package's `MyinvoisDocument` Eloquent model is morph-related to whatever host model "owns" each invoice. Attach the `HasMyinvoisDocument` trait to that model:

```php
use Jiannius\Myinvois\Models\Traits\HasMyinvoisDocument;

class Invoice extends Model
{
    use HasMyinvoisDocument;
}
```

The trait adds:

- `myinvoisDocuments()` — `MorphMany` for non-preprod docs
- `preprodMyinvoisDocuments()` — `MorphMany` for preprod docs
- `latestMyinvoisDocument()` / `preprodLatestMyinvoisDocument()` — `MorphOne` to the latest row within its own environment (production: `is_preprod` false or null; preprod: true), so a newer row from the other environment never hides it
- `isSubmittedToMyinvois($submitted = true, $preprod = false)` — boolean check
- `isMyinvoisSendLocked(?bool $preprod = null)` — the one guard before an edit or a void: a submission is queued or in flight, or one is pending (see [Guarding edits and voids](#guarding-edits-and-voids))
- `isMyinvoisSubmissionHeld(?bool $preprod = null)` — the lock alone
- `hasPendingMyinvoisAttempt(?bool $preprod = null)` — an earlier submission may have reached LHDN unrecorded
- `releasePendingMyinvoisAttempts(?bool $preprod = null, array $meta = [])` — close those attempts by hand after checking the MyInvois portal; returns the count
- `getMyinvoisValidationLink($preprod = false)` — share URL on the MyInvois portal
- `getMyinvoisQrCode($preprod = false)` — data-URI PNG of the QR for the validation link
- `scopeWithSubmittedMyinvoisDocument($submitted, $preprod)` — query scope
- Casts: `myinvois_status` and `myinvois_preprod_status` (both `Status` enum)

The trait registers an observer that auto-syncs `myinvois_status` / `myinvois_preprod_status` columns on the host model whenever a child `MyinvoisDocument` is saved (separated so preprod testing never overwrites prod state).

To link rows to their parent when submitting, use `forParents()` or `Myinvois::queueSubmission()` (see [Queued submission](#queued-submission)): the rows are created with `parent_type` / `parent_id` already set, the moment LHDN accepts. A plain `submitDocuments()` still creates unlinked rows, which you can link yourself afterwards.

### Swapping the document model

By default, the trait and `Myinvois` itself use the package's own `Jiannius\Myinvois\Models\MyinvoisDocument`. Host apps that want to add custom scopes/methods can extend it and register their subclass from a service provider:

```php
// app/Models/MyinvoisDocument.php
namespace App\Models;

class MyinvoisDocument extends \Jiannius\Myinvois\Models\MyinvoisDocument
{
    public function invoice() { return $this->parent(); }   // typed accessor, scopes, whatever
}

// app/Providers/AppServiceProvider.php
public function boot(): void
{
    \Jiannius\Myinvois\Models\MyinvoisDocument::useModel(\App\Models\MyinvoisDocument::class);
}
```

Both the trait's morph relations and the SDK's internal `create()`/`query()` calls resolve through `MyinvoisDocument::$useModel`, so both stay consistent.

## Enums

### `Jiannius\Myinvois\Enums\Status`

```php
Status::SUBMITTED   // 'submitted'
Status::VALID       // 'valid'
Status::INVALID     // 'invalid'
Status::CANCELLED   // 'cancelled'

$status->color();   // blue | green | red | gray
$status->label();   // Submitted | Valid | Invalid | Cancelled
$status->code();    // 1 | 2 | 3 | 4
$status->is('valid', 'VALID', Status::VALID);  // multi-arg match
```

### `Jiannius\Myinvois\Enums\TinType`

Special TINs LHDN reserves for non-traditional buyers:

```php
TinType::GENERAL_PUBLIC      // EI00000000010
TinType::FOREIGN_BUYER       // EI00000000020
TinType::FOREIGN_SUPPLIER    // EI00000000030
TinType::GOVERNMENT          // EI00000000040
```

When a buyer's TIN matches one of these, the validator skips the BRN/NRIC/phone/address requirements. (`GENERAL_PUBLIC` cannot be used on standard non-consolidated invoices — only credit/debit/refund notes or consolidated invoices.)

## On-behalf-of (intermediary submissions)

If you're a tax service provider submitting on behalf of clients, set the target TIN before each call:

```php
app('myinvois')
    ->setOnBehalfOf($clientTin, $clientBrn)
    ->submitDocuments($documents);
```

The TIN goes into the OAuth `onbehalfof` header. If `$clientTin` matches `config('services.myinvois.client_tin')`, the SDK clears the header (you're submitting as yourself).

The intermediary `IG`-prefixed format requires both TIN and BRN, joined as `IG...:BRN` — handled automatically by `setOnBehalfOf`.

## Rate limiting

The SDK enforces the per-endpoint limits LHDN publishes, using Laravel's `RateLimiter`. LHDN applies them **per client id**, so the limiter key is the endpoint (with any submission uid, document uuid or TIN in the URL stripped) plus the client id: every uid of the same endpoint shares one counter, and different client ids never share one. When the local counter hits the cap, a synchronous call sleeps for `60 / perMinute` seconds and clears the counter rather than rejecting outright. The queue jobs never sleep: they `release()` for the time left instead (the client throws `MyinvoisThrottledException`, nothing is sent).

| Endpoint family | Limit (per minute) |
|---|---|
| `documentsubmissions` (submit), `documents/*/raw`, `documents/*/details`, taxpayer search, `documentsubmissions/{uid}` | 60 |
| `documents/recent`, `documents/search`, `documents/state/*/state` | 12 |

## Token caching

OAuth tokens are cached under `myinvois_<clientId>_<onBehalfOf>` for 50 minutes (MyInvois issues 60-minute tokens; the 10-minute buffer prevents edge-of-window failures). The cache is automatically invalidated on expiry.

## License

MIT — see [LICENSE.md](LICENSE.md).
