<?php

namespace Jiannius\Myinvois;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Contracts\ResolvesMyinvoisClient;
use Jiannius\Myinvois\Enums\Status;
use Jiannius\Myinvois\Exceptions\MyinvoisAuthenticationException;
use Jiannius\Myinvois\Exceptions\MyinvoisException;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Exceptions\MyinvoisPermissionException;
use Jiannius\Myinvois\Exceptions\MyinvoisThrottledException;
use Jiannius\Myinvois\Exceptions\MyinvoisUnavailableException;
use Jiannius\Myinvois\Helpers\Sample;
use Jiannius\Myinvois\Helpers\Signature;
use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Helpers\Validator;
use Jiannius\Myinvois\Jobs\SubmitDocuments;
use Jiannius\Myinvois\Models\MyinvoisDocument;
use Jiannius\Myinvois\Models\Observers\MyinvoisDocumentObserver;
use Jiannius\Myinvois\Support\ParentReference;
use Jiannius\Myinvois\Support\ParentRows;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Support\SubmitAttempts;
use Jiannius\Myinvois\Testing\MyinvoisFake;

class Myinvois
{
    public $settings = [];

    public $baseUrl = [
        'prod' => 'https://api.myinvois.hasil.gov.my',
        'preprod' => 'https://preprod-api.myinvois.hasil.gov.my',
    ];

    public $failedCallback;

    /**
     * Default HTTP timeouts, in seconds. The total timeout is deliberately generous so a
     * slow but valid documentsubmissions POST of a large batch is not cut off.
     */
    public const DEFAULT_CONNECT_TIMEOUT = 10;

    public const DEFAULT_TIMEOUT = 60;

    /**
     * Total timeout (seconds) for the post-submit status poll, so the worst case of
     * submitDocuments() stays reasonable. The configured timeout wins when it is lower.
     */
    public const POLL_TIMEOUT = 15;

    /**
     * fetchInvalidReasons(): total timeout (seconds) of each details request, and the
     * seconds after which it stops starting new ones, so a queue job (60s) always finishes.
     */
    public const DETAILS_TIMEOUT = 10;

    public const DETAILS_BUDGET = 30;

    /**
     * Temporary ceiling on the total timeout, set only while the post-submit poll runs.
     */
    protected int|float|null $timeoutCap = null;

    /**
     * The parent models of the documents being submitted, keyed by the number of the
     * myinvois_documents row each one owns (see forParents()).
     *
     * @var array<string, Model>
     */
    protected array $parents = [];

    /**
     * Owner token of a lock the caller (a queue job) already holds for $parents.
     */
    protected ?string $lockOwner = null;

    /**
     * Whether the caller that holds $lockOwner frees it itself (see holderReleasesLock()).
     */
    protected bool $holderReleases = false;

    /**
     * Whether submitDocuments() polls for the verdict inline once LHDN accepts.
     */
    protected bool $polls = true;

    /**
     * Whether callApi() sleeps when the package's rate limiter is capped (the sync
     * default) or throws MyinvoisThrottledException so a queue job can release() instead.
     */
    protected bool $sleepsOnThrottle = true;

    /**
     * Set once submitDocuments() reaches the point of sending the POST, so a caller that
     * catches an unexpected exception can tell whether LHDN may have received the batch.
     */
    protected bool $postStarted = false;

    /**
     * Whether the last submitDocuments() ended keeping the lock (see lockKept()).
     */
    protected bool $lockKept = false;

    /**
     * Set with beforePost(): called right before the submission POST is sent.
     */
    protected ?\Closure $beforePost = null;

    /**
     * $beforePost while submitDocuments() has its POST in flight; sendRequest() calls it.
     * Null for every other request.
     */
    protected ?\Closure $beforeSend = null;

    /**
     * The pending submit attempts recorded for the POST of the current submitDocuments().
     *
     * @var \Illuminate\Support\Collection<int, \Jiannius\Myinvois\Models\MyinvoisSubmitAttempt>
     */
    protected $attempts;

    /**
     * Submissions the last submitDocuments() restored instead of sending (an earlier attempt
     * LHDN had accepted): submission uid => document numbers.
     *
     * @var array<string, array<int, string>>
     */
    protected array $recovered = [];

    /**
     * Swap the `myinvois` container binding for an in-memory fake (no network,
     * no signing, no sleeping). Host-app code calling app('myinvois')->... then
     * hits the fake. Returns it so tests can configure and assert against it.
     */
    public static function fake() : MyinvoisFake
    {
        $fake = new MyinvoisFake();

        app()->instance('myinvois', $fake);

        return $fake;
    }

    /**
     * A fresh client configured for a parent model: app('myinvois') (so a fake applies),
     * run through the parent's ResolvesMyinvoisClient contract when it has one. This is
     * how the queue jobs and the status sweep get per-org credentials back on a worker.
     * Parents without the contract use the plain config cascade.
     */
    public static function clientFor(Model $parent) : static
    {
        $client = app('myinvois');

        if ($parent instanceof ResolvesMyinvoisClient) {
            $configured = $parent->configureMyinvoisClient($client);

            if ($configured instanceof self) $client = $configured;
        }

        return $client;
    }

    /**
     * Link the documents of the next submitDocuments() call to their parent models.
     *
     * $parents maps a document number to its model. For a consolidated document that one
     * parent owns every line's row; alternatively each line may be keyed by its description,
     * unless that description also names another document of the batch (refused with
     * InvalidArgumentException: two documents sharing a line would get each other's parent).
     * The rows are created with parent_type / parent_id stamped, and the submission takes the
     * in-flight lock of every parent (MyinvoisInFlightException when one is held, or its
     * latest submission is SUBMITTED / VALID).
     *
     * With parents given, a pending submit attempt is recorded right before the POST and
     * looked up before the parent is sent again (see submitDocuments()).
     *
     * All the parents must resolve (clientFor()) to the same client -- client id,
     * on-behalf-of and environment -- or InvalidArgumentException is thrown: a submission is
     * signed and sent with one client's credentials, so a mixed batch would go out under the
     * wrong org.
     *
     * $lockOwner is for the queue job whose dispatcher already took the locks: they are
     * then re-checked (and re-taken if they lapsed) instead of acquired, and freed on the
     * same terms as locks taken here.
     *
     * @param  array<string, Model>|\Illuminate\Support\Collection  $parents
     */
    public function forParents($parents, ?string $lockOwner = null) : static
    {
        $parents = collect($parents)->all();

        // one submission is signed and sent with one client's credentials
        static::assertSingleClient($parents);

        $this->parents = $parents;
        $this->lockOwner = $lockOwner;
        // a client (or the fake) reused for another call goes back to freeing its own lock
        $this->holderReleases = false;

        return $this;
    }

    /**
     * Leave the lock passed to forParents() alone: submitDocuments() neither frees nor
     * shortens it, whatever happens, because the caller holds it across retries and frees it
     * once it has the outcome. Call it after forParents().
     *
     * @internal for Jobs\SubmitDocuments
     */
    public function holderReleasesLock(bool $holds = true) : static
    {
        $this->holderReleases = $holds;

        return $this;
    }

    /**
     * Skip the inline status poll after a submission is accepted: the rows are saved as
     * `submitted` and resolved later (the poll job, or the myinvois:sync sweep).
     */
    public function withoutPolling(bool $without = true) : static
    {
        $this->polls = ! $without;

        return $this;
    }

