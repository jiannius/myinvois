<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Events\SubmissionAccepted;
use Jiannius\Myinvois\Events\SubmissionFailed;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Jobs\PollSubmission;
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
use PHPUnit\Framework\AssertionFailedError;

/**
 * The app-facing side of the submission lock (jiannius/myinvois#35): claim before building
 * the documents, queue under the claim, ask whether a document is locked, unlock by hand.
 */
class SubmissionApiTest extends TestCase
{
    /** queueSubmission()'s hold: retry window + job timeout + slack. */
    protected const HOLD = 4020;

    /** @var mixed what the documentsubmissions POST answers */
    protected $post;

    protected int $postCount = 0;

    /** @var mixed the queue manager before the fake */
    protected $realQueue;

    /** @var array<int, SubmissionFailed> */
    protected array $failures = [];

    protected function setUp() : void
    {
        parent::setUp();

        config(['services.myinvois.preprod' => false]);
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Sleep::fake();
        $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));

        $this->post = fn () => $this->accepted();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/connect/token')) return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);

            if ($request->method() === 'POST' && str_contains($url, 'documentsubmissions')) {
                $this->postCount++;

                return value($this->post, $request);
            }

            return Http::response(['documentSummary' => []]);
        });

        Event::listen(SubmissionFailed::class, function (SubmissionFailed $event) {
            $this->failures[] = $event;
        });

        $this->realQueue = app('queue');
        Queue::fake([PollSubmission::class, SubmitDocuments::class]);
    }

    protected function tearDown() : void
    {
        DB::purge('locks');
        SubmissionLock::forgetDurable();

        parent::tearDown();
    }

    // ---- helpers -------------------------------------------------------

    protected function accepted(string $number = 'INV-0001', string $uid = 'SUB1')
    {
        return Http::response([
            'submissionUid' => $uid,
            'acceptedDocuments' => [['uuid' => 'UID-'.$number, 'invoiceCodeNumber' => $number]],
            'rejectedDocuments' => [],
        ], 202);
    }

    protected function invoice(string $number = 'INV-0001') : array
    {
        return DocumentFixture::invoice(['number' => $number]);
    }

    /** Queue one invoice under the claim and hand back the job ready to run. */
    protected function queuedUnder(string $owner, OrgOrder $order, string $number = 'INV-0001') : SubmitDocuments
    {
        Myinvois::queueSubmission([$this->invoice($number)], [$number => $order], owner: $owner);

        return Queue::pushed(SubmitDocuments::class)->last()->withFakeQueueInteractions();
    }

    protected function run_(SubmitDocuments $job) : void
    {
        $job->withFakeQueueInteractions();
        $job->handle();
    }

    protected function row(Order $order, bool $preprod = false) : ?object
    {
        return DB::table('myinvois_submission_locks')->where('parent_id', $order->id)->where('is_preprod', $preprod)->first();
    }

    protected function at(int $seconds) : string
    {
        return Carbon::parse('2026-11-10 10:00:00')->addSeconds($seconds)->toDateTimeString();
    }

    protected function assertInFlight(\Closure $call) : MyinvoisInFlightException
    {
        try {
            $call();
        }
        catch (MyinvoisInFlightException $e) {
            $this->addToAssertionCount(1);

            return $e;
        }

        $this->fail('Expected MyinvoisInFlightException.');
    }

    protected function assertNothingQueued() : void
    {
        Queue::assertNotPushed(SubmitDocuments::class);
    }

    protected function dropLockTable() : void
    {
        // rolled back with the test's transaction
        Schema::drop('myinvois_submission_locks');
        SubmissionLock::forgetDurable();
    }

    /** A lock table on its own connection, which no test transaction wraps. */
    protected function separateLockConnection() : \Illuminate\Database\Connection
    {
        config()->set('database.connections.locks', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $migration = require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php';
        DB::usingConnection('locks', fn () => $migration->up());
        config()->set('services.myinvois.lock_connection', 'locks');
        SubmissionLock::forgetDurable();
        SubmissionLock::durable();

        return DB::connection('locks');
    }

    /** @return array<int, string> the first word of every query $call runs on the connection */
    protected function verbs(\Illuminate\Database\Connection $connection, \Closure $call) : array
    {
        SubmissionLock::durable(); // the schema check is not what is being counted
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $call();
        $connection->disableQueryLog();

        return collect($connection->getQueryLog())->map(fn ($query) => strtok($query['query'], ' '))->all();
    }

    // ---- claimSubmission -----------------------------------------------

    #[Test]
    public function a_claim_holds_every_parent_for_lock_seconds_and_sends_nothing() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];

        $owner = Myinvois::claimSubmission([$a, $b]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $owner);

        foreach ([$a, $b] as $order) {
            $this->assertSame($owner, $this->row($order)->owner);
            $this->assertSame($this->at(300), $this->row($order)->expires_at);
        }

        $this->assertNothingQueued();
        Http::assertNothingSent();
    }

    #[Test]
    public function a_claim_takes_all_parents_or_none() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $first = Myinvois::claimSubmission([$b]);

        $e = $this->assertInFlight(fn () => Myinvois::claimSubmission([$a, $b]));

        $this->assertSame([['type' => OrgOrder::class, 'id' => $b->id]], $e->getParentReferences());
        $this->assertTrue($this->lockIsFree($a));
        $this->assertSame($first, $this->row($b)->owner);
    }

    #[Test]
    public function a_claim_accepts_the_same_parents_queue_submission_does() : void
    {
        $order = OrgOrder::create();

        $owner = Myinvois::claimSubmission(['INV-0001' => $order, 'INV-0002' => $order, 'INV-0003' => null]);

        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertSame(1, DB::table('myinvois_submission_locks')->count());

        $this->expectException(\InvalidArgumentException::class);
        Myinvois::claimSubmission([]);
    }

    #[Test]
    public function a_claim_is_in_the_environment_of_the_parents_client() : void
    {
        config(['services.myinvois.preprod' => true]);
        $order = Order::create();

        Myinvois::claimSubmission([$order]);

        $this->assertNotNull($this->row($order, preprod: true));
        $this->assertNull($this->row($order));
    }

    #[Test]
    public function a_claim_refuses_parents_of_different_clients() : void
    {
        config(['services.myinvois.client_id' => 'app-client']);
        [$a, $b] = [OrgOrder::create(), Order::create()];

        try {
            Myinvois::claimSubmission([$a, $b]);
            $this->fail('Expected InvalidArgumentException.');
        }
        catch (\InvalidArgumentException) {
        }

        $this->assertSame(0, DB::table('myinvois_submission_locks')->count());
    }

    // ---- queueSubmission(owner:) ---------------------------------------

    #[Test]
    public function queueing_under_a_claim_extends_it_to_the_queued_hold_and_the_job_sends() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);
        $this->travel(200)->seconds();

        $job = $this->queuedUnder($owner, $order);

        $this->assertSame($owner, $job->lockOwner);
        $this->assertTrue($job->marked);
        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertSame($this->at(200 + self::HOLD), $this->row($order)->expires_at);

        $this->run_($job);

        $this->assertSame(1, $this->postCount);
        $this->assertSame('accepted', $this->row($order)->outcome);
        $this->assertSame([], $this->failures);
        $this->assertSame($order->id, MyinvoisDocument::first()->parent_id);
    }

    public static function lostClaims() : array
    {
        return [
            'lapsed' => ['lapsed'],
            'released by hand' => ['hand'],
            'released by the app' => ['app'],
            'taken by another owner' => ['other'],
            'never claimed' => ['never'],
            'an empty owner' => ['empty'],
        ];
    }

    #[Test]
    #[DataProvider('lostClaims')]
    public function queueing_under_a_claim_no_longer_held_sends_nothing(string $how) : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        // `never`: only the first parent was claimed
        $owner = Myinvois::claimSubmission($how === 'never' ? [$a] : [$a, $b]);

        if ($how === 'lapsed') $this->travel(300)->seconds();
        if ($how === 'hand') Myinvois::releaseSubmissionLock($b);
        if ($how === 'app') Myinvois::releaseSubmission([$b], $owner);

        if ($how === 'other') {
            $this->travel(300)->seconds();
            Myinvois::claimSubmission([$b]);
            SubmissionLock::ensure([$a], false, $owner); // only b was lost
        }

        $before = DB::table('myinvois_submission_locks')->orderBy('parent_id')->get(['parent_id', 'owner', 'released_at', 'expires_at', 'outcome']);

        $this->assertInFlight(fn () => Myinvois::queueSubmission(
            [$this->invoice('INV-0001'), $this->invoice('INV-0002')],
            ['INV-0001' => $a, 'INV-0002' => $b],
            owner: $how === 'empty' ? '' : $owner,
        ));

        $this->assertNothingQueued();

        // nothing was extended or taken, and what the caller still holds is still the caller's
        $after = DB::table('myinvois_submission_locks')->orderBy('parent_id')->get(['parent_id', 'owner', 'released_at', 'expires_at', 'outcome']);
        $this->assertEquals(
            $before->where('owner', '!=', null)->values()->all(),
            $after->where('owner', '!=', null)->values()->all(),
        );
    }

    #[Test]
    public function a_refused_queue_leaves_the_claim_with_the_caller() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);
        $document = MyinvoisDocument::create(['parent_type' => OrgOrder::class, 'parent_id' => $order->id, 'status' => 'valid', 'is_preprod' => false]);

        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner));

        $this->assertNothingQueued();
        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertNull($this->row($order)->released_at);
        $this->assertSame($this->at(300), $this->row($order)->expires_at);

        // the same claim can still queue once the reason is gone
        $document->delete();
        $this->queuedUnder($owner, $order);
        Queue::assertPushed(SubmitDocuments::class, 1);
    }

    #[Test]
    public function a_dispatch_that_throws_leaves_the_claim_with_the_caller() : void
    {
        Queue::swap($this->realQueue);
        config()->set('services.myinvois.queue_connection', 'nope');
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        try {
            Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner);
            $this->fail('Expected the unknown connection to throw.');
        }
        catch (\InvalidArgumentException) {
        }

        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertNull($this->row($order)->released_at);
        $this->assertSame($this->at(300), $this->row($order)->expires_at);

        config()->set('services.myinvois.queue_connection', null);
        Queue::fake([SubmitDocuments::class]);
        $this->queuedUnder($owner, $order);
        Queue::assertPushed(SubmitDocuments::class, 1);
    }

    #[Test]
    public function a_claim_queues_only_once() : void
    {
        // two jobs under one owner token would share a run marker: the second would never send
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $owner = Myinvois::claimSubmission([$a, $b]);
        $job = $this->queuedUnder($owner, $a);

        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice('INV-0002')], ['INV-0002' => $b], owner: $owner));
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $a], owner: $owner));

        Queue::assertPushed(SubmitDocuments::class, 1);
        $this->assertSame($this->at(self::HOLD), $this->row($a)->expires_at, 'the queued hold is not cut short');
        $this->assertSame($this->at(300), $this->row($b)->expires_at, 'the parent left over is still claimed');

        $this->run_($job);
        $this->assertSame(1, $this->postCount);
    }

    #[Test]
    public function a_cache_clear_does_not_let_a_claim_queue_twice() : void
    {
        // the second job would share the first one's run marker and never send
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $owner = Myinvois::claimSubmission([$a, $b]);
        $this->queuedUnder($owner, $a);
        Cache::flush();

        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice('INV-0002')], ['INV-0002' => $b], owner: $owner));
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $a], owner: $owner));

        Queue::assertPushed(SubmitDocuments::class, 1);
        $this->assertSame($this->at(self::HOLD), $this->row($a)->expires_at, 'the queued hold is not cut short');
        $this->assertSame($this->at(300), $this->row($b)->expires_at);
        $this->assertNull($this->row($b)->released_at);
    }

    #[Test]
    public function a_parent_released_before_queueing_does_not_stop_the_rest_of_the_claim() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $owner = Myinvois::claimSubmission([$a, $b]);
        Myinvois::releaseSubmission([$b], $owner);

        $this->queuedUnder($owner, $a);

        Queue::assertPushed(SubmitDocuments::class, 1);
    }

    #[Test]
    public function a_cache_store_that_keeps_nothing_does_not_block_queueing_under_a_claim() : void
    {
        config()->set('cache.stores.nothing', ['driver' => 'null']);
        config()->set('services.myinvois.lock_store', 'nothing');
        $order = OrgOrder::create();

        $this->queuedUnder(Myinvois::claimSubmission([$order]), $order);

        Queue::assertPushed(SubmitDocuments::class, 1);
    }

    #[Test]
    public function a_claim_cannot_queue_again_after_an_ambiguous_failure() : void
    {
        $this->post = fn () => Http::response('', 502);
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);
        $this->run_($this->queuedUnder($owner, $order));

        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner));

        $this->assertSame($this->at(300), $this->row($order)->expires_at, 'the shortened mark is not lengthened');
    }

    #[Test]
    public function queueing_under_a_claim_on_the_sync_driver_sends_and_releases() : void
    {
        Queue::swap($this->realQueue);
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner);

        $this->assertSame(1, $this->postCount);
        $this->assertSame('accepted', $this->row($order)->outcome);
    }

    #[Test]
    public function a_sync_job_that_posted_before_the_queueing_threw_cannot_be_queued_again() : void
    {
        Queue::swap($this->realQueue);
        config()->set('services.myinvois.queue_connection', 'sync');
        $this->post = fn () => Http::response('', 502);
        Event::listen(JobProcessed::class, fn () => throw new \RuntimeException('listener broke'));
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        try {
            Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner);
            $this->fail('Expected the listener to throw.');
        }
        catch (\RuntimeException) {
        }

        Cache::flush();
        $e = $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner));

        $this->assertStringContainsString('already queued', $e->getMessage());
        $this->assertSame(1, $this->postCount);
    }

    #[Test]
    public function a_rollback_after_queueing_leaves_the_claim_with_the_caller() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        try {
            DB::transaction(function () use ($owner, $order) {
                $this->queuedUnder($owner, $order);

                throw new \RuntimeException('roll it back');
            });
        }
        catch (\RuntimeException) {
        }

        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertNull($this->row($order)->released_at);
        $this->assertSame($this->at(300), $this->row($order)->expires_at);

        // the job was discarded with the transaction, so a retry of it may queue again
        DB::transaction(fn () => $this->queuedUnder($owner, $order));
        $this->assertSame($this->at(self::HOLD), $this->row($order)->expires_at);
    }

    #[Test]
    public function a_rollback_cuts_a_claim_on_its_own_connection_back_to_lock_seconds() : void
    {
        $locks = $this->separateLockConnection();
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        try {
            DB::transaction(function () use ($owner, $order) {
                $this->queuedUnder($owner, $order);

                throw new \RuntimeException('roll it back');
            });
        }
        catch (\RuntimeException) {
        }

        $row = $locks->table('myinvois_submission_locks')->first();
        $this->assertSame($owner, $row->owner);
        $this->assertNull($row->released_at);
        $this->assertNull($row->outcome);
        $this->assertSame($this->at(300), $row->expires_at);

        // the job was discarded, so the claim may queue again, and then only once
        DB::transaction(fn () => $this->queuedUnder($owner, $order));
        Cache::flush();
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner));
    }

    // ---- releaseSubmission ---------------------------------------------

    #[Test]
    public function release_submission_frees_the_parents_left_out() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $owner = Myinvois::claimSubmission([$a, $b]);
        $job = $this->queuedUnder($owner, $a);

        Myinvois::releaseSubmission(['INV-0002' => $b], $owner);

        $this->assertSame('released', $this->row($b)->outcome);
        $this->assertTrue($this->lockIsFree($b));
        $this->assertNull($this->row($a)->released_at, 'the queued one is untouched');

        $this->run_($job);
        $this->assertSame(1, $this->postCount);
    }

    #[Test]
    public function release_submission_is_owner_checked_and_takes_an_empty_list() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        Myinvois::releaseSubmission([$order], 'someone-else');
        Myinvois::releaseSubmission([], $owner);

        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertNull($this->row($order)->released_at);
    }

    #[Test]
    public function a_job_whose_claim_was_released_does_not_send() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);
        $job = $this->queuedUnder($owner, $order);

        Myinvois::releaseSubmission([$order], $owner);
        $this->run_($job);

        $this->assertSame(0, $this->postCount);
        $this->assertCount(1, $this->failures);
        $this->assertSame(SubmissionFailed::ERROR, $this->failures[0]->reason);
        $this->assertSame('released', $this->row($order)->outcome);
    }

    #[Test]
    #[DataProvider('releasesOfAQueuedLock')]
    public function a_run_past_its_row_check_does_not_take_a_released_lock_again(string $how) : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $owner = Myinvois::claimSubmission([$a, $b]);
        Myinvois::queueSubmission(
            [$this->invoice('INV-0001'), $this->invoice('INV-0002')],
            ['INV-0001' => $a, 'INV-0002' => $b],
            owner: $owner,
        );
        $job = Queue::pushed(SubmitDocuments::class)->first();

        // the client is resolved after the job's row check and before ensure()
        $released = false;
        app()->resolving('myinvois', function () use ($how, $b, $owner, &$released) {
            if ($released) return;

            $released = true;

            if ($how === 'app') Myinvois::releaseSubmission([$b], $owner);
            else Myinvois::releaseSubmissionLock($b, preprod: false);
        });

        $this->run_($job);

        $this->assertSame(0, $this->postCount);
        $this->assertCount(1, $this->failures);
        $this->assertSame('released', $this->row($b)->outcome);
        $this->assertTrue($this->lockIsFree($a), 'the rest of the batch is freed, not held');
        $job->assertNotReleased();
    }

    public static function releasesOfAQueuedLock() : array
    {
        return ['by the app' => ['app'], 'by hand' => ['hand']];
    }

    #[Test]
    public function ensure_re_takes_a_lapsed_lock_and_one_released_without_an_outcome() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        SubmissionLock::release([$order], false, $owner);
        SubmissionLock::ensure([$order], false, $owner);
        $this->assertNull($this->row($order)->released_at);

        $this->travel(300)->seconds();
        SubmissionLock::ensure([$order], false, $owner);
        $this->assertSame($this->at(600), $this->row($order)->expires_at);

        // another owner is free to take what this one released
        Myinvois::releaseSubmission([$order], $owner);
        SubmissionLock::ensure([$order], false, 'someone-else');
        $this->assertSame('someone-else', $this->row($order)->owner);
    }

    // ---- releaseSubmissionLock -----------------------------------------

    #[Test]
    public function release_submission_lock_frees_whoever_holds_it_and_keeps_why() : void
    {
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);
        $this->travel(5)->seconds();

        $this->assertTrue(Myinvois::releaseSubmissionLock($order, meta: ['user_id' => 7, 'reason' => 'job lost']));

        $row = $this->row($order);
        $this->assertSame('released', $row->outcome);
        $this->assertSame($owner, $row->owner);
        $this->assertSame($this->at(5), $row->released_at);
        $this->assertSame(
            ['user_id' => 7, 'reason' => 'job lost', 'released_at' => now()->toIso8601String()],
            json_decode($row->meta, true),
        );
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function release_submission_lock_says_when_there_was_nothing_to_release() : void
    {
        [$never, $lapsed, $released] = [OrgOrder::create(), OrgOrder::create(), OrgOrder::create()];
        Myinvois::claimSubmission([$lapsed]);
        $this->travel(300)->seconds();
        $owner = Myinvois::claimSubmission([$released]);
        Myinvois::releaseSubmission([$released], $owner);

        foreach ([$never, $lapsed, $released] as $order) {
            $this->assertFalse(Myinvois::releaseSubmissionLock($order, meta: ['reason' => 'x']));
            $this->assertNull($this->row($order)?->meta);
        }
    }

    #[Test]
    public function release_submission_lock_is_per_environment() : void
    {
        $order = Order::create();
        SubmissionLock::acquire([$order], true);

        $this->assertFalse(Myinvois::releaseSubmissionLock($order), 'the client of this parent is production');
        $this->assertTrue(Myinvois::releaseSubmissionLock($order, preprod: true));
    }

    public static function stagesOfAQueuedJob() : array
    {
        return ['before its first run' => [false], 'between retries' => [true]];
    }

    #[Test]
    #[DataProvider('stagesOfAQueuedJob')]
    public function a_job_whose_lock_was_released_by_hand_does_not_send(bool $retrying) : void
    {
        $this->post = fn () => Http::response('', 429);
        $order = OrgOrder::create();
        Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order]);
        $job = Queue::pushed(SubmitDocuments::class)->first();

        if ($retrying) $this->run_($job);
        $sent = $this->postCount;

        $this->assertTrue(Myinvois::releaseSubmissionLock($order));
        $this->post = fn () => $this->accepted();
        $this->run_($job);

        $this->assertSame($sent, $this->postCount);
        $this->assertCount(1, $this->failures);
        $this->assertSame(SubmissionFailed::ERROR, $this->failures[0]->reason);
        $job->assertNotReleased();
    }

    // ---- submissionHeld ------------------------------------------------

    #[Test]
    public function held_follows_the_mark() : void
    {
        $order = OrgOrder::create();

        $this->assertFalse(Myinvois::submissionHeld($order));

        $owner = Myinvois::claimSubmission([$order]);
        $this->assertTrue(Myinvois::submissionHeld($order));
        $this->assertFalse(Myinvois::submissionHeld($order, preprod: true));

        Myinvois::releaseSubmission([$order], $owner);
        $this->assertFalse(Myinvois::submissionHeld($order));

        Myinvois::claimSubmission([$order]);
        $this->travel(299)->seconds();
        $this->assertTrue(Myinvois::submissionHeld($order));

        $this->travel(1)->seconds();
        $this->assertFalse(Myinvois::submissionHeld($order));
    }

    #[Test]
    public function a_model_not_saved_yet_is_never_held_and_locks_no_row() : void
    {
        // every unsaved model would otherwise share one row, and serialise all creates
        $this->assertFalse((new OrgOrder)->isMyinvoisSubmissionHeld());
        $this->assertFalse(Myinvois::submissionHeld(new OrgOrder));
        $this->assertSame(0, DB::table('myinvois_submission_locks')->count());
    }

    #[Test]
    public function held_takes_several_parents_of_one_save() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];

        $this->assertFalse(Myinvois::submissionHeld([$a, $b]));

        Myinvois::claimSubmission([$b]);

        $this->assertTrue(Myinvois::submissionHeld([$a, $b]));
        $this->assertFalse(Myinvois::submissionHeld([]));
    }

    #[Test]
    public function outside_a_transaction_held_is_one_plain_read() : void
    {
        $locks = $this->separateLockConnection();
        $order = OrgOrder::create();

        $this->assertSame(['select'], $this->verbs($locks, fn () => $this->assertFalse(Myinvois::submissionHeld($order))));
        $this->assertSame(0, $locks->table('myinvois_submission_locks')->count());

        Myinvois::claimSubmission([$order]);

        $this->assertSame(['select'], $this->verbs($locks, fn () => $this->assertTrue(Myinvois::submissionHeld($order))));
    }

    #[Test]
    public function inside_a_transaction_a_visibly_held_parent_is_refused_without_writing() : void
    {
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        Myinvois::claimSubmission([$a, $b]);
        // the one locked first is free: a check that locks as it goes would take it
        Myinvois::releaseSubmissionLock($a->id < $b->id ? $a : $b);

        DB::transaction(function () use ($a, $b) {
            $verbs = $this->verbs(DB::connection(), fn () => $this->assertTrue(Myinvois::submissionHeld([$a, $b])));

            $this->assertSame([], array_values(array_diff($verbs, ['select'])));
        });
    }

    #[Test]
    public function inside_a_transaction_held_locks_the_free_row() : void
    {
        $order = OrgOrder::create();

        DB::transaction(function () use ($order) {
            $verbs = $this->verbs(DB::connection(), fn () => $this->assertFalse(Myinvois::submissionHeld($order)));

            // the plain read, the upsert that makes sure of a row to lock, the locking read
            $this->assertSame(['select', 'insert', 'select'], $verbs);
        });

        $this->assertNull($this->row($order)->owner);
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function inside_a_transaction_a_row_used_since_the_plain_read_counts_as_held() : void
    {
        $order = OrgOrder::create();
        SubmissionLock::release([$order], false, SubmissionLock::acquire([$order], false));
        $this->travel(5)->seconds();
        $done = false;

        // another request's whole send, between the plain read and the locked one
        DB::connection()->beforeExecuting(function (string $query) use ($order, &$done) {
            if ($done || ! str_starts_with($query, 'insert into "myinvois_submission_locks"')) return;

            $done = true;
            DB::table('myinvois_submission_locks')->where('parent_id', $order->id)->update([
                'owner' => 'another-send', 'claimed_at' => now(), 'released_at' => now(), 'expires_at' => now()->addHour(),
            ]);
        });

        DB::transaction(fn () => $this->assertTrue(Myinvois::submissionHeld($order)));
    }

    // ---- the trait -----------------------------------------------------

    #[Test]
    public function the_trait_answers_held_and_send_locked() : void
    {
        $order = OrgOrder::create();

        $this->assertFalse($order->isMyinvoisSubmissionHeld());
        $this->assertFalse($order->isMyinvoisSendLocked());

        $owner = Myinvois::claimSubmission([$order]);
        $this->assertTrue($order->isMyinvoisSubmissionHeld());
        $this->assertTrue($order->isMyinvoisSendLocked());
        $this->assertFalse($order->isMyinvoisSendLocked(preprod: true));
        Myinvois::releaseSubmission([$order], $owner);

        MyinvoisSubmitAttempt::create([
            'parent_type' => $order->getMorphClass(), 'parent_id' => $order->id, 'is_preprod' => false,
            'document_number' => 'INV-0001', 'document_type' => '01', 'is_consolidate' => false,
            'status' => MyinvoisSubmitAttempt::PENDING,
        ]);

        $this->assertFalse($order->isMyinvoisSubmissionHeld());
        $this->assertTrue($order->isMyinvoisSendLocked());
        $this->assertFalse($order->isMyinvoisSendLocked(preprod: true));
    }

    // ---- the fake ------------------------------------------------------

    #[Test]
    public function the_fake_asserts_a_held_submission() : void
    {
        $fake = Myinvois::fake();
        $order = OrgOrder::create();

        try {
            $fake->assertSubmissionHeld($order);
            $this->fail('Nothing is held.');
        }
        catch (AssertionFailedError $e) {
            $this->assertStringContainsString('held', $e->getMessage());
        }

        Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order]);

        $fake->assertSubmissionHeld($order);

        $this->run_(Queue::pushed(SubmitDocuments::class)->first());

        $this->expectException(AssertionFailedError::class);
        $fake->assertSubmissionHeld($order);
    }

    // ---- without the lock table ----------------------------------------

    #[Test]
    public function without_the_table_claim_held_and_release_use_the_cache_lock() : void
    {
        $this->dropLockTable();
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];

        $this->assertFalse(Myinvois::submissionHeld($a));
        $this->assertTrue(Cache::lock(SubmissionLock::key($a, false), 5)->get(), 'asking takes no lock');
        Cache::lock(SubmissionLock::key($a, false))->forceRelease();

        $owner = Myinvois::claimSubmission([$a, $b]);
        $this->assertTrue(Myinvois::submissionHeld($a));
        $this->assertTrue($a->isMyinvoisSendLocked());
        DB::transaction(fn () => $this->assertTrue(Myinvois::submissionHeld([$a, $b])));
        $this->assertInFlight(fn () => Myinvois::claimSubmission([$b]));

        Myinvois::releaseSubmission([$a], 'someone-else');
        $this->assertTrue(Myinvois::submissionHeld($a));

        Myinvois::releaseSubmission([$a], $owner);
        $this->assertFalse(Myinvois::submissionHeld($a));
        $this->assertTrue(Myinvois::submissionHeld($b));
    }

    #[Test]
    public function without_the_table_the_hand_unlock_logs_what_it_cannot_store() : void
    {
        $this->dropLockTable();
        $order = OrgOrder::create();

        $this->assertFalse(Myinvois::releaseSubmissionLock($order));

        Myinvois::claimSubmission([$order]);
        Log::spy();

        $this->assertTrue(Myinvois::releaseSubmissionLock($order, meta: ['user_id' => 7]));
        $this->assertTrue($this->lockIsFree($order));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => ($context['meta']['user_id'] ?? null) === 7 && $context['parent_id'] === (string) $order->id)
            ->once();
    }

    #[Test]
    public function without_the_table_queueing_under_a_claim_checks_it_and_leaves_its_life() : void
    {
        $this->dropLockTable();
        $order = OrgOrder::create();
        $owner = Myinvois::claimSubmission([$order]);

        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: 'someone-else'));
        $this->assertNothingQueued();

        $job = $this->queuedUnder($owner, $order);

        $this->assertSame($owner, $job->lockOwner);
        $this->assertFalse($job->marked);
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order], owner: $owner));

        $this->run_($job);
        $this->assertSame(1, $this->postCount);
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function without_the_table_a_lapsed_or_released_claim_cannot_queue() : void
    {
        $this->dropLockTable();
        // the array store's locks never expire on read
        config()->set('services.myinvois.lock_store', 'file');
        Cache::store('file')->flush();
        [$a, $b] = [OrgOrder::create(), OrgOrder::create()];
        $lapsed = Myinvois::claimSubmission([$a]);
        $this->travel(301)->seconds();

        $this->assertFalse(Myinvois::submissionHeld($a));
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $a], owner: $lapsed));

        $released = Myinvois::claimSubmission([$b]);
        Myinvois::releaseSubmissionLock($b);
        $this->assertInFlight(fn () => Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $b], owner: $released));

        $this->assertNothingQueued();
        Cache::store('file')->flush();
    }

    #[Test]
    public function without_the_table_a_release_does_not_stop_a_job_already_queued() : void
    {
        // the cache lock has nowhere to keep "released": the job takes the free lock again
        $this->dropLockTable();
        $order = OrgOrder::create();
        Myinvois::queueSubmission([$this->invoice()], ['INV-0001' => $order]);

        Myinvois::releaseSubmissionLock($order);
        $this->run_(Queue::pushed(SubmitDocuments::class)->first());

        $this->assertSame(1, $this->postCount);
    }
}
