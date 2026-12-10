## Jiannius MyInvois

`jiannius/myinvois` integrates Laravel apps with the Malaysian LHDN MyInvois e-invoicing API. It builds UBL 2.1 JSON, signs with XAdES, submits to MyInvois, and tracks lifecycle state on a `myinvois_documents` table polymorphically attached to host models. The package's only public surface is the `Myinvois` class, resolvable as `app('myinvois')`.

### Setup

Settings cascade: explicit `set*()` → `config('services.myinvois.*')` → preprod auto-enabled outside the `production` environment. The OAuth token is cached per `clientId + onBehalfOf` for 50 minutes, and `callApi()` already honors LHDN's per-endpoint rate limits — don't add your own throttling. Every HTTP call (token and API) has a connect timeout (default 10s) and total timeout (default 60s); override with `setConnectTimeout($seconds)` / `setTimeout($seconds)` or `config('services.myinvois.connect_timeout')` / `config('services.myinvois.timeout')`. Invalid values (zero, negative, non-numeric) from the setter or config are ignored. A timeout throws `MyinvoisUnavailableException`. The status poll inside `submitDocuments()` uses a shorter 15s total timeout (or the configured one if lower); a direct `getSubmission()` call is unaffected.

The signing key and certificate belong in files, not in `.env`: set `services.myinvois.private_key_path` / `certificate_path` (env `MYINVOIS_PRIVATE_KEY_PATH` / `MYINVOIS_CERTIFICATE_PATH`) to absolute paths outside the web root and git, owned by the app user, mode 600, and call neither `setPrivateKey()` nor `setCertificate()`. The files are read when signing, so `config:cache` never holds the content; a missing or unreadable file throws a plain `\Exception` naming the setting. The path wins over the `private_key` / `certificate` config values, which still work; a value passed to a setter wins over the path (per-org keys). Never print or log the key or certificate.

@verbatim
<code-snippet name="Configure the singleton" lang="php">
$myinvois = app('myinvois')
    ->setClientId(config('services.myinvois.client_id'))
    ->setClientSecret(config('services.myinvois.client_secret'));

// Only for keys that are not in the configured files (e.g. per org)
$myinvois->setPrivateKey($org->myinvois_private_key)   // PEM string, not a file path
    ->setCertificate($org->myinvois_certificate);      // PEM string, not a file path

// Optional: act on behalf of another taxpayer (intermediary flow)
$myinvois->setOnBehalfOf(tin: 'C20880050010', brn: '202301234567');

// Optional: HTTP timeouts in seconds (defaults: connect 10, total 60)
$myinvois->setConnectTimeout(5)->setTimeout(120);

// Optional: hook failed API responses (logging, alerts)
$myinvois->setFailedCallback(fn ($response) => report(new \Exception($response->body())));
</code-snippet>
@endverbatim

### Submission flow

The package expects a **flat normalized document array**. The canonical input shape is in `vendor/jiannius/myinvois/src/Helpers/Sample.php` — read it before assembling a document. The deep UBL structure underneath is an internal detail; build inputs to match `Sample.php`, not the wire format.

Always validate before submitting. The validator runs against the flat input (not the built UBL), so its errors are user-friendly.

@verbatim
<code-snippet name="Validate then submit" lang="php">
$validator = app('myinvois')->validator($document);

if ($validator->fails()) {
    return back()->withErrors($validator->errors());
}

$response = app('myinvois')
    ->setClientId(...)->setClientSecret(...)
    ->setPrivateKey(...)->setCertificate(...)
    ->submitDocuments([$document]);  // accepts a batch
</code-snippet>
@endverbatim

`submitDocuments()` runs the pipeline: `UBL::build` → `Signature::build` (XAdES, SHA256) → POST to `documentsubmissions` → persist one `MyinvoisDocument` per accepted doc → poll `getSubmission()` up to 3× with 2s sleeps to flip `submitted` → `valid`/`invalid` (`withoutPolling()` skips the poll; `Myinvois::queueSubmission()` moves the whole thing onto a queue, see below). The signing JSON serialization in `Signature::toJson()` is load-bearing — never reformat the document between `UBL::build` and `Signature::build`.

### Consolidated e-invoices

