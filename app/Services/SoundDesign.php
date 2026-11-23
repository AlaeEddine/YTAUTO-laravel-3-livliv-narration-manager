<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Sound design for the render: one music bed, a few punctuation cues and a
 * side-chain duck so the narration always wins.
 *
 * Every asset is either generated locally (no third-party rights, so nothing to
 * license) or read from the motion library. The mix never re-encodes the video:
 * it copies the H.264 stream and replaces the audio track.
 */
class SoundDesign
{
    /** Music bed level under the voice, before ducking. */
    private const BED_GAIN = 0.18;

    public function libraryRoot(): string
    {
        return public_path('motion-library');
    }

    /**
     * The procedural bed: a slow minor pad, low-passed and slightly detuned so
     * it reads as tension rather than as a test tone. 60 s, loopable by trim.
     */
    public function ensureBed(): ?string
    {
        $dir = $this->libraryRoot().'/music/ambient-pad';
        $file = $dir.'/bed.wav';

        if (is_file($file)) {
            $this->publish($file, 'ambient-pad', 'music', [
                'name' => 'Ambient pad bed',
                'tags' => ['bed', 'ambient', 'corporate', 'tension'],
                'sectors' => ['generic', 'finance', 'industrial'],
                'duration' => 60.0,
            ]);

            return $file;
        }

        File::ensureDirectoryExists($dir);

        $graph = implode(',', [
            '[0:a]volume=0.30[a0]',
            '[1:a]volume=0.26[a1]',
            '[2:a]volume=0.22[a2]',
            '[3:a]volume=0.18[a3]',
            '[a0][a1][a2][a3]amix=inputs=4:normalize=0[pad]',
            '[pad]chorus=0.6:0.9:50|60:0.4|0.32:0.25|0.4:2|1.3,lowpass=f=1100,'
                .'tremolo=f=0.18:d=0.25,aecho=0.7:0.6:420|780:0.28|0.18,'
                .'afade=t=in:st=0:d=2,afade=t=out:st=57:d=3[out]',
        ]);

        $this->run([
            '-f', 'lavfi', '-i', 'sine=frequency=110:duration=60',
            '-f', 'lavfi', '-i', 'sine=frequency=164.81:duration=60',
            '-f', 'lavfi', '-i', 'sine=frequency=220:duration=60',
            '-f', 'lavfi', '-i', 'sine=frequency=277.18:duration=60',
            '-filter_complex', $graph,
            '-map', '[out]', '-ar', '48000', '-ac', '2',
            $file,
        ]);

        $this->publish($file, 'ambient-pad', 'music', [
            'name' => 'Ambient pad bed',
            'tags' => ['bed', 'ambient', 'corporate', 'tension'],
            'sectors' => ['generic', 'finance', 'industrial'],
            'duration' => 60.0,
        ]);

        return is_file($file) ? $file : null;
    }

