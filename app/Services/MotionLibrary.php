<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Local motion library: one folder per asset, one manifest per asset, one index
 * for search. An asset without an established commercial licence is never
 * indexed, so the render can never pick something it has no right to publish.
 */
class MotionLibrary
{
    /** Categories understood by the planner. */
    public const CATEGORIES = [
        '3d-object', 'effect', 'environment', 'typography', 'logo-animation',
        'background', 'overlay', 'sound-effect', 'music',
    ];

    public const SECTORS = ['finance', 'technology', 'luxury', 'retail', 'industrial', 'generic'];

    /** Cache court des manifests vérifiés (voir manifests()). */
    private const MANIFEST_CACHE_KEY = 'motion-library:manifests:v1';

    public function root(): string
    {
        return public_path('motion-library');
    }

    /**
     * Register a file (generated locally or downloaded) as a library asset.
     *
     * @param  array<string,mixed>  $meta
     */
    public function register(string $file, array $meta): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $category = (string) ($meta['category'] ?? '');

        if (! in_array($category, self::CATEGORIES, true)) {
            return null;
        }

        $licence = (array) ($meta['licence'] ?? []);

        if (($licence['commercial'] ?? false) !== true) {
            return null;
        }

        $id = (string) ($meta['id'] ?? '');
        $id = preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/', $id) === 1
            ? $id
            : trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($id !== '' ? $id : basename($file, '.'.$this->extension($file)))), '-');

        $dir = dirname($file);

        $record = array_merge([
            'id' => $id,
            'name' => (string) ($meta['name'] ?? $id),
            'category' => $category,
            'tags' => array_values(array_filter((array) ($meta['tags'] ?? []), 'is_string')),
            'sectors' => array_values(array_intersect((array) ($meta['sectors'] ?? ['generic']), self::SECTORS)) ?: ['generic'],
            'style' => (string) ($meta['style'] ?? ''),
            'colours' => (array) ($meta['colours'] ?? []),
            'formats' => [strtolower($this->extension($file))],
            'width' => (int) ($meta['width'] ?? 0),
            'height' => (int) ($meta['height'] ?? 0),
            'duration' => (float) ($meta['duration'] ?? 0),
            'fps' => (float) ($meta['fps'] ?? 0),
            'alpha' => (bool) ($meta['alpha'] ?? false),
            'licence' => [
                'name' => (string) ($licence['name'] ?? 'generated'),
                'url' => (string) ($licence['url'] ?? ''),
                'commercial' => true,
                'attribution' => (string) ($licence['attribution'] ?? ''),
            ],
            'source' => (string) ($meta['source'] ?? 'generated'),
            'restrictions' => (string) ($meta['restrictions'] ?? ''),
            'imported_at' => now()->toIso8601String(),
            'file' => basename($file),
            'sha256' => hash_file('sha256', $file) ?: '',
            'bytes' => filesize($file) ?: 0,
            // Free-form technical details (sprite grid, codec, etc.).
            'meta' => is_array($meta['meta'] ?? null) ? $meta['meta'] : [],
        ], []);

        File::ensureDirectoryExists($dir);
        file_put_contents($dir.'/manifest.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        try {
            Cache::forget(self::MANIFEST_CACHE_KEY);
        } catch (\Throwable) {
            // Un cache indisponible ne doit pas empêcher l'enregistrement.
        }

        return $record;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function manifests(): array
    {
        // hash_file() sur les assets domine cet appel et la page de rendu le
        // demande deux fois par capture. Hacher ~20 Mo à chaque requête rendait
        // la scène assez lente pour dépasser les limites PHP/Chromium quand
        // ffmpeg tournait. Les manifests sont petits : on met le résultat
        // vérifié en cache quelques minutes et on l'invalide à l'enregistrement.
        return Cache::remember(self::MANIFEST_CACHE_KEY, now()->addSeconds(120), function (): array {
            $entries = [];
            $root = $this->root();

            if (! is_dir($root)) {
                return [];
            }

            foreach (File::allFiles($root) as $file) {
                if ($file->getFilename() !== 'manifest.json') {
                    continue;
                }

                $decoded = json_decode((string) file_get_contents($file->getPathname()), true);

                if (! is_array($decoded) || ! isset($decoded['id'], $decoded['category'])) {
                    continue;
                }

                if (($decoded['licence']['commercial'] ?? false) !== true) {
                    continue;
                }

                $decoded['_path'] = $file->getPathname();
                $decoded['_ok'] = is_file($file->getPath().'/'.($decoded['file'] ?? ''))
                    && ($decoded['sha256'] ?? '') !== ''
                    && hash_file('sha256', $file->getPath().'/'.($decoded['file'] ?? '')) === $decoded['sha256'];

                $entries[] = $decoded;
            }

            return $entries;
        });
    }

    /**
     * Deterministic picks: hard filters, then a score, then a rotation seeded by
     * the job so two consecutive videos do not open on the same asset.
     *
     * @param  array{category?:string,sector?:string,tags?:list<string>,max_duration?:float,alpha?:bool,seed?:int}  $query
     * @return list<array<string,mixed>>
     */
    public function search(array $query): array
    {
        $category = (string) ($query['category'] ?? '');
        $sector = (string) ($query['sector'] ?? '');
        $tags = array_map('mb_strtolower', array_filter((array) ($query['tags'] ?? []), 'is_string'));
        $maxDuration = (float) ($query['max_duration'] ?? 0.0);
        $alpha = $query['alpha'] ?? null;
        $seed = (int) ($query['seed'] ?? 0);

        $scored = [];

        foreach ($this->manifests() as $asset) {
            if (! $asset['_ok']) {
                continue;
            }

            if ($category !== '' && $asset['category'] !== $category) {
                continue;
            }

            if ($sector !== '' && ! in_array($sector, $asset['sectors'], true) && ! in_array('generic', $asset['sectors'], true)) {
                continue;
            }

            if ($alpha !== null && (bool) $asset['alpha'] !== (bool) $alpha) {
                continue;
            }

            if ($maxDuration > 0 && (float) $asset['duration'] > $maxDuration) {
                continue;
            }

            $score = 0.0;

            foreach ($tags as $tag) {
                if (in_array($tag, array_map('mb_strtolower', $asset['tags']), true)) {
                    $score += 2.0;
                }
            }

            if ($sector !== '' && in_array($sector, $asset['sectors'], true)) {
                $score += 3.0;
            }

            $score += min(2.0, ((float) $asset['duration']) / 10);

            // Rotation: jitter the score with a per-job hash so equally good
            // assets alternate between campaigns.
            $scored[] = ['score' => $score + (crc32($asset['id'].'|'.$seed) % 100) / 100, 'asset' => $asset];
        }

        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(static fn ($row) => $row['asset'], $scored);
    }

    /**
     * Write public/motion-library/index.json and return a short summary.
     *
     * @return array{count:int,categories:array<string,int>,index:string}
     */
    public function writeIndex(): array
    {
        $entries = $this->manifests();
        $categories = [];

        foreach ($entries as $entry) {
            $categories[$entry['category']] = ($categories[$entry['category']] ?? 0) + 1;
        }

        $index = $this->root().'/index.json';

        File::ensureDirectoryExists(dirname($index));
        file_put_contents($index, json_encode([
            'generated_at' => now()->toIso8601String(),
            'count' => count($entries),
            'assets' => array_map(static fn ($entry) => [
                'id' => $entry['id'],
                'category' => $entry['category'],
                'file' => $entry['file'],
                'formats' => $entry['formats'],
                'sectors' => $entry['sectors'],
                'tags' => $entry['tags'],
                'duration' => $entry['duration'],
                'licence' => $entry['licence']['name'],
            ], $entries),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['count' => count($entries), 'categories' => $categories, 'index' => $index];
    }

    private function extension(string $file): string
    {
        return strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
    }
}
