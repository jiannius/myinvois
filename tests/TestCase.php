<?php

namespace Jiannius\Myinvois\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Jiannius\Myinvois\Exceptions\MyinvoisInFlightException;
use Jiannius\Myinvois\MyinvoisServiceProvider;
use Jiannius\Myinvois\Support\SubmissionLock;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * Whether nobody holds the parent's submission lock, whichever store backs it. It claims
     * and releases at once, so it needs no knowledge of that store.
     */
    protected function lockIsFree(Model $parent, bool $preprod = false) : bool
    {
        try {
            $owner = SubmissionLock::acquire([$parent], $preprod);
        }
        catch (MyinvoisInFlightException) {
            return false;
        }

        SubmissionLock::release([$parent], $preprod, $owner);

        return true;
    }

    protected function getPackageProviders($app) : array
    {
        return [MyinvoisServiceProvider::class];
    }

    protected function defineEnvironment($app) : void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        // array cache keeps the Carbon `expired_at` object intact for token caching
        $app['config']->set('cache.default', 'array');
    }

    /**
     * Create the supporting `orders` table used as a polymorphic parent in
     * the trait / observer tests. The package's own migration is registered
     * by the service provider and runs automatically under RefreshDatabase.
     */
    protected function defineDatabaseMigrations() : void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('myinvois_status')->nullable();
            $table->string('myinvois_preprod_status')->nullable();
            $table->timestamps();
        });
    }
}
