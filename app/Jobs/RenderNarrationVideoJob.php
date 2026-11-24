<?php

namespace App\Jobs;

use App\Models\NarrationJob;
use App\Services\VideoRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Captures the Livliv scene in headless Chromium and encodes it to MP4.
 * Video is best-effort: a failure still completes the narration job so
 * the upstream pipeline can consume the audio.
 */
class RenderNarrationVideoJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    // Must exceed config('video.timeout_seconds'): raising the renderer cap
    // to 7200 s without this job timeout just moves the cut to the worker.
    public int $timeout = 9000;

    // A failed video used to stay VIDEO_FAILED forever: L3 considered the
    // narration complete, L4 requires VIDEO_COMPLETED, so that language
    // silently disappeared from the daily uploads. Retry a few times.
    private const MAX_RENDER_ATTEMPTS = 3;

    public function __construct(
        public readonly int $narrationJobId,
    ) {}

    public function handle(VideoRenderer $renderer): void
    {
        $job = NarrationJob::find($this->narrationJobId);

        if ($job === null || $job->audio_path === null || $job->audio_path === '') {
            return;
        }

        // Un rendu déjà validé par la QA ne doit jamais être rejoué : un job
        // resté dans la file après un worker tué écraserait une vidéo conforme
        // et republierait un pack déjà livré à L4.
        if ($job->video_status === NarrationJob::VIDEO_COMPLETED
            && $job->video_path !== null
            && $job->video_path !== ''
            && Storage::disk('public')->exists($job->video_path)) {
            return;
        }

        // Un rendu rejeté pour ressemblance avec une vidéo déjà produite est
        // DÉFINITIF : le script et le plan créatif sont les mêmes, un 3e
        // essai donnera le même résultat ~98 % et mobilise le worker L3
        // pendant ~2 h pour rien (alors que les jobs suivants attendent).
        // Même garde-fou quand la limite de tentatives est atteinte : les
        // retries déjà en file sont ignorés sans toucher à la base à la main.
        if ($job->video_status === NarrationJob::VIDEO_FAILED && $this->isTerminalFailure($job)) {
            Log::info('Rendu ignoré : échec définitif (retry inutile)', [
                'narration_job_id' => $job->id,
                'error' => $job->video_error,
            ]);

            return;
        }

        $job->forceFill([
            'video_status' => NarrationJob::VIDEO_RENDERING,
            'video_error' => null,
        ])->save();

        try {
            if (! $renderer->isAvailable()) {
                throw new \RuntimeException(
                    'Renderer not installed: run `npm install` in '.config('video.renderer_path')
                );
            }

            $output = Storage::disk('public')->path(
                'video/narration_job_'.$job->id.'_'.now()->format('Ymd_His').'.mp4'
            );

            if (! is_dir(dirname($output))) {
                mkdir(dirname($output), 0777, true);
            }

            // Art direction comes from the local Qwen model, validated by
            // Laravel and cached; a failure falls back to a deterministic
            // plan so the video never depends on the LLM being up.
            $meta = is_array($job->meta) ? $job->meta : [];

            if (! is_array($meta['creative_plan'] ?? null)) {
                $meta['creative_plan'] = app(\App\Services\CreativeDirector::class)->plan(
                    (string) ($meta['title'] ?? $job->title ?? ''),
                    (string) $job->text,
                    $meta,
                    (string) $job->language
                );
                $job->forceFill(['meta' => $meta])->save();
            }

            // One local Logo Studio call per company: the render page reads
            // the stored SVG and animates it in the intro, so a missing
            // mark no longer degrades to a plain monogram forever.
            $company = trim((string) ($meta['company'] ?? ''));
            if ($company !== '') {
                try {
                    app(\App\Services\BrandAssets::class)->ensureLogo(
                        $company,
                        trim($company.' '.(string) ($meta['contract_type'] ?? '').' Maroc'),
                        trim((string) ($meta['offer_url'] ?? $meta['website'] ?? '')) ?: null
                    );
                } catch (\Throwable) {
                    // The scene falls back to the monogram.
                }
            }

            $signedUrl = URL::temporarySignedRoute(
                'render.page',
                now()->addMinutes(60),
                ['job' => $job->id]
            );

            $audioPath = Storage::disk('public')->path($job->audio_path);

            $result = $renderer->render($job->id, $signedUrl, $output, $audioPath, [], $job);
            $relative = 'video/'.basename($output);

            // Sound design: the scene writes a timeline sidecar with its own
            // beats, so music and cues land on the CTA instead of being guessed.
            $finalVideo = $output;

            try {
                $timeline = $this->timeline($output);
                $sound = app(\App\Services\SoundDesign::class);
                $withAudio = preg_replace('/\.mp4$/i', '', $output).'_sound.mp4';
                $duration = (float) ($timeline['total_duration'] ?? $timeline['duration'] ?? 0);

                if ($sound->mix(
                    $output,
                    $audioPath,
                    $withAudio,
                    $sound->defaultCues(
                        $duration > 0 ? $duration : 30.0,
                        isset($timeline['cta_start']) ? (float) $timeline['cta_start'] : null
                    )
                )) {
                    $finalVideo = $withAudio;
                    $relative = 'video/'.basename($withAudio);
                    $result['bytes'] = filesize($withAudio) ?: $result['bytes'];
                }
            } catch (\Throwable $e) {
                // A failed mix must not lose the picture: keep the silent bed.
            }

            // Blocking QA: a render is only "done" when the file itself passes.
            $qa = app(\App\Services\RenderQa::class)->check($finalVideo, [
                'width' => (int) config('video.width', 1920),
                'height' => (int) config('video.height', 1080),
                'fps' => (float) config('video.fps', 60),
                'audio' => true,
                // Le renderer peut produire jusqu'à VIDEO_TIMEOUT (7200 s) :
                // le gate QA ne doit pas rejeter une vidéo valide à 900 s.
                'min_duration' => 1.0,
                'max_duration' => (float) config('video.timeout_seconds', 7200),
            ], $job->id);

            app(\App\Services\MotionLibrary::class)->writeIndex();

            if ($qa['passed']) {
                unset($meta['render_attempts']);
            }

            $job->forceFill([
                'status' => NarrationJob::STATUS_COMPLETED,
                'audio_path' => $job->audio_path,
                'video_status' => $qa['passed'] ? NarrationJob::VIDEO_COMPLETED : NarrationJob::VIDEO_FAILED,
                'video_path' => $relative,
                'video_mime' => 'video/mp4',
                'video_bytes' => $result['bytes'],
                'video_error' => $qa['passed'] ? null : 'QA: '.implode(' | ', array_map(
                    static fn ($check) => $check['ok'] ? '' : $check['detail'],
                    array_filter($qa['checks'], static fn ($check) => ! $check['ok'])
                )),
                'video_rendered_at' => now(),
                'completed_at' => now(),
                'failed_at' => null,
                'error' => null,
                'meta' => $meta,
            ])->save();

            if (! $qa['passed']) {
                $this->scheduleRenderRetry($job);
            }

            $this->buildPack($job);
        } catch (\Throwable $e) {
            // Audio is still a valid deliverable: report the video problem
            // on the job but let the narration complete.
            $job->forceFill([
                'status' => NarrationJob::STATUS_COMPLETED,
                'video_status' => NarrationJob::VIDEO_FAILED,
                'video_error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
                'failed_at' => null,
            ])->save();

            $this->scheduleRenderRetry($job);

            $this->buildPack($job);
        }
    }

    /**
     * Publishing pack for the L4 uploader (hook title with FOMO, tags,
     * description, transcripts, thumbnail), built AFTER the final video
     * exists: SRT timings come from the real timeline, the thumbnail shows
     * the final frame. Best-effort: a failure is recorded on the job and a
     * repair pass is queued (a pack left empty would make this job
     * invisible to the L4 discovery SQL forever).
     */
    private function buildPack(NarrationJob $job): void
    {
        try {
            app(\App\Services\YouTubePack::class)->generate($job->fresh());
        } catch (\Throwable $e) {
            $fresh = $job->fresh();

            if ($fresh === null) {
                return;
            }

            $meta = is_array($fresh->meta) ? $fresh->meta : [];
            $meta['youtube_pack_error'] = mb_substr($e->getMessage(), 0, 500);
            $fresh->forceFill(['meta' => $meta])->save();

            GenerateYouTubePackJob::dispatch($job->id);
        }
    }

    /**
     * Timeline sidecar written by the renderer next to the MP4.
     *
     * @return array<string,mixed>
     */
    private function timeline(string $video): array
    {
        $file = preg_replace('/\.mp4$/i', '', $video).'.timeline.json';

        if (! is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Bounded recovery for a failed render. The counter lives in meta so it
     * survives worker restarts without a new database column.
     */
    private function scheduleRenderRetry(NarrationJob $job): void
    {
        $fresh = $job->fresh();

        if ($fresh === null) {
            return;
        }

        if ($this->isTerminalFailure($fresh)) {
            Log::warning('Rendu abandonné : doublon définitif', [
                'narration_job_id' => $fresh->id,
                'error' => $fresh->video_error,
            ]);

            return;
        }

        $meta = is_array($fresh->meta) ? $fresh->meta : [];
        $attempts = (int) ($meta['render_attempts'] ?? 0) + 1;
        $meta['render_attempts'] = $attempts;
        $fresh->forceFill(['meta' => $meta])->save();

        if ($attempts >= self::MAX_RENDER_ATTEMPTS) {
            Log::warning('Render abandoned after '.$attempts.' attempts', [
                'narration_job_id' => $fresh->id,
                'error' => $fresh->video_error,
            ]);

            return;
        }

        Log::info('Scheduling render retry '.$attempts.'/'.self::MAX_RENDER_ATTEMPTS, [
            'narration_job_id' => $fresh->id,
        ]);

        self::dispatch($fresh->id)->delay(now()->addMinutes(5));
    }

    /**
     * Un échec n'est pas retryable quand il vient du contrôle anti-doublon
     * ou quand le budget de tentatives est déjà épuisé : le rendu est
     * déterministe, rejouer ne peut pas le faire passer et ne fait que
     * retarder les vidéos suivantes sur l'unique worker L3.
     */
    private function isTerminalFailure(NarrationJob $job): bool
    {
        $error = (string) ($job->video_error ?? '');

        if ($error !== '' && str_contains($error, 'ressemblance')) {
            return true;
        }

        $meta = is_array($job->meta) ? $job->meta : [];

        return $job->status === NarrationJob::STATUS_COMPLETED
            && (int) ($meta['render_attempts'] ?? 0) >= self::MAX_RENDER_ATTEMPTS;
    }

    public function failed(\Throwable $e): void
    {
        $job = NarrationJob::find($this->narrationJobId);

        if ($job !== null) {
            $job->forceFill([
                'status' => NarrationJob::STATUS_COMPLETED,
                'video_status' => NarrationJob::VIDEO_FAILED,
                'video_error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
            ])->save();

            $this->scheduleRenderRetry($job);

            $this->buildPack($job);
        }
    }
}
