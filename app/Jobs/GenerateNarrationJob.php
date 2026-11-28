<?php

namespace App\Jobs;

use App\Models\NarrationJob;
use App\Services\NarrationSanitizer;
use App\Services\ScriptPolish;
use App\Services\TtsManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Synthesizes one API narration through the local TTS engines (Realistic-Air
 * for French, Habibi MAR for darija). Runs on the L3 queue worker so the
 * caller's HTTP request returns immediately: CPU synthesis can take minutes.
 */
class GenerateNarrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // One attempt: a failure is reported honestly on the job, never
    // re-synthesized in the background (which would duplicate paid work).
    public int $tries = 1;

    // CPU-only TTS: Realistic-Air runs ~40x real time, Habibi ~60x, so a
    // 100 s narration needs over an hour before the video render starts.
    // A 250 s Habibi narration needs more than 4 h on this machine.
    public int $timeout = 43200;

    public function __construct(
        public readonly int $narrationJobId,
    ) {}

    public function handle(TtsManager $ttsManager): void
    {
        $current = NarrationJob::find($this->narrationJobId);

        if ($current === null || $current->status === NarrationJob::STATUS_COMPLETED) {
            return;
        }

        // Un seul TTS à la fois. La machine n'a que 4 cœurs et aucun GPU :
        // deux synthèses simultanées se partagent le CPU et finissent TOUTES
        // les deux plus tard que si on les enchaîne (mesuré : FR5 à 25 % d'un
        // cœur quand Habibi tournait, 250 % une fois Habibi terminé). Le lock
        // est posé AVANT de passer le job en `processing` : le second attend
        // sagement dans la file au lieu de faire croire qu'il a démarré.
        // TTL du verrou > timeout du worker : le lock ne doit jamais
        // expirer avant la fin de la synthèse, sinon une seconde voix
        // pourrait démarrer en parallèle.
        Cache::lock('tts:synthesis', 46800)->block(43200, function () use ($ttsManager): void {
            // Rechargement APRÈS l'attente : jusqu'à 12 h peuvent s'écouler
            // dans block(). Une instance chargée avant l'attente écraserait
            // un texte, une voix ou une annulation modifiés entre-temps.
            $job = NarrationJob::find($this->narrationJobId);

            if ($job === null || $job->status === NarrationJob::STATUS_COMPLETED) {
                return;
            }

            $job->forceFill([
                'status' => NarrationJob::STATUS_PROCESSING,
                'started_at' => now(),
                'error' => null,
                'attempts' => $job->attempts + 1,
            ])->save();

            try {
                $meta = is_array($job->meta) ? $job->meta : [];

                // Guarantee the greeting and the subscribe/share CTA before any
                // audio exists, so the WAV and the captions share one script.
                $polish = app(ScriptPolish::class)->apply(
                    (string) $job->text,
                    (array) ($meta['sections'] ?? []),
                    (string) $job->language
                );

                if ($polish['changed']) {
                    $meta['sections'] = $polish['sections'];
                    $job = $job->fresh() ?? $job;
                    $job->forceFill(['text' => $polish['text'], 'meta' => $meta])->save();
                }

                // Strip any sentence coming from a TTS reference transcript. The
                // engines no longer recite them, but an old job or an L2 draft can
                // still contain one; it must never reach synthesis.
                $sanitizer = app(NarrationSanitizer::class);
                $script = $sanitizer->clean($polish['text'], (string) $job->language);
                $sections = $sanitizer->cleanSections((array) ($meta['sections'] ?? []), (string) $job->language);
                $removed = array_values(array_unique(array_merge($script['removed'], $sections['removed'])));

                // For Arabic, latin/acronym normalization is TTS-only: keep original
                // text/sections for captions, YouTube pack and display. This avoids
                // Habibi garbling mixed tokens without regressing visible content.
                $isArabic = str_starts_with(strtolower((string) $job->language), 'ar');
                $ttsText = $script['text'];
                $ttsSections = $sections['sections'];

                if ($removed !== []) {
                    $meta['reference_text_removed'] = $removed;
                }

                if ($isArabic) {
                    $latinRemoved = array_values(array_filter($removed, fn ($r) => str_starts_with((string) $r, 'latin:') || str_starts_with((string) $r, 'acronym:') || str_starts_with((string) $r, 'latinword:') || $r === 'latin tokens normalized for AR TTS'));
                    if ($latinRemoved !== []) {
                        $meta['tts_ar_normalized'] = $latinRemoved;
                        // restore original cleaned-of-reference text for display/captions
                        $displayScript = $sanitizer->cleanForDisplay($polish['text'], (string) $job->language);
                        $displaySections = $sanitizer->cleanSectionsForDisplay((array) ($meta['sections'] ?? $polish['sections']), (string) $job->language);
                        $meta['sections'] = $displaySections['sections'];
                        $job = $job->fresh() ?? $job;
                        $job->forceFill(['text' => $displayScript['text'], 'meta' => $meta])->save();
                    } elseif ($removed !== [] || $sections['sections'] !== ($meta['sections'] ?? [])) {
                        $meta['sections'] = $sections['sections'];
                        $job = $job->fresh() ?? $job;
                        $job->forceFill(['text' => $script['text'], 'meta' => $meta])->save();
                    }
                } elseif ($removed !== [] || $sections['sections'] !== ($meta['sections'] ?? [])) {
                    $meta['sections'] = $sections['sections'];
                    $job = $job->fresh() ?? $job;
                    $job->forceFill(['text' => $script['text'], 'meta' => $meta])->save();
                }

                $engineId = $ttsManager->engineIdForLanguage($meta['tts'] ?? null, (string) $job->language);
                $tts = $ttsManager->for($engineId);

                if (! $tts->health()['ok']) {
                    throw new \RuntimeException($tts->health()['message']);
                }

                // Old AR jobs may carry legacy/empty voice. Resolve empty/male_mar to
                // configured AR default; keep explicit arab1/arab2 choices (refs are
                // present and sanitizer strips any reference-text leakage).
                $voice = $job->voice;
                $defaultAr = strtolower((string) config('tts.habibi.voice_ar', 'arab1_ref'));

                if ($engineId === 'habibi'
                    && in_array(strtolower(trim((string) $voice)), ['male_mar', ''], true)) {
                    $voice = $defaultAr;
                }

                $synth = $tts->synthesize($ttsText, $voice);

                $filename = 'narration_job_'.$job->id.'_'.now()->format('Ymd_His')
                    .'_'.strtolower(Str::random(4)).'.wav';

                Storage::disk('public')->put('audio/'.$filename, $synth['wav']);

                $withVideo = app(\App\Services\VideoRenderer::class)->isAvailable();

                // Dernier rechargement avant l'écriture finale : la synthèse
                // a pu durer plusieurs heures.
                $job = $job->fresh() ?? $job;
                $job->forceFill([
                    'status' => $withVideo ? NarrationJob::STATUS_RENDERING : NarrationJob::STATUS_COMPLETED,
                    'audio_path' => 'audio/'.$filename,
                    'audio_mime' => 'audio/wav',
                    'bytes' => strlen($synth['wav']),
                    'video_status' => $withVideo ? NarrationJob::VIDEO_RENDERING : NarrationJob::VIDEO_NONE,
                    'endpoint' => $synth['endpoint'],
                    'voice' => $synth['voice'],
                    // Synthèse potentially plusieurs heures : `$meta` est une
                    // copie lue avant le TTS. On repart du meta rechargé à la
                    // ligne précédente pour ne pas écraser une correction
                    // intervenue pendant la synthèse.
                    'meta' => array_merge(is_array($job->meta) ? $job->meta : [], ['tts_engine' => $engineId]),
                    'error' => null,
                    'completed_at' => $withVideo ? null : now(),
                    'failed_at' => null,
                ])->save();

                if ($withVideo) {
                    RenderNarrationVideoJob::dispatch($job->id);
                }

                // Publishing pack for the L4 uploader: hook/title, tags,
                // description, transcript and thumbnail. When a video render is
                // queued, RenderNarrationVideoJob builds the pack itself once
                // the real duration is known (accurate SRT timings, thumbnail
                // matching the final frame). Audio-only jobs are never
                // discovered by L4 (its discovery SQL requires
                // video_status = 'completed'), so a queued pack job here cannot
                // race l4:sync.
                if (! $withVideo) {
                    GenerateYouTubePackJob::dispatch($job->id);
                }
            } catch (\Throwable $e) {
                $job->forceFill([
                    'status' => NarrationJob::STATUS_FAILED,
                    'error' => mb_substr($e->getMessage(), 0, 2000),
                    'failed_at' => now(),
                ])->save();
            }
        });
    }

    public function failed(\Throwable $e): void
    {
        $job = NarrationJob::find($this->narrationJobId);

        if ($job !== null && $job->status !== NarrationJob::STATUS_COMPLETED) {
            $job->forceFill([
                'status' => NarrationJob::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'failed_at' => now(),
                // Aucun rendu démarré : ne pas laisser un video_status
                // « rendering » bloquer une future reprise.
                'video_status' => $job->audio_path
                    ? $job->video_status
                    : NarrationJob::VIDEO_NONE,
                'completed_at' => null,
            ])->save();
        }
    }
}
