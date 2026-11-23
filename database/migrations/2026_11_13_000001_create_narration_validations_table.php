<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App-owned table for validation results. YOUR existing narration table is
 * never created or altered here - only read. (An optional write-back of the
 * validation status onto your table is performed at runtime and guarded by
 * Schema::hasColumn(); see config/narration.php.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('narration_validations', function (Blueprint $table) {
            $table->id();
            $table->string('narration_table', 191)->nullable();
            $table->string('narration_key', 191)->nullable()->index();
            $table->string('title_snapshot', 500)->nullable();
            $table->longText('text_snapshot')->nullable();
            $table->string('avatar_id', 64)->nullable();
            $table->string('voice', 191)->nullable();
            $table->string('tts_endpoint', 32)->nullable();
            $table->string('audio_path', 512)->nullable();
            $table->string('status', 32)->default('generated')->index();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('narration_validations');
    }
};
