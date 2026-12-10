<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\Myinvois;
use Jiannius\Myinvois\MyinvoisServiceProvider;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The row locks behind SubmissionLock on a real MySQL 8 server. Skipped unless
 * DB_CONNECTION=mysql; run by hand against an EMPTY throwaway database:
 *
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=<throwaway> DB_USERNAME=root DB_PASSWORD= \
 *       vendor/bin/phpunit --group mysql
 *
 * It creates the lock table and drops it again, and refuses a database that already has one.
 * The user needs to read performance_schema.data_locks.
 */
#[Group('mysql')]
class MySqlSubmissionLockTest extends Orchestra
{
    protected bool $created = false;

    protected function getPackageProviders($app) : array
    {
        return [MyinvoisServiceProvider::class];
    }

    protected function defineEnvironment($app) : void
    {
        if (getenv('DB_CONNECTION') !== 'mysql') return;

        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql_other', $app['config']->get('database.connections.mysql'));
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp() : void
    {
        parent::setUp();

        if (getenv('DB_CONNECTION') !== 'mysql') $this->markTestSkipped('Needs DB_CONNECTION=mysql.');

        if (! getenv('DB_DATABASE') || Schema::hasTable('myinvois_submission_locks')) {
            $this->fail('Point DB_DATABASE at an empty throwaway database (drop myinvois_submission_locks left by a killed run).');
        }

        (require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php')->up();
        $this->created = true;
        SubmissionLock::forgetDurable();
    }

    protected function tearDown() : void
    {
        if ($this->created) {
            DB::purge('mysql_other');

            while (DB::transactionLevel() > 0) DB::rollBack();

            Schema::drop('myinvois_submission_locks');
            SubmissionLock::forgetDurable();
        }

        parent::tearDown();
    }

    protected function order(string $id) : Order
    {
        return (new Order)->forceFill(['id' => $id]);
    }

    /** Rows around the ones under test, so a gap lock would have a gap to take. */
    protected function seedRows(string ...$ids) : void
    {
        foreach ($ids as $id) {
            $order = $this->order($id);
            SubmissionLock::release([$order], false, SubmissionLock::acquire([$order], false));
        }
    }

    /** Lock modes on the table's index records, as another session sees them. */
    protected function recordLocks() : array
    {
        return collect(DB::connection('mysql_other')->select(
            "select lock_mode as mode from performance_schema.data_locks
             where object_schema = ? and object_name = 'myinvois_submission_locks' and lock_type = 'RECORD'",
            [getenv('DB_DATABASE')],
        ))->pluck('mode')->unique()->values()->all();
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

    protected function otherSession(string $first, string $second = '', string $expiresAt = '', bool $sent = false) : array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/../Fixtures/mysql_hold_row.php', $first, $second, $expiresAt, $sent ? '1' : ''],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        $this->assertSame("locked\n", fgets($pipes[1]));

        return [$process, $pipes[1]];
    }

    protected function finish(array $session) : string
    {
        [$process, $out] = $session;
        $result = trim(stream_get_contents($out));
        fclose($out);
        proc_close($process);

        return $result;
    }

    // ---- a caller whose transaction holds an old snapshot ----------------

    /** What another process wrote on its own connection: a whole send, claim to release. */
    protected function otherSend(Order $order) : void
    {
        config()->set('services.myinvois.lock_connection', 'mysql_other');
        SubmissionLock::release([$order], false, SubmissionLock::acquire([$order], false));
        config()->set('services.myinvois.lock_connection', null);
    }

    protected function beginWithSnapshot() : void
    {
        DB::beginTransaction();
        DB::table('myinvois_submission_locks')->count();
    }

    public static function priorRows() : array
    {
        return ['first ever claim' => [false], 'existing row' => [true]];
    }

    #[Test]
    #[DataProvider('priorRows')]
    public function a_claim_that_waited_out_another_send_refuses_a_stale_snapshot(bool $existing) : void
    {
        if ($existing) {
            $this->seedRows('a');
            // so the other send's claimed_at / released_at are not the seeded second
            sleep(1);
        }

        $this->beginWithSnapshot();
        // the other session holds the row X-locked through its send, then commits it released
        $session = $this->otherSession('a', sent: true);
        $started = microtime(true);

        $e = $this->expectInFlight(fn () => SubmissionLock::acquire([$this->order('a')], false));

        $this->assertGreaterThan(0.5, microtime(true) - $started, 'it waited for the other session');
        $this->assertSame([['type' => Order::class, 'id' => 'a']], $e->getParentReferences());
        $this->assertSame('ok', $this->finish($session));
        DB::rollBack();

        // a new transaction sees that send, so assertSubmittable() can judge it
        SubmissionLock::release([$this->order('a')], false, SubmissionLock::acquire([$this->order('a')], false));
    }

    #[Test]
    #[DataProvider('priorRows')]
    public function a_send_finished_since_the_snapshot_refuses_claim_and_ensure(bool $existing) : void
    {
        $order = $this->order('a');

        if ($existing) {
            $this->seedRows('a');
            sleep(1);
        }

        $this->beginWithSnapshot();
        $this->otherSend($order);

        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));
        $this->expectInFlight(fn () => SubmissionLock::ensure([$order], false, 'job-owner'));
    }

