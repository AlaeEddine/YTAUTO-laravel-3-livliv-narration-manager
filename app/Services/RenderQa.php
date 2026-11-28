<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * Blocking pre-publication check. "FFmpeg exited 0" is not a verdict: this
 * service probes the actual file, looks at the audio and samples frames, then
 * writes a review sheet next to the render.
 */
class RenderQa
{
    /**
     * @param  array{width?:int,height?:int,fps?:float,min_duration?:float,max_duration?:float,audio?:bool}  $expect
     * @return array{passed:bool,checks:array<string,array{ok:bool,detail:string}>,frames:list<string>,report:?string}
     */
    public function check(string $video, array $expect = [], ?int $jobId = null): array
    {
        $checks = [];

        $checks['exists'] = $this->assert(is_file($video), 'fichier présent: '.basename($video));

        if (! is_file($video)) {
            return ['passed' => false, 'checks' => $checks, 'frames' => [], 'report' => null];
        }

        $probe = $this->probe($video);
        $video_stream = $this->firstStream($probe, 'video');
        $audio_stream = $this->firstStream($probe, 'audio');

        $checks['video_stream'] = $this->assert($video_stream !== null, 'flux vidéo: '.($video_stream['codec_name'] ?? 'absent'));

        if ($video_stream !== null) {
            $width = (int) ($video_stream['width'] ?? 0);
            $height = (int) ($video_stream['height'] ?? 0);
            $fps = $this->fps((string) ($video_stream['r_frame_rate'] ?? '0/1'));
            $duration = (float) ($probe['format']['duration'] ?? 0);

            $expectWidth = (int) ($expect['width'] ?? 1920);
            $expectHeight = (int) ($expect['height'] ?? 1080);
            $expectFps = (float) ($expect['fps'] ?? 60);
            $minDuration = (float) ($expect['min_duration'] ?? 1.0);
            $maxDuration = (float) ($expect['max_duration'] ?? 900.0);

            $checks['resolution'] = $this->assert(
                $width === $expectWidth && $height === $expectHeight,
                $width.'x'.$height.' (attendu '.$expectWidth.'x'.$expectHeight.')'
            );
            $checks['framerate'] = $this->assert(
                abs($fps - $expectFps) < 0.5,
                rtrim(rtrim(number_format($fps, 3, '.', ''), '0'), '.').' fps (attendu '.$expectFps.')'
            );
            $checks['duration'] = $this->assert(
                $duration >= $minDuration && $duration <= $maxDuration,
                number_format($duration, 2, '.', '').' s (bornes '.$minDuration.'�??'.$maxDuration.')'
            );
        }

        $wantsAudio = (bool) ($expect['audio'] ?? true);
        $checks['audio_stream'] = $this->assert(
            ! $wantsAudio || $audio_stream !== null,
            $audio_stream !== null
                ? 'audio '.($audio_stream['codec_name'] ?? '').' '.($audio_stream['channels'] ?? '?').'ch'
                : 'aucune piste audio'
        );

        if ($audio_stream !== null) {
            $loudness = $this->loudness($video);
            $checks['loudness'] = $this->assert(
                $loudness !== null && $loudness >= -22.0 && $loudness <= -12.0,
                $loudness === null ? 'mesure impossible' : number_format($loudness, 1, '.', '').' LUFS (cible -16)'
            );
        }

        // Lip sync: the renderer writes a trace of the mouth command next to
        // the frame level it was driven by. A static mouth (timeline-only
        // animation) has no correlation with the voice and fails here.
        $lipsync = $this->lipsyncReport($video);

        // The trace is written by every render (render.mjs). A missing trace
        // means an old renderer or a failed telemetry write: never let that
        // silently pass as "lip sync OK".
        if ($lipsync === null) {
            $checks['lipsync'] = $this->assert(false, 'trace lip-sync absente (renderer divergent)');
        } else {
            $checks['lipsync'] = $this->assert(
                $lipsync['samples'] >= 20
                    && $lipsync['correlation'] >= 0.45
                    // Restored natural mapping stays inside the first viseme
                    // (<= 0.34); correlation is the decisive signal.
                    && $lipsync['max'] >= 0.28
                    && $lipsync['quiet'] <= 0.35,
                'corrélation bouche/voix '.number_format($lipsync['correlation'], 2, '.', '')
                .', ouverture max '.number_format($lipsync['max'], 2, '.', '')
                .', bouche au silence '.number_format($lipsync['quiet'], 2, '.', '')
                .' ('.$lipsync['samples'].' points)'
            );
        }

        $black = $this->longestBlack($video);
        $checks['no_black'] = $this->assert($black < 1.2, number_format($black, 2, '.', '').' s de noir consécutif');

        $freeze = $this->longestFreeze($video);
        $checks['no_freeze'] = $this->assert($freeze < 2.0, number_format($freeze, 2, '.', '').' s d\'image figée');

        $frames = $this->sampleFrames($video, $jobId, (float) ($probe['format']['duration'] ?? 0));
        $checks['frame_samples'] = $this->assert($frames !== [], count($frames).' captures de contrôle');

        // Picture checks: a flat, empty, clipped or frozen frame is a failed
        // render even when the container is valid.
        $reports = array_values(array_filter(array_map(fn ($frame) => $this->frameReport($frame), $frames)));

        if ($reports !== []) {
            $minContrast = min(array_column($reports, 'std'));
            $maxDark = max(array_column($reports, 'dark'));
            $minDark = min(array_column($reports, 'dark'));
            $maxBorder = max(array_column($reports, 'border_bright'));

            $checks['frame_contrast'] = $this->assert(
                $minContrast >= 12.0,
                'écart-type minimal '.number_format($minContrast, 1, '.', '').' (plancher 12)'
            );
            $checks['frame_exposure'] = $this->assert(
                $minDark >= 0.04 && $maxDark <= 0.94,
                'part sombre '.number_format($minDark * 100, 1, '.', '').'�??'.number_format($maxDark * 100, 1, '.', '').' %'
            );
            $checks['safe_margins'] = $this->assert(
                $maxBorder <= 0.06,
                'bord clair '.number_format($maxBorder * 100, 2, '.', '').' % (max 6 %)'
            );

            $distinct = $this->frameDistance($reports);

            // Relative distance: the 16x9 signature is an average luminance in
            // 0..255, so a dark palette (75-85% near-black) can only move a few
            // units even when the picture really changes. Normalising by the
            // frame brightness keeps the check fair across all palettes while
            // still returning ~0 for a frozen render.
            $checks['frames_distinct'] = $this->assert(
                $distinct >= 3.0,
                'écart moyen relatif entre captures '.number_format($distinct, 1, '.', '').' %'
            );

            // A factory must not publish the same film twice: the frame
            // signature is compared with the last renders before release. A
            // different duration means a different film, so it is not compared.
            $signature = array_merge(...array_map(static fn ($report) => $report['signature'], $reports));
            [$duplicateOf, $similarity] = $this->duplicateLookup($signature, (float) ($probe['format']['duration'] ?? 0), $jobId);

            $duplicateEnabled = (bool) config('video.qa_duplicate_enabled', true);
            $duplicateThreshold = (float) config('video.qa_duplicate_threshold', 0.975);
            $checks['not_duplicate'] = $this->assert(
                ! $duplicateEnabled || $duplicateOf === null || $similarity < $duplicateThreshold,
                ! $duplicateEnabled
                    ? 'contrôle doublon désactivé'
                    : ($duplicateOf === null
                        ? 'aucun rendu comparable en mémoire'
                        : 'ressemblance '.number_format($similarity * 100, 1, '.', '').' % avec le job '.$duplicateOf.' (seuil '.number_format($duplicateThreshold * 100, 1, '.', '').' %)')
            );

            if ($checks['not_duplicate']['ok'] && (bool) config('video.qa_duplicate_enabled', true)) {
                $this->rememberSignature($signature, $jobId, (float) ($probe['format']['duration'] ?? 0));
            }
        }

        // Zone checks: an empty header, an empty text panel or an empty avatar
        // frame is a broken composition even when the whole image looks fine.
        if ($frames !== []) {
            $zones = [];

            foreach ($frames as $frame) {
                $zones[] = $this->zoneReport($frame);
            }

            $zones = array_values(array_filter($zones));
        }

        if (($zones ?? []) !== []) {
            $minPanel = min(array_map(static fn ($zone) => $zone['panel'], $zones));
            $minAvatar = min(array_map(static fn ($zone) => $zone['avatar'], $zones));
            $minHeader = min(array_map(static fn ($zone) => $zone['header'], $zones));

            $checks['panel_content'] = $this->assert(
                $minPanel >= 12.0,
                'contraste panneau minimal '.number_format($minPanel, 1, '.', '')
            );
            $checks['avatar_content'] = $this->assert(
                $minAvatar >= 10.0,
                'contraste avatar minimal '.number_format($minAvatar, 1, '.', '')
            );
            $checks['header_content'] = $this->assert(
                $minHeader >= 6.0,
                'contraste en-tête minimal '.number_format($minHeader, 1, '.', '')
            );
        }

        $passed = true;

        foreach ($checks as $check) {
            if (! $check['ok']) {
                $passed = false;
            }
        }

        $report = $this->writeReport($video, $checks, $frames, $jobId);

        return ['passed' => $passed, 'checks' => $checks, 'frames' => $frames, 'report' => $report];
    }

