<?php

namespace App\Services;

use App\Contracts\TtsEngine;
use Illuminate\Support\Facades\Process;

/**
 * Realistic-Air 0.6B, French engine.
 *
 * Runs the local transformers checkpoint (C:\AI-TTS\realistic-air\realistic-air-model)
 * through its own virtualenv, one process per synthesis. Entirely offline:
 * the reference voice comes from the voices/ folder (francais1 by default
 * — the production voice; francais2 stays selectable from the studio), the
 * checkpoint is read from disk and the WAV is optionally sped up with the
 * bundled ffmpeg (atempo, pitch preserved) to keep the commercial 1.12 pace.
 */
class RealisticAirClient implements TtsEngine
{
    public function health(): array
    {
        $python = (string) config('tts.realisticair.python', '');
        $script = (string) config('tts.realisticair.script', '');
        $model = (string) config('tts.realisticair.model_dir', '');

        $missing = [];

        if ($python === '' || ! is_file($python)) {
            $missing[] = 'python';
        }

        if ($script === '' || ! is_file($script)) {
            $missing[] = 'script';
        }

        if ($model === '' || ! is_dir($model)) {
            $missing[] = 'model';
        }

        return [
            'ok' => $missing === [],
            'message' => $missing === []
                ? 'Realistic-Air 0.6B runtime ready.'
                : 'Missing Realistic-Air component(s): '.implode(', ', $missing),
            'detail' => ['model_dir' => $model, 'python' => $python],
        ];
    }

    public function synthesize(string $text, ?string $voice = null): array
    {
        $text = trim($text);

        if ($text === '') {
            throw new \RuntimeException('Realistic-Air: empty text.');
        }

        $health = $this->health();

        if (! $health['ok']) {
            throw new \RuntimeException($health['message']);
        }

        $cfg = (array) config('tts.realisticair', []);
        $home = (string) config('tts.home', 'C:\\Users\\Admin');
        $voiceId = $this->resolveVoice($voice);
        $voicesDir = rtrim((string) $cfg['voices_dir'], '\\/');
        $refAudio = $voicesDir.DIRECTORY_SEPARATOR.$voiceId.'.mp3';
        $refText = $voicesDir.DIRECTORY_SEPARATOR.$voiceId.'.txt';

        if (! is_file($refAudio) || ! is_file($refText)) {
            throw new \RuntimeException('Realistic-Air: reference voice not found for "'.$voiceId.'".');
        }

        $textFile = tempnam(sys_get_temp_dir(), 'ra_text_');
        // One sentence group per line: the model collapses on long input, so
        // the script generates each line separately and joins the results.
        file_put_contents($textFile, implode("\n", $this->chunkText($text)));

        $out = tempnam(sys_get_temp_dir(), 'ra_out_').'.wav';

        $startedAt = microtime(true);

        try {
            $result = Process::timeout((int) $cfg['timeout'])
                ->env([
                    'PYTHONIOENCODING' => 'utf-8',
                    'PYTHONUTF8' => '1',
                    'OMP_NUM_THREADS' => (string) $cfg['threads'],
                    // Apache runs without a user profile; transformers/torch
                    // still resolve caches through Path.home().
                    'USERPROFILE' => $home,
                    'HOME' => $home,
                    'HOMEDRIVE' => substr($home, 0, 2),
                    'HOMEPATH' => substr($home, 2),
                    'XDG_CACHE_HOME' => $home.DIRECTORY_SEPARATOR.'.cache',
                    'HF_HOME' => $home.DIRECTORY_SEPARATOR.'.cache'.DIRECTORY_SEPARATOR.'huggingface',
                ])
                ->run([
                    (string) $cfg['python'],
                    (string) $cfg['script'],
                    '--model', (string) $cfg['model_dir'],
                    '--text-file', $textFile,
                    '--ref-audio', $refAudio,
                    '--ref-text-file', $refText,
                    '--out', $out,
                    '--threads', (string) $cfg['threads'],
                    '--temperature', (string) $cfg['temperature'],
                    '--top-p', (string) $cfg['top_p'],
                    '--max-new-tokens', (string) $cfg['max_new_tokens'],
                ]);

            if (! $result->successful() || ! is_file($out) || filesize($out) < 1024) {
                // Les FutureWarning torch ne sont pas la cause : ils sont au
                // début de stderr, alors qu'on ne gardait que les 1200
                // derniers caractères. On journalise TOUTE la sortie avec le
                // code de sortie et la durée pour identifier la vraie erreur
                // (timeout, OOM, chunk trop court...).
                $elapsed = round(microtime(true) - $startedAt, 1);
                $stdout = (string) $result->output();
                $stderr = (string) $result->errorOutput();
                $logFile = storage_path('logs/realisticair_'.date('Ymd_His').'_'.bin2hex(random_bytes(3)).'.log');

                @file_put_contents($logFile, sprintf(
                    "exit=%d elapsed=%.1fs out=%s\n--- STDOUT ---\n%s\n--- STDERR ---\n%s\n",
                    $result->exitCode(),
                    $elapsed,
                    $out,
                    $stdout,
                    $stderr
                ));

                $detail = mb_substr(trim(sprintf(
                    "exit=%d elapsed=%.1fs\n%s\n%s",
                    $result->exitCode(),
                    $elapsed,
                    $stderr,
                    $stdout
                )), -3000);

                throw new \RuntimeException('Realistic-Air synthesis failed (log: '.basename($logFile).'): '.$detail);
            }

            $wav = (string) file_get_contents($out);
        } finally {
            @unlink($textFile);
            @unlink($out);
        }

        $wav = $this->applyTempo($wav);

        return [
            'wav' => $wav,
            'voice' => $voiceId,
            'endpoint' => 'realisticair:local',
        ];
    }

