<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('narration_jobs', function (Blueprint $table) {
            $table->string('avatar', 191)->nullable()->after('voice');
            $table->json('meta')->nullable()->after('avatar');

            $table->string('video_status', 16)->default('none')->after('bytes');
            $table->string('video_path')->nullable()->after('video_status');
            $table->string('video_mime', 64)->nullable()->after('video_path');
            $table->unsignedBigInteger('video_bytes')->nullable()->after('video_mime');
            $table->text('video_error')->nullable()->after('video_bytes');
            $table->timestamp('video_rendered_at')->nullable()->after('video_error');
        });
    }

    public function down(): void
    {
        Schema::table('narration_jobs', function (Blueprint $table) {
            $table->dropColumn([
                'avatar',
                'meta',
                'video_status',
                'video_path',
                'video_mime',
                'video_bytes',
                'video_error',
                'video_rendered_at',
            ]);
        });
    }
};
