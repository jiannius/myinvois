<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Events\SubmissionAccepted;
use Jiannius\Myinvois\Events\SubmissionFailed;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Jobs\SubmitDocuments;
use Jiannius\Myinvois\Models\MyinvoisDocument;
use Jiannius\Myinvois\Models\MyinvoisSubmitAttempt;
use Jiannius\Myinvois\Myinvois;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Tests\Fixtures\CertFixture;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use Jiannius\Myinvois\Tests\Fixtures\OrgOrder;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** A job whose retry bookkeeping blows up, to get an exception out of handle(). */
class EscapingSubmitDocuments extends SubmitDocuments
{
    protected function countRetry() : int
    {
        throw new \RuntimeException('cache is down');
    }
}

/**
 * The queued hold (jiannius/myinvois#35): a queued send holds the mark from
 * queueSubmission() until its job records an outcome.
 */
class QueuedHoldTest extends TestCase
{
    /** queueSubmission()'s hold: retry window + job timeout + slack. */
    protected const HOLD = 4020;

    /** @var mixed what the token endpoint answers */
    protected $token;

    /** @var mixed what the documentsubmissions POST answers */
    protected $post;

    /** @var mixed what documents/recent answers */
    protected $recent;

    protected int $postCount = 0;

    /** @var array<int, object> what the app was told: [event, whether each parent was free then] */
    protected array $told = [];

    /** @var array<int, OrgOrder> the parents of the queued job, in document order */
    protected array $orders = [];