    /**
     * Punctuation cues. Generated once, then reused by every video.
     *
     * @return array{whoosh:string,impact:string,riser:string}
     */
    public function ensureCues(): array
    {
        $root = $this->libraryRoot().'/sound-effects';

        $defs = [
            'whoosh' => [
                'file' => $root.'/whoosh/whoosh.wav',
                'build' => [
                    '-f', 'lavfi', '-i', 'anoisesrc=c=pink:d=0.9:r=48000',
                    '-filter_complex',
                    'highpass=f=300,lowpass=f=5200,'
                        .'afade=t=in:st=0:d=0.45,afade=t=out:st=0.35:d=0.55,volume=0.55',
                    '-ar', '48000', '-ac', '2',
                ],
            ],
            'impact' => [
                'file' => $root.'/impact/impact.wav',
                'build' => [
                    '-f', 'lavfi', '-i', 'sine=frequency=62:duration=0.7',
                    '-f', 'lavfi', '-i', 'anoisesrc=c=white:d=0.2:r=48000',
                    '-filter_complex',
                    '[0:a]afade=t=out:st=0.05:d=0.65,volume=0.9[bass];'
                        .'[1:a]lowpass=f=3600,afade=t=out:st=0.02:d=0.18,volume=0.35[click];'
                        .'[bass][click]amix=inputs=2:normalize=0[out]',
                    '-map', '[out]', '-ar', '48000', '-ac', '2',
                ],
            ],
            'riser' => [
                'file' => $root.'/riser/riser.wav',
                'build' => [
                    '-f', 'lavfi', '-i', 'aevalsrc=(sin(2*PI*(240*t+520*t*t))*0.5+sin(2*PI*(120*t+260*t*t))*0.3):d=1.6:s=48000',
                    '-filter_complex',
                    'highpass=f=200,lowpass=f=7000,afade=t=in:st=0.2:d=1.3,afade=t=out:st=1.45:d=0.15,volume=0.35',
                    '-ar', '48000', '-ac', '2',
                ],
            ],
        ];

        $paths = [];

        foreach ($defs as $kind => $def) {
            if (! is_file($def['file'])) {
                File::ensureDirectoryExists(dirname($def['file']));
                $this->run(array_merge($def['build'], [$def['file']]));
            }

            $paths[$kind] = $def['file'];

            $this->publish($def['file'], $kind, 'sound-effect', [
                'name' => ucfirst($kind),
                'tags' => [$kind, 'transition', 'cue'],
                'sectors' => ['generic'],
                'duration' => $kind === 'riser' ? 1.6 : ($kind === 'impact' ? 0.7 : 0.9),
            ]);
        }

        return $paths;
    }

    /**
     * Register a generated file in the motion library, best effort: a broken
     * manifest must never stop a render.
     *
     * @param  array<string,mixed>  $meta
     */
    private function publish(string $file, string $id, string $category, array $meta): void
    {
        $manifest = dirname($file).'/manifest.json';

        if (is_file($manifest) && ! is_file($file)) {
            return;
        }

        if (is_file($manifest) && filesize($manifest) > 0) {
            return;
        }

        try {
            app(MotionLibrary::class)->register($file, array_merge($meta, [
                'id' => $id,
                'category' => $category,
                'source' => 'generated',
                'licence' => [
                    'name' => 'Generated in-house (no third-party rights)',
                    'commercial' => true,
                ],
            ]));
        } catch (\Throwable) {
            // Library indexing is not on the critical path.
        }
    }

    /**
     * Default cue sheet derived from the timeline, used when the creative plan
     * carries no explicit audio_cues. Times are seconds.
     *
     * @return list<array{kind:string,at:float,volume:float}>
     */
    public function defaultCues(float $duration, ?float $ctaStart = null): array
    {
        $cues = [
            ['kind' => 'whoosh', 'at' => 0.10, 'volume' => 0.45],
        ];

        if ($ctaStart !== null && $ctaStart > 2.0) {
            $cues[] = ['kind' => 'riser', 'at' => max(0.0, $ctaStart - 1.5), 'volume' => 0.30];
            $cues[] = ['kind' => 'impact', 'at' => $ctaStart, 'volume' => 0.55];
        }

        if ($duration > 6) {
            $cues[] = ['kind' => 'whoosh', 'at' => max(0.0, $duration - 1.1), 'volume' => 0.35];
        }

        return $cues;
    }

