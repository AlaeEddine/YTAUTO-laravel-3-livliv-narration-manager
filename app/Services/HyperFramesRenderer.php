<?php

namespace App\Services;

use App\Models\NarrationJob;
use Symfony\Component\Process\Process;

/**
 * HyperFrames renderer: builds a job-specific HTML composition (static
 * clips + a paused GSAP timeline) and lets the local HyperFrames CLI seek
 * and encode it to MP4. Entirely local: bundled fonts, local GSAP, local
 * Chromium and local ffmpeg; no cloud credits are involved.
 */
class HyperFramesRenderer
{
    public function __construct(private readonly BrandAssets $brands) {}

    public function isAvailable(): bool
    {
        $script = (string) config('video.hyperframes.script', '');
        $nodeModules = (string) config('video.renderer_path', '').'/node_modules';

        return (bool) config('video.enabled', true)
            && is_file($script)
            && is_dir($nodeModules)
            && is_file((string) config('video.hyperframes.ffmpeg', ''))
            && is_file((string) config('video.hyperframes.ffprobe', ''));
    }

    /**
     * @return array{path:string,bytes:int,duration:float|null}
     */
    public function render(NarrationJob $job, string $audioPath, string $outputPath, array $options = []): array
    {
        if (! is_file($audioPath)) {
            throw new \RuntimeException('Narration audio not found: '.$audioPath);
        }

        $workRoot = (string) config('video.hyperframes.work_dir', storage_path('app/hf-work'));
        $workDir = $workRoot.'/job-'.$job->id;
        $payloadPath = $workRoot.'/job-'.$job->id.'.json';

        if (! is_dir($workRoot)) {
            mkdir($workRoot, 0777, true);
        }

        $payload = $this->payload($job, $audioPath, $options);
        file_put_contents($payloadPath, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        $node = (string) config('video.node_binary', 'node');
        $script = (string) config('video.hyperframes.script');
        $timeout = (int) ($options['timeout'] ?? config('video.timeout_seconds', 2400));

        $env = [
            'HYPERFRAMES_FFMPEG_PATH' => (string) config('video.hyperframes.ffmpeg'),
            'HYPERFRAMES_FFPROBE_PATH' => (string) config('video.hyperframes.ffprobe'),
            'HYPERFRAMES_NO_UPDATE_CHECK' => '1',
            'HYPERFRAMES_NO_AUTO_INSTALL' => '1',
        ];

        $browser = (string) config('video.hyperframes.browser', '');

        if ($browser === '') {
            $defaultChrome = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
            $browser = is_file($defaultChrome) ? $defaultChrome : '';
        }

        if ($browser !== '' && is_file($browser)) {
            $env['HYPERFRAMES_BROWSER_PATH'] = $browser;
        }

        $command = [
            $node,
            $script,
            '--data', $payloadPath,
            '--out', $outputPath,
            '--work', $workDir,
        ];

        $process = new Process($command, base_path('video-renderer'), $env, null, $timeout + 180);
        $process->run();

        $result = null;

        foreach (preg_split('/\r\n|\r|\n/', $process->getOutput()) ?: [] as $line) {
            if (str_starts_with($line, 'RESULT ')) {
                $decoded = json_decode(substr($line, 7), true);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            }
        }

        if (! $process->isSuccessful() || $result === null || ! ($result['ok'] ?? false)) {
            $detail = is_array($result) ? ($result['error'] ?? '') : '';
            $detail = $detail !== '' ? $detail : mb_substr($process->getErrorOutput()."\n".$process->getOutput(), -1600);

            throw new \RuntimeException('HyperFrames render failed: '.($detail !== '' ? $detail : 'unknown error'));
        }

        if (! is_file($outputPath) || filesize($outputPath) < 20000) {
            throw new \RuntimeException('HyperFrames reported success but produced no usable MP4.');
        }

        return [
            'path' => $outputPath,
            'bytes' => (int) filesize($outputPath),
            'duration' => isset($result['duration']) ? (float) $result['duration'] : null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(NarrationJob $job, string $audioPath, array $options): array
    {
        $meta = is_array($job->meta) ? $job->meta : [];
        $language = str_starts_with(strtolower((string) $job->language), 'ar') ? 'ar' : 'fr';
        $title = (string) ($meta['title'] ?? $job->title ?? '');
        $brandInput = is_array($meta['brand'] ?? null) ? $meta['brand'] : [];
        // An explicit identity slug wins over the company name so several
        // offers of the same company can pin one brand manifest.
        $brandLookup = trim((string) ($meta['identity'] ?? ''))
            ?: (string) ($meta['company'] ?? $brandInput['name'] ?? '');
        $brand = $this->brands->for($brandLookup, $brandInput);

        return [
            'job' => $job->id,
            'title' => $title,
            'language' => $language,
            'format' => (string) ($options['format'] ?? $meta['format'] ?? config('video.format', '16:9')),
            'profile' => (string) ($meta['profile'] ?? ''),
            'composition_template' => (string) ($meta['composition_template'] ?? 'emploi'),
            'target_duration' => (int) ($meta['target_duration'] ?? 0),
            'pronunciation_profile' => (string) ($meta['pronunciation_profile'] ?? ''),
            'fps' => (int) config('video.fps', 30),
            'crf' => (int) config('video.hyperframes.crf', 18),
            'outro_seconds' => (float) config('video.outro_seconds', 1.5),
            'timeout' => (int) config('video.timeout_seconds', 2400),
            'audio' => $audioPath,
            'facts' => [
                'company' => (string) ($meta['company'] ?? ''),
                'position' => $title,
                'location' => (string) ($meta['location'] ?? ''),
                'contract' => (string) ($meta['contract_type'] ?? ''),
                'salary' => (string) ($meta['salary'] ?? ''),
            ],
            'sections' => array_values(array_filter(array_map(
                static fn ($section) => is_string($section) ? trim($section) : '',
                (array) ($meta['sections'] ?? [])
            ))),
            'brand' => $brand,
        ];
    }
}