    protected function setUp() : void
    {
        parent::setUp();

        config(['services.myinvois.preprod' => false]);
        // the sync driver encrypts the job like any other
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Sleep::fake();
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));

        $this->token = fn () => Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
        $this->post = fn () => $this->accepted();
        $this->recent = fn () => $this->recentPage([]);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/connect/token')) return value($this->token, $request);
            if (str_contains($url, 'documents/recent')) return value($this->recent, $request);

            if ($request->method() === 'POST' && str_contains($url, 'documentsubmissions')) {
                $this->postCount++;

                return value($this->post, $request);
            }

            return Http::response(['documentSummary' => []]);
        });

        // the app's listeners: they must already find the parents they are told about free
        Event::listen([SubmissionAccepted::class, SubmissionFailed::class], function (object $event) {
            $held = collect($event->parents)
                ->reject(fn ($reference) => $this->markIsFree($reference['id']))
                ->pluck('id')->values()->all();

            $this->told[] = (object) ['event' => $event, 'held' => $held];
        });

        Queue::fake([\Jiannius\Myinvois\Jobs\PollSubmission::class]);
    }

    // ---- helpers -------------------------------------------------------

    protected function accepted(string $uuid = 'UID1', string $number = 'INV-0001', string $uid = 'SUB1')
    {
        return Http::response([
            'submissionUid' => $uid,
            'acceptedDocuments' => [['uuid' => $uuid, 'invoiceCodeNumber' => $number]],
            'rejectedDocuments' => [],
        ], 202);
    }

    protected function recentPage(array $entries)
    {
        return Http::response(['result' => $entries, 'metadata' => ['totalPages' => 1, 'totalCount' => count($entries)]]);
    }

    protected function entry(array $overrides = []) : array
    {
        return [
            'uuid' => 'UIDX',
            'submissionUID' => 'SUBX',
            'longId' => 'LONGX',
            'internalId' => 'INV-0001',
            'typeName' => 'Invoice',
            'dateTimeIssued' => '2026-01-15T09:30:00Z',
            'dateTimeReceived' => '2026-11-10T10:00:05Z',
            'status' => 'Valid',
            ...$overrides,
        ];
    }

    protected function pendingAttempt(OrgOrder $order, string $number = 'INV-0001') : MyinvoisSubmitAttempt
    {
        return MyinvoisSubmitAttempt::create([
            'parent_type' => $order->getMorphClass(),
            'parent_id' => $order->getKey(),
            'is_preprod' => false,
            'document_number' => $number,
            'document_type' => '01',
            'is_consolidate' => false,
            'issued_at' => '2026-01-15T09:30:00Z',
            'status' => MyinvoisSubmitAttempt::PENDING,
        ]);
    }

    /** Queue $count invoices, one parent each, and hand back the job ready to run. */
    protected function queued(int $count = 1, string $class = SubmitDocuments::class) : SubmitDocuments
    {
        Queue::fake();
        $documents = [];
        $parents = [];
        $this->orders = [];

        foreach (range(1, $count) as $i) {
            $number = 'INV-000'.$i;
            $documents[] = DocumentFixture::invoice(['number' => $number]);
            $parents[$number] = $this->orders[] = OrgOrder::create();
        }

        Myinvois::queueSubmission($documents, $parents);

        $job = Queue::pushed(SubmitDocuments::class)->first();

        if ($class !== SubmitDocuments::class) {
            $job = new $class($job->documents, $job->parents, $job->preprod, $job->lockOwner, $job->context, $job->marked);
        }

        $job->withFakeQueueInteractions();

        return $job;
    }

    protected function run_(SubmitDocuments $job) : void
    {
        $job->withFakeQueueInteractions();
        $job->handle();
    }

    protected function redelivered(SubmitDocuments $job) : SubmitDocuments
    {
        $copy = unserialize(serialize($job));
        $copy->withFakeQueueInteractions();

        return $copy;
    }

    protected function row(string $parentId, bool $preprod = false) : ?object
    {
        return DB::table('myinvois_submission_locks')->where('parent_id', $parentId)->where('is_preprod', $preprod)->first();
    }

    /** Whether the mark is free, read from the table without claiming it. */
    protected function markIsFree(string $parentId) : bool
    {
        $row = $this->row($parentId);

        return ! $row || $row->released_at !== null || Carbon::parse($row->expires_at)->isPast();
    }

    protected function assertHeld(int $order = 0, int $seconds = self::HOLD) : void
    {
        $row = $this->row($this->orders[$order]->id);

        $this->assertNull($row->released_at, 'the mark was released');
        $this->assertSame(Carbon::parse('2026-11-10 10:00:00')->addSeconds($seconds)->toDateTimeString(), $row->expires_at);
    }

    protected function assertReleasedAs(string $outcome, int $order = 0) : void
    {
        $row = $this->row($this->orders[$order]->id);

        $this->assertNotNull($row->released_at, 'the mark is still held');
        $this->assertSame($outcome, $row->outcome);
    }

    /** Shortened to lock_seconds from now (the clock does not move in these runs). */
    protected function assertShortened(int $order = 0) : void
    {
        $this->assertHeld($order, 300);
    }

    /** @return array<int, object> */
    protected function failures() : array
    {
        return array_values(array_filter($this->told, fn ($told) => $told->event instanceof SubmissionFailed));
    }

    protected function assertFailedOnce(string $reason) : SubmissionFailed
    {
        $failures = $this->failures();

        $this->assertCount(1, $failures, 'exactly one SubmissionFailed expected');
        $this->assertSame($reason, $failures[0]->event->reason);

        return $failures[0]->event;
    }

    protected function assertListenersSawFreeParents() : void
    {
        $this->assertNotEmpty($this->told);

        foreach ($this->told as $told) {
            $this->assertSame([], $told->held, $told->event::class.' fired while the parent was still held');
        }
    }

    // ---- the claim -------------------------------------------------------

    #[Test]
    public function queue_submission_holds_the_mark_for_the_whole_life_of_the_job() : void
    {
        $job = $this->queued();

        $this->assertSame(self::HOLD, SubmitDocuments::HOLD_SECONDS);
        $this->assertHeld();
        $this->assertTrue($job->marked);
        // a run starts before retryUntil() and lasts at most $timeout: the mark outlives it
        $this->assertSame(3600, (int) now()->diffInSeconds($job->retryUntil()));
        $this->assertLessThan(self::HOLD, 3600 + $job->timeout);

        $this->travel(600)->seconds();
        $this->assertFalse($this->lockIsFree($this->orders[0]), 'far past lock_seconds');
    }

    #[Test]
    public function a_dispatch_that_throws_releases_the_mark() : void
    {
        config()->set('services.myinvois.queue_connection', 'nope');
        $order = OrgOrder::create();

        try {
            Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
            $this->fail('Expected the unknown connection to throw.');
        }
        catch (\InvalidArgumentException) {
        }

        $this->assertTrue($this->lockIsFree($order));
    }

    // ---- exits that release ----------------------------------------------

    #[Test]
    public function an_accepted_send_releases_before_the_event() : void
    {
        $this->run_($this->queued());

        $this->assertReleasedAs('accepted');
        $this->assertSame([], $this->failures());
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_rejected_send_releases_before_the_event() : void
    {
        $this->post = fn () => Http::response(['error' => ['message' => 'Batch too large']], 400);

        $this->run_($this->queued());

        $this->assertReleasedAs('rejected');
        $this->assertFailedOnce(SubmissionFailed::REJECTED);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function rejected_credentials_release_as_failed() : void
    {
        $this->token = fn () => Http::response(['error' => 'invalid_client'], 400);

        $this->run_($this->queued());

        $this->assertReleasedAs('failed');
        $this->assertFailedOnce(SubmissionFailed::ERROR);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_deleted_parent_releases_as_failed() : void
    {
        $job = $this->queued();
        $this->orders[0]->delete();

        $this->run_($job);

        $this->assertReleasedAs('failed');
        $this->assertFailedOnce(SubmissionFailed::ERROR);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_changed_environment_releases_as_failed() : void
    {
        $order = OrgOrder::create(); // resolves to production
        $this->orders = [$order];
        $owner = SubmissionLock::acquire([$order], true, self::HOLD);
        $job = new SubmitDocuments([DocumentFixture::invoice()], ['INV-0001' => ['type' => OrgOrder::class, 'id' => $order->id]], true, $owner, [], true);

        $this->run_($job);

        $this->assertSame('failed', $this->row($order->id, preprod: true)->outcome);
        $this->assertNotNull($this->row($order->id, preprod: true)->released_at);
        $this->assertFailedOnce(SubmissionFailed::ENVIRONMENT);
    }

    #[Test]
    public function retries_keep_the_mark_and_giving_up_releases_it() : void
    {
        $this->post = fn () => Http::response('', 429);
        $job = $this->queued();

        foreach ([30, 60, 120] as $delay) {
            $this->run_($job);
            $job->assertReleased($delay);
            $this->assertHeld();

            try {
                Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $this->orders[0]]);
                $this->fail('Another send must be refused while the job retries.');
            }
            catch (MyinvoisInFlightException) {
            }
        }

        $this->run_($job);

        $job->assertNotReleased();
        $this->assertReleasedAs('given_up');
        $this->assertFailedOnce(SubmissionFailed::UNAVAILABLE);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_token_failure_keeps_the_mark_for_the_retry() : void
    {
        $this->token = fn () => throw new ConnectionException('cURL error 28');
        $job = $this->queued();

        $this->run_($job);

        $job->assertReleased(30);
        $this->assertHeld();
    }

    #[Test]
    public function a_throttled_job_keeps_the_mark() : void
    {
        $job = $this->queued();
        $key = Myinvois::clientFor($this->orders[0])->getThrottleKey('documentsubmissions');
        for ($i = 0; $i < 60; $i++) RateLimiter::hit($key);

        $this->run_($job);

        $job->assertReleased(RateLimiter::availableIn($key));
        $this->assertHeld();
    }

    #[Test]
    public function waiting_on_a_young_pending_attempt_keeps_the_mark() : void
    {
        $job = $this->queued();
        $this->pendingAttempt($this->orders[0]);

        $this->run_($job);

        $this->assertTrue($job->job->isReleased());
        $this->assertHeld();
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function a_lookup_that_keeps_failing_keeps_the_mark_then_gives_up() : void
    {
        $job = $this->queued();
        $this->pendingAttempt($this->orders[0]);
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));
        MyinvoisSubmitAttempt::query()->update(['created_at' => now()->subMinutes(15)]);
        $this->recent = fn () => Http::response([], 500);

        foreach ([30, 60, 120] as $delay) {
            $this->run_($job);
            $job->assertReleased($delay);
            $this->assertHeld();
        }

        $this->run_($job);

        $this->assertReleasedAs('given_up');
        $this->assertFailedOnce(SubmissionFailed::PENDING);
        $this->assertListenersSawFreeParents();
        $this->assertSame(0, $this->postCount);
    }

    #[Test]
    public function several_live_matches_release_as_failed() : void
    {
        $job = $this->queued();
        $this->pendingAttempt($this->orders[0]);
        MyinvoisSubmitAttempt::query()->update(['created_at' => now()->subMinutes(15)]);
        $this->recent = fn () => $this->recentPage([$this->entry(), $this->entry(['uuid' => 'UIDY'])]);

        $this->run_($job);

        $job->assertNotReleased();
        $this->assertReleasedAs('failed');
        $this->assertFailedOnce(SubmissionFailed::PENDING);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_fully_restored_send_releases_before_the_event() : void
    {
        $job = $this->queued();
        $this->pendingAttempt($this->orders[0]);
        $this->recent = fn () => $this->recentPage([$this->entry()]);

        $this->run_($job);

        $this->assertReleasedAs('accepted');
        $this->assertSame(0, $this->postCount);
        $this->assertCount(1, $this->told);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_restored_parent_is_released_while_the_rest_of_the_batch_waits() : void
    {
        $job = $this->queued(2);
        $this->pendingAttempt($this->orders[0]);
        $this->recent = fn () => $this->recentPage([$this->entry()]);
        $this->post = fn () => Http::response([], 429, ['Retry-After' => '5']);

        $this->run_($job);

        $job->assertReleased(5);
        $this->assertReleasedAs('accepted', 0);
        $this->assertHeld(1);
        $this->assertListenersSawFreeParents();

        // the retry sends the rest only, although the restored parent's mark is released
        $this->post = fn () => $this->accepted('UID2', 'INV-0002', 'SUB2');
        $this->run_($job);

        $this->assertReleasedAs('accepted', 1);
        $this->assertSame(2, $this->postCount);
        $this->assertSame([], $this->failures());
        $this->assertSame(2, MyinvoisDocument::count());
    }

    #[Test]
    public function a_cache_clear_after_a_partial_restore_still_sends_the_rest() : void
    {
        $job = $this->queued(2);
        $this->pendingAttempt($this->orders[0]);
        $this->recent = fn () => $this->recentPage([$this->entry()]);
        $this->post = fn () => Http::response([], 429, ['Retry-After' => '5']);
        $this->run_($job);

        Cache::flush(); // the restored list and the run marker are gone
        $this->post = fn (Request $request) => $this->accepted('UID2', 'INV-0002', 'SUB2');

        $this->run_($job);

        $this->assertReleasedAs('accepted', 1);
        $this->assertSame([], $this->failures());
        $sent = Http::recorded(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), 'documentsubmissions'))->last()[0];
        $this->assertSame(['INV-0002'], collect($sent['documents'])->pluck('codeNumber')->all());
    }

    #[Test]
    public function a_job_with_nothing_left_to_send_releases() : void
    {
        $job = $this->queued();
        Cache::put('myinvois:submit-restored:'.$job->lockOwner, ['INV-0001'], 600);

        $this->run_($job);

        $this->assertReleasedAs('accepted');
        $this->assertSame(0, $this->postCount);
    }

    #[Test]
    public function a_refusal_on_the_worker_releases_our_mark() : void
    {
        $job = $this->queued();
        MyinvoisDocument::create(['parent_type' => OrgOrder::class, 'parent_id' => $this->orders[0]->id, 'status' => 'valid', 'is_preprod' => false]);

        $this->run_($job);

        $this->assertReleasedAs('failed');
        $this->assertFailedOnce(SubmissionFailed::IN_FLIGHT);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function an_unknown_error_before_the_post_releases() : void
    {
        $job = $this->queued();
        // fails in the refusal check, before anything is built or sent
        DB::connection()->beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'select * from "myinvois_documents"')) throw new \RuntimeException('boom');
        });

        $this->run_($job);

        $this->assertReleasedAs('failed');
        $this->assertFailedOnce(SubmissionFailed::ERROR);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_redelivery_after_acceptance_releases_before_the_event() : void
    {
        $job = $this->queued();
        MyinvoisDocument::create(['submission_uid' => 'SUB1', 'document_number' => 'INV-0001', 'status' => 'submitted', 'is_preprod' => false]);
        Cache::put('myinvois:submit-run:'.$job->lockOwner, 'accepted:SUB1', 600);

        $this->run_($job);

        $this->assertReleasedAs('accepted');
        $this->assertListenersSawFreeParents();
    }

    // ---- exits that shorten ----------------------------------------------

    public static function ambiguousAnswers() : array
    {
        return ['timeout' => ['timeout'], '502' => ['502'], '408' => ['408']];
    }

    #[Test]
    #[DataProvider('ambiguousAnswers')]
    public function an_ambiguous_failure_shortens_the_mark_and_leaves_the_attempt(string $how) : void
    {
        $this->post = $how === 'timeout'
            ? fn () => throw new ConnectionException('timed out')
            : fn () => Http::response('', (int) $how);

        $this->run_($this->queued());

        $this->assertShortened();
        $this->assertSame('ambiguous', $this->row($this->orders[0]->id)->outcome);
        $this->assertFailedOnce(SubmissionFailed::AMBIGUOUS);
        $this->assertTrue(Myinvois::hasPendingAttempt($this->orders[0]));

        $this->travel(300)->seconds();
        $this->assertTrue($this->lockIsFree($this->orders[0]));
    }

    #[Test]
    public function an_unknown_error_after_the_post_shortens() : void
    {
        MyinvoisDocument::creating(fn () => throw new \RuntimeException('disk full'));

        $this->run_($this->queued());

        $this->assertShortened();
        $this->assertTrue($this->assertFailedOnce(SubmissionFailed::ERROR)->ambiguous);
    }

    #[Test]
    public function an_unknown_error_from_the_post_itself_shortens() : void
    {
        $this->post = fn () => throw new \RuntimeException('boom');

        $this->run_($this->queued());

        $this->assertSame(1, $this->postCount);
        $this->assertShortened();
        $this->assertSame('ambiguous', $this->row($this->orders[0]->id)->outcome);
        $this->assertTrue($this->assertFailedOnce(SubmissionFailed::ERROR)->ambiguous);
    }

    #[Test]
    public function a_configuration_error_at_the_token_step_releases() : void
    {
        // a plain Order: the config cascade, with a key and certificate but no client id / secret
        config()->set('services.myinvois.private_key', CertFixture::privateKey());
        config()->set('services.myinvois.certificate', CertFixture::certificate());
        Queue::fake();
        $order = Order::create();
        Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);

        $this->run_(Queue::pushed(SubmitDocuments::class)->first());

        $this->assertSame(0, $this->postCount);
        $row = $this->row($order->id);
        $this->assertNotNull($row->released_at, 'the mark is still held');
        $this->assertSame('failed', $row->outcome);
        $this->assertFalse($this->assertFailedOnce(SubmissionFailed::ERROR)->ambiguous);
        $this->assertListenersSawFreeParents();
    }

    #[Test]
    public function a_redelivery_that_finds_posting_shortens() : void
    {
        $job = $this->queued();
        Cache::put('myinvois:submit-run:'.$job->lockOwner, 'posting', 600);

        $this->run_($job);

        $this->assertShortened();
        $this->assertFailedOnce(SubmissionFailed::AMBIGUOUS);
    }

    #[Test]
    public function an_accepted_marker_without_rows_shortens() : void
    {
        $job = $this->queued();
        Cache::put('myinvois:submit-run:'.$job->lockOwner, 'accepted:GONE', 600);

        $this->run_($job);

        $this->assertShortened();
        $this->assertFailedOnce(SubmissionFailed::AMBIGUOUS);
    }

    #[Test]
    public function a_job_the_queue_gave_up_on_shortens() : void
    {
        $job = $this->queued();

        $job->failed(new \RuntimeException('worker timeout'));

        $this->assertShortened();
        $this->assertFailedOnce(SubmissionFailed::AMBIGUOUS);
    }

    // ---- exits that leave the mark alone ----------------------------------

    #[Test]
    public function an_exception_escaping_the_job_keeps_the_mark() : void
    {
        $this->post = fn () => Http::response('', 429);
        $job = $this->queued(class: EscapingSubmitDocuments::class);

        try {
            $job->handle();
            $this->fail('the exception should escape handle()');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('cache is down', $e->getMessage());
        }

        $this->assertHeld();
    }

    #[Test]
    public function a_superseded_copy_leaves_the_mark_alone() : void
    {
        $job = $this->queued();
        $this->token = function () use ($job) {
            Cache::put('myinvois:submit-run:'.$job->lockOwner, 'claimed:someone-else', 150);

            return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
        };

        $this->run_($job);

        $job->assertReleased(SubmitDocuments::CLAIMED_SECONDS);
        $this->assertHeld();
    }

    #[Test]
    public function a_release_that_throws_does_not_lose_the_events() : void
    {
        Exceptions::fake();
        $job = $this->queued();
        DB::connection()->beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'update "myinvois_submission_locks" set "released_at"')) {
                throw new \RuntimeException('release failed');
            }
        });

        $this->run_($job);

        $this->assertCount(1, $this->told);
        $this->assertInstanceOf(SubmissionAccepted::class, $this->told[0]->event);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'release failed');
    }

    // ---- the mark row check ------------------------------------------------

    #[Test]
    public function a_finished_job_redelivered_after_a_cache_clear_does_nothing() : void
    {
        $this->post = fn () => Http::response(['error' => ['message' => 'Batch too large']], 400);
        $job = $this->queued();
        $this->run_($job);
        Cache::flush();

        $this->run_($job);

        $this->assertSame(1, $this->postCount);
        $this->assertCount(1, $this->told);
        $job->assertNotReleased();
    }

    public static function handReleases() : array
    {
        return ['released by hand' => ['released'], 'released with no outcome' => [null]];
    }

    #[Test]
    #[DataProvider('handReleases')]
    public function a_job_whose_mark_was_released_by_someone_else_does_not_send(?string $outcome) : void
    {
        $job = $this->queued();
        SubmissionLock::release([$this->orders[0]], false, $job->lockOwner, $outcome);

        $this->run_($job);

        $this->assertSame(0, $this->postCount);
        $this->assertFalse($this->assertFailedOnce(SubmissionFailed::ERROR)->ambiguous);
        $this->assertSame($outcome, $this->row($this->orders[0]->id)->outcome, 'left as it was');
    }

    #[Test]
    public function a_job_whose_parent_was_claimed_since_does_not_send() : void
    {
        $job = $this->queued(2);
        SubmissionLock::release([$this->orders[0]], false, $job->lockOwner);
        $other = SubmissionLock::acquire([$this->orders[0]], false);

        $this->run_($job);

        $this->assertSame(0, $this->postCount);
        $this->assertSame(['INV-0001', 'INV-0002'], $this->assertFailedOnce(SubmissionFailed::IN_FLIGHT)->documentNumbers);
        $this->assertSame($other, $this->row($this->orders[0]->id)->owner);
        $this->assertNull($this->row($this->orders[0]->id)->released_at);
        $this->assertReleasedAs('failed', 1); // the job is over: its other parent is not left held
    }

    #[Test]
    public function a_job_whose_mark_row_is_gone_does_not_send() : void
    {
        $job = $this->queued();
        DB::table('myinvois_submission_locks')->delete();

        $this->run_($job);

        $this->assertSame(0, $this->postCount);
        $this->assertFailedOnce(SubmissionFailed::ERROR);
    }

    #[Test]
    public function a_lapsed_mark_of_its_own_is_taken_again_and_sent() : void
    {
        $job = $this->queued();
        $this->travel(self::HOLD + 1)->seconds();

        $this->run_($job);

        $this->assertSame(1, $this->postCount);
        $this->assertReleasedAs('accepted');
    }

    #[Test]
    public function a_job_queued_by_an_older_version_skips_the_check_and_takes_the_free_row() : void
    {
        $order = OrgOrder::create();
        $this->orders = [$order];
        $job = new SubmitDocuments([DocumentFixture::invoice()], ['INV-0001' => ['type' => OrgOrder::class, 'id' => $order->id]], false, 'old-owner');

        // its payload has no such property at all
        $payload = preg_replace('/s:6:"marked";b:0;/', '', serialize($job), 1, $removed);
        $payload = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+):/', fn ($m) => $m[1].($m[2] - 1).':', $payload);
        $this->assertSame(1, $removed);
        $old = unserialize($payload);

        $this->assertFalse($old->marked);
        $this->run_($old);

        $this->assertSame(1, $this->postCount);
        $this->assertSame('old-owner', $this->row($order->id)->owner);
        $this->assertReleasedAs('accepted');
    }

    #[Test]
    public function the_mark_is_read_from_the_write_connection() : void
    {
        [$write, $read] = [tempnam(sys_get_temp_dir(), 'myinvois-w'), tempnam(sys_get_temp_dir(), 'myinvois-r')];

        try {
            $migration = require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php';

            foreach (['primary' => $write, 'replica' => $read] as $name => $file) {
                config()->set("database.connections.$name", ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']);
                DB::usingConnection($name, fn () => $migration->up());
            }

            config()->set('database.connections.split', [
                'driver' => 'sqlite', 'prefix' => '', 'database' => $write,
                'read' => ['database' => $read], 'write' => ['database' => $write],
            ]);
            config()->set('services.myinvois.lock_connection', 'split');
            $order = OrgOrder::create();

            // the replica lags: it still shows somebody's mark, the primary does not
            DB::connection('replica')->table('myinvois_submission_locks')->insert([
                'parent_type' => OrgOrder::class, 'parent_id' => $order->id, 'is_preprod' => false,
                'owner' => 'long-gone', 'expires_at' => now()->addHour(),
            ]);

            Queue::fake();
            Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
            $job = Queue::pushed(SubmitDocuments::class)->first();

            $this->run_($job);

            $this->assertSame([], $this->failures());
            $this->assertSame(1, $this->postCount);
        }
        finally {
            DB::purge('split');
            DB::purge('primary');
            DB::purge('replica');
            @unlink($write);
            @unlink($read);
        }
    }

    // ---- caller transactions ----------------------------------------------

    #[Test]
    public function a_rolled_back_queue_submission_leaves_nothing_held() : void
    {
        Queue::fake();
        $order = OrgOrder::create();

        try {
            DB::transaction(function () use ($order) {
                Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);

                throw new \RuntimeException('roll it back');
            });
        }
        catch (\RuntimeException) {
        }

        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function a_nested_commit_then_an_outer_rollback_leaves_nothing_held() : void
    {
        Queue::fake();
        $order = OrgOrder::create();

        try {
            DB::transaction(function () use ($order) {
                DB::transaction(fn () => Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]));

                throw new \RuntimeException('roll it back');
            });
        }
        catch (\RuntimeException) {
        }

        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function a_mark_on_its_own_connection_is_released_when_the_callers_transaction_rolls_back() : void
    {
        $file = tempnam(sys_get_temp_dir(), 'myinvois-locks');

        try {
            config()->set('database.connections.locks', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']);
            $migration = require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php';
            DB::usingConnection('locks', fn () => $migration->up());
            config()->set('services.myinvois.lock_connection', 'locks');
            Queue::fake();
            $order = OrgOrder::create();

            DB::beginTransaction();
            Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
            $this->assertFalse($this->lockIsFree($order), 'visible at once');
            DB::rollBack();

            $this->assertTrue($this->lockIsFree($order));
        }
        finally {
            DB::purge('locks');
            @unlink($file);
        }
    }

    #[Test]
    public function a_deadlock_inside_the_callers_transaction_surfaces_as_itself_and_dispatches_nothing() : void
    {
        Queue::fake();
        $order = OrgOrder::create();
        DB::connection()->beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'insert into "myinvois_submission_locks"')) {
                throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            DB::transaction(fn () => Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]));
            $this->fail('Expected the database error.');
        }
        catch (\PDOException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_stale_snapshot_inside_the_callers_transaction_refuses_and_dispatches_nothing() : void
    {
        Queue::fake();
        $order = OrgOrder::create();
        SubmissionLock::release([$order], false, SubmissionLock::acquire([$order], false));
        $used = false;

        // another request uses the parent between the plain read and the locked one
        DB::connection()->beforeExecuting(function (string $query) use (&$used, $order) {
            if (! $used && str_starts_with($query, 'insert into "myinvois_submission_locks"')) {
                $used = true;
                DB::table('myinvois_submission_locks')->where('parent_id', $order->id)->update(['owner' => 'another-request']);
            }
        });

        try {
            DB::transaction(fn () => Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]));
            $this->fail('Expected MyinvoisInFlightException.');
        }
        catch (MyinvoisInFlightException $e) {
            $this->assertStringContainsString('since this database transaction began', $e->getMessage());
        }

        Queue::assertNothingPushed();
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function a_hand_release_of_attempts_is_refused_while_the_job_holds_the_mark() : void
    {
        $job = $this->queued();
        $this->post = fn () => Http::response(['error' => ['message' => 'no']], 400);
        $this->pendingAttempt($this->orders[0], 'OTHER');

        try {
            Myinvois::releasePendingAttempts($this->orders[0]);
            $this->fail('Expected MyinvoisInFlightException.');
        }
        catch (MyinvoisInFlightException) {
        }

        $this->orders[0]->delete(); // any outcome will do
        $this->run_($job);

        $this->assertSame(1, Myinvois::releasePendingAttempts($this->orders[0], preprod: false));
    }

    // ---- the sync driver ----------------------------------------------------

    protected function submitInline(OrgOrder $order) : void
    {
        config()->set('services.myinvois.queue_connection', 'sync');
        $this->orders = [$order];

        Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
    }

    #[Test]
    public function on_the_sync_driver_a_retry_never_comes_so_the_mark_is_freed() : void
    {
        $this->post = fn () => Http::response('', 429, ['Retry-After' => '7']);

        $this->submitInline(OrgOrder::create());

        $this->assertReleasedAs('given_up');
    }

    #[Test]
    public function on_the_sync_driver_an_ambiguous_failure_stays_shortened_even_if_something_throws_after() : void
    {
        $this->post = fn () => throw new ConnectionException('timed out');
        // runs inside the dispatch, after the job: an app's own queue listener
        Event::listen(JobProcessed::class, function (JobProcessed $event) {
            if ($event->job->resolveQueuedJobClass() === SubmitDocuments::class) throw new \RuntimeException('listener broke');
        });

        try {
            $this->submitInline(OrgOrder::create());
            $this->fail('Expected the listener to throw.');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('listener broke', $e->getMessage());
        }

        $this->assertFalse($this->lockIsFree($this->orders[0]), 'LHDN may have the document');
        $this->assertShortened();
    }

    #[Test]
    public function on_the_sync_driver_a_run_that_never_posted_is_freed_when_something_throws() : void
    {
        // before the job runs, so nothing in it can release the mark
        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            if ($event->job->resolveQueuedJobClass() === SubmitDocuments::class) throw new \RuntimeException('listener broke');
        });
        $order = OrgOrder::create();

        try {
            $this->submitInline($order);
            $this->fail('Expected the listener to throw.');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('listener broke', $e->getMessage());
        }

        $this->assertSame(0, $this->postCount);

        $this->assertTrue($this->lockIsFree($order));
    }

    // ---- without the table ------------------------------------------------

    #[Test]
    public function without_the_table_a_queued_send_behaves_as_before() : void
    {
        Schema::drop('myinvois_submission_locks');
        SubmissionLock::forgetDurable();
        $this->post = fn () => Http::response('', 429, ['Retry-After' => '7']);

        try {
            Queue::fake();
            $order = OrgOrder::create();
            Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
            $job = Queue::pushed(SubmitDocuments::class)->first();
            $this->assertFalse($job->marked);
            $this->assertFalse($this->lockIsFree($order));

            $this->run_($job);

            $job->assertReleased(7);
            $this->assertTrue($this->lockIsFree($order), 'freed between runs, as before');

            $this->post = fn () => $this->accepted();
            $this->run_($job);

            $this->assertSame(1, MyinvoisDocument::count());
            $this->assertTrue($this->lockIsFree($order));
        }
        finally {
            SubmissionLock::forgetDurable();
        }
    }

    // ---- the fake ----------------------------------------------------------

    #[Test]
    public function with_the_fake_the_job_records_the_outcome_and_the_fake_keeps_releasing_its_own() : void
    {
        $fake = Myinvois::fake();
        $job = $this->queued();

        $this->run_($job);

        $this->assertReleasedAs('accepted');

        $order = Order::create();
        $fake->forParents(['INV-0001' => $order])->submitDocuments([DocumentFixture::invoice()]);
        $this->assertNotNull($this->row($order->id)->released_at);
    }

    #[Test]
    public function with_the_fake_an_unknown_error_while_saving_rows_still_shortens() : void
    {
        Myinvois::fake();
        $job = $this->queued();
        MyinvoisDocument::creating(fn () => throw new \RuntimeException('disk full'));

        $this->run_($job);

        $this->assertShortened();
        $this->assertTrue($this->assertFailedOnce(SubmissionFailed::ERROR)->ambiguous);
    }
}