    /**
     * Replace the audio track of $video with voice + ducked bed + cues.
     *
     * @param  list<array{kind:string,at:float,volume?:float}>  $cues
     */
    public function mix(string $video, string $voice, string $out, array $cues = []): bool
    {
        if (! is_file($video) || ! is_file($voice)) {
            return false;
        }

        $bed = $this->ensureBed();
        $sfx = $this->ensureCues();
        $duration = $this->duration($video);

        if ($duration <= 0) {
            return false;
        }

        $inputs = [$video, $voice];
        $filters = [];
        $labels = [];

        // Narration (input 1 = the WAV) is authoritative: the MP4 track is a
        // copy of it, and a base render produced without --audio has no audio
        // stream at all. Reading input 1 keeps the voice in every case.
        $filters[] = '[1:a]aformat=channel_layouts=stereo,volume=1.0,asplit=2[vox][voxKey]';

        $bedIndex = null;

        if ($bed !== null) {
            $bedIndex = count($inputs);
            $inputs[] = $bed;
            $trim = number_format($duration, 3, '.', '');
            $outFade = number_format(max(0.0, $duration - 1.4), 3, '.', '');
            $filters[] = '['.$bedIndex.':a]aformat=channel_layouts=stereo,'
                .'volume='.self::BED_GAIN.',atrim=0:'.$trim.',asetpts=N/SR/TB,'
                .'afade=t=in:st=0:d=1.5,afade=t=out:st='.$outFade.':d=1.4[bed]';
            $filters[] = '[bed][voxKey]sidechaincompress=threshold=0.02:ratio=10:attack=12:release=420[duck]';
            $labels = ['[vox]', '[duck]'];
        } else {
            $labels = ['[vox]'];
        }

        $mixInputs = implode('', $labels);
        $filters[] = $mixInputs.'amix=inputs='.count($labels).':duration=first:normalize=0[mix0]';

        $previous = '[mix0]';
        $cueCount = 0;

        foreach ($cues as $cue) {
            $kind = (string) ($cue['kind'] ?? '');
            $file = $sfx[$kind] ?? null;

            if ($file === null || ! is_file($file)) {
                continue;
            }

            $index = count($inputs);
            $inputs[] = $file;
            $delayMs = max(0, (int) round(((float) ($cue['at'] ?? 0)) * 1000));
            $volume = max(0.0, min(1.0, (float) ($cue['volume'] ?? 0.4)));
            $label = '[sfx'.$index.']';

            $filters[] = '['.$index.':a]aformat=channel_layouts=stereo,'
                .'volume='.number_format($volume, 3, '.', '').',adelay='.$delayMs.'|'.$delayMs.$label;

            $next = '[mix'.($cueCount + 1).']';
            $filters[] = $previous.$label.'amix=inputs=2:duration=first:normalize=0'.$next;
            $previous = $next;
            $cueCount++;
        }

        $filters[] = $previous.'loudnorm=I=-16:TP=-1.5:LRA=11[aout]';

        $args = [];

        foreach ($inputs as $path) {
            $args[] = '-i';
            $args[] = $path;
        }

        $args = array_merge($args, [
            '-filter_complex', implode(';', $filters),
            '-map', '0:v:0',
            '-map', '[aout]',
            '-c:v', 'copy',
            '-c:a', 'aac',
            '-b:a', '192k',
            '-ar', '48000',
            '-movflags', '+faststart',
            '-y',
            $out,
        ]);

        return $this->run($args, allowFailure: true) === 0 && is_file($out);
    }

    private function duration(string $file): float
    {
        $probe = (string) config('video.ffprobe', base_path('video-renderer/node_modules/ffprobe-static/bin/win32/x64/ffprobe.exe'));

        $cmd = escapeshellarg($probe).' -v error -show_entries format=duration -of default=nw=1:nk=1 '.escapeshellarg($file).' 2>&1';
        exec($cmd, $lines, $code);

        return $code === 0 ? (float) trim(implode('', $lines)) : 0.0;
    }

    /** @var list<string> */
    public array $lastOutput = [];

    /**
     * @param  list<string>  $args
     */
    private function run(array $args, bool $allowFailure = false): int
    {
        $ffmpeg = (string) config('video.ffmpeg', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe'));

        if (! is_file($ffmpeg)) {
            throw new RuntimeException('FFmpeg introuvable: '.$ffmpeg);
        }

        $command = escapeshellarg($ffmpeg).' -hide_banner -v error -nostdin';

        foreach ($args as $arg) {
            $command .= ' '.escapeshellarg($arg);
        }

        exec($command.' 2>&1', $output, $code);

        $this->lastOutput = $output;

        if ($code !== 0 && ! $allowFailure) {
            throw new RuntimeException('FFmpeg a échoué ('.$code.'): '.implode(' | ', array_slice($output, -4)));
        }

        return $code;
    }
}