    /**
     * Never sleep on the rate limiter: when it is capped, throw MyinvoisThrottledException
     * (nothing was sent) carrying the seconds to wait. For queue jobs, which must release()
     * rather than block a worker.
     */
    public function withoutThrottleSleep(bool $without = true) : static
    {
        $this->sleepsOnThrottle = ! $without;

        return $this;
    }

    /**
     * Run $callback right before submitDocuments() sends the POST -- after building, signing,
     * the lock checks, the token and the rate limiter, so it only runs when the request
     * really is about to leave. A queue job uses it to record that LHDN may now have the batch.
     */
    public function beforePost(?\Closure $callback) : static
    {
        $this->beforePost = $callback;

        return $this;
    }

    /**
     * Submissions the last submitDocuments() found already accepted by MyInvois (an earlier
     * attempt that timed out or crashed) and restored instead of sending: submission uid =>
     * document numbers. Their rows are written and linked; the rest of the batch was sent.
     *
     * @return array<string, array<int, string>>
     */
    public function recoveredSubmissions() : array
    {
        return $this->recovered;
    }

    /**
     * Whether the last submitDocuments() got as far as sending the POST to MyInvois.
     */
    public function postStarted() : bool
    {
        return $this->postStarted;
    }

    /**
     * Whether the last submitDocuments() decided the lock must be kept, because LHDN may have
     * the batch. Narrower than postStarted(), which is also true when the token step failed.
     * A holder of the lock (see holderReleasesLock()) shortens it then, and frees it if not.
     *
     * @internal for Jobs\SubmitDocuments
     */
    public function lockKept() : bool
    {
        return $this->lockKept;
    }

    /**
     * Submit documents on a queue worker instead of inside the request.
     *
     * $documents is the flat contract (see Helpers/Sample.php); validate it first.
     * $parents maps each document number to its model (see forParents() for consolidated
     * documents), and every row must have one (InvalidArgumentException otherwise). All documents in one call must be submitted by
     * the same client (org); queue one call per org.
     *
     * Takes the in-flight lock of every parent and checks none is already SUBMITTED / VALID
     * (MyinvoisInFlightException otherwise), then dispatches Jobs\SubmitDocuments and returns.
     * The job holds the lock, across its retries, until it has an outcome; it expires about
     * 67 minutes after dispatch if the job is lost (SubmitDocuments::HOLD_SECONDS).
     * The outcome arrives as events (SubmissionAccepted / Succeeded / Failed) carrying
     * $context, an opaque array of scalars the app can use to find its way back (a user id,
     * a batch id). The job payload holds the documents, parent references, the lock token and
     * $context -- never a credential, key or token: the worker rebuilds the client from the
     * first parent via ResolvesMyinvoisClient.
     *
     * With $owner (from claimSubmission()) the job is queued under that claim, which must
     * still hold every parent -- unreleased and unexpired -- or MyinvoisInFlightException is
     * thrown and nothing is sent, as the documents may have been built from stale data. The
     * claim is extended to the queued hold. It can queue only once; claim again for another
     * call. When this method throws, the claim stays yours (releaseSubmission()), for no
     * longer than lock_seconds. The same holds when your transaction rolls back and the job
     * is discarded with it, and that claim may then queue again. Without the lock table
     * (migration 005) the claim is checked but cannot be extended.
     *
     * @param  array<int, array>  $documents
     * @param  array<string, Model>  $parents
     * @param  array<string, scalar|array>  $context
     */
    public static function queueSubmission(array $documents, array $parents, array $context = [], ?string $owner = null) : void
    {
        $documents = array_values($documents);

        if (! $documents) throw new \InvalidArgumentException('No documents to submit');

        UBL::assertDescriptionLengths($documents);

        $parents = array_filter(collect($parents)->all(), fn ($parent) => $parent instanceof Model);
        $entries = ParentRows::resolve($documents, $parents);
        $missing = ParentRows::missing($entries);

        if ($missing) {
            throw new \InvalidArgumentException('No parent model given for: '.implode(', ', $missing));
        }

        // only the keys the rows use: they travel in the job payload
        $models = collect($entries)->mapWithKeys(fn ($entry) => [$entry['key'] => $entry['parent']]);

        // the job signs and sends everything with the first parent's client: refuse a batch
        // that spans clients before taking any lock
        static::assertSingleClient($models);

        $preprod = (bool) static::clientFor($models->first())->getSettings('preprod');
        // without the table the cache lock keeps its usual life, as before
        $marked = SubmissionLock::durable();
        $claimed = $owner !== null;
        $used = null;

        // The job's run marker is named after the owner token, so a second job under the same
        // claim would find the first one's marker and silently never send. With the table,
        // keep() holds that flag; without it, it is this cache entry.
        if ($claimed && ! $marked) {
            $store = Cache::store(config('services.myinvois.lock_store'));
            $used = 'myinvois:submit-claim-used:'.$owner;

            // has(): a store that keeps nothing refuses every add(), and must not block the queue
            if (! $store->add($used, true, SubmitDocuments::SETTLED_SECONDS) && $store->has($used)) {
                throw new MyinvoisInFlightException(
                    'This claim has already queued a submission. Claim the documents again.',
                    $models->map(fn ($parent) => ParentReference::make($parent))->values()->all(),
                );
            }
        }
        elseif (! $claimed) {
            $owner = SubmissionLock::acquire($models, $preprod, $marked ? SubmitDocuments::HOLD_SECONDS : null);
        }

        // what happens to the lock when no job will run: ours is freed, a caller's claim is
        // given back to them, cut to lock_seconds, and may queue again
        $abandon = function () use ($models, $preprod, $owner, $claimed, $marked, $used) {
            if (! $claimed) {
                SubmissionLock::release($models, $preprod, $owner);

                return;
            }

            if ($marked) SubmissionLock::unqueue($owner, $preprod);
            else Cache::store(config('services.myinvois.lock_store'))->forget($used);

            SubmissionLock::shorten($models, $preprod, $owner, null);
        };

        // outside the try: a refusal here has changed nothing, and the queued mark it found
        // belongs to an earlier call, so there is nothing to give back
        if ($claimed && $marked) SubmissionLock::keep($models, $preprod, $owner, SubmitDocuments::HOLD_SECONDS);

        try {
            if ($claimed && ! $marked) SubmissionLock::keep($models, $preprod, $owner, SubmitDocuments::HOLD_SECONDS);

            // The job runs only after the surrounding transaction commits (afterCommit) and is
            // discarded when it rolls back: nothing would ever free the locks, and the caller
            // could not queue the same documents again until they expire. (A caller's claim is
            // only touched once the job is dispatched: see below.)
            if (! $claimed && DB::transactionLevel() > 0) DB::afterRollBack($abandon);

            SubmissionLock::assertSubmittable($models, $preprod);

            SubmitDocuments::dispatch(
                $documents,
                $models->map(fn ($parent) => ParentReference::make($parent))->all(),
                $preprod,
                $owner,
                $context,
                $marked,
            )
                ->onConnection(config('services.myinvois.queue_connection'))
                ->onQueue(config('services.myinvois.queue'));

            // only once dispatched: a call that threw leaves the claim as the catch does
            if ($claimed && DB::transactionLevel() > 0) DB::afterRollBack($abandon);
        }
        catch (\Throwable $e) {
            // a sync job that threw after its POST has already settled the lock (shortened
            // when LHDN may have the documents): leave it
            if (! SubmitDocuments::postedInline($owner)) $abandon();

            throw $e;
        }
        finally {
            SubmitDocuments::forgetInline($owner);
        }
    }

