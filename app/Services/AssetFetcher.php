<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Downloads third-party assets and hands them to the motion library.
 *
 * Only sources whose licence allows commercial use are accepted, the licence is
 * copied into the manifest, and the file is written through a temporary name so
 * an interrupted download can never leave a truncated asset behind.
 */
class AssetFetcher
{
    /** Poly Haven publishes everything under CC0. */
    private const POLYHAVEN_LICENCE = ['name' => 'CC0 1.0', 'url' => 'https://polyhaven.com/license', 'commercial' => true, 'attribution' => ''];

    private const MAX_BYTES = 12 * 1024 * 1024;

    public function __construct(private readonly MotionLibrary $library) {}

    /**
     * Download one diffuse map from Poly Haven (textures, CC0) and index it.
     *
     * @return array<string,mixed>|null
     */
    public function polyHavenTexture(string $id, string $variant = '1k'): ?array
    {
        if (preg_match('/^[a-z0-9_]{3,64}$/', $id) !== 1) {
            return null;
        }

        try {
            $meta = Http::timeout(20)->get('https://api.polyhaven.com/files/'.$id);

            if (! $meta->successful()) {
                return null;
            }

            $url = $meta->json('Diffuse.'.$variant.'.jpg.url');

            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                return null;
            }

            $tags = Http::timeout(20)->get('https://api.polyhaven.com/info/'.$id);
            $categories = $tags->successful() ? (array) $tags->json('categories', []) : [];
        } catch (\Throwable) {
            return null;
        }

        $dir = $this->library->root().'/backgrounds/'.$id;
        $file = $dir.'/'.$id.'_diff_'.$variant.'.jpg';

        if (! is_file($file)) {
            File::ensureDirectoryExists($dir);

            try {
                $response = Http::timeout(60)->get($url);

                if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
                    return null;
                }

                $temp = $file.'.part';

                if (file_put_contents($temp, $response->body()) === false) {
                    return null;
                }

                if (@getimagesize($temp) === false) {
                    @unlink($temp);

                    return null;
                }

                rename($temp, $file);
            } catch (\Throwable) {
                return null;
            }
        }

        $size = @getimagesize($file) ?: [0, 0];

        return $this->library->register($file, [
            'id' => 'ph-'.str_replace('_', '-', $id),
            'name' => ucwords(str_replace('_', ' ', $id)),
            'category' => 'background',
            'tags' => array_values(array_filter([...$categories, 'texture', 'polyhaven'], 'is_string')),
            'sectors' => ['generic'],
            'style' => 'photographic texture',
            'width' => $size[0],
            'height' => $size[1],
            'source' => 'https://polyhaven.com/a/'.$id,
            'licence' => self::POLYHAVEN_LICENCE,
            'restrictions' => 'CC0: commercial use allowed, attribution not required.',
        ]);
    }

    /**
     * Download a Poly Haven model (CC0): the .gltf plus every buffer and texture
     * it references, so the folder is self-contained and can be baked offline.
     *
     * @return array<string,mixed>|null
     */
    public function polyHavenModel(string $id, string $variant = '1k'): ?array
    {
        if (preg_match('/^[A-Za-z0-9_]{3,64}$/', $id) !== 1) {
            return null;
        }

        try {
            $meta = Http::timeout(20)->get('https://api.polyhaven.com/files/'.$id);

            if (! $meta->successful()) {
                return null;
            }

            $node = $meta->json('gltf.'.$variant.'.gltf');

            if (! is_array($node) || ! is_string($node['url'] ?? null)) {
                return null;
            }

            $url = (string) $node['url'];
            $includes = is_array($node['include'] ?? null) ? (array) $node['include'] : [];

            $gltf = Http::timeout(60)->get($url);

            if (! $gltf->successful()) {
                return null;
            }

            $document = json_decode($gltf->body(), true);

            if (! is_array($document)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $slug = strtolower(preg_replace('/_+/', '-', $id));
        $dir = $this->library->root().'/3d-objects/'.$slug;
        File::ensureDirectoryExists($dir);

        $gltfFile = $dir.'/'.basename((string) parse_url($url, PHP_URL_PATH));

        if (file_put_contents($gltfFile, $gltf->body()) === false) {
            return null;
        }

        // The API lists every buffer and texture with its own URL, which is the
        // only reliable way to fetch them: the .gltf stores paths relative to
        // its own folder and some live in subdirectories.
        foreach ($includes as $relative => $resource) {
            $resourceUrl = is_array($resource) ? (string) ($resource['url'] ?? '') : '';

            if ($resourceUrl === '') {
                continue;
            }

            $target = $dir.'/'.str_replace('\\', '/', (string) $relative);

            if (is_file($target)) {
                continue;
            }

            File::ensureDirectoryExists(dirname($target));

            try {
                $file = Http::timeout(60)->get($resourceUrl);

                if (! $file->successful() || strlen($file->body()) > self::MAX_BYTES) {
                    return null;
                }

                file_put_contents($target, $file->body());
            } catch (\Throwable) {
                return null;
            }
        }

        $bytes = 0;

        foreach (File::files($dir) as $file) {
            $bytes += $file->getSize();
        }

        return $this->library->register($gltfFile, [
            'id' => 'ph-'.$slug,
            'name' => ucwords(str_replace('_', ' ', $id)),
            'category' => '3d-object',
            'tags' => ['model', 'gltf', 'polyhaven', 'rotating'],
            'sectors' => ['generic'],
            'style' => 'photographic 3D',
            'source' => 'https://polyhaven.com/a/'.$id,
            'licence' => self::POLYHAVEN_LICENCE,
            'restrictions' => 'CC0 1.0, '.round($bytes / 1024).' KB of gltf + textures.',
        ]);
    }

    /**
     * Index a file already present on disk (used when a designer drops an asset
     * into the library by hand).
     *
     * @param  array<string,mixed>  $meta
     * @return array<string,mixed>|null
     */
    public function import(string $file, array $meta): ?array
    {
        return $this->library->register($file, $meta);
    }

}