    #[Test]
    public function one_transaction_may_claim_the_same_parent_again() : void
    {
        $this->seedRows('m');
        $this->beginWithSnapshot();
        $parents = [$this->order('c'), $this->order('m')];

        $owner = SubmissionLock::acquire($parents, false);
        SubmissionLock::ensure($parents, false, $owner);
        SubmissionLock::release($parents, false, $owner);

        SubmissionLock::ensure($parents, false, $owner);
        SubmissionLock::release($parents, false, $owner);

        $next = SubmissionLock::acquire($parents, false);
        SubmissionLock::release($parents, false, $next);

        $this->assertNotSame($owner, $next);
    }

    #[Test]
    public function a_visibly_held_parent_is_refused_without_taking_any_lock() : void
    {
        $this->seedRows('a', 'b');
        config()->set('services.myinvois.lock_connection', 'mysql_other');
        SubmissionLock::acquire([$this->order('b')], false);
        config()->set('services.myinvois.lock_connection', null);

        DB::beginTransaction();
        $this->expectInFlight(fn () => SubmissionLock::acquire([$this->order('a'), $this->order('b')], false));

        $this->assertSame([], $this->recordLocks());
    }

    #[Test]
    public function the_lock_view_does_show_a_gap_lock() : void
    {
        // the control for the test below: a locking read of a missing key takes one
        $this->seedRows('a', 'm', 'z');

        DB::beginTransaction();
        DB::table('myinvois_submission_locks')
            ->where('parent_type', Order::class)->where('parent_id', 'c')->where('is_preprod', false)
            ->lockForUpdate()->get();

        $this->assertStringContainsString('GAP', implode(' ', $this->recordLocks()));
    }

    #[Test]
    public function claim_ensure_and_release_take_record_locks_only() : void
    {
        $this->seedRows('a', 'm', 'z');
        $new = $this->order('c');
        $existing = $this->order('m');
        $only = ['X,REC_NOT_GAP'];

        DB::beginTransaction();

        $owner = SubmissionLock::acquire([$existing, $new], false);
        $this->assertSame($only, $this->recordLocks(), 'claim');

        SubmissionLock::ensure([$existing, $new], false, $owner);
        $this->assertSame($only, $this->recordLocks(), 'ensure of held rows');

        SubmissionLock::ensure([$this->order('p')], false, $owner);
        $this->assertSame($only, $this->recordLocks(), 'ensure of a new row');

        SubmissionLock::release([$existing, $new], false, $owner);
        $this->assertSame($only, $this->recordLocks(), 'release');

        SubmissionLock::release([$this->order('r')], false, $owner);
        $this->assertSame($only, $this->recordLocks(), 'release of a parent never claimed');
    }

