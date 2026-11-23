<?php

namespace App\Services;

use App\Contracts\TtsEngine;

/**
 * Resolves a TTS engine by id. The id travels in the narration payload
 * (meta.tts) so L2 decides the engine per job; anything unknown fails
 * explicitly instead of silently falling back to another voice.
 *
 * Two production engines exist, nothing else: realisticair (French) and
 * habibi (darija MAR).
 */
class TtsManager
{
    public function engineId(?string $requested = null): string
    {
        $id = self::normalizeRequested($requested);
        self::assertAllowed($id);

        if ($id !== '' && $id !== 'auto') {
            return $id;
        }

        return strtolower((string) config('tts.language_defaults.fr', 'realisticair'));
    }

    private static function normalizeRequested(?string $requested): string
    {
        return strtolower(trim((string) $requested));
    }

    /**
     * Liste blanche issue de la configuration : une demande explicite doit
     * correspondre à un moteur réellement installé, sinon elle échoue au lieu
     * de retomber silencieusement sur une autre voix.
     */
    private static function assertAllowed(string $id): void
    {
        if ($id === '' || $id === 'auto' || array_key_exists($id, (array) config('tts.engines', []))) {
            return;
        }

        throw new \RuntimeException('TTS engine "'.$id.'" is not installed on this machine.');
    }

    /**
     * Language routing: an explicit engine (tests, manual studio runs) wins;
     * otherwise French uses Realistic-Air and darija uses Habibi.
     */
    public function engineIdForLanguage(?string $requested, string $language): string
    {
        $id = self::normalizeRequested($requested);
        self::assertAllowed($id);

        if ($id !== '' && $id !== 'auto') {
            return $id;
        }

        $lang = str_starts_with(strtolower($language), 'ar') ? 'ar' : 'fr';
        $default = (string) config('tts.language_defaults.'.$lang, '');

        return $default !== '' ? $default : 'realisticair';
    }

    public function forLanguage(?string $requested, string $language): TtsEngine
    {
        return $this->for($this->engineIdForLanguage($requested, $language));
    }

    public function for(?string $requested = null): TtsEngine
    {
        $id = $this->engineId($requested);
        $map = (array) config('tts.engines', []);

        $class = $map[$id] ?? null;

        if (! is_string($class) || ! class_exists($class)) {
            throw new \RuntimeException('TTS engine "'.$id.'" is not installed on this machine.');
        }

        $engine = app($class);

        if (! $engine instanceof TtsEngine) {
            throw new \RuntimeException('TTS engine "'.$id.'" does not implement the TtsEngine contract.');
        }

        return $engine;
    }

    /**
     * Health of every configured engine, for the doctor and the dashboard.
     *
     * @return array<int, array{id: string, ok: bool, message: string, detail: array}>
     */
    public function health(): array
    {
        $engines = [];

        foreach ((array) config('tts.engines', []) as $id => $class) {
            if (! is_string($class) || ! class_exists($class)) {
                continue;
            }

            try {
                $engine = app($class);
                $health = $engine instanceof TtsEngine ? $engine->health() : ['ok' => false, 'message' => 'not a TtsEngine'];
            } catch (\Throwable $e) {
                $health = ['ok' => false, 'message' => $e->getMessage()];
            }

            $engines[] = [
                'id' => (string) $id,
                'ok' => (bool) ($health['ok'] ?? false),
                'message' => (string) ($health['message'] ?? ''),
                'detail' => (array) ($health['detail'] ?? []),
            ];
        }

        return $engines;
    }

    /**
     * Reference voices installed in the shared voices/ folder, for the
     * studio voice selector for the two production engines.
     *
     * @return list<string>
     */
    public function voices(): array
    {
        $dir = rtrim((string) config('tts.realisticair.voices_dir', ''), '\\/');

        if ($dir === '' || ! is_dir($dir)) {
            return ['francais1', 'arab1_ref'];
        }

        $voices = [];

        foreach (glob($dir.DIRECTORY_SEPARATOR.'*.mp3') ?: [] as $file) {
            $name = basename($file, '.mp3');
            // A voice needs its reference text next to the sample.
            if (is_file($dir.DIRECTORY_SEPARATOR.$name.'.txt')) {
                $voices[] = $name;
            }
        }

        sort($voices);

        return $voices !== [] ? $voices : ['francais1', 'arab1_ref'];
    }
}
