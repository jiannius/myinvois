<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Events\SubmissionAccepted;
use Jiannius\Myinvois\Events\SubmissionFailed;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Exceptions\MyinvoisUnavailableException;
use Jiannius\Myinvois\Jobs\SubmitDocuments;
use Jiannius\Myinvois\Models\MyinvoisDocument;
use Jiannius\Myinvois\Myinvois;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Tests\Fixtures\CertFixture;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use Jiannius\Myinvois\Tests\Fixtures\OrgOrder;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The submission lock as a durable mark: one myinvois_submission_locks row per parent and
 * environment (jiannius/myinvois#35).
 */
class SubmissionLockTest extends TestCase
{
    protected ?string $locksDatabase = null;

    protected function setUp() : void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    protected function tearDown() : void
    {
        parent::tearDown();

        if ($this->locksDatabase) @unlink($this->locksDatabase);
    }

    protected function row(Order $order, bool $preprod = false, ?string $connection = null) : ?object
    {
        return DB::connection($connection)->table('myinvois_submission_locks')
            ->where('parent_type', $order->getMorphClass())
            ->where('parent_id', $order->id)
            ->where('is_preprod', $preprod)
            ->first();
    }

    protected function expectInFlight(\Closure $call) : MyinvoisInFlightException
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

    protected function at(int $seconds) : string
    {
        return now()->addSeconds($seconds)->format('Y-m-d H:i:s');
    }

    // ---- claim ---------------------------------------------------------

    #[Test]
    public function a_claim_writes_a_held_row_per_parent() : void
    {
        $order = Order::create();

        $owner = SubmissionLock::acquire([$order], false);
        $row = $this->row($order);

        $this->assertSame($owner, $row->owner);
        $this->assertSame($this->at(0), $row->claimed_at);
        $this->assertSame($this->at(300), $row->expires_at);
        $this->assertNull($row->released_at);
        $this->assertNull($this->row($order, true), 'the other environment has its own row');
    }

    #[Test]
    public function a_claim_can_ask_for_its_own_lifetime() : void
    {
        $order = Order::create();

        SubmissionLock::acquire([$order], false, 4020);

        $this->assertSame($this->at(4020), $this->row($order)->expires_at);
    }

    #[Test]
    public function a_claim_over_overlapping_parents_takes_all_or_nothing() : void
    {
        $a = Order::forceCreate(['id' => 'a-order']);
        $b = Order::forceCreate(['id' => 'b-order']);
        $c = Order::forceCreate(['id' => 'c-order']);
        $owner = SubmissionLock::acquire([$b], false);

        // a sorts before the held parent, c after it: neither may be left claimed
        $e = $this->expectInFlight(fn () => SubmissionLock::acquire([$c, $b, $a], false));

        $this->assertSame([['type' => Order::class, 'id' => 'b-order']], $e->getParentReferences());
        $this->assertSame($owner, $this->row($b)->owner);
        $this->assertTrue($this->lockIsFree($a));
        $this->assertTrue($this->lockIsFree($c));
    }

    #[Test]
    public function an_expired_mark_is_taken_over_and_its_old_owner_cannot_free_it() : void
    {
        $order = Order::create();
        $old = SubmissionLock::acquire([$order], false);

        $this->travel(299)->seconds();
        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));

        $this->travel(1)->seconds();
        $new = SubmissionLock::acquire([$order], false);

        $this->assertNotSame($old, $new);
        SubmissionLock::release([$order], false, $old);
        $this->assertSame($new, $this->row($order)->owner);
        $this->assertNull($this->row($order)->released_at);
    }

    // ---- release -------------------------------------------------------

    #[Test]
    public function only_the_owner_releases_and_the_row_is_kept() : void
    {
        $order = Order::create();
        $owner = SubmissionLock::acquire([$order], false);

        SubmissionLock::release([$order], false, 'someone-else');
        $this->assertNull($this->row($order)->released_at);

        SubmissionLock::release([$order], false, $owner);
        $this->assertSame($this->at(0), $this->row($order)->released_at);
        $this->assertSame($owner, $this->row($order)->owner);
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function releasing_a_reference_to_a_parent_never_claimed_is_harmless() : void
    {
        $order = Order::create();

        SubmissionLock::release([['type' => Order::class, 'id' => $order->id]], false, 'someone');

        $this->assertTrue($this->lockIsFree($order));
    }

    // ---- ensure --------------------------------------------------------

    #[Test]
    public function ensure_extends_a_mark_it_holds_and_never_shortens_it() : void
    {
        $order = Order::create();
        $long = Order::create();
        $owner = SubmissionLock::acquire([$order], false);
        $longOwner = SubmissionLock::acquire([$long], false, 4000);
        $longExpiry = $this->row($long)->expires_at;
        $claimedAt = $this->row($order)->claimed_at;

        $this->travel(200)->seconds();
        SubmissionLock::ensure([$order], false, $owner);
        SubmissionLock::ensure([$long], false, $longOwner);

        $this->assertSame($this->at(300), $this->row($order)->expires_at);
        $this->assertSame($claimedAt, $this->row($order)->claimed_at);
        $this->assertSame($longExpiry, $this->row($long)->expires_at);
    }

    #[Test]
    public function ensure_retakes_a_lapsed_released_or_never_written_mark() : void
    {
        $lapsed = Order::create();
        $released = Order::create();
        $never = Order::create();
        $owner = SubmissionLock::acquire([$lapsed, $released], false);
        SubmissionLock::release([$released], false, $owner);
        $this->travel(400)->seconds();

        SubmissionLock::ensure([$lapsed, $released, $never], false, $owner);

        foreach ([$lapsed, $released, $never] as $order) {
            $this->assertSame($owner, $this->row($order)->owner);
            $this->assertSame($this->at(300), $this->row($order)->expires_at);
            $this->assertNull($this->row($order)->released_at);
        }
    }

    #[Test]
    public function ensure_refuses_another_owner_and_takes_nothing() : void
    {
        Sleep::fake();
        $free = Order::forceCreate(['id' => 'a-order']);
        $held = Order::forceCreate(['id' => 'b-order']);
        $other = SubmissionLock::acquire([$held], false);

        $e = $this->expectInFlight(fn () => SubmissionLock::ensure([$free, $held], false, 'job-owner'));

        $this->assertSame([['type' => Order::class, 'id' => 'b-order']], $e->getParentReferences());
        $this->assertSame($other, $this->row($held)->owner);
        $this->assertTrue($this->lockIsFree($free));
        Sleep::assertSleptTimes(SubmissionLock::RETAKE_TRIES);
    }

    // ---- durability ----------------------------------------------------

    #[Test]
    public function clearing_the_cache_does_not_free_a_mark() : void
    {
        $order = Order::create();
        SubmissionLock::acquire([$order], false);

        Cache::flush();

        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));
    }

    #[Test]
    public function a_cache_clear_between_queueing_and_the_job_lets_nobody_else_in() : void
    {
        Queue::fake();
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*documentsubmissions*' => Http::response(['submissionUid' => 'SUB1', 'acceptedDocuments' => [['uuid' => 'UID1', 'invoiceCodeNumber' => 'INV-0001']]]),
        ]);
        $order = OrgOrder::create();
        Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]);
        $job = Queue::pushed(SubmitDocuments::class)->first();
        $job->withFakeQueueInteractions();

        Cache::flush();

        $this->expectInFlight(fn () => Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => $order]));

        $job->handle();

        $this->assertSame(1, MyinvoisDocument::count());
        $this->assertTrue($this->lockIsFree($order));
    }

    // ---- a caller's transaction rolling back ----------------------------

    protected function myinvois() : Myinvois
    {
        return (new Myinvois)
            ->setClientId('id')
            ->setClientSecret('secret')
            ->setPreprod(false)
            ->setPrivateKey(CertFixture::privateKey())
            ->setCertificate(CertFixture::certificate())
            ->withoutPolling();
    }

    protected function submit(Order $order) : void
    {
        $this->myinvois()->forParents(['INV-0001' => $order])->submitDocuments([DocumentFixture::invoice()]);
    }

    protected function answer(string $how) : void
    {
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*documentsubmissions*' => match ($how) {
                'timeout' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
                '503' => Http::response('', 503),
                '408' => Http::response('', 408),
                '429' => Http::response('', 429),
                'accepted' => Http::response(['submissionUid' => 'SUB1', 'acceptedDocuments' => [['uuid' => 'UID1', 'invoiceCodeNumber' => 'INV-0001']]]),
            },
        ]);
    }

    public static function ambiguousAnswers() : array
    {
        return ['timeout' => ['timeout'], '503' => ['503'], '408' => ['408']];
    }

    #[Test]
    #[DataProvider('ambiguousAnswers')]
    public function an_ambiguous_failure_stays_held_when_the_callers_transaction_rolls_back(string $how) : void
    {
        $this->answer($how);
        $order = Order::create();

        try {
            DB::transaction(fn () => $this->submit($order));
            $this->fail('Expected MyinvoisUnavailableException.');
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->assertFalse($this->lockIsFree($order));
        $this->assertSame($this->at(300), $this->row($order)->expires_at, 'held for lock_seconds, as the cache lock was');

        $this->travel(300)->seconds();
        $this->assertTrue($this->lockIsFree($order));
    }

    #[Test]
    public function rows_failing_to_save_after_acceptance_stay_held_when_the_transaction_rolls_back() : void
    {
        $this->answer('accepted');
        $order = Order::create();
        MyinvoisDocument::creating(fn () => throw new \RuntimeException('disk full'));

        try {
            DB::transaction(fn () => $this->submit($order));
            $this->fail('Expected RuntimeException.');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }

        $this->assertFalse($this->lockIsFree($order));
    }

    #[Test]
    public function the_mark_survives_an_inner_and_then_an_outer_rollback() : void
    {
        $this->answer('timeout');
        $order = Order::create();

        try {
            DB::transaction(fn () => DB::transaction(fn () => $this->submit($order)));
            $this->fail('Expected MyinvoisUnavailableException.');
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->assertFalse($this->lockIsFree($order));
    }

    #[Test]
    public function putting_the_mark_back_opens_no_transaction_of_its_own() : void
    {
        // a transaction begun and committed inside a rollback callback would run the commit
        // callbacks of work that is being rolled back
        $this->answer('timeout');
        $order = Order::create();
        DB::beginTransaction();
        $this->expectException(MyinvoisUnavailableException::class);

        try {
            $this->submit($order);
        }
        finally {
            $begun = 0;
            Event::listen(TransactionBeginning::class, function () use (&$begun) { $begun++; });
            DB::rollBack();

            $this->assertSame(0, $begun);
            $this->assertFalse($this->lockIsFree($order));
        }
    }

    #[Test]
    public function a_mark_taken_by_someone_else_right_after_the_rollback_is_left_to_them() : void
    {
        $this->answer('timeout');
        $order = Order::create();
        $other = null;
        DB::beginTransaction();
        // registered first, so it runs before the package puts its mark back
        DB::afterRollBack(function () use ($order, &$other) { $other = SubmissionLock::acquire([$order], false); });

        try {
            $this->submit($order);
        }
        catch (MyinvoisUnavailableException) {
        }

        DB::rollBack();

        $this->assertNotNull($other);
        $this->assertSame($other, $this->row($order)->owner);
    }

    #[Test]
    public function a_definite_failure_in_a_rolled_back_transaction_leaves_nothing_held() : void
    {
        $this->answer('429');
        $order = Order::create();

        try {
            DB::transaction(fn () => $this->submit($order));
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->assertTrue($this->lockIsFree($order));
    }

    // ---- a release that throws -----------------------------------------

    /** Make the statement that frees a mark fail on the connection. */
    protected function breakRelease(?string $connection = null) : void
    {
        DB::connection($connection)->beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'update "myinvois_submission_locks" set "released_at"')) {
                throw new \RuntimeException('release failed');
            }
        });
    }

    #[Test]
    public function a_release_that_throws_after_acceptance_still_returns_the_rows() : void
    {
        Exceptions::fake();
        $this->useSeparateLockConnection();
        $this->answer('accepted');
        $order = Order::create();
        $this->breakRelease('locks');

        $result = $this->myinvois()->forParents(['INV-0001' => $order])->submitDocuments([DocumentFixture::invoice()]);

        $this->assertCount(1, $result['myinvois_documents']);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'release failed');
        $this->assertNull($this->row($order, connection: 'locks')->released_at, 'left to lapse');
        $this->assertSame($this->at(300), $this->row($order, connection: 'locks')->expires_at);
    }

    #[Test]
    public function a_queued_job_still_announces_acceptance_when_the_release_throws() : void
    {
        Exceptions::fake();
        Event::fake([SubmissionAccepted::class, SubmissionFailed::class]);
        $this->useSeparateLockConnection();
        Queue::fake();
        $this->answer('accepted');
        Myinvois::queueSubmission([DocumentFixture::invoice()], ['INV-0001' => OrgOrder::create()]);
        $job = Queue::pushed(SubmitDocuments::class)->first();
        $job->withFakeQueueInteractions();
        $this->breakRelease('locks');

        $job->handle();

        Event::assertDispatched(SubmissionAccepted::class);
        Event::assertNotDispatched(SubmissionFailed::class);
    }

    #[Test]
    public function a_release_that_throws_inside_a_transaction_is_rethrown() : void
    {
        $order = Order::create();
        $owner = SubmissionLock::acquire([$order], false);
        $this->breakRelease();
        $this->assertGreaterThan(0, DB::transactionLevel());

        $this->expectExceptionMessage('release failed');

        SubmissionLock::release([$order], false, $owner);
    }

    // ---- a concurrency error while claiming ----------------------------

    protected function deadlockOnClaim(?string $connection = null) : void
    {
        DB::connection($connection)->beforeExecuting(function (string $query) {
            if (str_starts_with($query, 'insert into "myinvois_submission_locks"')) {
                throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });
    }

    #[Test]
    public function a_deadlock_inside_the_callers_transaction_is_not_turned_into_in_flight() : void
    {
        $order = Order::create();
        $this->deadlockOnClaim();
        $this->assertGreaterThan(0, DB::transactionLevel());

        $this->expectException(\PDOException::class);

        SubmissionLock::acquire([$order], false);
    }

    #[Test]
    public function a_deadlock_outside_a_transaction_is_in_flight_with_its_cause() : void
    {
        $this->useSeparateLockConnection();
        $order = Order::create();
        $this->deadlockOnClaim('locks');

        $e = $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));

        $this->assertStringContainsString('try again', $e->getMessage());
        $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
    }

    // ---- lock_connection ------------------------------------------------

    protected function useSeparateLockConnection() : void
    {
        $this->locksDatabase = tempnam(sys_get_temp_dir(), 'myinvois-locks');
        config()->set('database.connections.locks', ['driver' => 'sqlite', 'database' => $this->locksDatabase, 'prefix' => '']);
        $migration = require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php';
        DB::usingConnection('locks', fn () => $migration->up());
        config()->set('services.myinvois.lock_connection', 'locks');
    }

    #[Test]
    public function the_marks_can_live_on_their_own_connection() : void
    {
        $this->useSeparateLockConnection();
        $order = Order::create();

        $owner = SubmissionLock::acquire([$order], false);

        $this->assertSame($owner, $this->row($order, connection: 'locks')->owner);
        $this->assertNull($this->row($order));
        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));

        SubmissionLock::release([$order], false, $owner);
        $this->assertNotNull($this->row($order, connection: 'locks')->released_at);
    }

    #[Test]
    public function a_mark_on_its_own_connection_is_untouched_by_the_callers_rollback() : void
    {
        $this->useSeparateLockConnection();
        $this->answer('timeout');
        $order = Order::create();

        try {
            DB::transaction(fn () => $this->submit($order));
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->assertFalse($this->lockIsFree($order));
    }

    #[Test]
    public function the_package_runs_without_the_table_on_the_default_connection_when_marks_live_elsewhere() : void
    {
        $this->useSeparateLockConnection();
        Schema::drop('myinvois_submission_locks');
        $order = Order::create();

        SubmissionLock::acquire([$order], false);
        Cache::flush();

        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));
    }
}