For consolidated submissions (e.g. summarizing daily POS receipts), set `is_consolidate => true` on the document. The package then auto-emits classification code `004` (the LHDN consolidated marker) on every line and skips per-line classifications/tariffs.

@verbatim
<code-snippet name="Consolidated document" lang="php">
use Jiannius\Myinvois\Enums\TinType;

$document = [
    'is_consolidate' => true,
    'document_type' => '01',  // Invoice
    'supplier' => [...],
    'buyer' => [
        'tin' => TinType::GENERAL_PUBLIC->value,
        'name' => 'General Public',
    ],
    'line_items' => [
        ['description' => 'POS Receipt #1001', 'qty' => 1, 'unit_price' => 25.00, 'subtotal' => 25.00, ...],
        ['description' => 'POS Receipt #1002', 'qty' => 1, 'unit_price' => 18.50, 'subtotal' => 18.50, ...],
    ],
    // ...totals, taxes
];
</code-snippet>
@endverbatim

Consolidated submissions persist **one `MyinvoisDocument` row per line item**, with the line `description` stored as `document_number` and the parent invoice number as `consolidate_number`. A line description over 300 characters (LHDN's maximum, any document) makes `submitDocuments()` / `queueSubmission()` throw `InvalidArgumentException` naming the line, before anything is sent; `validator()` reports the same message, so validate first. One over 255 characters is stored (and announced in events) cut to `mb_substr($description, 0, 255)`; parent keys stay the whole description. This lets each underlying sale (typically one host model per line, e.g. a POS receipt) link back to its own MyInvois status via the polymorphic `parent` relation. Available since `v1.1.0`; the legacy convention (every line tagged with classification `004` instead of the flag) still works.

### Rounding adjustment

For an optional rounding amount (e.g. Malaysia's 5-sen rounding), set `payable_rounding` on the document. When non-zero it is sent as `LegalMonetaryTotal/PayableRoundingAmount` (with `currencyID`), between `TaxInclusiveAmount` and `PayableAmount`; when `0`, `null` or missing, nothing is sent. The package does not compute it: you keep the totals consistent, with `grand_total` before rounding, `payable_total` after rounding, and `payable_rounding` the difference. `UBL::restore()` reads it back as `payable_rounding`.

Pass `payable_rounding` already rounded to 2 decimal places, e.g. `round($payable - $grand, 2)`: the validator rejects more than 2 decimals, scientific notation and whitespace-padded strings, and the builder rounds to 2dp as a safety net (a value that rounds to `0` sends nothing). `payable_total` must be supplied when `payable_rounding` is non-zero; otherwise `PayableAmount` falls back to `grand_total` and won't reflect the rounding.

@verbatim
<code-snippet name="Document with a rounding adjustment" lang="php">
$document = [
    // ...
    'grand_total' => 11.01,      // before rounding
    'payable_rounding' => -0.01, // optional, round($payable - $grand, 2)
    'payable_total' => 11.00,    // after rounding
];
</code-snippet>
@endverbatim

### Document lifecycle

A `MyinvoisDocument` row moves through the `Status` enum: `submitted` → `valid` / `invalid` → optionally `cancelled`.

@verbatim
<code-snippet name="Cancel a document (within 72 hours)" lang="php">
$doc = $sale->latestMyinvoisDocument;

if ($doc->isCancellable()) {
    app('myinvois')->cancelDocument($doc->document_uuid, reason: 'Wrong buyer details');
}
</code-snippet>
@endverbatim

LHDN only accepts cancellations within 72 hours of validation — `MyinvoisDocument::isCancellable()` enforces this (from the response's `dateTimeValidated` when present, else the row's `created_at`). Do not bypass it.

@verbatim
<code-snippet name="Read validation errors and share-link" lang="php">
$doc = $sale->latestMyinvoisDocument;

if ($doc->status->is('INVALID')) {
    foreach ($doc->getErrors() as $error) {
        // $error['code'], $error['message']
    }
}

$shareUrl = $doc->validation_link; // public LHDN URL once the doc is VALID
</code-snippet>
@endverbatim

Use `cancelDocument()` to retract a doc you issued; use `rejectDocument()` when **you are the buyer** rejecting a doc someone else issued to you. `rejectDocument()` sends a `PUT` and returns LHDN's JSON; unlike `cancelDocument()` it does not write local `myinvois_documents` state. LHDN requires a reason for both: `rejectDocument()` throws `\InvalidArgumentException` before any network call when the reason is blank, and `cancelDocument()` should always be given one too.

### Handling API failures

Every failure talking to MyInvois is a typed exception under `Jiannius\Myinvois\Exceptions`, all extending `MyinvoisException` (a `RuntimeException`). Catch the base type to show one message, or a subclass to react differently:

- `MyinvoisUnavailableException` — network failure/timeout, HTTP 5xx or 429, a token 408/429, or an unusable token response. Transient: tell the user to try again later. For a network failure `getReason()` holds the connection error text (URL query strings stripped; the original exception is not chained, so `getPrevious()` is `null`); for a 429 `getRetryAfter()` may hold seconds.
- `MyinvoisAuthenticationException` — OAuth token rejected (any 4xx from `/connect/token` except 408/429, e.g. wrong client id/secret or prod vs sandbox mismatch; `unauthorized_client` with an on-behalf-of TIN means the intermediary is not registered/linked for that taxpayer TIN on this environment, and the message says so) or a 401 that persists after the SDK has discarded the cached token and retried once with a fresh one. Retrying won't help; fix the credentials.
- `MyinvoisPermissionException` — HTTP 403 (taxpayer/intermediary not permitted).
- `MyinvoisInFlightException` — only from `forParents()` / `queueSubmission()`: the parent is locked by another submission, its latest submission is already `submitted` / `valid`, or a claim cannot be used; also from `claimSubmission()` and `releasePendingAttempts()`. Raised before anything is sent.
- `MyinvoisPendingAttemptException` (a subclass of the above) — an earlier submission of the parent may have reached LHDN unrecorded (a timeout, 5xx or crash after the POST). `getReason()`: `still_checking` (nothing found yet, attempt under 10 minutes old: try again later), `lookup_failed` (MyInvois could not be checked: try again later), `multiple_matches` (a person must check MyInvois; never resubmit automatically), `recovered` (the earlier submission was found and its rows restored: it is submitted, nothing to resend). Nothing is sent in any case.

Each has `getStatus()` (null on a network failure), `getEndpoint()` (no query string), `getResponseBody()` and `getResponseData()`. Don't put the raw body in a user-facing message — a gateway error is usually HTML.

@verbatim
<code-snippet name="Catch MyInvois failures" lang="php">
use Jiannius\Myinvois\Exceptions\MyinvoisException;
use Jiannius\Myinvois\Exceptions\MyinvoisUnavailableException;

try {
    app('myinvois')->cancelDocument($doc->document_uuid, reason: 'Wrong buyer details');
} catch (MyinvoisUnavailableException $e) {
    // 5xx / 429 / network — safe to retry later
    return back()->with('error', 'MyInvois is not responding. Please try again later.');
} catch (MyinvoisException $e) {
    // auth, permission, anything else from the SDK
    report($e);
    return back()->with('error', $e->getMessage());
}
</code-snippet>
@endverbatim

Other 4xx responses (400, 404, 422...) are **not** thrown: they come back as the LHDN JSON body (e.g. `submitDocuments()` returns the rejection details; `validateTaxpayerTIN()` returns `false` on 404), and `cancelDocument()` / `getDocumentDetails()` leave the local `MyinvoisDocument` untouched. A `setFailedCallback()` return value still replaces the response before any exception is considered; it runs once, on the final response (after the 401 retry). After **any** `Unavailable` error from `submitDocuments()` (especially a timeout) the submission may still have reached LHDN — check with `getSubmission()` or `getRecentDocuments()` before resubmitting. Once LHDN has accepted a submission, the follow-up status polling never throws: if it fails the local rows stay `submitted` and `submitDocuments()` returns normally.

Configuration errors (missing client id/secret, private key/certificate, or sandbox credentials) are not converted: they are still a plain `\Exception`. Known limitation: `MyinvoisFake` cannot simulate these failures; use `Http::fake()` to test error handling.

### Host-model integration

Mix `HasMyinvoisDocument` into models that own invoices (a `Sale`, `Order`, `Invoice`, etc.). The trait wires the polymorphic relations, casts, observer, and helpers. Preprod and production are tracked in separate columns so they never collide.

@verbatim
<code-snippet name="Attach to a host model" lang="php">
use Jiannius\Myinvois\Models\Traits\HasMyinvoisDocument;

class Sale extends Model
{
    use HasMyinvoisDocument;
}

// Required columns on the host table:
// - myinvois_status (string, nullable)
// - myinvois_preprod_status (string, nullable)
</code-snippet>
@endverbatim

The trait exposes:

- `myinvoisDocuments()` / `preprodMyinvoisDocuments()` — `morphMany` to all docs.
- `latestMyinvoisDocument()` / `preprodLatestMyinvoisDocument()` — `morphOne` to the most recent doc within its own environment (a newer row from the other environment does not hide it).
- `isSubmittedToMyinvois(submitted: true, preprod: false)` — true when the latest doc is `submitted` or `valid`.
- `scopeWithSubmittedMyinvoisDocument(submitted: true, preprod: false)` — eloquent scope for queries.
- `getMyinvoisValidationLink(preprod: false)` — public LHDN share URL for the latest doc.
- `getMyinvoisQrCode(preprod: false)` — base64 PNG QR code wrapping the share URL.
- `isMyinvoisSendLocked(?bool $preprod = null)` — the one guard before an edit or a void (submission lock held, or a submit attempt pending). `isMyinvoisSubmissionHeld()` / `hasPendingMyinvoisAttempt()` answer them separately.

The cast attributes `myinvois_status` and `myinvois_preprod_status` (both `Status` enums) are kept in sync by `MyinvoisDocumentObserver` every time a child document is saved or deleted — read them on the host model, don't recompute.

To extend the document model (custom relations, mutators, etc.), subclass and register from a service provider — Sanctum/Cashier-style swap:

@verbatim
<code-snippet name="Swap the document model" lang="php">
use Jiannius\Myinvois\Models\MyinvoisDocument;

// in App\Providers\AppServiceProvider::boot()
MyinvoisDocument::useModel(\App\Models\MyinvoisDocument::class);
</code-snippet>
@endverbatim

### Queued submission, in-flight lock and status sync

Plain `submitDocuments()` is synchronous: it posts, saves the rows, then polls LHDN inline (seconds per submission). For batches, or whenever the same document must not be submitted twice at once, use the queued path instead. It is additive — don't change existing `submitDocuments()` callers unless asked.

1. Implement `Jiannius\Myinvois\Contracts\ResolvesMyinvoisClient` on the **parent** model (the one with `HasMyinvoisDocument`). `configureMyinvoisClient(Myinvois $client): Myinvois` sets on-behalf-of, preprod and any per-org client id / secret / private key / certificate. It runs on the queue worker and in the sweep, so credentials never go into a job payload. Parents without the contract use the `services.myinvois.*` config cascade. `Myinvois::clientFor($model)` gives the configured client. It runs once per distinct parent in a call (the single-client check, then again on the worker), so keep it cheap: no network calls, use `loadMissing()`.
2. Call `Myinvois::queueSubmission($documents, $parents, $context)`. `$documents` is the flat contract (validate first). `$parents` maps each document number to its model; a consolidated document's parent owns all its line rows. Keying a consolidated document's lines by `description` still works but is refused (`InvalidArgumentException`) when that description names another document of the batch, so prefer document numbers. Every row needs a parent (`InvalidArgumentException`); one call = one client/org (parents resolving to different client ids / TINs / environments throw `InvalidArgumentException`; `forParents()` too).
3. Listen to the events. A failed outcome is an event, not a failed queue job.

@verbatim
<code-snippet name="Queue a submission" lang="php">
use Jiannius\Myinvois\Contracts\ResolvesMyinvoisClient;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Myinvois;

class Invoice extends Model implements ResolvesMyinvoisClient
{
    use HasMyinvoisDocument;

    public function configureMyinvoisClient(Myinvois $client) : Myinvois
    {
        return $client->setOnBehalfOf($this->org->tin, $this->org->brn)
            ->setClientId($this->org->myinvois_client_id)
            ->setClientSecret($this->org->myinvois_client_secret)
            ->setPrivateKey($this->org->myinvois_private_key)
            ->setCertificate($this->org->myinvois_certificate)
            ->setPreprod($this->org->myinvois_preprod);
    }
}

try {
    Myinvois::queueSubmission(
        documents: [$document],
        parents: [$invoice->number => $invoice],
        context: ['batch_id' => $batch->id],   // comes back in every event
    );
} catch (MyinvoisInFlightException $e) {
    // already being submitted, or its latest submission is submitted / valid
}
</code-snippet>
@endverbatim

Events (`Jiannius\Myinvois\Events`): `SubmissionAccepted` (LHDN accepted the POST, rows saved as `submitted`), `SubmissionSucceeded` (valid), `SubmissionFailed` (`$reason`: `rejected`, `invalid` after accept with LHDN's messages in `$errors` (read from `getDocumentDetails()`: an INVALID outcome costs one extra details call per document, and if it fails the event still fires with empty `$errors`), `in_flight`, `pending` (an earlier attempt may have reached LHDN unrecorded and the lookup refused to resend: several live matches, or MyInvois still could not be checked after three retries; the job waits out "still checking" itself; `$errors` says why), `unavailable`, `environment`, `error`, `ambiguous`), and `DocumentStatusChanged($row, $from, $to)` for any status change from any path. They carry parent references (morph class + key), document numbers, the submission uid, your `$context`, and no buyer details.

Behaviour to rely on: retries only when LHDN definitely did not get the request (token failure or 429: `Retry-After`, else 30/60/120s, three retries); the job holds the lock across them. On the `sync` queue driver (also `deferred` / `background`) a send that would retry is dropped **without an event**. After a timeout or 5xx on the POST the job does **not** retry and the lock is cut to `lock_seconds` (default 300) — check LHDN before resubmitting. Jobs never sleep on the rate limiter, they `release()`. Once accepted, `PollSubmission` backs off 10/20/40/60/120/300/600s, then the sweep takes over. The job payload is encrypted (`APP_KEY` required) and holds no credentials. Set the queue connection's `retry_after` above the submit job's 120s timeout (Laravel's default 90s is too low), or a long run is delivered to a second worker. A run marker (`claimed:<run id>` -> `posting` -> `accepted` -> `done`) handles a redelivery: a copy served again takes the marker over and submits normally, and a slower earlier copy checks right before its request that the marker is still its own and stands down and `release()`s itself (150s) so the queue re-checks later in case the other copy died before posting (the lock cannot do this, both copies hold the same token); after a crash while posting it fires `SubmissionFailed` (`ambiguous`) and keeps the lock for at most `lock_seconds` (no second POST); after a crash once LHDN accepted and the rows were saved it dispatches the poll and fires `SubmissionAccepted`; after a finished run it does nothing. In a rare overlap the app can get `SubmissionFailed` (`ambiguous`) and then `SubmissionAccepted` for the same documents: treat `SubmissionAccepted` / `SubmissionSucceeded` as authoritative. A throwing event listener is reported and never stops the submission. Both jobs run after the open DB transaction commits. Optional config: `queue_connection`, `queue`, `lock_seconds`, `lock_connection`, `lock_store`, `attempts_connection`, `sync_schedule`, `sync_limit`.

Sync path opt-in: `app('myinvois')->forParents($map)->submitDocuments($docs)` stamps `parent_type` / `parent_id` when LHDN accepts and takes the same lock; `->withoutPolling()` skips the inline poll.

**In-flight lock.** One per parent and environment, all or nothing for a batch. It is a row in `myinvois_submission_locks`, so `cache:clear` does not free it; rows are never deleted (one per parent and environment, plus one per claim that queued). A synchronous send frees it once rows are written or the failure is definite. A queued send holds it until the job has an outcome (including retries), frees it before `SubmissionAccepted` / `SubmissionFailed`, and it expires about 67 minutes after dispatch if the job is lost. After a failure that may have reached LHDN it lasts at most `lock_seconds` more, and the pending submit attempt is the guard. `lock_seconds` (300) is the life of a lock nothing releases; `lock_connection` puts the table on another connection (default: the default connection); `lock_store` is the cache store for the jobs' markers, and for the lock only until the table is migrated.

Upgrading: `php artisan migrate`, **then** `php artisan queue:restart` (an old worker never frees the lock of a newly queued job: stuck about 67 minutes). Without the table the lock lives in the cache (`cache:clear` frees it, a queued job is not held for its whole life, neither release stops a queued job).

Claim **before** reading the documents and building the payload:

@verbatim
<code-snippet name="Claim, build, queue, and guard edits" lang="php">
$token = Myinvois::claimSubmission($parents);   // [number => model]; all or nothing, MyinvoisInFlightException if held

try {
    $documents = $this->buildDocuments($parents);
    Myinvois::queueSubmission($documents, $parents, owner: $token);
}
catch (\Throwable $e) {
    Myinvois::releaseSubmission($parents, $token);   // nothing was queued
    throw $e;
}

// the one guard before an edit or a void, inside the transaction that saves it
DB::transaction(function () use ($invoice) {
    abort_if($invoice->isMyinvoisSendLocked(), 409, 'This invoice is being sent to MyInvois.');
    $invoice->update([...]);
});

// admin "unlock" for a lost job; false when nobody held it
Myinvois::releaseSubmissionLock($invoice, meta: ['user_id' => auth()->id()]);
</code-snippet>
@endverbatim

- A claim lives `lock_seconds` and queues **only one batch**: a second `queueSubmission()` with the same token is refused (don't release the token then, that would stop the first job). A lapsed or released claim is refused: claim again and rebuild. If your transaction rolls back and takes the job with it, the claim may queue again if you claimed outside that transaction (or on a separate `services.myinvois.lock_connection`); otherwise claim again. Free parents you leave out with `releaseSubmission($leftOut, $token)`. `claimSubmission()` does not check what was submitted before; `queueSubmission()` does.
- `Myinvois::submissionHeld($parentOrParents, ?bool $preprod = null)` is the lock alone; pass several parents in one call when one save touches several. Inside a transaction a `false` holds the parent's row until commit (a claim waits), so keep it short. Outside one, or with a separate `lock_connection`, it is a plain read and holds nothing off.
- A release (`releaseSubmission` / `releaseSubmissionLock`) makes a waiting or retrying job send nothing (`SubmissionFailed`), but cannot recall a run already past its lock check. Unlock only a job you believe is lost.
- Inside your own transaction: a send is refused if another request used the document since the transaction began, and a deadlock or lock-wait timeout surfaces as the database error. Avoid a synchronous `submitDocuments()` there; if you must, set `attempts_connection` to a second connection, or a rollback after a timeout erases the pending attempt (`lock_connection` keeps only the lock, for `lock_seconds`).
- The table lock is tested on SQLite and MySQL 8, not run on PostgreSQL.

**Unrecorded submissions.** With parents given, a submit attempt is recorded (table `myinvois_submit_attempts`) right before the POST and closed on a definite answer; after a timeout, 5xx or crash it stays pending and the next submission of that parent looks it up (local unlinked rows, then LHDN `documents/recent` matching `internalId` + exact `dateTimeIssued`) before sending anything. Every document of a batch is decided before anything is written, so one refusal changes nothing. A live match is adopted (rows written and linked, that document dropped from the batch and the rest sent; `$client->recoveredSubmissions()` lists what was restored, and `MyinvoisPendingAttemptException` `recovered` is thrown only when nothing is left to send; the queued job fires `SubmissionAccepted` per restored submission; read `recoveredSubmissions()` after any exception, since a database failure while closing attempts can follow a restore); no match after 10 minutes resends, reusing the original issue time under 2 hours so DV302 catches a missed original. While `Myinvois::hasPendingAttempt($parent)` / `$parent->hasPendingMyinvoisAttempt()` is true, don't let the user edit or void the document. An attempt the next submission cannot settle (a lookup that keeps failing, several live copies) is closed by an admin action after checking the MyInvois portal: `Myinvois::releasePendingAttempts($parent, ?bool $preprod = null, array $meta = [])` / `$parent->releasePendingMyinvoisAttempts(...)` returns the count, stores `$meta` + `released_at`, refuses with `MyinvoisInFlightException` while a submission (queued ones included) holds the lock, and the next submit POSTs with no lookup and a fresh issue time. Release only once the portal shows the document is not there: with a fresh issue time DV302 cannot catch a copy. `services.myinvois.lookup_pages` (default 5 pages of 100, at most 12) bounds the lookup. A 408 on the submission POST is ambiguous like a timeout (lock and attempt kept). Don't call `submitDocuments()` inside a DB transaction you might roll back (the attempt row rolls back too), or set `services.myinvois.attempts_connection` to a second connection to the same database.

**Status sync** — `php artisan myinvois:sync {--limit=} {--dry-run} {--include-valid}` re-asks LHDN about outbound rows still `submitted` (any parent model), one `getSubmission()` call per submission. `invalid` is final and never re-checked (rows the sweep turns `invalid` get their reasons stored via one `getDocumentDetails()` call per document, so `getErrors()` works; no `SubmissionFailed` is fired); `--include-valid` adds each parent's latest `valid` row for its first 72 hours. The schedule is **off by default**: set `services.myinvois.sync_schedule` to `'hourly'` or a cron expression to have the package schedule it (`withoutOverlapping(30)->onOneServer()`). The sweep checks newest submissions first, so an old stuck one is reached only after newer ones clear. Don't write your own sweep.

### Other API surfaces

`Myinvois` also wraps these endpoints — use them when you need to query MyInvois state outside the submission flow:

- `searchTaxpayerTIN($idType, $idValue, $taxpayerName)` / `validateTaxpayerTIN($tin, $brn, $nric)` — TIN lookup and verification.
- `getDocument($uid)` / `getDocumentDetails($uid)` — fetch a single document by UUID.
- `getSubmission($uid)` — fetch a submission and its accepted/rejected children (also called internally by the post-submit poll).
- `getRecentDocuments($data)` / `searchDocuments($data)` — list/search across the taxpayer's docs.

All of these go through `callApi()`, which respects per-endpoint rate limits and the auth token cache automatically.

### Codes and enums

Codes (countries, states, currencies, MSIC, units, taxes, classifications, payment-modes, document-types/versions) are accessed via `Jiannius\Myinvois\Helpers\Code` — pass either the human label or the LHDN code; both resolve to the LHDN value.

@verbatim
<code-snippet name="Resolve codes" lang="php">
use Jiannius\Myinvois\Helpers\Code;

Code::countries()->value('Malaysia');         // → 'MYS'
Code::states()->value('Kuala Lumpur');        // auto-prefixes 'Wilayah Persekutuan'
Code::classifications()->value('Others');     // → '022'
Code::documentTypes()->value('Invoice');      // → '01'
Code::documentVersions()->value('1.0');       // version-keyed
Code::msic()->value('XXXXX');                 // Malaysia Standard Industrial Classification
</code-snippet>
@endverbatim

Special TINs (general public, foreign buyer, government) live in `Jiannius\Myinvois\Enums\TinType`. Use these when the buyer has no real TIN — but note: without an `is_consolidate => true` flag, the validator rejects standard submissions to `GENERAL_PUBLIC` for Invoice / Credit Note / Debit Note / Refund Note types.

### Testing your integration

The package already tests its own internals (UBL build, signing, validator, codes, models, the submission pipeline). **Don't re-test those.** What *your* app owns — and should test — is the mapping from your domain models into the flat document array, plus your submit/cancel flows.

Two patterns cover almost everything, both offline:

**1. Assert your mapping produces a valid, buildable document** (no network, no keys):

@verbatim
<code-snippet name="Test your mapping offline" lang="php">
use Jiannius\Myinvois\Helpers\UBL;

$document = $order->toMyinvoisDocument();        // your mapper

$this->assertTrue(app('myinvois')->validator($document)->passes());
$this->assertIsArray(UBL::build($document));     // throws if the shape is wrong
</code-snippet>
@endverbatim

**2. Test submit / cancel flows with `Myinvois::fake()`** — swaps the `myinvois` binding for an in-memory double that never signs, calls the network, or sleeps. It records calls and persists `MyinvoisDocument` rows exactly like the real pipeline (consolidated-aware), so observers and `myinvois_status` write-back still fire:

@verbatim
<code-snippet name="Test flows with the fake" lang="php">
use Jiannius\Myinvois\Myinvois;

$fake = Myinvois::fake();              // no client id/secret/key/cert needed

$order->submitToMyinvois();           // your code: app('myinvois')->submitDocuments([...])

$fake->assertSubmitted();
$fake->assertDocumentSubmitted($order->invoice_number);
$this->assertTrue($order->fresh()->isSubmittedToMyinvois());

// configure outcomes and canned read responses:
Myinvois::fake()->resolveStatus('invalid');                          // persisted status
Myinvois::fake()->respondToApi('taxpayer/search/*', ['tin' => 'C1']); // read endpoints
</code-snippet>
@endverbatim

Available assertions on the fake: `assertSubmissionHeld($parent, ?bool $preprod = null)`, `assertSubmitted(?callable)`, `assertNothingSubmitted()`, `assertSubmittedCount(int)`, `assertDocumentSubmitted($number)`, `assertCancelled(?$uid)`, `assertNotCancelled()`, `assertRejected(?$uid)`.

The queue jobs resolve `app('myinvois')`, so they run against the fake too. `assertSingleClient()` cannot detect mixed clients under the fake (all parents share the one fake instance); test that rule against the real class. It honours `forParents()` (parent-stamped rows, the same lock and submitted/valid refusal). `pollResolvesTo('valid'|'invalid', ?array $errors)` saves rows as `submitted` and resolves them only when the poll job runs; `resolveStatus('invalid')` makes the rows invalid straight away. Combine with `Queue::fake()` / `Event::fake()` and run the pushed jobs with `->withFakeQueueInteractions()->handle()`.

True end-to-end (a real signature accepted by LHDN) still requires the **preprod sandbox** — the fake proves your wiring, not that LHDN accepts the payload.

### LHDN constraints to respect

- **72-hour cancellation window** — enforced by `isCancellable()`; LHDN rejects late cancellations anyway.
- **Rate limits** — already handled by `callApi()` via Laravel `RateLimiter`, keyed per endpoint **and per client id** (LHDN limits apply per client id). Use `Myinvois::queueSubmission()` for queued work and don't add a second throttle.
- **Document shape is the contract** — the flat array in `Helpers/Sample.php` is the documented input. Don't hand-roll UBL.
- **Preprod vs prod isolation** — preprod docs auto-route to `preprod.myinvois.hasil.gov.my`; status columns are kept separate. The package toggles preprod based on environment, but you can force it with `setPreprod(true|false)`.
- **Test offline with `Myinvois::fake()` and `validator()`** (see "Testing your integration") — but there is no local dry-run of a real LHDN submission. Validate end-to-end against the preprod sandbox before touching prod.

### LHDN policy beyond this package

This guideline covers using the package. For questions about LHDN's own rules — current classification / payment-mode / MSIC code lists, validation rules per document type, mandate rollout phases, sector exemptions — go to the source rather than guessing:

- SDK home: https://sdk.myinvois.hasil.gov.my (start here for code lists, validation specs, API reference)
- Production portal: https://myinvois.hasil.gov.my (preprod sandbox: https://preprod.myinvois.hasil.gov.my)

The package's repo also keeps a short `docs/lhdn-references.md` with the load-bearing invariants the code depends on (72h cancel window, classification `004` semantics, General Public TIN rules, etc.) — useful if you're touching the package itself.

### Preflight checklist when wiring this into a feature

- Configure client id, client secret, and the private key and certificate (file paths in config, or PEM strings).
- Add `myinvois_status` and `myinvois_preprod_status` (nullable string) columns to the host table.
- Apply `HasMyinvoisDocument` to the host model.
- Build a flat document matching `Helpers/Sample.php`.
- Call `app('myinvois')->validator($document)` and surface errors before submitting.
- For consolidated docs: set `is_consolidate => true`, use the `GENERAL_PUBLIC` TIN, and skip line-item classifications.
- For batches or double-submit protection: implement `ResolvesMyinvoisClient` on the parent, use `Myinvois::queueSubmission()`, listen to the events, and set `sync_schedule` (see "Queued submission").
- Track status via `$model->myinvois_status` / `latestMyinvoisDocument` rather than re-querying MyInvois.
- For cancellation, gate the UI on `isCancellable()` so users don't try after the 72-hour window.
- Test the mapping offline with `validator()` / `UBL::build()`, and the submit/cancel flow with `Myinvois::fake()`, before validating end-to-end on preprod.
