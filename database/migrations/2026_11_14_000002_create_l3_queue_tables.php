<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L3-owned queue tables. The shared MySQL database also holds the
 * collector's queue tables, so every app must use its own names - a
 * worker can then never consume another application's jobs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $jobs = (string) config('queue.connections.database.table', 'l3_jobs');
        $batches = (string) config('queue.batching.table', 'l3_job_batches');
        $failed = (string) config('queue.failed.table', 'l3_failed_jobs');

        Schema::create($jobs, function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at')->index();
            $table->unsignedInteger('created_at');
        });

        Schema::create($batches, function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create($failed, function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('queue.connections.database.table', 'l3_jobs'));
        Schema::dropIfExists((string) config('queue.batching.table', 'l3_job_batches'));
        Schema::dropIfExists((string) config('queue.failed.table', 'l3_failed_jobs'));
    }
};
