<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams generated audio and video from storage/app/public without
 * requiring the public/storage symlink (Windows-friendly).
 */
class MediaController
{
    public function audio(string $path): Response
    {
        if (! preg_match('/^[A-Za-z0-9._-]+\.wav$/', $path)) {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists('audio/'.$path)) {
            abort(404);
        }

        return $disk->response('audio/'.$path, null, [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function video(string $path): Response
    {
        if (! preg_match('/^[A-Za-z0-9._-]+\.mp4$/', $path)) {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists('video/'.$path)) {
            abort(404);
        }

        return $disk->response('video/'.$path, null, [
            'Content-Type' => 'video/mp4',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function thumbnail(string $path): Response
    {
        if (! preg_match('/^[A-Za-z0-9._-]+\.jpe?g$/', $path)) {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists('thumbnail/'.$path)) {
            abort(404);
        }

        return $disk->response('thumbnail/'.$path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function transcript(string $path): Response
    {
        if (! preg_match('/^[A-Za-z0-9._-]+\.(srt|txt)$/', $path)) {
            abort(404);
        }

        $disk = Storage::disk('public');

        if (! $disk->exists('transcript/'.$path)) {
            abort(404);
        }

        return $disk->response('transcript/'.$path, null, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function logo(string $folder, string $file): Response
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{2,80}$/', $folder)) {
            abort(404);
        }

        $types = [
            'logo.svg' => 'image/svg+xml',
            'logo.json' => 'application/json',
        ];

        if (preg_match('/^animation-(reveal|pulse|slide|zoom)\.mp4$/', $file)) {
            $types[$file] = 'video/mp4';
        }

        if (! isset($types[$file])) {
            abort(404);
        }

        $disk = Storage::disk((string) config('brand_studio.disk', 'public'));
        $path = trim((string) config('brand_studio.logo_dir', 'logos'), '/').'/'.$folder.'/'.$file;

        if (! $disk->exists($path)) {
            abort(404);
        }

        return $disk->response($path, null, [
            'Content-Type' => $types[$file],
            'Cache-Control' => 'no-store',
        ]);
    }
}