    /**
     * Sentence groups of at most `chunk_chars` characters: the zero-shot
     * model drifts on long input, so each group is generated separately.
     *
     * @return list<string>
     */
    private function chunkText(string $text): array
    {
        $max = max(80, (int) config('tts.realisticair.chunk_chars', 190));
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $sentences = preg_split('/(?<=[.!?…])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];

        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            foreach ($this->cutLongSentence(trim($sentence), $max) as $piece) {
                $candidate = $current === '' ? $piece : $current.' '.$piece;

                if ($current === '' || mb_strlen($candidate) <= $max) {
                    $current = $candidate;

                    continue;
                }

                $chunks[] = $current;
                $current = $piece;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        // Avoid a tiny orphan line: fold it back into its predecessor.
        if (count($chunks) > 1 && mb_strlen((string) end($chunks)) < 60) {
            $tail = array_pop($chunks);
            $chunks[count($chunks) - 1] .= ' '.$tail;
        }

        return $chunks;
    }

    /** @return list<string> */
    private function cutLongSentence(string $sentence, int $limit): array
    {
        if (mb_strlen($sentence) <= $limit) {
            return [$sentence];
        }

        // Prefer clause boundaries (commas, semicolons) so the voice does not
        // pause mid-thought; only a clause longer than the limit is wrapped.
        $clauses = preg_split('/(?<=[,;:])\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: [$sentence];

        if (count($clauses) === 1) {
            return $this->wrapWords($sentence, $limit);
        }

        $pieces = [];
        $current = '';

        foreach ($clauses as $clause) {
            if (mb_strlen($clause) > $limit) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }

                foreach ($this->wrapWords($clause, $limit) as $wrapped) {
                    $pieces[] = $wrapped;
                }

                continue;
            }

            $candidate = $current === '' ? $clause : $current.' '.$clause;

            if ($current === '' || mb_strlen($candidate) <= $limit) {
                $current = $candidate;

                continue;
            }

            $pieces[] = $current;
            $current = $clause;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /** @return list<string> */
    private function wrapWords(string $text, int $limit): array
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        $pieces = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($current === '' || mb_strlen($candidate) <= $limit) {
                $current = $candidate;

                continue;
            }

            $pieces[] = $current;
            $current = $word;
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    private function resolveVoice(?string $voice): string
    {
        $wanted = strtolower(trim((string) $voice));
        $default = (string) config('tts.realisticair.voice_fr', 'francais1');
        $voicesDir = rtrim((string) config('tts.realisticair.voices_dir'), '\\/');

        // Only installed reference voices are accepted: a caller sending a
        // removed engine id or a missing sample falls back to the production
        // voice instead of failing the whole narration.
        $allowed = array_values(array_filter(array_map('strtolower', array_map('trim', (array) config(
            'tts.realisticair.allowed_voices',
            [$default]
        )))));

        if ($wanted !== '' && in_array($wanted, $allowed, true)
            && is_file($voicesDir.DIRECTORY_SEPARATOR.$wanted.'.mp3')) {
            return $wanted;
        }

        return $default;
    }

    private function applyTempo(string $wav): string
    {
        $tempo = (float) config('tts.realisticair.tempo', 1.0);

        if ($tempo <= 1.0 || $tempo > 2.0) {
            return $wav;
        }

        $ffmpeg = (string) config('tts.realisticair.ffmpeg', 'ffmpeg');

        if (! is_file($ffmpeg)) {
            return $wav;
        }

        $filter = 'atempo='.rtrim(rtrim(number_format($tempo, 3, '.', ''), '0'), '.');
        $in = tempnam(sys_get_temp_dir(), 'ra_in_').'.wav';
        $out = tempnam(sys_get_temp_dir(), 'ra_tempo_').'.wav';

        try {
            file_put_contents($in, $wav);

            $result = Process::timeout(180)->run([
                $ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
                '-i', $in, '-filter:a', $filter, '-f', 'wav', $out,
            ]);

            if (! $result->successful() || ! is_file($out) || filesize($out) < 1024) {
                return $wav;
            }

            return (string) file_get_contents($out);
        } catch (\Throwable) {
            return $wav;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }
}
