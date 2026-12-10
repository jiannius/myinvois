<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\MyinvoisServiceProvider;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use Orchestra\Testbench\TestCase as Orchestra;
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
            return $e;
        }

        $this->fail('Expected MyinvoisInFlightException.');
    }

    protected function otherSession(string $first, string $second = '', string $expiresAt = '') : array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/../Fixtures/mysql_hold_row.php', $first, $second, $expiresAt],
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

        // inside a caller's transaction MySQL undoes only the timed-out statement, and the
        // caller may carry on and commit
        DB::beginTransaction();
        $this->expectInFlight(fn () => SubmissionLock::acquire([$free, $busy], false));
        DB::commit();

        $other->rollBack();

        SubmissionLock::release([$free], false, SubmissionLock::acquire([$free], false));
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
