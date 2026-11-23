<?php

namespace App\Http\Controllers;

use App\Models\NarrationValidation;
use App\Services\LivlivAssets;
use App\Services\NarrationRepository;
use App\Services\TtsManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NarrationManagerController
{
    public function __construct(
        private readonly NarrationRepository $narrations,
        private readonly LivlivAssets $livliv,
        private readonly TtsManager $tts,
    ) {}

    /**
     * The single page of the application.
     */
    public function index(): View
    {
        $listing = $this->narrations->listing();
        $characters = $this->livliv->characters();

        $validationsOk = true;
        $validatedMap = [];

        try {
            $rows = NarrationValidation::query()
                ->where('status', 'validated')
                ->orderByDesc('validated_at')
                ->orderByDesc('id')
                ->get(['narration_key', 'avatar_id', 'audio_path', 'validated_at']);

            foreach ($rows as $row) {
                $key = (string) $row->narration_key;
                if ($key !== '' && ! array_key_exists($key, $validatedMap)) {
                    $validatedMap[$key] = [
                        'avatar_id' => $row->avatar_id,
                        'validated_at' => $row->validated_at?->format('Y-m-d H:i'),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $validationsOk = false;
        }

        $narrations = [];
        $narrationsFr = [];
        $narrationsAr = [];
        foreach ($listing['rows'] as $row) {
            $title = $this->toUtf8($row['title']);
            $content = $this->toUtf8($row['content']);
            // The narration table has no language column. Arabic script in the
            // title or the body is the same detection used by fromValidation().
            $language = preg_match('/\p{Arabic}/u', $title.' '.$content) === 1 ? 'ar' : 'fr';
            $narration = [
                'key' => $this->toUtf8($row['key']),
                'title' => $title,
                'language' => $language,
                'validated' => array_key_exists($row['key'], $validatedMap),
            ];
            $narrations[] = $narration;

            if ($language === 'ar') {
                $narrationsAr[] = $narration;
            } else {
                $narrationsFr[] = $narration;
            }
        }

        $payload = [
            'narrations' => $narrations,
            'validated' => $validatedMap,
            'characters' => $characters,
            'urls' => [
                'generate' => url('/api/generate'),
                'validate' => url('/api/validate'),
                'reset' => url('/api/reset'),
            ],
            'tts' => [
                'engines' => collect($this->tts->health())->map(static fn (array $engine): array => [
                    'id' => (string) $engine['id'],
                    'ok' => (bool) $engine['ok'],
                    'message' => (string) $engine['message'],
                ])->values()->all(),
                'voices' => $this->tts->voices(),
                'voice_fr' => (string) config('tts.realisticair.voice_fr', 'francais1'),
                'voice_ar' => (string) config('tts.habibi.voice_ar', 'arab1_ref'),
            ],
            'livliv' => [
                'built' => $this->livliv->isBuilt(),
                'characters_count' => count($characters),
            ],
            'look' => [
                'themes' => (array) config('theme.themes', []),
                'palettes' => collect((array) config('theme.palettes', []))
                    ->map(static fn (array $palette, string $key) => [
                        'id' => $key,
                        'label' => (string) ($palette['label'] ?? $key),
                        'primary' => (string) ($palette['primary'] ?? ''),
                        'accent' => (string) ($palette['accent'] ?? ''),
                        'bg1' => (string) ($palette['bg1'] ?? ''),
                        'bg2' => (string) ($palette['bg2'] ?? ''),
                    ])
                    ->values()
                    ->all(),
            ],
        ];

        $appJson = json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        if ($appJson === false) {
            // Extremely defensive: never leave the app-data script empty.
            $appJson = '{"narrations":[],"validated":{},"characters":[],"urls":{},"tts":{},"livliv":{}}';
        }

        return view('narration', [
            'appJson' => $appJson,
            'narrations' => $narrations,
            'narrationsFr' => $narrationsFr,
            'narrationsAr' => $narrationsAr,
            'mapping' => $listing['mapping'],
            'dbError' => $listing['error'],
            'validationsOk' => $validationsOk,
            'livlivUrls' => $this->livliv->distUrls(),
            'livlivBuilt' => $this->livliv->isBuilt(),
            'livlivPath' => $this->livliv->playerPath(),
            'charactersCount' => count($characters),
            'ttsEngines' => collect($this->tts->health())->map(static fn (array $engine): array => [
                'id' => (string) $engine['id'],
                'ok' => (bool) $engine['ok'],
                'message' => (string) $engine['message'],
            ])->values()->all(),
            'ttsVoices' => $this->tts->voices(),
            'ttsVoiceFr' => (string) config('tts.realisticair.voice_fr', 'francais1'),
            'ttsVoiceAr' => (string) config('tts.habibi.voice_ar', 'arab1_ref'),
        ]);
    }

    /**
     * MySQL data may contain invalid UTF-8 (e.g. legacy latin1 tables);
     * strip invalid sequences so json_encode never fails.
     */
    private function toUtf8($value): string
    {
        $value = (string) $value;
        $clean = mb_convert_encoding($value, 'UTF-8', 'UTF-8');

        return $clean === '' && $value !== '' ? $value : $clean;
    }

    /**
     * GET /api/narrations/{key} - one narration row (content included).
     */
    public function show(string $key): JsonResponse
    {
        $row = $this->narrations->findRow($key);

        if ($row === null) {
            return response()->json(['error' => 'Narration not found: '.$key], 404);
        }

        return response()->json($row);
    }

    /**
     * GET /api/tts/status - health of every local TTS engine
     * (Realistic-Air for French, Habibi MAR for darija).
     */
    public function ttsStatus(): JsonResponse
    {
        $engines = $this->tts->health();
        $ok = collect($engines)->contains(static fn (array $engine): bool => $engine['ok']);

        return response()->json([
            'ok' => $ok,
            'engines' => $engines,
            'voice_fr' => (string) config('tts.realisticair.voice_fr', 'francais1'),
            'voice_ar' => (string) config('tts.habibi.voice_ar', 'arab1_ref'),
        ]);
    }

    /**
     * GET /api/tts/voices - reference voices installed in voices/.
     */
    public function ttsVoices(): JsonResponse
    {
        return response()->json(['voices' => $this->tts->voices()]);
    }

    /**
     * POST /api/generate - synthesize the (edited) text with the local
     * engine for its language (Realistic-Air for French, Habibi MAR for
     * darija), save the WAV file, and record the draft.
     */
    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'narration_id' => ['nullable', 'string', 'max:191'],
            'text' => ['required', 'string', 'max:20000'],
            'voice' => ['nullable', 'string', 'max:191'],
            'avatar_id' => ['nullable', 'string', 'max:64'],
            'tts' => ['nullable', 'string', 'max:50'],
        ], [
            'text.required' => 'The narration text is empty.',
            'text.max' => 'The narration text is too long (max 20000 characters).',
        ]);

        $text = $validated['text'];
        $narrationId = ($validated['narration_id'] ?? null);
        $narrationId = ($narrationId !== null && $narrationId !== '') ? (string) $narrationId : null;

        // CPU synthesis of a full narration takes tens of minutes.
        set_time_limit(0);

        $language = preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'fr';

        try {
            $engine = $this->tts->forLanguage($validated['tts'] ?? null, $language);
            $synth = $engine->synthesize($text, $validated['voice'] ?? null);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        $safeKey = $narrationId !== null
            ? preg_replace('/[^A-Za-z0-9_-]+/', '_', $narrationId)
            : 'free';
        $safeKey = Str::limit($safeKey, 60, '');
        $filename = 'narration_'.$safeKey.'_'.now()->format('Ymd_His').'_'.strtolower(Str::random(4)).'.wav';

        try {
            Storage::disk('public')->put('audio/'.$filename, $synth['wav']);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => 'Audio was generated but could not be stored: '.$e->getMessage(),
            ], 500);
        }

        $record = null;
        $mapping = $this->narrations->resolveMapping();

        $titleSnapshot = null;
        if ($narrationId !== null) {
            $row = $this->narrations->findRow($narrationId);
            $titleSnapshot = $row['title'] ?? null;
        }

        try {
            $record = NarrationValidation::create([
                'narration_table' => $mapping['table'] ?? null,
                'narration_key' => $narrationId,
                'title_snapshot' => $titleSnapshot !== null
                    ? Str::limit($titleSnapshot, 480, '')
                    : null,
                'text_snapshot' => $text,
                'avatar_id' => $validated['avatar_id'] ?? null,
                'voice' => $synth['voice'],
                'tts_endpoint' => $synth['endpoint'],
                'audio_path' => 'audio/'.$filename,
                'status' => 'generated',
            ]);
        } catch (\Throwable $e) {
            // Audio still works; only persistence failed (e.g. migration not run).
        }

        return response()->json([
            'validation_id' => $record?->id,
            'audio_url' => url('/media/audio/'.$filename),
            'audio_path' => 'audio/'.$filename,
            'bytes' => strlen($synth['wav']),
            'voice' => $synth['voice'],
            'endpoint' => $synth['endpoint'],
            'text' => $text,
            'persisted' => $record !== null,
            'notice' => $record === null
                ? 'Audio generated, but the result could not be persisted - run `php artisan migrate` once.'
                : null,
        ]);
    }

    /**
     * POST /api/validate - confirm the narration: persist its status and
     * the associated audio file (dedicated table + optional write-back).
     */
    public function validateNarration(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'validation_id' => ['required', 'integer'],
            'avatar_id' => ['nullable', 'string', 'max:64'],
        ], [
            'validation_id.required' => 'No generation record selected.',
            'validation_id.integer' => 'Invalid generation record.',
        ]);

        try {
            /** @var NarrationValidation|null $record */
            $record = NarrationValidation::query()->find((int) $validated['validation_id']);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Validation storage unavailable: '.$e->getMessage()], 500);
        }

        if ($record === null) {
            return response()->json([
                'error' => 'Generation record #'.$validated['validation_id']
                    .' not found. Generate the audio first.',
            ], 404);
        }

        $record->status = 'validated';
        $record->validated_at = now();
        if (isset($validated['avatar_id']) && $validated['avatar_id'] !== null && $validated['avatar_id'] !== '') {
            $record->avatar_id = (string) $validated['avatar_id'];
        }
        $record->save();

        $writeBack = null;
        if ((string) $record->narration_key !== '') {
            $writeBack = $this->narrations->writeBack(
                (string) $record->narration_key,
                (string) config('narration.writeback.status_value', 'validated'),
                $record->audio_path !== null ? url('/media/'.$record->audio_path) : null
            );
        }

        return response()->json([
            'validated' => true,
            'validation_id' => $record->id,
            'narration_key' => $record->narration_key,
            'avatar_id' => $record->avatar_id,
            'audio_path' => $record->audio_path,
            'audio_url' => $record->audio_path !== null ? url('/media/'.$record->audio_path) : null,
            'validated_at' => $record->validated_at?->format('Y-m-d H:i'),
            'writeback' => $writeBack,
        ]);
    }

    /**
     * POST /api/reset - clear generation/validation status for the current
     * narration: draft records are deleted and their (unvalidated) audio
     * files removed from disk. Validated history is kept.
     */
    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'narration_id' => ['nullable', 'string', 'max:191'],
        ]);

        $key = ($validated['narration_id'] ?? null);
        $key = ($key !== null && $key !== '') ? (string) $key : null;

        try {
            $query = NarrationValidation::query()->where('status', 'generated');

            if ($key !== null) {
                $query->where('narration_key', $key);
            }

            $drafts = $query->get();

            $filesDeleted = 0;
            foreach ($drafts as $draft) {
                if ($draft->audio_path !== null && $draft->audio_path !== '') {
                    try {
                        if (Storage::disk('public')->delete($draft->audio_path)) {
                            $filesDeleted++;
                        }
                    } catch (\Throwable $e) {
                        // Keep deleting the rest even if one file fails.
                    }
                }
                $draft->delete();
            }

            return response()->json([
                'cleared' => true,
                'records' => $drafts->count(),
                'audio_files_deleted' => $filesDeleted,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'cleared' => false,
                'error' => 'Could not clear drafts: '.$e->getMessage(),
            ], 500);
        }
    }
}
