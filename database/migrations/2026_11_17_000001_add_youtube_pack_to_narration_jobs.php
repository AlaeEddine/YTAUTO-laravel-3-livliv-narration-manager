<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything an uploader (L4) needs to publish the video without guessing:
 * title/hook, description, tags, transcript and a ready-made thumbnail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('narration_jobs', function (Blueprint $table) {
            $table->string('youtube_title', 200)->nullable()->after('video_rendered_at');
            $table->text('youtube_description')->nullable()->after('youtube_title');
            $table->json('youtube_tags')->nullable()->after('youtube_description');
            $table->string('transcript_path', 500)->nullable()->after('youtube_tags');
            $table->string('transcript_txt_path', 500)->nullable()->after('transcript_path');
            $table->string('thumbnail_path', 500)->nullable()->after('transcript_txt_path');
            $table->timestamp('youtube_generated_at')->nullable()->after('thumbnail_path');
        });
    }

    public function down(): void
    {
        Schema::table('narration_jobs', function (Blueprint $table) {
            $table->dropColumn([
                'youtube_title',
                'youtube_description',
                'youtube_tags',
                'transcript_path',
                'transcript_txt_path',
                'thumbnail_path',
                'youtube_generated_at',
            ]);
        });
    }
};
