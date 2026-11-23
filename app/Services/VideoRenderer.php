<?php

namespace App\Services;

use App\Models\NarrationJob;
use Symfony\Component\Process\Process;

/**
 * Runs the Node capture (headless Chromium) and ffmpeg encode for one
 * narration, returning the produced MP4 path inside the public disk.
 */
class VideoRenderer
{
    public function __construct(private readonly HyperFramesRenderer $hyperframes) {}

    public function isAvailable(): bool
    {
        if ($this->engine() === 'hyperframes') {
            return $this->hyperframes->isAvailable();
        }

        $dir = (string) config('video.renderer_path', '');

        return (bool) config('video.enabled', true)
            && is_dir($dir)
            && is_file($dir.'/render.mjs')
            && is_dir($dir.'/node_modules');
    }

    /**
     * @param  array{width?:int,height?:int,fps?:int,timeout?:int,format?:string}  $options
     * @return array{path: string, bytes: int, duration: float|null}
     */
    public function render(int $jobId, string $signedUrl, string $outputPath, string $audioPath = '', array $options = [], ?NarrationJob $job = null): array
    {
        if ($this->engine() === 'hyperframes') {
            if ($job === null) {
                throw new \RuntimeException('The HyperFrames engine needs the narration job payload.');
            }

            return $this->hyperframes->render($job, $audioPath, $outputPath, $options);
        }
        $dir = (string) config('video.renderer_path');
        $node = (string) config('video.node_binary', 'node');
        $timeout = (int) ($options['timeout'] ?? config('video.timeout_seconds', 2400));

        $command = [
            $node,
            $dir.'/render.mjs',
            '--url', $signedUrl,
            '--out', $outputPath,
            '--width', (string) ($options['width'] ?? config('video.width', 1920)),
            '--height', (string) ($options['height'] ?? config('video.height', 1080)),
            '--fps', (string) ($options['fps'] ?? config('video.fps', 60)),
            '--crf', (string) ($options['crf'] ?? config('video.crf', 18)),
            '--preset', (string) ($options['preset'] ?? config('video.preset', 'veryfast')),
            '--audio-bitrate', (string) ($options['audio_bitrate'] ?? config('video.audio_bitrate', '192k')),
            '--timeout', (string) $timeout,
        ];

        if ($audioPath !== '') {
            $command[] = '--audio';
            $command[] = $audioPath;
        }

        $process = new Process($command, $dir, null, null, $timeout + 120);
        $process->run();

        $output = $process->getOutput();
        $result = null;

        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            if (str_starts_with($line, 'RESULT ')) {
                $decoded = json_decode(substr($line, 7), true);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            }
        }

        if (! $process->isSuccessful() || $result === null || ! ($result['ok'] ?? false)) {
            $detail = is_array($result) ? ($result['error'] ?? '') : '';
            $detail = $detail !== '' ? $detail : mb_substr($process->getErrorOutput(), -1200);

            throw new \RuntimeException('Video renderer failed: '.($detail !== '' ? $detail : 'unknown error'));
        }

        if (! is_file($outputPath) || filesize($outputPath) < 10000) {
            throw new \RuntimeException('Video renderer reported success but produced no usable MP4.');
        }

        return [
            'path' => $outputPath,
            'bytes' => (int) filesize($outputPath),
            'duration' => isset($result['capture']['duration']) ? (float) $result['capture']['duration'] : null,
            'job_id' => $jobId,
        ];
    }

    private function engine(): string
    {
        return strtolower((string) config('video.engine', 'livliv')) === 'hyperframes' ? 'hyperframes' : 'livliv';
    }
}