    /**
     * Take the submission lock of the parents before reading the documents and building the
     * payload, so nobody else can send or (with submissionHeld()) edit them meanwhile. All or
     * nothing; returns the owner token for queueSubmission(owner:) or releaseSubmission().
     *
     * The lock lives lock_seconds, in the environment of the parents' client. It does not
     * check what was submitted before: queueSubmission() does. $parents is what
     * queueSubmission() takes; they must all resolve to the same client.
     *
     * @param  array<array-key, Model>  $parents
     *
     * @throws MyinvoisInFlightException when any lock is already held
     */
    public static function claimSubmission(array $parents) : string
    {
        $models = static::modelsOf($parents);

        if (! $models) throw new \InvalidArgumentException('No parent models given');

        static::assertSingleClient($models);

        return SubmissionLock::acquire($models, (bool) static::clientFor($models[0])->getSettings('preprod'));
    }

    /**
     * Free the parents a claim holds, e.g. those left out of queueSubmission(). Owner-checked.
     *
     * A parent already queued under this claim counts too: its job then sends nothing of its
     * batch and fires SubmissionFailed. A run already past SubmissionLock::ensure() (just
     * before it builds and sends) cannot be recalled, and ensure() takes the lock again if
     * somebody else has claimed and freed the parent since this release. Without the lock
     * table (migration 005) a queued job is NOT stopped.
     *
     * @param  array<array-key, Model>  $parents
     */
    public static function releaseSubmission(array $parents, string $owner) : void
    {
        $models = static::modelsOf($parents);

        if (! $models) return;

        SubmissionLock::release($models, (bool) static::clientFor($models[0])->getSettings('preprod'), $owner, SubmissionLock::RELEASED);
    }

    /**
     * Whether a submission holds the parent's lock (one parent, or every parent of one save,
     * which are then locked in the order claimers use). Pending submit attempts are separate:
     * see hasPendingAttempt(), or HasMyinvoisDocument::isMyinvoisSendLocked() for both.
     *
     * Inside a transaction on the lock connection, a false answer holds until it ends: the
     * row stays locked and a claim waits for it. It also answers true when the lock was used
     * since this transaction read it, as what the transaction reads may miss that send.
     * Outside one it is a plain read. Without the lock table it only reads the cache lock.
     *
     * $preprod defaults to the environment of each parent's client (clientFor()).
     *
     * @param  Model|array<array-key, Model>  $parent
     */
    public static function submissionHeld(Model|array $parent, ?bool $preprod = null) : bool
    {
        return collect(static::modelsOf($parent instanceof Model ? [$parent] : $parent))
            // a model not saved yet has nothing to hold, and all would share one row
            ->filter(fn ($model) => $model->getKey() !== null)
            ->groupBy(fn ($model) => (int) ($preprod ?? (bool) static::clientFor($model)->getSettings('preprod')))
            ->sortKeys()
            ->contains(fn ($models, $environment) => SubmissionLock::guard($models, (bool) $environment));
    }

    /**
     * Free the parent's submission lock whoever holds it: an admin "unlock" for a job that
     * is lost (or was queued across a deploy without queue:restart). $meta (e.g. user_id,
     * reason) is kept on the lock row with released_at. Returns false when nobody held it.
     *
     * A job still waiting to run, or to retry, then sends nothing. A run already past
     * SubmissionLock::ensure() (building, signing, waiting for a token or in the POST) CANNOT
     * be recalled. What then guards against a double send is the pending
     * submit attempt, recorded just before the POST: the next submission of the parent looks
     * LHDN up before sending anything. A run that has not reached its POST has no attempt
     * yet, so only unlock a job you believe is lost.
     *
     * Without the lock table the cache lock is dropped, $meta is only logged, and a queued
     * job is NOT stopped. Pending submit attempts are untouched (releasePendingAttempts()).
     * $preprod defaults to the parent's client (clientFor()).
     */
    public static function releaseSubmissionLock(Model $parent, ?bool $preprod = null, array $meta = []) : bool
    {
        $preprod ??= (bool) static::clientFor($parent)->getSettings('preprod');

        return SubmissionLock::releaseHeld($parent, $preprod, [...$meta, 'released_at' => now()->toIso8601String()]);
    }

    /**
     * @return array<int, Model>
     */
    protected static function modelsOf(array $parents) : array
    {
        return array_values(array_filter($parents, fn ($parent) => $parent instanceof Model));
    }

    /**
     * Refuse parents that resolve (clientFor()) to different clients. The client is
     * identified by its client id, on-behalf-of and environment.
     *
     * @param  iterable<Model>  $parents
     *
     * @throws \InvalidArgumentException
     */
    public static function assertSingleClient(iterable $parents) : void
    {
        $identities = [];
        $seen = [];

        foreach ($parents as $parent) {
            $key = ParentReference::make($parent);
            $key = $key['type'].':'.$key['id'];

            if (isset($seen[$key])) continue;

            $seen[$key] = true;
            $settings = static::clientFor($parent)->getSettings();

            $identities[json_encode([
                data_get($settings, 'client_id'),
                data_get($settings, 'on_behalf_of'),
                (bool) data_get($settings, 'preprod'),
            ])] = true;
        }

        if (count($identities) > 1) {
            throw new \InvalidArgumentException(
                'All documents in one submission must be for the same client (client id, on-behalf-of and environment). Submit one batch per org.'
            );
        }
    }

    /**
     * Whether the parent has a submit attempt that is still pending: an earlier POST timed
     * out, failed with a 5xx or its process died, so LHDN may hold the document although no
     * row says so. The next submission of the parent looks it up before sending anything;
     * meanwhile the app should not let the document be edited or voided.
     *
     * $preprod defaults to the environment of the parent's client (clientFor()).
     */
    public static function hasPendingAttempt(Model $parent, ?bool $preprod = null) : bool
    {
        $preprod ??= (bool) static::clientFor($parent)->getSettings('preprod');

        return SubmitAttempts::pendingFor($parent, $preprod);
    }

    /**
     * Close every pending submit attempt of the parent, for an admin "mark as checked" after a
     * person checked the MyInvois portal: an attempt the next submission cannot settle (more
     * documents in the window than the lookup reads, older than LHDN's recent window, several
     * live copies, a document the validator now refuses) would otherwise stay pending for good.
     *
     * Closed with outcome RELEASED and $meta (e.g. user_id, reason) plus released_at in the
     * attempt's meta column (migration 004; skipped when the column is missing). Returns how many
     * were closed. The next submission POSTs without a lookup and with the document's own issue
     * time (never a reused one). Nothing is cancelled or asked of MyInvois.
     *
     * The caller does not hold the submission lock: it is taken for the moment of the release, and
     * a submission in flight, a queued one that has no outcome yet, or a lock kept after an
     * ambiguous failure (until its TTL) refuses it with MyinvoisInFlightException. $preprod defaults to the parent's client (clientFor()).
     *
     * @throws MyinvoisInFlightException
     */
    public static function releasePendingAttempts(Model $parent, ?bool $preprod = null, array $meta = []) : int
    {
        $preprod ??= (bool) static::clientFor($parent)->getSettings('preprod');

        if (! SubmitAttempts::pendingFor($parent, $preprod)) return 0;

        $owner = SubmissionLock::acquire([$parent], $preprod);

        try {
            return SubmitAttempts::release($parent, $preprod, $meta);
        }
        finally {
            SubmissionLock::release([$parent], $preprod, $owner);
        }
    }

