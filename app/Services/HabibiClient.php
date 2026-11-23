<?php

namespace App\Services;

use App\Contracts\TtsEngine;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Habibi-TTS (F5-TTS 1.1.22) darija engine.
 *
 * Local CLI, CPU only, Specialized model + MAR dialect. The production
 * reference voice is "arab1_ref" from the shared voices/ folder: the first
 * two sentences of arab1 (~9.6 s) with a transcript that matches the cut.
 * Keeping the reference short matters twice: F5-TTS can only leak words
 * that are in its context (the old 21 s sample ended on "خذ وقتك، فأنا
 * بجانبك دائما."), and the CLI derives its chunk size from the reference
 * duration (max_chars = ref_bytes / ref_seconds * (22 - ref_seconds)).
 * arab1/arab2 stay selectable for manual studio runs. When the shared
 * folder is absent the legacy ref_audio/ref_text config keeps the engine
 * working.
 * The narration text is handed over through a UTF-8 file (-f) so Arabic
 * never travels through a Windows command line.
 */
class HabibiClient implements TtsEngine
{
    public function health(): array
    {
        $cli = (string) config('tts.habibi.cli', '');
        $voice = $this->resolveVoice(null);

        $missing = [];

        if ($cli === '' || ! is_file($cli)) {
            $missing[] = 'cli';
        }

        if ($voice['ref_audio'] === '' || ! is_file($voice['ref_audio'])) {
            $missing[] = 'reference voice';
        }

        return [
            'ok' => $missing === [],
            'message' => $missing === []
                ? 'Habibi-TTS MAR runtime ready.'
                : 'Missing Habibi component(s): '.implode(', ', $missing),
            'detail' => ['cli' => $cli, 'ref_audio' => $voice['ref_audio']],
        ];
    }

    public function synthesize(string $text, ?string $voice = null): array
    {
        $text = trim($text);

        if ($text === '') {
            throw new \RuntimeException('Habibi: empty text.');
        }

        if (! preg_match('/\p{Arabic}/u', $text)) {
            throw new \RuntimeException('Habibi: the narration is not Arabic script; refusing to synthesize.');
        }

        $health = $this->health();

        if (! $health['ok']) {
            throw new \RuntimeException($health['message']);
        }

        $cfg = (array) config('tts.habibi', []);
        $resolved = $this->resolveVoice($voice);
        $home = (string) config('tts.home', 'C:\\Users\\Admin');
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'habibi_'.Str::lower(Str::random(8));
        mkdir($dir, 0777, true);

        $textFile = $dir.DIRECTORY_SEPARATOR.'narration.txt';
        $name = 'narration.wav';
        file_put_contents($textFile, $text);

        // fix_duration is the TOTAL (reference + generated) length of each
        // batch. Forcing it made every sentence fit the same short window and
        // truncated the narration, so it is opt-in only (0 = auto duration).
        $fixDuration = (float) ($cfg['batch_fix_duration'] ?? 0);

        $arguments = [
            (string) $cfg['cli'],
            '-m', (string) $cfg['model'],
            '-d', (string) $cfg['dialect'],
            '-r', $resolved['ref_audio'],
            '-s', $resolved['ref_text'],
            '-f', $textFile,
            '-o', $dir,
            '-w', $name,
            '--device', (string) $cfg['device'],
        ];

        if ($fixDuration > 0) {
            $arguments[] = '--fix_duration';
            $arguments[] = (string) $fixDuration;
        }

        try {
            $result = Process::timeout((int) $cfg['timeout'])
                ->path((string) $cfg['cwd'])
                ->env([
                    'PYTHONUTF8' => '1',
                    'PYTHONIOENCODING' => 'utf-8',
                    'OMP_NUM_THREADS' => (string) $cfg['threads'],
                    // Apache has no user profile: Path.home() and the HF cache
                    // both come from these, not from the service environment.
                    'USERPROFILE' => $home,
                    'HOME' => $home,
                    'HOMEDRIVE' => substr($home, 0, 2),
                    'HOMEPATH' => substr($home, 2),
                    'XDG_CACHE_HOME' => $home.DIRECTORY_SEPARATOR.'.cache',
                    'HF_HOME' => $home.DIRECTORY_SEPARATOR.'.cache'.DIRECTORY_SEPARATOR.'huggingface',
                    // Everything is already downloaded: never reach the network.
                    'HF_HUB_OFFLINE' => '1',
                    'TRANSFORMERS_OFFLINE' => '1',
                    // httpx chokes on the bracketed IPv6 entry this machine
                    // exports in NO_PROXY ("Invalid port: :1]"), so the child
                    // gets a clean, loopback-only proxy environment.
                    'NO_PROXY' => 'localhost,127.0.0.1',
                    'no_proxy' => 'localhost,127.0.0.1',
                    'HTTP_PROXY' => '',
                    'HTTPS_PROXY' => '',
                    'ALL_PROXY' => '',
                    'http_proxy' => '',
                    'https_proxy' => '',
                    'all_proxy' => '',
                ])
                ->run($arguments);

            $candidate = $dir.DIRECTORY_SEPARATOR.$name;

            if (! is_file($candidate)) {
                $found = glob($dir.DIRECTORY_SEPARATOR.'*.wav') ?: [];
                $candidate = $found[0] ?? '';
            }

            if (! $result->successful() || $candidate === '' || ! is_file($candidate) || filesize($candidate) < 1024) {
                $detail = mb_substr(trim($result->errorOutput()."\n".$result->output()), -1200);

                throw new \RuntimeException('Habibi synthesis failed: '.$detail);
            }

            $wav = (string) file_get_contents($candidate);
        } finally {
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        return [
            'wav' => $wav,
            'voice' => $resolved['id'],
            'endpoint' => 'habibi:local',
        ];
    }

    /**
     * Resolve a reference voice from the shared voices/ folder (arab1_ref by
     * default). Falls back to the legacy ref_audio/ref_text config when the
     * folder is missing so an older install keeps synthesizing.
     *
     * @return array{id: string, ref_audio: string, ref_text: string}
     */
    private function resolveVoice(?string $voice): array
    {
        $wanted = strtolower(trim((string) $voice));
        $default = strtolower((string) config('tts.habibi.voice_ar', 'arab1_ref'));
        $allowed = array_values(array_filter(array_map(
            'strtolower',
            array_map('trim', (array) config('tts.habibi.allowed_voices', [$default]))
        )));
        $id = $wanted !== '' && in_array($wanted, $allowed, true) ? $wanted : $default;

        $dir = rtrim((string) config('tts.habibi.voices_dir', ''), '\\/');
        $refAudio = $dir !== '' ? $dir.DIRECTORY_SEPARATOR.$id.'.mp3' : '';
        $refTextFile = $dir !== '' ? $dir.DIRECTORY_SEPARATOR.$id.'.txt' : '';

        if ($refAudio !== '' && is_file($refAudio) && is_file($refTextFile)) {
            return [
                'id' => $id,
                'ref_audio' => $refAudio,
                // Trim only outer whitespace: the reference transcript stays
                // verbatim (it must match the recorded sample).
                'ref_text' => trim((string) file_get_contents($refTextFile)),
            ];
        }

        // Legacy install: keep the configured single reference (male_mar)
        // and label it honestly.
        return [
            'id' => 'male_mar',
            'ref_audio' => (string) config('tts.habibi.ref_audio', ''),
            'ref_text' => (string) config('tts.habibi.ref_text', ''),
        ];
    }
}
