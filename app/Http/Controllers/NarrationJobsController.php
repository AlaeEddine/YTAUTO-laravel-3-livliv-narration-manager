<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateNarrationJob;
use App\Jobs\RenderNarrationVideoJob;
use App\Models\NarrationJob;
use App\Models\NarrationValidation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Machine API used by upstream services (Laravel 2 orchestrator):
 *
 *   POST /api/jobs          -> queue a narration, returns {id, status}
 *   GET  /api/jobs/{id}     -> poll {status: queued|processing|completed|failed}
 *   GET  /api/jobs/{id}/audio -> stream the finished WAV
 *
 * Submissions are idempotent on `source_ref`: re-submitting the same
 * reference returns (or requeues) the existing job instead of duplicating
 * synthesis work.
 */
class NarrationJobsController
{
    /** Recent automated jobs (dashboard panel, newest first). */
    public function index(): JsonResponse
    {
        $jobs = NarrationJob::latest('id')->limit(20)->get();

        return response()->json([
            'jobs' => $jobs->map(static fn (NarrationJob $job) => $job->toApiPayload())->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Callers may send `meta` as a JSON object or as a JSON-encoded
        // string (form-style clients cannot nest objects).
        $rawMeta = $request->input('meta');

        if (is_string($rawMeta) && trim($rawMeta) !== '') {
            $decoded = json_decode($rawMeta, true);
            $request->merge(['meta' => is_array($decoded) ? $decoded : $rawMeta]);
        }

        $validated = $request->validate([
            'text' => ['required', 'string', 'max:20000'],
            'language' => ['nullable', 'string', 'max:20'],
            'voice' => ['nullable', 'string', 'max:191'],
            'title' => ['nullable', 'string', 'max:300'],
            'avatar' => ['nullable', 'string', 'max:191'],
            'meta' => ['nullable', 'array'],
            'source_ref' => ['nullable', 'string', 'max:191'],
            // Payload v2 (all optional, retrocompatible with v1 callers).
            'tts' => ['nullable', 'string', 'max:50'],
            'engine' => ['nullable', 'string', 'max:50'],
            'format' => ['nullable', 'string', 'max:10'],
            'profile' => ['nullable', 'string', 'max:100'],
        ], [
            'text.required' => 'The narration text is empty.',
            'text.max' => 'The narration text is too long (max 20000 characters).',
        ]);

        $sourceRef = $validated['source_ref'] ?? null;
        $sourceRef = is_string($sourceRef) && trim($sourceRef) !== '' ? trim($sourceRef) : null;

        if ($sourceRef !== null) {
            $existing = NarrationJob::where('source_ref', $sourceRef)->first();

            if ($existing !== null) {
                // Never re-queue a job that is already synthesizing. A FAILED
                // job is requeued on re-submission so the pipeline can retry
                // it without duplicating the source.
                if ($existing->status === NarrationJob::STATUS_FAILED) {
                    $existing->forceFill([
                        'status' => NarrationJob::STATUS_QUEUED,
                        'error' => null,
                        'failed_at' => null,
                        'queued_at' => now(),
                        'video_status' => NarrationJob::VIDEO_NONE,
                        'video_path' => null,
                        'video_mime' => null,
                        'video_bytes' => null,
                        'video_error' => null,
                        'video_rendered_at' => null,
                        'completed_at' => null,
                    ])->save();

                    GenerateNarrationJob::dispatch($existing->id);

                    return response()->json($existing->fresh()->toApiPayload(), 202);
                }

                return response()->json($existing->toApiPayload(), 200);
            }
        }

        // Callers may omit the avatar: pin the first Livliv character so the
        // dashboard shows a real avatar instead of "default" and every
        // video renders the same character.
        $avatar = trim((string) ($validated['avatar'] ?? ''));

        if ($avatar === '') {
            $avatar = app(\App\Services\LivlivAssets::class)->characters()[0]['id'] ?? null;
        }

        $job = NarrationJob::create([
            'source_ref' => $sourceRef,
            'title' => $validated['title'] ?? null,
            'text' => $validated['text'],
            'language' => $validated['language'] ?? 'fr-FR',
            'voice' => $validated['voice'] ?? null,
            'avatar' => $avatar ?: null,
            'meta' => $this->meta($validated),
            'status' => NarrationJob::STATUS_QUEUED,
            'queued_at' => now(),
        ]);

        GenerateNarrationJob::dispatch($job->id);

        return response()->json($job->toApiPayload(), 202);
    }

    public function show(int $id): JsonResponse
    {
        $job = NarrationJob::find($id);

        if ($job === null) {
            return response()->json(['error' => 'Narration job '.$id.' not found.'], 404);
        }

        return response()->json($job->toApiPayload());
    }

    public function audio(int $id): Response
    {
        $job = NarrationJob::find($id);

        if ($job === null || $job->audio_path === null || $job->audio_path === '') {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($job->audio_path)) {
            abort(404);
        }

        return $disk->response($job->audio_path, null, [
            'Content-Type' => $job->audio_mime ?: 'audio/wav',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function video(int $id): Response
    {
        $job = NarrationJob::find($id);

        if ($job === null || $job->video_path === null || $job->video_path === '') {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($job->video_path)) {
            abort(404);
        }

        return $disk->response($job->video_path, null, [
            'Content-Type' => $job->video_mime ?: 'video/mp4',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Create (or refresh) the video job for a manually validated narration:
     * the audio already exists, only the look must be chosen. Re-clicking the
     * same validation reuses its job instead of duplicating it.
     */
    public function fromValidation(Request $request, int $id): JsonResponse
    {
        $validation = NarrationValidation::find($id);

        if ($validation === null) {
            return response()->json(['error' => 'Generation record #'.$id.' not found.'], 404);
        }

        if ($validation->status !== 'validated') {
            return response()->json(['error' => 'Valide la narration avant de créer la vidéo.'], 422);
        }

        $audioPath = (string) $validation->audio_path;

        if ($audioPath === '' || ! Storage::disk('public')->exists($audioPath)) {
            return response()->json(['error' => 'Le fichier audio de cette validation est introuvable.'], 422);
        }

        $validated = $request->validate([
            'avatar_id' => ['nullable', 'string', 'max:64'],
            'art_direction' => ['nullable', 'string', Rule::in(array_keys((array) config('theme.themes', [])))],
            'palette' => ['nullable', 'string', Rule::in(array_keys((array) config('theme.palettes', [])))],
        ]);

        $theme = trim((string) ($validated['art_direction'] ?? ''));
        $palette = trim((string) ($validated['palette'] ?? ''));
        $renderTheme = array_filter([
            'art_direction' => $theme !== '' ? $theme : null,
            'palette' => $palette !== '' ? $palette : null,
        ], static fn ($value) => $value !== null);

        $title = trim((string) $validation->title_snapshot);
        if ($title === '') {
            $firstLine = trim((string) Str::of((string) $validation->text_snapshot)->explode("\n")->first());
            $title = Str::limit($firstLine, 80, '') ?: 'Narration #'.$validation->id;
        }

        $avatar = trim((string) ($validated['avatar_id'] ?? '')) ?: trim((string) $validation->avatar_id);
        $avatar = $avatar !== '' ? $avatar : null;
        $sourceRef = 'manual:'.$validation->id;
        $bytes = (int) Storage::disk('public')->size($audioPath);

        $job = NarrationJob::where('source_ref', $sourceRef)->first();

        if ($job !== null && $job->video_status === NarrationJob::VIDEO_RENDERING) {
            return response()->json(['error' => 'Un rendu est déjà en cours pour cette narration.'], 409);
        }

        $meta = $job !== null && is_array($job->meta) ? $job->meta : [];
        $meta['title'] = $title;
        $meta['validation_id'] = $validation->id;
        $meta['narration_key'] = $validation->narration_key;

        if ($renderTheme === []) {
            unset($meta['render_theme']);
        } else {
            $meta['render_theme'] = $renderTheme;
        }

        $attributes = [
            'title' => $title,
            'text' => (string) $validation->text_snapshot,
            'language' => preg_match('/\p{Arabic}/u', (string) $validation->text_snapshot) ? 'ar' : 'fr',
            'voice' => $validation->voice,
            'avatar' => $avatar,
            'meta' => $meta,
            'status' => NarrationJob::STATUS_COMPLETED,
            'error' => null,
            'audio_path' => $audioPath,
            'audio_mime' => 'audio/wav',
            'bytes' => $bytes > 0 ? $bytes : null,
            'video_status' => NarrationJob::VIDEO_RENDERING,
            'video_path' => null,
            'video_mime' => null,
            'video_bytes' => null,
            'video_error' => null,
            'video_rendered_at' => null,
            'queued_at' => now(),
            'completed_at' => now(),
            'failed_at' => null,
        ];

        if ($job === null) {
            $job = NarrationJob::create(['source_ref' => $sourceRef] + $attributes);
        } else {
            $job->forceFill($attributes)->save();
        }

        RenderNarrationVideoJob::dispatch($job->id);

        try {
            app(\App\Services\YouTubePack::class)->generate($job->fresh());
        } catch (\Throwable) {
            // Regenerable from the dashboard / POST /api/youtube/{id}.
        }

        return response()->json($job->fresh()->toApiPayload(), 202);
    }

    /**
     * Rebuild the YouTube publishing pack (title, tags, description,
     * transcript, thumbnail) for an existing job.
     */
    public function youtube(int $id): JsonResponse
    {
        $job = NarrationJob::find($id);

        if ($job === null) {
            return response()->json(['error' => 'Narration job '.$id.' not found.'], 404);
        }

        try {
            app(\App\Services\YouTubePack::class)->generate($job);
        } catch (\Throwable $e) {
            return response()->json(['error' => mb_substr($e->getMessage(), 0, 500)], 500);
        }

        return response()->json($job->fresh()->toApiPayload());
    }

    /**
     * Pin the video look (creative family and/or palette) on a job and queue
     * a fresh render. Browser action from the L3 dashboard: CSRF-validated
     * web route, not part of the machine API.
     */
    public function look(Request $request, int $id): JsonResponse
    {
        $job = NarrationJob::find($id);

        if ($job === null) {
            return response()->json(['error' => 'Narration job '.$id.' not found.'], 404);
        }

        $validated = $request->validate([
            'art_direction' => ['nullable', 'string', Rule::in(array_keys((array) config('theme.themes', [])))],
            'palette' => ['nullable', 'string', Rule::in(array_keys((array) config('theme.palettes', [])))],
        ]);

        if ($job->audio_path === null || $job->audio_path === '') {
            return response()->json(['error' => 'Génère d\'abord la narration avant de re-rendre la vidéo.'], 422);
        }

        if ($job->video_status === NarrationJob::VIDEO_RENDERING) {
            return response()->json(['error' => 'Un rendu est déjà en cours pour ce job.'], 409);
        }

        $meta = is_array($job->meta) ? $job->meta : [];
        $theme = trim((string) ($validated['art_direction'] ?? ''));
        $palette = trim((string) ($validated['palette'] ?? ''));

        if ($theme === '' && $palette === '') {
            unset($meta['render_theme']);
        } else {
            $meta['render_theme'] = array_filter([
                'art_direction' => $theme !== '' ? $theme : null,
                'palette' => $palette !== '' ? $palette : null,
            ], static fn ($value) => $value !== null);
        }

        $job->forceFill([
            'meta' => $meta,
            'video_status' => NarrationJob::VIDEO_RENDERING,
            'video_path' => null,
            'video_mime' => null,
            'video_bytes' => null,
            'video_error' => null,
            'video_rendered_at' => null,
        ])->save();

        RenderNarrationVideoJob::dispatch($job->id);

        return response()->json($job->fresh()->toApiPayload(), 202);
    }

    /**
     * Merge payload-v2 fields into the free-form meta so v1 callers keep
     * working and every job carries its rendering/TTS intent.
     */
    private function meta(array $validated): ?array
    {
        $meta = is_array($validated['meta'] ?? null) ? $validated['meta'] : [];

        foreach (['tts' => 'tts', 'engine' => 'video_engine', 'format' => 'format', 'profile' => 'profile'] as $input => $key) {
            $value = trim((string) ($validated[$input] ?? ''));

            if ($value !== '') {
                $meta[$key] = $value;
            }
        }

        return $meta !== [] ? $meta : null;
    }
}
