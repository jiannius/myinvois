<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The durable submission lock: one row per parent and environment, held while
     * released_at is null and expires_at is in the future, and never deleted.
     *
     * The natural primary key is deliberate: on MySQL an upsert that hits a duplicate
     * primary key takes a record lock, on a duplicate secondary unique key a gap lock too.
     */
    public function up(): void
    {
        if (Schema::hasTable('myinvois_submission_locks')) return;

        Schema::create('myinvois_submission_locks', function (Blueprint $table) {
            $table->string('parent_type');
            $table->string('parent_id');
            $table->boolean('is_preprod')->default(false);
            $table->string('owner')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('outcome')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->primary(['parent_type', 'parent_id', 'is_preprod'], 'myinvois_submission_locks_primary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('myinvois_submission_locks');
    }
};
