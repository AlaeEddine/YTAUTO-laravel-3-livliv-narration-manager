<?php

namespace App\Http\Controllers;

use App\Services\BrandStudio;
use App\Services\VideoRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * Logo Studio: a local, free logo maker. The brief is sent to the local
 * Ollama model, the SVG is sanitized and stored, then the same headless
 * renderer used for narrations encodes a short logo animation.
 */
class LogoStudioController
{
    public function __construct(
        private readonly BrandStudio $studio,
        private readonly VideoRenderer $renderer,
    ) {}

    public function index(): View
    {
        return view('logo-studio', [
            'enabled' => (bool) config('brand_studio.enabled', true),
            'styles' => $this->studio->styles(),
            'animations' => $this->studio->animations(),
            'model' => (string) config('brand_studio.model'),
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'brief' => ['required', 'string', 'min:3', 'max:600'],
            'style' => ['nullable', 'string', 'in:'.implode(',', $this->studio->styles())],
        ]);

        set_time_limit(0);

        try {
            $logo = $this->studio->generate($data['brief'], (string) ($data['style'] ?? 'minimal'));
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }

        return response()->json(['ok' => true, 'logo' => $logo]);
    }

    public function animate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{2,80}$/'],
            'animation' => ['nullable', 'string', 'in:'.implode(',', $this->studio->animations())],
        ]);

        if ($this->studio->find($data['folder']) === null) {
            return response()->json(['ok' => false, 'error' => 'Logo not found.'], 404);
        }

        $animation = (string) ($data['animation'] ?? 'reveal');
        $relative = $this->studio->animationOutput($data['folder'], $animation);
        $absolute = Storage::disk((string) config('brand_studio.disk', 'public'))->path($relative);

        $signed = URL::temporarySignedRoute('render.logo', now()->addMinutes(15), [
            'folder' => $data['folder'],
            'animation' => $animation,
        ]);

        set_time_limit(0);

        try {
            $cfg = (array) config('brand_studio.animation');
            $result = $this->renderer->render(0, $signed, $absolute, '', [
                'width' => (int) ($cfg['width'] ?? 512),
                'height' => (int) ($cfg['height'] ?? 512),
                'fps' => (int) ($cfg['fps'] ?? 30),
                'timeout' => 300,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }

        return response()->json([
            'ok' => true,
            'url' => url('/media/logo/'.$data['folder'].'/'.basename($relative)),
            'bytes' => $result['bytes'],
        ]);
    }
}
