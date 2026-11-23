<?php

namespace App\Http\Controllers;

use App\Services\BrandStudio;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Scene rendered by the headless capture for a logo animation. Signed and
 * short-lived; the SVG is inlined so the page needs no network at all.
 */
class LogoRenderController
{
    public function __construct(private readonly BrandStudio $studio) {}

    public function show(Request $request, string $folder): View
    {
        $logo = $this->studio->find($folder);

        if ($logo === null) {
            abort(404, 'Logo not found.');
        }

        $requested = (string) $request->query('animation', 'reveal');
        $animation = in_array($requested, $this->studio->animations(), true) ? $requested : 'reveal';
        $cfg = (array) config('brand_studio.animation');

        $palette = array_values(array_filter((array) ($logo['palette'] ?? []), 'is_string'));
        $payload = [
            'svg' => (string) $logo['svg'],
            'name' => (string) ($logo['name'] ?? ''),
            'tagline' => (string) ($logo['tagline'] ?? ''),
            'palette' => $palette,
            'animation' => $animation,
            'background' => '#0B1220',
            'width' => (int) ($cfg['width'] ?? 512),
            'height' => (int) ($cfg['height'] ?? 512),
            'fps' => (int) ($cfg['fps'] ?? 30),
            'seconds' => (float) ($cfg['seconds'] ?? 4),
        ];

        return view('logo-render', [
            'appJson' => json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'width' => $payload['width'],
            'height' => $payload['height'],
        ]);
    }
}
