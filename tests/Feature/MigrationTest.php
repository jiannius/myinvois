<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class MigrationTest extends TestCase
{
    #[Test]
    public function it_creates_the_myinvois_documents_table() : void
    {
        $this->assertTrue(Schema::hasTable('myinvois_documents'));
    }

    #[Test]
    public function the_table_has_the_expected_columns() : void
    {
        $this->assertTrue(Schema::hasColumns('myinvois_documents', [
            'id',
            'document_uuid',
            'submission_uid',
            'document_number',
            'consolidate_number',
            'status',
            'request',
            'response',
            'is_preprod',
            'parent_type',
            'parent_id',
            'created_at',
            'updated_at',
        ]));
    }

    #[Test]
    public function submit_attempts_have_a_meta_column() : void
    {
        $this->assertTrue(Schema::hasColumn('myinvois_submit_attempts', 'meta'));
    }

    #[Test]
    public function the_submission_locks_table_has_the_expected_columns() : void
    {
        $this->assertTrue(Schema::hasColumns('myinvois_submission_locks', [
            'parent_type',
            'parent_id',
            'is_preprod',
            'owner',
            'claimed_at',
            'expires_at',
            'released_at',
            'outcome',
            'meta',
            'created_at',
            'updated_at',
        ]));
    }

    #[Test]
    public function a_submission_lock_is_keyed_by_parent_and_environment() : void
    {
        $primary = collect(Schema::getIndexes('myinvois_submission_locks'))->firstWhere('primary', true);

        $this->assertSame(['parent_type', 'parent_id', 'is_preprod'], $primary['columns'] ?? null);
    }

    #[Test]
    public function the_submission_locks_migration_runs_twice_without_failing() : void
    {
        $migration = require __DIR__.'/../../database/migrations/myinvois_005_myinvois_submission_locks.php';

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasTable('myinvois_submission_locks'));
    }
}
