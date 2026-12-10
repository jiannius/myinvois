<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Jiannius\Myinvois\Support\SubmissionLock;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use PHPUnit\Framework\Attributes\Test;

/**
 * A host that has not run migration 005: every test of ParentLinkAndLockTest again, on the
 * cache lock.
 */
class CacheFallbackLockTest extends ParentLinkAndLockTest
{
    protected function setUp() : void
    {
        parent::setUp();

        // rolled back with the test's transaction
        Schema::drop('myinvois_submission_locks');
        SubmissionLock::forgetDurable();
    }

    protected function tearDown() : void
    {
        SubmissionLock::forgetDurable();

        parent::tearDown();
    }

    #[Test]
    public function without_the_table_the_lock_is_the_cache_lock_and_says_so_once() : void
    {
        Log::spy();
        $order = Order::create();

        $owner = SubmissionLock::acquire([$order], false);
        SubmissionLock::ensure([$order], false, $owner);

        $this->assertFalse(SubmissionLock::durable());
        $this->assertFalse(Cache::lock(SubmissionLock::key($order, false), 5)->get());

        SubmissionLock::release([$order], false, $owner);

        $this->assertTrue(Cache::lock(SubmissionLock::key($order, false), 5)->get());
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function without_the_table_a_claim_can_still_ask_for_its_own_lifetime() : void
    {
        $order = Order::create();
        SubmissionLock::acquire([$order], false, 4000);

        $this->travel(3999)->seconds();
        $this->assertFalse($this->lockIsFree($order));

        $this->travel(2)->seconds();
        $this->assertTrue($this->lockIsFree($order));
    }
}