    /**
     * @return array{ok:bool,detail:string}
     */
    private function assert(bool $ok, string $detail): array
    {
        return ['ok' => $ok, 'detail' => $detail];
    }

    /**
     * @return array<string,mixed>
     */
    private function probe(string $video): array
    {
        $probe = (string) config('video.ffprobe', base_path('video-renderer/node_modules/ffprobe-static/bin/win32/x64/ffprobe.exe'));

        $command = escapeshellarg($probe).' -v error -show_entries stream=codec_type,codec_name,width,height,r_frame_rate,channels'
            .' -show_entries format=duration,size -of json '.escapeshellarg($video).' 2>&1';

        exec($command, $lines, $code);
        $decoded = json_decode(implode('', $lines), true);

        return $code === 0 && is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string,mixed>  $probe
     * @return array<string,mixed>|null
     */
    private function firstStream(array $probe, string $type): ?array
    {
        foreach ((array) ($probe['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === $type) {
                return $stream;
            }
        }

        return null;
    }

    private function fps(string $rate): float
    {
        $parts = explode('/', $rate);

        if (count($parts) !== 2 || (float) $parts[1] === 0.0) {
            return 0.0;
        }

        return (float) $parts[0] / (float) $parts[1];
    }

    private function loudness(string $video): ?float
    {
        $ffmpeg = (string) config('video.ffmpeg', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe'));

        $command = escapeshellarg($ffmpeg).' -hide_banner -nostats -i '.escapeshellarg($video)
            .' -map 0:a -af ebur128=framelog=quiet -f null - 2>&1';

        exec($command, $lines, $code);

        foreach (array_reverse($lines) as $line) {
            if (preg_match('/I:\s*(-?\d+(?:\.\d+)?)\s*LUFS/', $line, $match)) {
                return (float) $match[1];
            }
        }

        return null;
    }

    private function longestBlack(string $video): float
    {
        $ffmpeg = (string) config('video.ffmpeg', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe'));

        $command = escapeshellarg($ffmpeg).' -hide_banner -nostats -i '.escapeshellarg($video)
            .' -vf blackdetect=d=0.5:pix_th=0.10 -an -f null - 2>&1';

        exec($command, $lines, $code);
        $longest = 0.0;

        foreach ($lines as $line) {
            if (preg_match('/black_duration:(\d+(?:\.\d+)?)/', $line, $match)) {
                $longest = max($longest, (float) $match[1]);
            }
        }

        return $longest;
    }

    private function longestFreeze(string $video): float
    {
        $ffmpeg = (string) config('video.ffmpeg', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe'));

        $command = escapeshellarg($ffmpeg).' -hide_banner -nostats -i '.escapeshellarg($video)
            .' -vf freezedetect=n=-60dB:d=2 -an -f null - 2>&1';

        exec($command, $lines, $code);
        $longest = 0.0;

        foreach ($lines as $line) {
            if (preg_match('/freeze_duration:(\d+(?:\.\d+)?)/', $line, $match)) {
                $longest = max($longest, (float) $match[1]);
            }
        }

        return $longest;
    }

    /**
     * Read the renderer's mouth/voice trace and measure whether the rig is
     * actually driven by the narration rather than by the frame clock.
     *
     * @return array{samples:int,correlation:float,max:float,quiet:float}|null
     */
    private function lipsyncReport(string $video): ?array
    {
        $stem = (string) preg_replace('/\.mp4$/i', '', $video);
        $candidates = [$stem.'.lipsync.json'];

        // The published file is the sound-design mux; the trace sits next to
        // the base render it was produced from.
        if (preg_match('/_sound$/i', $stem) === 1) {
            $candidates[] = (string) preg_replace('/_sound$/i', '', $stem).'.lipsync.json';
        }

        $rows = null;

        foreach ($candidates as $file) {
            if (! is_file($file)) {
                continue;
            }

            $decoded = json_decode((string) file_get_contents($file), true);

            if (is_array($decoded) && $decoded !== []) {
                $rows = $decoded;
                break;
            }
        }

        if ($rows === null) {
            return null;
        }

        $points = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['mouth'], $row['level'])) {
                continue;
            }

            $points[] = ['mouth' => (float) $row['mouth'], 'level' => (float) $row['level']];
        }

        if ($points === []) {
            return null;
        }

        $speech = array_values(array_filter($points, static fn (array $point): bool => $point['level'] > 0.12));
        $quiet = array_values(array_filter($points, static fn (array $point): bool => $point['level'] <= 0.05));

        return [
            'samples' => count($speech),
            'correlation' => $this->pearson(
                array_column($speech, 'level'),
                array_column($speech, 'mouth')
            ),
            'max' => max(array_column($points, 'mouth')),
            'quiet' => $quiet === [] ? 0.0 : max(array_column($quiet, 'mouth')),
        ];
    }

    /**
     * @param  list<float>  $xs
     * @param  list<float>  $ys
     */
    private function pearson(array $xs, array $ys): float
    {
        $n = min(count($xs), count($ys));

        if ($n < 3) {
            return 0.0;
        }

        $meanX = array_sum($xs) / $n;
        $meanY = array_sum($ys) / $n;
        $cov = 0.0;
        $varX = 0.0;
        $varY = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $dx = $xs[$i] - $meanX;
            $dy = $ys[$i] - $meanY;
            $cov += $dx * $dy;
            $varX += $dx * $dx;
            $varY += $dy * $dy;
        }

        if ($varX <= 0.0 || $varY <= 0.0) {
            return 0.0;
        }

        return $cov / sqrt($varX * $varY);
    }

    /**
     * @return list<string>
     */
    private function sampleFrames(string $video, ?int $jobId, float $duration): array
    {
        $ffmpeg = (string) config('video.ffmpeg', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe'));
        $dir = storage_path('app/qa/'.($jobId ?? 'adhoc'));
        File::ensureDirectoryExists($dir);

        $frames = [];
        $points = [0.12, 0.45, 0.85];

        foreach ($points as $index => $ratio) {
            $at = max(0.0, $duration * $ratio);
            $file = $dir.'/frame_'.($index + 1).'.jpg';
            $command = escapeshellarg($ffmpeg).' -hide_banner -v error -ss '.number_format($at, 3, '.', '')
                .' -i '.escapeshellarg($video).' -frames:v 1 -q:v 3 -y '.escapeshellarg($file).' 2>&1';

            exec($command, $lines, $code);

            if ($code === 0 && is_file($file) && filesize($file) > 0) {
                $frames[] = $file;
            }
        }

        return $frames;
    }

    /**
     * Luminance profile of one frame: contrast, darkness, and how much light
     * reaches the outer band (a title clipped by the frame edge shows up there).
     *
     * @return array{std:float,dark:float,border_bright:float,signature:list<float>}|null
     */
    public function frameReport(string $image): ?array
    {
        $resource = @imagecreatefromjpeg($image);

        if ($resource === false) {
            return null;
        }

        $width = imagesx($resource);
        $height = imagesy($resource);
        $step = max(1, (int) round($width / 240));
        $margin = max(8, (int) round($width * 0.012));

        $sum = 0.0;
        $sumSq = 0.0;
        $dark = 0;
        $border = 0;
        $borderBright = 0;
        $count = 0;
        $grid = array_fill(0, 16 * 9, 0.0);
        $gridCount = array_fill(0, 16 * 9, 0);
        // Per-edge counters: a title clipped on the right must not be diluted
        // by the three other edges that stay dark.
        $edges = ['top' => [0, 0], 'bottom' => [0, 0], 'left' => [0, 0], 'right' => [0, 0]];

        for ($y = 0; $y < $height; $y += $step) {
            for ($x = 0; $x < $width; $x += $step) {
                $rgb = imagecolorat($resource, $x, $y);
                $luminance = 0.2126 * (($rgb >> 16) & 0xFF) + 0.7152 * (($rgb >> 8) & 0xFF) + 0.0722 * ($rgb & 0xFF);

                $sum += $luminance;
                $sumSq += $luminance * $luminance;
                $count++;

                if ($luminance < 32) {
                    $dark++;
                }

                if ($x < $margin || $y < $margin || $x > $width - $margin || $y > $height - $margin) {
                    $border++;

                    if ($luminance > 170) {
                        $borderBright++;
                    }
                }

                $bright = $luminance > 170;

                if ($x < $margin) {
                    $edges['left'][0]++;
                    if ($bright) $edges['left'][1]++;
                }
                if ($x > $width - $margin) {
                    $edges['right'][0]++;
                    if ($bright) $edges['right'][1]++;
                }
                if ($y < $margin) {
                    $edges['top'][0]++;
                    if ($bright) $edges['top'][1]++;
                }
                if ($y > $height - $margin) {
                    $edges['bottom'][0]++;
                    if ($bright) $edges['bottom'][1]++;
                }

                $cell = (int) floor($y / $height * 9) * 16 + (int) floor($x / $width * 16);
                $grid[$cell] += $luminance;
                $gridCount[$cell]++;
            }
        }

        imagedestroy($resource);

        $mean = $count > 0 ? $sum / $count : 0.0;
        $variance = $count > 0 ? max(0.0, $sumSq / $count - $mean * $mean) : 0.0;

        $signature = [];

        foreach ($grid as $index => $total) {
            $signature[] = $gridCount[$index] > 0 ? $total / $gridCount[$index] : 0.0;
        }

        $worstEdge = 0.0;

        foreach ($edges as $edge) {
            if ($edge[0] > 0) {
                $worstEdge = max($worstEdge, $edge[1] / $edge[0]);
            }
        }

        return [
            'std' => sqrt($variance),
            'dark' => $count > 0 ? $dark / $count : 0.0,
            'border_bright' => $worstEdge,
            'signature' => $signature,
        ];
    }

    /**
     * @param  list<array{signature:list<float>}>  $reports
     */
    private function frameDistance(array $reports): float    {
        $distances = [];

        for ($i = 1; $i < count($reports); $i++) {
            $a = $reports[$i - 1]['signature'];
            $b = $reports[$i]['signature'];
            $meanA = array_sum($a) / max(1, count($a));
            $meanB = array_sum($b) / max(1, count($b));
            $scale = max(3.0, ($meanA + $meanB) / 2.0);
            $sum = 0.0;

            foreach ($a as $index => $value) {
                $sum += abs($value - ($b[$index] ?? 0));
            }

            // Percentage of the available luminance range actually changing.
            $distances[] = 100.0 * ($sum / max(1, count($a))) / $scale;
        }

        return $distances === [] ? 0.0 : array_sum($distances) / count($distances);
    }

    /**
     * Contrast per composition zone: the header bar, the text panel and the
     * avatar. Each zone must carry real detail, otherwise a layer silently
     * failed to draw.
     *
     * @return array{header:float,panel:float,avatar:float}|null
     */
    public function zoneReport(string $image): ?array
    {
        $resource = @imagecreatefromjpeg($image);

        if ($resource === false) {
            return null;
        }

        $width = imagesx($resource);
        $height = imagesy($resource);

        $report = [
            'header' => $this->boxStd($resource, 0, (int) ($height * 0.02), $width, (int) ($height * 0.11)),
            'panel' => $this->boxStd($resource, 0, (int) ($height * 0.12), (int) ($width * 0.62), (int) ($height * 0.9)),
            'avatar' => $this->boxStd($resource, (int) ($width * 0.65), (int) ($height * 0.08), $width, (int) ($height * 0.92)),
        ];

        imagedestroy($resource);

        return $report;
    }

    private function boxStd(\GdImage $resource, int $x0, int $y0, int $x1, int $y1): float
    {
        $step = 3;
        $count = 0;
        $sum = 0.0;
        $sumSq = 0.0;

        for ($y = $y0; $y < $y1; $y += $step) {
            for ($x = $x0; $x < $x1; $x += $step) {
                $rgb = imagecolorat($resource, $x, $y);
                $luminance = 0.2126 * (($rgb >> 16) & 0xFF) + 0.7152 * (($rgb >> 8) & 0xFF) + 0.0722 * ($rgb & 0xFF);
                $sum += $luminance;
                $sumSq += $luminance * $luminance;
                $count++;
            }
        }

        if ($count === 0) {
            return 0.0;
        }

        $mean = $sum / $count;

        return sqrt(max(0.0, $sumSq / $count - $mean * $mean));
    }

    /**
     * Compare a frame signature with the last published renders.
     *
     * @param  list<float>  $signature
     * @return array{0:?int,1:float}
     */
    private function duplicateLookup(array $signature, float $duration, ?int $jobId = null): array
    {
        $registry = $this->registry();
        $best = null;
        $bestSimilarity = 0.0;

        foreach ($registry as $entry) {
            $other = (array) ($entry['signature'] ?? []);
            $otherDuration = (float) ($entry['duration'] ?? 0);

            if ($other === [] || count($other) !== count($signature)) {
                continue;
            }

            // Re-rendering the same job after a fix is a normal operation, not
            // a duplicate publication.
            if ($jobId !== null && (int) ($entry['job'] ?? 0) === $jobId) {
                continue;
            }

            if ($duration > 0 && $otherDuration > 0 && abs($duration - $otherDuration) / max($duration, $otherDuration) > 0.1) {
                continue;
            }

            $sum = 0.0;

            foreach ($signature as $index => $value) {
                $sum += abs($value - (float) $other[$index]);
            }

            $similarity = 1.0 - min(1.0, ($sum / count($signature)) / 255.0);

            if ($similarity > $bestSimilarity) {
                $bestSimilarity = $similarity;
                $best = (int) ($entry['job'] ?? 0);
            }
        }

        return [$best, $bestSimilarity];
    }

    /**
     * @param  list<float>  $signature
     */
    private function rememberSignature(array $signature, ?int $jobId, float $duration): void
    {
        if ($jobId === null) {
            return;
        }

        $file = storage_path('app/qa/registry.json');
        $entries = $this->registry();
        $entries[] = [
            'job' => $jobId,
            'at' => now()->toIso8601String(),
            'duration' => round($duration, 3),
            'signature' => array_map(static fn ($v) => round((float) $v, 1), $signature),
        ];
        $entries = array_slice($entries, -30);

        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, json_encode(['entries' => $entries], JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function registry(): array
    {
        $file = storage_path('app/qa/registry.json');

        if (! is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded['entries'] ?? null) ? (array) $decoded['entries'] : [];
    }

    /**
     * @param  array<string,array{ok:bool,detail:string}>  $checks
     * @param  list<string>  $frames
     */
    private function writeReport(string $video, array $checks, array $frames, ?int $jobId): string
    {
        $dir = storage_path('app/qa/'.($jobId ?? 'adhoc'));
        File::ensureDirectoryExists($dir);
        $file = $dir.'/report.json';

        file_put_contents($file, json_encode([
            'video' => $video,
            'checked_at' => now()->toIso8601String(),
            'passed' => ! in_array(false, array_column($checks, 'ok'), true),
            'checks' => $checks,
            'frames' => $frames,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $file;
    }
}