    /**
     * The myinvois_documents row numbers a flat document will produce: its own number, or
     * for a consolidated document the description of each line item, cut to the 255
     * characters the column holds. (Not the parent keys: see forParents().)
     *
     * @return array<int, string>
     */
    public static function rowNumbers($document) : array
    {
        if (UBL::isConsolidated($document)) {
            return collect(data_get($document, 'line_items', []))
                ->pluck('description')
                ->filter()
                ->map(fn ($description) => ParentRows::rowNumber($description))
                ->unique()
                ->values()
                ->all();
        }

        return array_values(array_filter([data_get($document, 'number')]));
    }

    /**
     * Set the client id
     */
    public function setClientId($value)
    {
        $this->settings['client_id'] = $value;
        return $this;
    }

    /**
     * Set the client secret
     */
    public function setClientSecret($value)
    {
        $this->settings['client_secret'] = $value;
        return $this;
    }

    /**
     * Set the preprod
     */
    public function setPreprod($value)
    {
        $this->settings['preprod'] = $value;
        return $this;
    }

    /**
     * Set the on behalf of
     */
    public function setOnBehalfOf($tin, $brn = null)
    {
        $this->settings['on_behalf_of'] = $brn && str($tin)->is('IG*') && !str($tin)->is('*:*')
            ? "$tin:$brn"
            : $tin;

        return $this;
    }

    /**
     * Set the private key
     */
    public function setPrivateKey($value)
    {
        $this->settings['private_key'] = $value;
        return $this;
    }

    /**
     * Set the certificate
     */
    public function setCertificate($value)
    {
        $this->settings['certificate'] = $value;
        return $this;
    }

    /**
     * Set the connect timeout in seconds (how long to wait to establish the connection)
     */
    public function setConnectTimeout($seconds)
    {
        $this->settings['connect_timeout'] = $seconds;
        return $this;
    }

    /**
     * Set the total request timeout in seconds
     */
    public function setTimeout($seconds)
    {
        $this->settings['timeout'] = $seconds;
        return $this;
    }

    /**
     * Set the failed callback
     */
    public function setFailedCallback($callback)
    {
        $this->failedCallback = $callback;
        return $this;
    }

    /**
     * Get the settings
     */
    public function getSettings($key = null)
    {
        $preprod = is_bool(data_get($this->settings, 'preprod')) ? data_get($this->settings, 'preprod') : (
            is_bool(config('services.myinvois.preprod')) ? config('services.myinvois.preprod') : !app()->environment('production')
        );

        // Preprod and prod are separate LHDN environments with separate credentials.
        // Never fall back from one to the other — a missing preprod credential must
        // fail loud (see getToken) instead of silently authenticating with prod creds
        // against the preprod endpoint, which LHDN rejects as a misleading "invalid_client".
        $clientId = data_get($this->settings, 'client_id') ?? (
            $preprod ? config('services.myinvois.preprod_client_id') : config('services.myinvois.client_id')
        );

        $clientSecret = data_get($this->settings, 'client_secret') ?? (
            $preprod ? config('services.myinvois.preprod_client_secret') : config('services.myinvois.client_secret')
        );

        $settings = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'on_behalf_of' => data_get($this->settings, 'on_behalf_of'),
            'private_key' => data_get($this->settings, 'private_key') ?? config('services.myinvois.private_key'),
            'certificate' => data_get($this->settings, 'certificate') ?? config('services.myinvois.certificate'),
            'private_key_path' => $this->resolvePemPath('private_key'),
            'certificate_path' => $this->resolvePemPath('certificate'),
            'preprod' => $preprod,
            'connect_timeout' => $this->resolveTimeout('connect_timeout', static::DEFAULT_CONNECT_TIMEOUT),
            'timeout' => $this->resolveTimeout('timeout', static::DEFAULT_TIMEOUT),
        ];

        if (data_get($settings, 'on_behalf_of') === config('services.myinvois.client_tin')) {
            $settings['on_behalf_of'] = null;
        }

        // dd($settings);

