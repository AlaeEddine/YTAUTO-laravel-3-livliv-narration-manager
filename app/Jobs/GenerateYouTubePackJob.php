<?php

namespace App\Jobs;

use App\Models\NarrationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Builds (or repairs) the YouTube pack of one narration job: hook title,
 * tags, description, transcripts and thumbnail.
 *
 * The L3 worker runs with --tries=1, so a failed attempt never retries by
 * itself: this job re-dispatches a fresh instance (up to MAX_ATTEMPTS)
 * instead. A pack left empty matters more than a failed render: the L4
 * discovery SQL only picks narration jobs that already carry a title.
 */
class GenerateYouTubePackJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const MAX_ATTEMPTS = 3;

    // Ollama hook (60 s) + thumbnail Chromium (up to 120 s) + transcripts.
    public int $timeout = 600;

    public function __construct(
        public readonly int $narrationJobId,
        public readonly int $attemptNo = 1,
    ) {}

    public function handle(): void
    {
        $job = NarrationJob::find($this->narrationJobId);

        if ($job === null) {
            return;
        }

        // Idempotent: a pack already generated (previous attempt, dashboard
        // retry or POST /api/youtube/{id}) is never rebuilt over a good one.
        if ($job->youtube_generated_at !== null) {
            return;
        }

        try {
            app(\App\Services\YouTubePack::class)->generate($job);
        } catch (\Throwable $e) {
            // Keep the reason on the job for the dashboard, then retry with
            // a fresh instance (the worker itself runs with --tries=1).
            $meta = is_array($job->meta) ? $job->meta : [];
            $meta['youtube_pack_error'] = mb_substr($e->getMessage(), 0, 500);
            $job->forceFill(['meta' => $meta])->save();

            if ($this->attemptNo < self::MAX_ATTEMPTS) {
                self::dispatch($this->narrationJobId, $this->attemptNo + 1)
                    ->delay(now()->addMinutes(2));
            }
        }
    }
}