    #[Test]
    public function shorten_and_the_job_s_read_take_no_gap_locks() : void
    {
        $this->seedRows('a', 'm', 'z');
        $parents = [$this->order('c'), $this->order('m')];

        DB::beginTransaction();

        $owner = SubmissionLock::acquire($parents, false, 4000);
        SubmissionLock::shorten($parents, false, $owner);
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'shorten');
        SubmissionLock::shorten([$this->order('p')], false, $owner);
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'shorten of a parent never claimed');

        SubmissionLock::release($parents, false, $owner, SubmissionLock::ACCEPTED);
        DB::commit();

        DB::beginTransaction();
        $this->assertSame([null, 'accepted'], array_values(array_map(
            fn ($row) => $row?->outcome,
            SubmissionLock::marks([$this->order('d'), $this->order('m')], false),
        )));
        $this->assertSame([], $this->recordLocks(), 'a plain read locks nothing');
    }

    #[Test]
    public function a_shortened_mark_keeps_its_other_columns_and_is_never_lengthened() : void
    {
        $order = $this->order('a');
        $owner = SubmissionLock::acquire([$order], false, 4000);

        SubmissionLock::shorten([$order], false, $owner);
        $first = SubmissionLock::marks([$order], false)[SubmissionLock::key($order, false)];
        sleep(1);
        SubmissionLock::shorten([$order], false, $owner);
        $second = SubmissionLock::marks([$order], false)[SubmissionLock::key($order, false)];

        $this->assertSame($first->expires_at, $second->expires_at, 'shortened once is not moved later');
        $this->assertSame('ambiguous', $second->outcome);
        $this->assertSame($owner, $second->owner);
        $this->assertNull($second->released_at);
    }

    #[Test]
    public function a_competing_claim_waits_for_the_other_session_and_then_refuses() : void
    {
        $this->seedRows('a');
        $session = $this->otherSession('a', expiresAt: now()->addMinutes(5)->format('Y-m-d H:i:s'));
        $started = microtime(true);

        $e = $this->expectInFlight(fn () => SubmissionLock::acquire([$this->order('a')], false));

        $this->assertGreaterThan(0.5, microtime(true) - $started, 'it waited for the other session');
        $this->assertStringContainsString('already being submitted', $e->getMessage());
        $this->assertSame('ok', $this->finish($session));
    }

    #[Test]
    public function multi_parent_claims_in_opposite_input_order_do_not_deadlock() : void
    {
        $this->seedRows('a', 'b');

        foreach ([['a', 'b'], ['b', 'a']] as $input) {
            // the other session takes a, pauses, then wants b: a claim that took b first would deadlock
            $session = $this->otherSession('a', 'b');
            $parents = array_map(fn ($id) => $this->order($id), $input);

            $owner = SubmissionLock::acquire($parents, false);

            $this->assertSame('ok', $this->finish($session), implode(',', $input));
            SubmissionLock::release($parents, false, $owner);
        }
    }

    #[Test]
    public function a_lock_wait_timeout_is_in_flight_and_leaves_nothing_half_taken() : void
    {
        $this->seedRows('a', 'b');
        $free = $this->order('a');
        $busy = $this->order('b');
        DB::statement('set session innodb_lock_wait_timeout = 1');

        $other = DB::connection('mysql_other');
        $other->beginTransaction();
        $other->table('myinvois_submission_locks')
            ->where('parent_type', Order::class)->where('parent_id', 'b')->where('is_preprod', false)
            ->lockForUpdate()->get();

        $e = $this->expectInFlight(fn () => SubmissionLock::acquire([$free, $busy], false));
        $this->assertSame([['type' => Order::class, 'id' => 'b']], $e->getParentReferences());
        $this->assertStringContainsString('try again', $e->getMessage());

        $this->expectInFlight(fn () => SubmissionLock::ensure([$free, $busy], false, 'job-owner'));

        // inside a caller's transaction the original error reaches the caller (on a deadlock
        // MySQL has already dropped its earlier writes). A lock-wait timeout undoes only its
        // own statement, so a caller that carries on and commits must find nothing taken
        DB::beginTransaction();

        try {
            SubmissionLock::acquire([$free, $busy], false);
            $this->fail('Expected the database error.');
        }
        catch (\PDOException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }

        DB::commit();

        $other->rollBack();

        SubmissionLock::release([$free], false, SubmissionLock::acquire([$free], false));
    }

    // ---- the guard around an edit, and the hand unlock -------------------

    /** Claim on another connection, so it is committed whatever this one's transaction does. */
    protected function claimElsewhere(Order $order) : string
    {
        config()->set('services.myinvois.lock_connection', 'mysql_other');
        $owner = SubmissionLock::acquire([$order], false);
        config()->set('services.myinvois.lock_connection', null);

        return $owner;
    }

    #[Test]
    public function held_inside_a_transaction_takes_record_locks_only() : void
    {
        $this->seedRows('a', 'm', 'z');

        DB::beginTransaction();

        $this->assertFalse(Myinvois::submissionHeld($this->order('m'), false));
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'existing row');

        $this->assertFalse(Myinvois::submissionHeld($this->order('c'), false));
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'new row');
    }

    #[Test]
    public function a_visibly_held_parent_reads_as_held_without_a_lock() : void
    {
        $this->seedRows('a', 'b');
        $this->claimElsewhere($this->order('b'));

        DB::beginTransaction();

        $this->assertTrue(Myinvois::submissionHeld([$this->order('a'), $this->order('b')], false));
        $this->assertSame([], $this->recordLocks());
    }

    #[Test]
    #[DataProvider('priorRows')]
    public function a_claim_waits_for_a_guard_s_transaction_and_is_refused_when_it_outlasts_it(bool $existing) : void
    {
        if ($existing) $this->seedRows('a');

        $order = $this->order('a');
        DB::connection('mysql_other')->statement('set session innodb_lock_wait_timeout = 1');
        DB::beginTransaction();
        $this->assertFalse(Myinvois::submissionHeld($order, false));

        $started = microtime(true);
        $e = $this->expectInFlight(fn () => $this->claimElsewhere($order));

        $this->assertGreaterThan(0.9, microtime(true) - $started, 'it waited for the guard');
        $this->assertStringContainsString('try again', $e->getMessage());

        DB::commit();
        $this->assertNotEmpty($this->claimElsewhere($order));
    }

    #[Test]
    #[DataProvider('priorRows')]
    public function a_send_finished_since_the_snapshot_reads_as_held(bool $existing) : void
    {
        $order = $this->order('a');

        if ($existing) {
            $this->seedRows('a');
            sleep(1);
        }

        $this->beginWithSnapshot();
        $this->otherSend($order);

        $this->assertTrue(Myinvois::submissionHeld($order, false));
        DB::rollBack();

        $this->beginWithSnapshot();
        $this->assertFalse(Myinvois::submissionHeld($order, false), 'nothing happened since this one');
    }

    #[Test]
    public function the_hand_unlock_and_queueing_under_a_claim_take_no_gap_locks() : void
    {
        $this->seedRows('a', 'm', 'z');
        $owner = SubmissionLock::acquire([$this->order('m')], false);

        DB::beginTransaction();

        SubmissionLock::keep([$this->order('m')], false, $owner, 4000);
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'keep');
        $this->expectInFlight(fn () => SubmissionLock::keep([$this->order('c')], false, $owner, 4000));
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'keep of a parent never claimed');
        $e = $this->expectInFlight(fn () => SubmissionLock::keep([$this->order('m')], false, $owner, 4000));
        $this->assertStringContainsString('already queued', $e->getMessage());
        SubmissionLock::unqueue($owner, false);
        SubmissionLock::keep([$this->order('m')], false, $owner, 4000);
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'the claim row: refused, undone and set again');

        $this->assertTrue(Myinvois::releaseSubmissionLock($this->order('m'), false, ['user_id' => 7]));
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'release of a held row');
        $this->assertFalse(Myinvois::releaseSubmissionLock($this->order('p'), false));
        $this->assertSame(['X,REC_NOT_GAP'], $this->recordLocks(), 'release of a parent never claimed');

        DB::commit();

        $meta = json_decode(DB::table('myinvois_submission_locks')->where('parent_id', 'm')->value('meta'), true);
        $this->assertSame(7, $meta['user_id']);
        $this->assertArrayHasKey('released_at', $meta);
    }

    #[Test]
    public function a_released_mark_is_refused_by_ensure_without_a_retry() : void
    {
        $order = $this->order('gone');
        $owner = SubmissionLock::acquire([$order], false);
        SubmissionLock::release([$order], false, $owner, SubmissionLock::RELEASED);

        $e = $this->expectInFlight(fn () => SubmissionLock::ensure([$order], false, $owner));

        $this->assertStringContainsString('released', $e->getMessage());
        $this->assertSame('released', DB::table('myinvois_submission_locks')->where('parent_id', 'gone')->value('outcome'));
    }

    #[Test]
    public function a_mark_kept_through_a_rollback_is_put_back() : void
    {
        $order = $this->order('new');

        DB::beginTransaction();
        $owner = SubmissionLock::acquire([$order], false);
        SubmissionLock::holdThroughRollback([$order], false, $owner);
        DB::rollBack();

        $this->assertSame($owner, DB::table('myinvois_submission_locks')->where('parent_id', 'new')->value('owner'));
        $this->expectInFlight(fn () => SubmissionLock::acquire([$order], false));
    }
}
