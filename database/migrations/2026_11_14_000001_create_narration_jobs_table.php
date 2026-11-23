<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Narration jobs submitted by other services (e.g. the Laravel 2
 * orchestrator) through the machine API. The local TTS engines
 * (Realistic-Air FR / Habibi MAR AR) run on CPU and can take minutes, so
 * every submission is queued and polled, never held open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('narration_jobs', function (Blueprint $table) {
            $table->id();

            // Idempotency: the caller's stable reference (e.g. "job_offers_published#12").
            $table->string('source_ref', 191)->nullable()->unique();

            $table->string('title', 300)->nullable();
            $table->longText('text');
            $table->string('language', 20)->default('fr-FR');
            $table->string('voice', 191)->nullable();

            // queued | processing | completed | failed
            $table->string('status', 20)->default('queued');
            $table->text('error')->nullable();

            $table->string('audio_path', 500)->nullable();
            $table->string('audio_mime', 100)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('endpoint', 30)->nullable();

            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();

            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('narration_jobs');
    }
};