        return $key ? data_get($settings, $key) : $settings;
    }

    /**
     * The file to sign with for 'private_key' or 'certificate', or null to use the value.
     * config('services.myinvois.<key>_path') wins over the config value, but never over a
     * set*() value: an app signing per org must not be handed the app-wide file instead.
     */
    protected function resolvePemPath(string $key) : ?string
    {
        if (data_get($this->settings, $key) !== null) return null;

        $path = config('services.myinvois.'.$key.'_path');

        return is_string($path) && trim($path) !== '' ? $path : null;
    }

    /**
     * The PEM to sign with, read from its file when a path is configured. Only called when
     * signing, so the content never reaches config (or `config:cache`).
     *
     * The messages name the setting and never the file content, nor the configured path:
     * someone may have pasted the key itself into the path variable.
     *
     * @throws \Exception
     */
    protected function getSigningPem(string $key) : ?string
    {
        $path = $this->getSettings($key.'_path');

        if ($path === null) return $this->getSettings($key);

        $setting = 'services.myinvois.'.$key.'_path (MYINVOIS_'.strtoupper($key).'_PATH)';

        // checked before touching the filesystem, whose warnings quote the path
        throw_if(str_contains($path, '-----BEGIN') || str_contains($path, "\n"), \Exception::class, "$setting must be the path of a file, not its content");

        $pem = @is_file($path) && @is_readable($path) ? @file_get_contents($path) : false;

        throw_if($pem === false, \Exception::class, "The file set in $setting is missing or not readable");

        $pem = trim($pem);

        throw_if($pem === '', \Exception::class, "The file set in $setting is empty");

        // the certificate file's content goes into the signed document sent to LHDN
        throw_if($key === 'certificate' && str_contains($pem, 'PRIVATE KEY'), \Exception::class, "The file set in $setting holds a private key; it must hold the certificate only");

        return $pem;
    }

    /**
     * Resolve a timeout in seconds: setter -> config('services.myinvois.<key>') -> default.
     * Anything that is not a positive number (0 would mean "wait forever") is ignored.
     */
    protected function resolveTimeout(string $key, int $default) : int|float
    {
        foreach ([data_get($this->settings, $key), config('services.myinvois.'.$key)] as $value) {
            if (is_numeric($value) && $value > 0) return $value + 0;
        }

        return $default;
    }

    /**
     * The total timeout for the next request: the resolved setting, lowered to the
     * temporary cap (see pollSubmission()) when one is active -- never raised by it.
     */
    protected function getRequestTimeout() : int|float
    {
        $timeout = $this->getSettings('timeout');

        return $this->timeoutCap === null ? $timeout : min($timeout, $this->timeoutCap);
    }

    /**
     * Get the endpoint
     */
    public function getEndpoint($uri)
    {
        $base = $this->getSettings('preprod') ? $this->baseUrl['preprod'] : $this->baseUrl['prod'];
        $prefix = str($uri)->startsWith('/') ? '' : '/api/v1.0/';

        return $base.$prefix.$uri;
    }

    /**
     * Get the cache key the access token is stored under
     */
    protected function getTokenCacheKey() : string
    {
        return collect([
            'myinvois',
            $this->getSettings('client_id'),
            $this->getSettings('on_behalf_of'),
        ])->filter()->join('_');
    }

    /**
     * Get the token
     */
    public function getToken()
    {
        $clientId = $this->getSettings('client_id');
        $clientSecret = $this->getSettings('client_secret');
        $onBehalfOf = $this->getSettings('on_behalf_of');

        throw_if(!$clientId || !$clientSecret, \Exception::class, $this->getSettings('preprod')
            ? 'Missing MyInvois sandbox (preprod) Client ID / Client Secret'
            : 'Missing MyInvois Client ID / Client Secret');

        $cachekey = $this->getTokenCacheKey();
        $cache = cache($cachekey);
        $token = data_get($cache, 'access_token');
        $expiry = data_get($cache, 'expired_at');

        if ($token && $expiry?->isFuture()) return $token;

        cache()->forget($cachekey);

        $url = $this->getEndpoint('/connect/token');

        $data = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'grant_type' => 'client_credentials',
            'scope' => 'InvoicingAPI',
        ];

        $http = Http::asForm()
            ->connectTimeout($this->getSettings('connect_timeout'))
            ->timeout($this->getRequestTimeout());

        if ($onBehalfOf) $http->withHeaders(['onbehalfof' => $onBehalfOf]);

        try {
            $response = $http->post(url: $url, data: $data);
        }
        catch (ConnectionException $e) {
            throw MyinvoisUnavailableException::fromConnectionException($e, 'Could not reach MyInvois to authenticate. Please try again later.', $url);
        }

        // 408 (request timeout) and 429 (throttled) are transient, like a 5xx -- not a credentials problem
        if ($response->clientError() && !in_array($response->status(), [408, 429])) {
            throw MyinvoisAuthenticationException::fromResponse($response, $url, $this->getTokenErrorMessage($response));
        }

        if ($response->failed()) {
            throw MyinvoisUnavailableException::fromResponse($response, $url);
        }

        $json = $response->json();

        if (!is_array($json) || !data_get($json, 'access_token')) {
            throw MyinvoisUnavailableException::fromResponse(
                $response,
                $url,
                "MyInvois returned an unexpected response while authenticating (HTTP {$response->status()}). Please try again later.",
            );
        }

        cache()->put($cachekey, [
            ...$json,
            'expired_at' => now()->addMinutes(50),
        ]);

        return $this->getToken();
    }

    /**
     * Build a human-friendly message for a failed /connect/token request.
     * LHDN returns either an OAuth-style {"error":"<code>"} body (e.g. invalid_client)
     * or a gateway-style {"statusCode":..,"message":".."} body on a 4xx.
     */
    protected function getTokenErrorMessage($response) : string
    {
        $json = $response->json();
        $code = data_get($json, 'error') ?? data_get($json, 'message');

        // only a plain string is safe to show -- the body is not ours to trust
        if (!is_string($code) || $code === '') $code = null;

        // unauthorized_client with an on-behalf-of TIN: the intermediary (client id) itself is fine,
        // but LHDN does not know it as an intermediary for that taxpayer on this environment.
        // The TIN is a business identifier, not a secret; never mention the client id / secret.
        $onBehalfOf = $this->getSettings('on_behalf_of');

        if ($code === 'unauthorized_client' && is_string($onBehalfOf) && $onBehalfOf !== '') {
            $env = $this->getSettings('preprod') ? 'preprod' : 'production';

            return "MyInvois says this intermediary (the Client ID) is not authorised to act on behalf of taxpayer TIN {$onBehalfOf} on the {$env} environment. The taxpayer may not be registered or linked to this intermediary on the {$env} environment, or the TIN is wrong.";
        }

        return match ($code) {
            'invalid_client' => 'MyInvois rejected the API credentials. Check that the MyInvois Client ID and Client Secret are correct and match the selected environment (production vs sandbox).',
            default => 'MyInvois authentication failed'.($code ? " ($code)" : " (HTTP {$response->status()})").'. Please try again or contact support.',
        };
    }

    /**
     * URI segments that name an endpoint, as opposed to an id (submission uid, document
     * uuid, TIN) embedded in the path. Anything else becomes a placeholder in the throttle
     * key, so the limiter is shared by every id of the same endpoint.
     */
    protected const THROTTLE_LITERALS = [
        'taxpayer', 'search', 'tin', 'validate', 'documents', 'recent', 'raw', 'details',
        'state', 'documentsubmissions',
    ];

    /**
     * Get the rate limiter key for an API uri: one per endpoint (ids stripped) and per
     * client id -- LHDN rate limits apply per client id, whatever the uid being asked for.
     */
    public function getThrottleKey($uri) : string
    {
        $endpoint = collect(explode('/', trim((string) $uri, '/')))
            ->map(fn ($segment) => in_array($segment, static::THROTTLE_LITERALS, true) ? $segment : 'id')
            ->join('-');

        return 'myinvois.'.$this->getSettings('client_id').'.'.$endpoint;
    }

    /**
     * Call the API
     */
    public function callApi($uri, $method = 'GET', $data = [], $perMinute = null)
    {
        $method = strtolower($method);
        $token = $this->getToken();

        if (!$token) throw new MyinvoisAuthenticationException('Missing MyInvois API access token');

        if ($perMinute) {
            $timeout = 60 / $perMinute;
            $throttleKey = $this->getThrottleKey($uri);
            $tooManyAttempts = RateLimiter::tooManyAttempts($throttleKey, $perMinute);

            if ($tooManyAttempts) {
                if (! $this->sleepsOnThrottle) {
                    throw new MyinvoisThrottledException(
                        'The MyInvois rate limit is reached. Please try again shortly.',
                        status: 429,
                        endpoint: $this->getEndpoint($uri),
                        retryAfter: max(1, RateLimiter::availableIn($throttleKey)),
                    );
                }

                Sleep::sleep($timeout);
                RateLimiter::clear($throttleKey);
            }
            else {
                RateLimiter::increment($throttleKey);
            }
        }

        $endpoint = $this->getEndpoint($uri);

        $result = $this->sendRequest($method, $endpoint, $data, $token);

        // a 401 means the token we hold is no longer good (revoked, rotated secret, or
        // expired earlier than our 50 minute cache). Drop it and retry exactly once with
        // a fresh one -- no loop: a second 401 falls through to throwIfUnrecoverable().
        if ($result->status() === 401) {
            cache()->forget($this->getTokenCacheKey());
            $result = $this->sendRequest($method, $endpoint, $data, $this->getToken());
        }

        if ($result->failed()) {
            if ($result->status() === 403) {
                throw MyinvoisPermissionException::fromResponse($result, $endpoint, 'Permissions denied from MyInvois Portal');
            }

            // a callback that returns nothing (or anything that is not a response) did not
            // recover the call -- keep the original failed response rather than lose it
            if ($callback = $this->failedCallback) {
                $replacement = $callback($result);

                if ($replacement instanceof Response) $result = $replacement;
            }

            $this->throwIfUnrecoverable($result, $endpoint);
        }

        return $result;
    }

    /**
     * Send one authenticated request, turning a network failure into a typed exception.
     * The original ConnectionException is deliberately not chained: it carries the
     * Guzzle request (Authorization header, form body) and the full URL with its query.
     */
    protected function sendRequest(string $method, string $endpoint, $data, string $token) : Response
    {
        if ($this->beforeSend) ($this->beforeSend)();

        try {
            return Http::withToken($token)
                ->connectTimeout($this->getSettings('connect_timeout'))
                ->timeout($this->getRequestTimeout())
                ->$method($endpoint, $data);
        }
        catch (ConnectionException $e) {
            throw MyinvoisUnavailableException::fromConnectionException($e, 'Could not reach MyInvois. Please try again later.', $endpoint);
        }
    }

    /**
     * Turn a failed response the failed callback did not recover into a typed
     * exception, so a failure is never reported as success.
     *
     * Only auth (401), throttling (429) and server (5xx) failures throw. Any
     * other 4xx (400/404/422...) is an application-level answer from LHDN --
     * e.g. a validation rejection with a JSON body -- and is still returned to
     * the caller as before.
     */
    protected function throwIfUnrecoverable($result, string $endpoint) : void
    {
        if (!$result instanceof Response || !$result->failed()) return;

        $status = $result->status();

        if ($status === 401) {
            throw MyinvoisAuthenticationException::fromResponse($result, $endpoint, 'MyInvois rejected the access token again after refreshing it (HTTP 401). Check the Client ID / Client Secret and that they match the selected environment (production vs sandbox).');
        }

        if ($status === 429 || $status >= 500) {
            throw MyinvoisUnavailableException::fromResponse($result, $endpoint);
        }
    }

    /**
     * Search the taxpayer TIN
     */
    public function searchTaxpayerTIN($idType = null, $idValue = null, $taxpayerName = null)
    {
        $api = $this->callApi(
            uri: 'taxpayer/search/tin',
            data: [
                'idType' => $idType,
                'idValue' => $idValue,
                'taxpayerName' => $taxpayerName,
            ],
            perMinute: 60,
        );

        return data_get($api->json(), 'tin');
    }

    /**
     * Validate the taxpayer TIN
     */
    public function validateTaxpayerTIN($tin, $brn = null, $nric = null)
    {
        $idType = $brn ? 'BRN' : ($nric ? 'NRIC' : null);
        $idValue = $brn ?? $nric;

        $api = $this->callApi(
            uri: 'taxpayer/validate/'.$tin,
            data: [
                'idType' => $idType,
                'idValue' => $idValue,
            ],
        );

        return $api->ok();
    }

    /**
     * Get the recent documents
     */
    public function getRecentDocuments($data = [])
    {
        $api = $this->callApi(
            uri: 'documents/recent',
            data: $data,
            perMinute: 12,
        );

        return $api->json();
    }

    /**
     * Get the submission
     */
    public function getSubmission($uid, $pageNo = null, $pageSize = null)
    {
        $api = $this->callApi(
            uri: 'documentsubmissions/'.$uid,
            data: [
                'pageNo' => $pageNo,
                'pageSize' => $pageSize,
            ],
            perMinute: 60,
        );

        foreach (data_get($api->json(), 'documentSummary') ?? [] as $response) {
            $this->updateMyinvoisDocuments($response);
        }

        return $api->json();
    }

    /**
     * Get the document
     */
    public function getDocument($uid)
    {
        $api = $this->callApi(
            uri: 'documents/'.$uid.'/raw',
            perMinute: 60,
        );

        return $api->json();
    }

    /**
     * Get the document details
     */
    public function getDocumentDetails($uid)
    {
        $api = $this->callApi(
            uri: 'documents/'.$uid.'/details',
            perMinute: 60,
        );

        $json = $api->json();

        // never write a failed (4xx) or empty / non-JSON response back onto the local record
        if ($api->successful() && is_array($json)) $this->updateMyinvoisDocuments($json);

        return $json;
    }

    /**
     * Store LHDN's reasons on rows that just turned INVALID. The submission poll
     * (getSubmission()) reports the verdict only; the reasons live in the document details,
     * so this makes one getDocumentDetails() call per distinct document uuid (a consolidated
     * e-invoice's rows share one) and the rows' getErrors() then work.
     *
     * Best effort, never throws: a throttle (it never sleeps), an outage, a 4xx or a body
     * that is not JSON just leaves the rows as they are, so a queue job or the sweep carries
     * on. Rows that are not INVALID, or already hold validation results, are skipped, so
     * nothing is fetched twice. The details write keeps the row's status (INVALID stays
     * INVALID: no DocumentStatusChanged), and the parent's updated_at is not touched.
     *
     * @param  iterable<int, MyinvoisDocument>  $rows
     */
    public function fetchInvalidReasons(iterable $rows) : void
    {
        $uuids = collect($rows)
            ->filter(fn ($row) => $row->document_uuid && $row->status?->is(Status::INVALID) && ! $row->hasValidationDetails())
            ->pluck('document_uuid')
            ->unique()
            ->values();

        if ($uuids->isEmpty()) return;

        $previousCap = $this->timeoutCap;
        $previousSleeps = $this->sleepsOnThrottle;
        $this->timeoutCap = $previousCap === null ? static::DETAILS_TIMEOUT : min($previousCap, static::DETAILS_TIMEOUT);
        $this->sleepsOnThrottle = false;
        $started = microtime(true);

        try {
            foreach ($uuids as $uuid) {
                if (microtime(true) - $started > static::DETAILS_BUDGET) break;

                try {
                    $this->getDocumentDetails($uuid);
                }
                catch (MyinvoisThrottledException) {
                    break; // the limiter is capped: nothing more will go out for now
                }
                catch (MyinvoisAuthenticationException|MyinvoisPermissionException $e) {
                    $this->logDetailsFailure($uuid, $e);
                    break;
                }
                catch (MyinvoisException $e) {
                    $this->logDetailsFailure($uuid, $e);

                    if ($e instanceof MyinvoisUnavailableException && $e->getStatus() === 429) break;
                }
                catch (\Throwable $e) {
                    report($e);
                    break;
                }
            }
        }
        finally {
            $this->timeoutCap = $previousCap;
            $this->sleepsOnThrottle = $previousSleeps;
        }
    }

    protected function logDetailsFailure(string $uuid, MyinvoisException $e) : void
    {
        Log::warning('MyInvois: could not fetch the validation details of an invalid document.', [
            'document_uuid' => $uuid,
            'status' => $e->getStatus(),
            'exception' => class_basename($e),
        ]);
    }

    /**
     * Search the documents
     */
    public function searchDocuments($data = [])
    {
        $api = $this->callApi(
            uri: 'documents/search',
            data: $data,
            perMinute: 12,
        );

        return $api->json();
    }

    /**
     * Submit the documents.
     *
     * With forParents(): the in-flight lock is taken, the parents' pending submit attempts
     * are looked up first (MyinvoisPendingAttemptException when that refuses, or when it
     * restored an earlier accepted submission -- nothing is sent then), and a pending attempt
     * per document and parent is recorded right before the POST leaves. It is closed when
     * LHDN answers definitely, and stays pending after a timeout, a 5xx or a crash.
     */
    public function submitDocuments($documents = [])
    {
        if ($documents === 'sample') $documents = [$this->getSample()];

        $documents = collect($documents)->values()->all();
        $preprod = (bool) $this->getSettings('preprod');
        $parents = $this->parentsOf($documents);
        $owner = $this->lockOwner;
        // a lock the caller holds across retries is theirs to free (see holderReleasesLock())
        $holds = $this->holderReleases && $owner;
        $this->postStarted = false;
        $this->lockKept = false;
        $this->attempts = collect();
        $this->recovered = [];

        try {
            $pkey = $this->getSigningPem('private_key');
            $cert = $this->getSigningPem('certificate');

            throw_if(!$pkey || !$cert, \Exception::class, 'Missing private key / certificate');

            $this->assertParentsCover($documents);
            UBL::assertDescriptionLengths($documents);
        }
        catch (\Throwable $e) {
            // a definite failure before anything is sent: a lock the caller (a queue job)
            // already took for us is freed now, not left to expire. Owner-checked, so a
            // lock someone else holds is untouched.
            if ($owner && $parents && ! $holds) SubmissionLock::release($parents, $preprod, $owner);

            throw $e;
        }

        $recordsAttempts = $parents && SubmitAttempts::available();

        if ($parents) {
            try {
                if ($owner) SubmissionLock::ensure($parents, $preprod, $owner);
                else $owner = SubmissionLock::acquire($parents, $preprod);

                // an earlier POST that may have reached LHDN unrecorded: look it up first. A
                // restored document is dropped from the batch (and its parent then holds a
                // SUBMITTED / VALID row, so only the parents still to send are checked).
                if ($recordsAttempts) {
                    $recovery = new SubmitAttempts($this, $preprod);

                    try {
                        $documents = $recovery->recover($documents, $parents, $this->parents);
                    }
                    finally {
                        $this->recovered = $recovery->recovered();
                    }
                }

                SubmissionLock::assertSubmittable($this->parentsOf($documents), $preprod);
            }
            catch (\Throwable $e) {
                // only frees locks this owner holds; a lock someone else took is left alone
                if ($owner && ! $holds) SubmissionLock::release($parents, $preprod, $owner);

                throw $e;
            }
        }

        // The lock is freed once the outcome is known: rows written, or a definite failure.
        // After an ambiguous failure (a timeout / 5xx: LHDN may have accepted the batch) it
        // is kept until its TTL so nobody resubmits blindly. The attempts follow the lock:
        // closed when it is freed, left pending when it is kept.
        $keepLock = false;

        try {
            $issued = [];

            $payload = collect($documents)->map(function ($document) use ($pkey, $cert, &$issued) {
                $codeNumber = data_get($document, 'number');
                $document = UBL::build($document);
                $document = Signature::build($document, $pkey, $cert);
                $json = json_encode($document);
                $hash = hash('sha256', $json);
                $base64 = base64_encode($json);

                $date = data_get($document, 'Invoice.0.IssueDate.0._');
                $time = data_get($document, 'Invoice.0.IssueTime.0._');
                $issued[(string) $codeNumber] = $date && $time ? $date.'T'.$time : null;

                return [
                    'format' => 'JSON',
                    'document' => $base64,
                    'documentHash' => $hash,
                    'codeNumber' => $codeNumber,
                ];
            })->toArray();

            $entries = $recordsAttempts ? ParentRows::resolve($documents, $this->parents) : [];

            $this->postStarted = true;

            // right before the request leaves (after the token and the rate limiter): the
            // caller's hook, then the attempts -- once, a 401 retry re-sends through here
            $this->beforeSend = function () use ($recordsAttempts, $documents, $entries, $issued, $preprod) {
                if ($this->beforePost) ($this->beforePost)();

                if ($recordsAttempts && $this->attempts->isEmpty()) {
                    $this->attempts = (new SubmitAttempts($this, $preprod))->record($documents, $entries, $issued);
                }
            };

            try {
                $api = $this->callApi(
                    uri: 'documentsubmissions',
                    method: 'POST',
                    data: ['documents' => $payload],
                    perMinute: 60,
                );
            }
            finally {
                $this->beforeSend = null;
            }

            // a 408 on the POST: the gateway gave up waiting, LHDN may still have the batch.
            // Ambiguous like a timeout: the lock and the attempts are kept.
            if ($api->status() === 408) {
                throw MyinvoisUnavailableException::fromResponse($api, $this->getEndpoint('documentsubmissions'), 'MyInvois did not answer in time (HTTP 408). The submission may still have reached MyInvois.');
            }

            // accepted by LHDN: from here a failure to save the rows must not free the lock
            if (data_get($api->json(), 'acceptedDocuments')) $keepLock = true;

            $myinvoisDocuments = $this->persistMyinvoisDocuments($api->json(), $documents);

            $keepLock = false;

            // the rows are saved: closed before the lock is freed, so a submission waiting on
            // the lock finds them closed. A failure to close is reported and leaves them
            // pending; the next submission finds the rows and closes them then.
            $this->closeAttempts(fn ($attempts) => SubmitAttempts::closeAfterResponse($attempts, $api));
        }
        catch (\Throwable $e) {
            // a plain \Exception is a configuration error (missing client id / secret), thrown
            // before anything was sent
            if ($this->postStarted && ($e instanceof MyinvoisException ? $e->mayHaveReachedMyinvois() : $e::class !== \Exception::class)) {
                $keepLock = true;
            }

            if (! $keepLock) $this->closeAttempts(fn ($attempts) => SubmitAttempts::closeAll($attempts, \Jiannius\Myinvois\Models\MyinvoisSubmitAttempt::FAILED));

            throw $e;
        }
        finally {
            $this->lockKept = $keepLock;

            // kept: it must also outlive a rollback of the caller's transaction
            if ($owner && $keepLock) SubmissionLock::holdThroughRollback($parents, $preprod, $owner);
            elseif ($owner && ! $holds) SubmissionLock::release($parents, $preprod, $owner);
        }

        if ($myinvoisDocuments) {
            if ($this->polls) $this->pollAfterSubmit(data_get($api->json(), 'submissionUid'));

            return [
                'myinvois_documents' => $myinvoisDocuments,
                'response' => $api->json(),
            ];
        }

        return $api->json();
    }

    /**
     * Close this submission's attempts; never throws (a failure is reported and the attempts
     * stay pending, which only costs a lookup on the next submission).
     */
    protected function closeAttempts(\Closure $close) : void
    {
        if (! $this->attempts || $this->attempts->isEmpty()) return;

        try {
            $close($this->attempts);
        }
        catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The parents the given documents' rows belong to (what the submission locks).
     *
     * @return array<int, Model>
     */
    protected function parentsOf($documents) : array
    {
        try {
            $parents = collect(ParentRows::resolve($documents, $this->parents))->pluck('parent');
        }
        catch (\InvalidArgumentException) {
            // refused by assertParentsCover(); every parent given is what a caller's lock covers
            $parents = collect($this->parents);
        }

        return $parents
            ->filter(fn ($parent) => $parent instanceof Model)
            ->unique(fn ($parent) => $parent->getMorphClass().':'.$parent->getKey())
            ->values()
            ->all();
    }

    /**
     * Every row of the documents must have a parent when forParents() is used, and a line key
     * must not be ambiguous -- checked before any network call, so a half-linked (or wrongly
     * linked) submission can never be created.
     *
     * @throws \InvalidArgumentException
     */
    protected function assertParentsCover($documents) : void
    {
        if (!$this->parents) return;

        $missing = ParentRows::missing(ParentRows::resolve($documents, $this->parents));

        if ($missing) {
            throw new \InvalidArgumentException('No parent model given for: '.implode(', ', $missing));
        }
    }

    /**
     * The parent of each row of the documents (see ParentRows), or none without forParents().
     *
     * @return array<int, array{document: ?string, row: ?string, line: ?string, key: ?string, parent: mixed}>
     */
    protected function parentEntries($documents) : array
    {
        if (! $this->parents) return [];

        try {
            return ParentRows::resolve(collect($documents)->values()->all(), $this->parents);
        }
        catch (\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Cancel the document
     */
    public function cancelDocument($uid, $reason = null)
    {
        $api = $this->callApi(
            uri: 'documents/state/'.$uid.'/state',
            method: 'PUT',
            data: [
                'status' => 'cancelled',
                'reason' => $reason,
            ],
            perMinute: 12,
        );

        $json = $api->json();

        // never write a failed (4xx) or empty / non-JSON response back onto the local record
        if ($api->successful() && is_array($json)) $this->updateMyinvoisDocuments([...$json, 'reason' => $reason]);

        return $json;
    }

    /**
     * Reject the document (buyer side, on a received document).
     *
     * Deliberately does not write local state: the local row may not exist or may be an
     * inbound document, LHDN answers with a "requested" state the supplier still has to
     * act on, and `rejected` is not a `Status` case.
     */
    public function rejectDocument($uid, $reason = null)
    {
        // LHDN marks `reason` as required; fail before any network call
        if (blank($reason)) throw new \InvalidArgumentException('A rejection reason is required by LHDN');

        $api = $this->callApi(
            uri: 'documents/state/'.$uid.'/state',
            method: 'PUT',
            data: [
                'status' => 'rejected',
                'reason' => $reason,
            ],
            perMinute: 12,
        );

        return $api->json();
    }

    /**
     * Create the myinvois documents, then poll LHDN for the verdict (unless
     * withoutPolling() was called).
     */
    public function createMyinvoisDocuments($response, $documents)
    {
        $myinvoisDocuments = $this->persistMyinvoisDocuments($response, $documents);

        if ($myinvoisDocuments && $this->polls) $this->pollAfterSubmit(data_get($response, 'submissionUid'));

        return $myinvoisDocuments;
    }

    /**
     * The parent_type / parent_id of a row, from forParents().
     *
     * @param  array<int, array>  $entries  parentEntries() of the submitted documents
     * @param  mixed  $line  the document number, or a consolidated line's whole description:
     *                       two lines cut to the same row number may have different parents
     */
    protected function parentAttributes(array $entries, $documentNumber, $line) : array
    {
        $entry = collect($entries)->first(fn ($entry) => $entry['document'] === (string) $documentNumber && $entry['line'] === (string) $line);
        $parent = $entry['parent'] ?? null;

        return $parent instanceof Model ? ['parent_type' => $parent->getMorphClass(), 'parent_id' => $parent->getKey()] : [];
    }

    /**
     * Save one `submitted` row per accepted document (per line item for a consolidated
     * one), stamped with its parent when forParents() was used.
     */
    protected function persistMyinvoisDocuments($response, $documents)
    {
        // status events fire once every row is written, and a listener cannot stop the loop
        return MyinvoisDocumentObserver::deferEvents(fn () => $this->createMyinvoisRows($response, $documents));
    }

    protected function createMyinvoisRows($response, $documents)
    {
        if (!Schema::hasTable('myinvois_documents')) return;

        $submissionUid = data_get($response, 'submissionUid');
        $accepted = data_get($response, 'acceptedDocuments');

        if (!$accepted) return;

        $myinvoisDocuments = collect();
        $model = MyinvoisDocument::$useModel;
        $entries = $this->parentEntries($documents);

        foreach ($accepted as $data) {
            $document = collect($documents)->firstWhere('number', data_get($data, 'invoiceCodeNumber'));

            if (UBL::isConsolidated($document)) {
                foreach (data_get($document, 'line_items', []) as $lineItem) {
                    $myinvoisDocuments->push($model::create([
                        'document_uuid' => data_get($data, 'uuid'),
                        'submission_uid' => $submissionUid,
                        'document_number' => ParentRows::rowNumber(data_get($lineItem, 'description')),
                        'consolidate_number' => data_get($document, 'number'),
                        'status' => 'submitted',
                        'is_preprod' => $this->getSettings('preprod'),
                        ...$this->parentAttributes($entries, data_get($document, 'number'), data_get($lineItem, 'description')),
                    ]));
                }
            }
            else {
                $myinvoisDocuments->push($model::create([
                    'document_uuid' => data_get($data, 'uuid'),
                    'submission_uid' => $submissionUid,
                    'document_number' => data_get($data, 'invoiceCodeNumber'),
                    'status' => 'submitted',
                    'is_preprod' => $this->getSettings('preprod'),
                    ...$this->parentAttributes($entries, data_get($data, 'invoiceCodeNumber'), data_get($data, 'invoiceCodeNumber')),
                ]));
            }
        }

        return $myinvoisDocuments;
    }

    /**
     * Immediately update the document status with max 2 retries.
     */
    protected function pollAfterSubmit($submissionUid) : void
    {
        $model = MyinvoisDocument::$useModel;
        $try = 1;
        $max = 3;

        while ($try <= $max) {
            Sleep::sleep(2);

            // the documents are already accepted and saved locally at this point, so a
            // failed poll must never throw -- the caller would lose the submission uid
            // and may resubmit an accepted invoice. Leave the rows `submitted`; a later
            // getSubmission() call (the poll job, the sweep) flips them.
            try {
                $this->pollSubmission($submissionUid);

                $stillSubmitted = $model::where('submission_uid', $submissionUid)->where('status', 'submitted')->count();
            }
            catch (MyinvoisException) {
                break;
            }
            catch (\Throwable $e) {
                report($e);
                break;
            }

            if ($stillSubmitted) $try++;
            else $try = $max + 1;
        }
    }

    /**
     * getSubmission() with a short total timeout (POLL_TIMEOUT, or the configured one if
     * lower) for the post-submit poll. The cap is scoped to this call and always restored.
     */
    protected function pollSubmission($submissionUid)
    {
        $previous = $this->timeoutCap;
        $this->timeoutCap = $previous === null ? static::POLL_TIMEOUT : min($previous, static::POLL_TIMEOUT);

        try {
            return $this->getSubmission($submissionUid);
        }
        finally {
            $this->timeoutCap = $previous;
        }
    }

    /**
     * Update the myinvois documents
     */
    public function updateMyinvoisDocuments($response)
    {
        if (!Schema::hasTable('myinvois_documents')) return;

        $documentUuid = data_get($response, 'uuid');
        $submissionUid = data_get($response, 'submissionUid');
        $model = MyinvoisDocument::$useModel;
        $documents = $model::query()
            ->where('document_uuid', $documentUuid)
            ->when($submissionUid, fn ($q) => $q->where('submission_uid', $submissionUid));

        if (!$documents->count()) return;

        // a response without a status (a partial body) must not blank the row's status, and
        // one the Status enum does not know is ignored rather than thrown from the cast
        $status = data_get($response, 'status');
        $status = is_string($status) && $status !== '' ? Status::tryFrom(strtolower($status))?->value : null;

        if ($status === null && is_string(data_get($response, 'status')) && data_get($response, 'status') !== '') {
            Log::warning('MyInvois: ignored an unknown document status.', [
                'document_uuid' => $documentUuid,
                'status' => data_get($response, 'status'),
            ]);
        }

        // one event batch for all the rows of the submission, after the last is written
        MyinvoisDocumentObserver::deferEvents(fn () => $documents->each(function ($document) use ($response, $status) {
            $attributes = ['response' => $response];

            if ($status) $attributes['status'] = $status;

            // a submission poll (documentSummary) carries no validation results: keep the ones
            // already stored from the document details while the status has not changed
            $stored = data_get($document->response, 'validationResults');

            if ($stored !== null && data_get($response, 'validationResults') === null && ($status === null || $status === $document->status?->value)) {
                $attributes['response'] = [...(array) $response, 'validationResults' => $stored];
            }

            $document->update($attributes);
        }));
    }

    /**
     * Get the validator
     */
    public function validator($document)
    {
        if ($document === 'sample') $document = $this->getSample();

        return app(Validator::class)->build($document);
    }

    /**
     * Get the sample
     */
    public function getSample()
    {
        return Sample::build();
    }
}
