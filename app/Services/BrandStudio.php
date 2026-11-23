<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Logo Studio: generates a brand mark (name, tagline, palette, SVG) with
 * the local Ollama model, sanitizes the SVG, stores it on the public disk
 * and renders short animations with the existing headless renderer.
 *
 * Everything stays local: the LLM is the Ollama daemon and the animation
 * is encoded by the bundled ffmpeg-static binary.
 */
class BrandStudio
{
    private const STYLES = ['minimal', 'geometric', 'organic', 'bold', 'luxury', 'tech'];

    private const ANIMATIONS = ['reveal', 'pulse', 'slide', 'zoom'];

    private const ALLOWED_TAGS = [
        'svg', 'g', 'path', 'circle', 'rect', 'ellipse', 'line', 'polygon', 'polyline',
        'text', 'tspan', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask',
    ];

    private const ALLOWED_ATTRS = [
        'd', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity',
        'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'opacity', 'transform',
        'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'width', 'height',
        'points', 'viewbox', 'preserveaspectratio', 'id', 'class', 'font-size', 'font-family',
        'font-weight', 'text-anchor', 'dominant-baseline', 'letter-spacing', 'offset',
        'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'clip-path',
        'clip-rule', 'mask',
    ];

    public function styles(): array
    {
        return self::STYLES;
    }

    public function animations(): array
    {
        return self::ANIMATIONS;
    }

    /**
     * @return array{folder:string,name:string,tagline:string,palette:array<int,string>,svg:string,svg_url:string,meta_url:string}
     */
    public function generate(string $brief, string $style): array
    {
        $brief = trim($brief);
        $style = in_array($style, self::STYLES, true) ? $style : 'minimal';

        $response = Http::timeout((int) config('brand_studio.timeout', 300))
            ->acceptJson()
            ->post(rtrim((string) config('brand_studio.base_url'), '/').'/api/chat', [
                'model' => (string) config('brand_studio.model', 'qwen3.5:4b'),
                'stream' => false,
                'think' => false,
                'format' => 'json',
                // Éviter de laisser un modèle de ~4 Go résident après la
                // génération d'un logo sur une machine sans GPU.
                'keep_alive' => '0m',
                'messages' => [['role' => 'user', 'content' => $this->prompt($brief, $style)]],
                'options' => ['temperature' => 0.55, 'num_predict' => 1800],
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Local LLM HTTP '.$response->status());
        }

        $content = (string) ($response->json('message.content') ?? '');
        $parsed = $this->parseJson($content);

        $name = $this->shortText((string) ($parsed['name'] ?? ''), 60);
        $tagline = $this->shortText((string) ($parsed['tagline'] ?? ''), 90);
        $palette = $this->palette($parsed['palette'] ?? []);

        if ($name === '') {
            $name = $this->shortText($brief, 40);
        }

        $svg = $this->sanitizeSvg((string) ($parsed['svg'] ?? ''), $palette, $name);

        return $this->persist($brief, $style, $name, $tagline, $palette, $svg);
    }

    /** Stored logo metadata, or null when the folder does not exist. */
    public function find(string $folder): ?array
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{2,80}$/', $folder)) {
            return null;
        }

        $disk = Storage::disk((string) config('brand_studio.disk', 'public'));
        $dir = trim((string) config('brand_studio.logo_dir', 'logos'), '/').'/'.$folder;

        if (! $disk->exists($dir.'/logo.json') || ! $disk->exists($dir.'/logo.svg')) {
            return null;
        }

        $meta = json_decode((string) $disk->get($dir.'/logo.json'), true);

        if (! is_array($meta)) {
            return null;
        }

        $meta['folder'] = $folder;
        $meta['svg'] = (string) $disk->get($dir.'/logo.svg');
        $meta['svg_url'] = url('/media/logo/'.$folder.'/logo.svg');

        return $meta;
    }

    public function animationOutput(string $folder, string $animation): string
    {
        $animation = in_array($animation, self::ANIMATIONS, true) ? $animation : 'reveal';

        return trim((string) config('brand_studio.logo_dir', 'logos'), '/').'/'.$folder.'/animation-'.$animation.'.mp4';
    }

    private function prompt(string $brief, string $style): string
    {
        return <<<PROMPT
        You are a senior brand designer. Create one logo for this brief:
        "{$brief}"

        Visual style: {$style}.

        Answer with a single JSON object, nothing else:
        {
          "name": "brand name, max 40 characters",
          "tagline": "short punchy tagline, max 80 characters",
          "palette": ["#RRGGBB", "#RRGGBB", "#RRGGBB"],
          "svg": "<svg xmlns=\\"http://www.w3.org/2000/svg\\" viewBox=\\"0 0 100 100\\">...</svg>"
        }

        Rules for the SVG:
        - pure vector emblem, centered, readable at small size, viewBox exactly "0 0 100 100";
        - use only these elements: svg, g, path, circle, rect, ellipse, line, polygon, polyline, defs, linearGradient, radialGradient, stop;
        - no <text>, no <image>, no <script>, no <style>, no external URL, no href;
        - fill and stroke colors come from the palette in the JSON;
        - the SVG string must be valid XML, one line, max 4000 characters.
        PROMPT;
    }

    private function parseJson(string $content): array
    {
        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start === false || $end === false || $end <= $start) {
            throw new \RuntimeException('The local model did not return JSON.');
        }

        $data = json_decode(substr($content, $start, $end - $start + 1), true);

        if (! is_array($data)) {
            throw new \RuntimeException('The local model returned invalid JSON.');
        }

        return $data;
    }

    private function shortText(string $value, int $limit): string
    {
        $value = trim(preg_replace('/[\r\n\t]+/u', ' ', strip_tags($value)) ?? $value);

        return mb_substr($value, 0, $limit);
    }

    /** @return array<int,string> */
    private function palette(mixed $palette): array
    {
        $colors = [];

        foreach (is_array($palette) ? $palette : [] as $color) {
            if (is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', trim($color))) {
                $colors[] = strtoupper(trim($color));
            }
        }

        $colors = array_values(array_unique($colors));

        return $colors !== [] ? array_slice($colors, 0, 6) : ['#19C6B5', '#F0B429', '#0B1220'];
    }

    private function sanitizeSvg(string $raw, array $palette, string $name): string
    {
        $start = strpos($raw, '<svg');
        $end = strrpos($raw, '</svg>');

        if ($start === false || $end === false || $end <= $start) {
            return $this->fallbackSvg($name, $palette);
        }

        $svg = substr($raw, $start, $end - $start + 6);

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || ! $doc->documentElement instanceof DOMElement
            || strtolower($doc->documentElement->localName) !== 'svg') {
            return $this->fallbackSvg($name, $palette);
        }

        $root = $doc->documentElement;
        $this->sanitizeAttributes($root);
        $this->sanitizeElement($root);

        if (! $this->hasDrawing($root)) {
            return $this->fallbackSvg($name, $palette);
        }

        if (! $root->hasAttribute('viewBox')) {
            $root->setAttribute('viewBox', '0 0 100 100');
        }

        $root->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $root->setAttribute('width', '100%');
        $root->setAttribute('height', '100%');
        $root->setAttribute('preserveAspectRatio', 'xMidYMid meet');

        $clean = $doc->saveXML($root) ?: '';

        return str_contains($clean, '<svg') ? $clean : $this->fallbackSvg($name, $palette);
    }

    private function sanitizeElement(DOMElement $element): void
    {
        $children = [];

        foreach ($element->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                if (! in_array(strtolower($child->localName), self::ALLOWED_TAGS, true)) {
                    $element->removeChild($child);
                    continue;
                }

                $this->sanitizeAttributes($child);
                $this->sanitizeElement($child);
            } elseif (! $child instanceof DOMNode) {
                $element->removeChild($child);
            }
        }
    }

    private function sanitizeAttributes(DOMElement $element): void
    {
        $remove = [];

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;

            if (! in_array($name, self::ALLOWED_ATTRS, true)) {
                $remove[] = $attribute->nodeName;
                continue;
            }

            if (preg_match('/javascript:|data:|expression|@import|<|>/i', $value)) {
                $remove[] = $attribute->nodeName;
                continue;
            }

            if (preg_match('/url\(/i', $value) && ! preg_match('/^url\(#[A-Za-z0-9_-]+\)$/i', trim($value))) {
                $remove[] = $attribute->nodeName;
            }
        }

        foreach ($remove as $name) {
            $element->removeAttribute($name);
        }
    }

    private function hasDrawing(DOMElement $root): bool
    {
        foreach (['path', 'circle', 'rect', 'ellipse', 'line', 'polygon', 'polyline'] as $tag) {
            if ($root->getElementsByTagName($tag)->length > 0) {
                return true;
            }
        }

        return false;
    }

    private function fallbackSvg(string $name, array $palette): string
    {
        [$primary, $accent, $ink] = array_pad($palette, 3, '#19C6B5');
        $initial = mb_strtoupper(mb_substr($name !== '' ? $name : 'LOGO', 0, 1));
        $initial = htmlspecialchars($initial, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="100%" height="100%" preserveAspectRatio="xMidYMid meet">'
            .'<defs><linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">'
            .'<stop offset="0" stop-color="'.$primary.'"/><stop offset="1" stop-color="'.$ink.'"/>'
            .'</linearGradient></defs>'
            .'<circle cx="50" cy="50" r="46" fill="url(#bg)"/>'
            .'<circle cx="50" cy="50" r="34" fill="none" stroke="'.$accent.'" stroke-width="3" opacity="0.85"/>'
            .'<path d="M34 62 L50 30 L66 62 Z" fill="'.$accent.'" opacity="0.9"/>'
            .'<text x="50" y="58" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="22" font-weight="700" fill="'.$ink.'">'.$initial.'</text>'
            .'</svg>';
    }

    /**
     * @return array{folder:string,name:string,tagline:string,palette:array<int,string>,svg:string,svg_url:string,meta_url:string}
     */
    private function persist(string $brief, string $style, string $name, string $tagline, array $palette, string $svg): array
    {
        $disk = Storage::disk((string) config('brand_studio.disk', 'public'));
        $base = trim((string) config('brand_studio.logo_dir', 'logos'), '/');
        $slug = Str::slug($name) !== '' ? Str::slug($name) : 'logo';
        $folder = mb_substr($slug, 0, 40).'-'.now()->format('YmdHis');
        $dir = $base.'/'.$folder;

        $meta = [
            'folder' => $folder,
            'name' => $name,
            'tagline' => $tagline,
            'palette' => $palette,
            'style' => $style,
            'brief' => mb_substr($brief, 0, 600),
            'model' => (string) config('brand_studio.model'),
            'created_at' => now()->toIso8601String(),
        ];

        $disk->put($dir.'/logo.svg', $svg);
        $disk->put($dir.'/logo.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'folder' => $folder,
            'name' => $name,
            'tagline' => $tagline,
            'palette' => $palette,
            'svg' => $svg,
            'svg_url' => url('/media/logo/'.$folder.'/logo.svg'),
            'meta_url' => url('/media/logo/'.$folder.'/logo.json'),
        ];
    }
}
