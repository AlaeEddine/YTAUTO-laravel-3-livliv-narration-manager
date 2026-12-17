<?php

namespace App\Http\Controllers;

use App\Models\NarrationJob;
use App\Services\CreativeDirector;
use App\Services\LivlivAssets;
use App\Support\DisplayTitle;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Scene used by the headless renderer: the Livliv avatar plus a broadcast
 * style offer card. Loaded through a short-lived signed URL so narration
 * text and audio stay private.
 */
class RenderPageController
{
    public function __construct(
        private readonly LivlivAssets $livliv,
        private readonly CreativeDirector $director,
    ) {}

    public function show(Request $request, int $job): View
    {
        // Le renderer laisse 120 s à la navigation Chromium. Sous charge
        // (ffmpeg + Chromium + worker L3), la limite web PHP de 30 s peut
        // frapper une page pourtant valide et annuler un rendu entier.
        // On garde une marge au-dessus du budget de navigation.
        @set_time_limit(300);

        $narration = NarrationJob::findOrFail($job);

        if ($narration->audio_path === null || $narration->audio_path === '') {
            abort(404, 'Narration has no audio yet.');
        }

        $characters = $this->livliv->characters();
        $wanted = $narration->avatar ?: ($narration->meta['avatar'] ?? null);
        $avatar = null;

        foreach ($characters as $character) {
            if ($wanted !== null && $character['id'] === $wanted) {
                $avatar = $character;
                break;
            }
        }

        $avatar ??= $characters[0] ?? null;

        if ($avatar === null) {
            abort(503, 'No Livliv character found in '.($this->livliv->playerPath() ?? 'player path').'/characters');
        }

        $meta = is_array($narration->meta) ? $narration->meta : [];
        $language = str_starts_with(strtolower((string) $narration->language), 'ar') ? 'ar' : 'fr';

        // The headless page must fetch the avatar model, the audio and the
        // player modules from the SAME origin: a cached or configured host
        // (127.0.0.1 vs l3.ytauto.local) makes Chromium block the fetch with
        // CORS and the render silently loses the talking avatar.
        $origin = $request->getSchemeAndHttpHost();
        $rooted = static function (?string $url) use ($origin): ?string {
            if ($url === null || $url === '') {
                return $url;
            }

            $path = parse_url($url, PHP_URL_PATH);

            return is_string($path) && $path !== '' ? $origin.$path : $url;
        };

        $labels = $language === 'ar'
            ? [
                'brand' => 'فرص عمل بالمغرب',
                'offer' => 'العرض',
                'position' => 'المنصب',
                'location' => 'المدينة',
                'contract' => 'العقد',
                'salary' => 'الأجر',
                'cta' => 'قدم الآن عبر رابط العرض',
                'subscribe' => 'اشترك',
                'like' => 'أعجبني',
                'share' => 'شارك',
            ]
            : [
                'brand' => "OFFRES D'EMPLOI AU MAROC",
                'offer' => "L'OFFRE",
                'position' => 'LE POSTE',
                'location' => 'VILLE',
                'contract' => 'CONTRAT',
                'salary' => 'SALAIRE',
                'cta' => 'Postulez via le lien de l’offre',
                'subscribe' => 'Abonne-toi',
                'like' => 'Like',
                'share' => 'Partage',
            ];

        // The channel owns the brand, not the recruiting company: every video
        // carries the Dream Job mark and wordmark, whatever the offer is.
        $brand = [
            'name' => 'Dream Job',
            'initials' => 'DJ',
            'primary' => '#F0B429',
            'secondary' => '#19C6B5',
            'accent' => '#FFD166',
            'logo' => null,
        ];

        $logoFile = public_path('assets/dream-job-logo.png');

        if (is_file($logoFile) && filesize($logoFile) < 400000) {
            $brand['logo'] = 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile));
        }

        // The model call happens once in RenderNarrationVideoJob and lands in
        // meta. The page itself must answer in seconds: if the plan is
        // missing, build the deterministic fallback instead of waiting on
        // Ollama (a 60 s call would blow PHP's execution limit).
        $plan = is_array($meta['creative_plan'] ?? null)
            ? $meta['creative_plan']
            : $this->director->plan(
                (string) ($meta['title'] ?? $narration->title ?? ''),
                (string) $narration->text,
                $meta,
                (string) $narration->language,
                false
            );

        // Archived plans predate the art-direction field: give them a family
        // derived from their own text so old jobs are not stuck on one look.
        $plan = $this->director->ensureArtDirection(
            $plan,
            (string) $narration->text,
            (string) ($meta['title'] ?? $narration->title ?? '')
        );

        // Operator-pinned look: a family and/or palette chosen on the L3 job
        // card wins over the planner's random pick. Only whitelisted values
        // reach the scene; anything unknown falls back to the plan.
        $lookMeta = is_array($meta['render_theme'] ?? null) ? $meta['render_theme'] : [];
        $lookTheme = (string) ($lookMeta['art_direction'] ?? '');

        if (in_array($lookTheme, CreativeDirector::ART_DIRECTIONS, true)) {
            $plan['art_direction'] = $lookTheme;
        }

        $lookPaletteKey = (string) ($lookMeta['palette'] ?? '');
        $lookPaletteConfig = config('theme.palettes.'.$lookPaletteKey);
        $lookPalette = null;

        if (is_array($lookPaletteConfig)) {
            $lookPalette = [
                'id' => $lookPaletteKey,
                'label' => (string) ($lookPaletteConfig['label'] ?? $lookPaletteKey),
                'primary' => (string) ($lookPaletteConfig['primary'] ?? ''),
                'accent' => (string) ($lookPaletteConfig['accent'] ?? ''),
                'bg1' => (string) ($lookPaletteConfig['bg1'] ?? ''),
                'bg2' => (string) ($lookPaletteConfig['bg2'] ?? ''),
            ];
        }

        // End-of-video donation CTA: the QR image lives in public/assets so
        // the signed page can fetch it from its own origin, and the labels
        // follow the narration language. The wording matches the donation
        // CTA published in the video description (same message everywhere).
        $donation = null;
        $qrFile = public_path('assets/qr-dream-job.png');

        if (is_file($qrFile)) {
            $donation = [
                'qr_url' => $origin.'/assets/qr-dream-job.png',
                'url' => 'https://whydonate.com/fundraising/dream-job',
                'url_label' => 'whydonate.com/fundraising/dream-job',
                'heading' => $language === 'ar' ? '☕ عاونونا نكملو هاد المبادرة!' : '☕ Soutenez notre mission !',
                'body' => $language === 'ar'
                    ? 'واش لقيتي خدمة بفضل الفيديوهات ديالنا؟ إلا عجباتك الخدمة، تقدر تساهم معانا بقهوة! ❤️'
                    : "Vous avez décroché un emploi grâce à l'une de nos vidéos ? Offrez-nous un café ! ❤️",
                'qr_label' => $language === 'ar' ? 'امسح رمز QR' : 'Scanne le QR code',
            ];
        }

        $width = (int) config('video.width', 1920);
        $height = (int) config('video.height', 1080);

        // Preview-only override: lets QA render the same job under another
        // creative family without touching the stored plan.
        $artPreview = (string) $request->query('art', '');
        if (in_array($artPreview, CreativeDirector::ART_DIRECTIONS, true)) {
            $plan['art_direction'] = $artPreview;
        }

        // Qwen's asset hints drive what the library is asked for: sector and
        // object words, not a blind rotation.
        $assetHints = is_array($plan['assets'] ?? null) ? $plan['assets'] : [];
        $assetQuery = [
            'sector' => (string) ($assetHints['sector'] ?? ''),
            'tags' => array_values(array_filter((array) ($assetHints['tags'] ?? []), 'is_string')),
            'seed' => (int) $narration->id,
        ];

        // A baked 3D object (sprite sheet) brings depth behind the cards. It is
        // optional: with no asset the scene simply has no object layer.
        $object = null;

        foreach (app(\App\Services\MotionLibrary::class)->search(['category' => '3d-object'] + $assetQuery) as $asset) {
            $manifestPath = (string) ($asset['_path'] ?? '');
            $absolute = str_replace('\\', '/', dirname($manifestPath).'/'.(string) ($asset['file'] ?? ''));
            $grid = (array) ($asset['meta'] ?? []);

            if ($manifestPath === '' || ! is_file($absolute) || (int) ($grid['frames'] ?? 0) < 8) {
                continue;
            }

            $relative = ltrim(substr($absolute, strlen(str_replace('\\', '/', public_path()))), '/');
            $object = [
                'url' => $origin.'/'.$relative,
                'frames' => (int) $grid['frames'],
                'columns' => (int) ($grid['columns'] ?? 8),
                'rows' => (int) ($grid['rows'] ?? 6),
            ];
            break;
        }

        // A photographic backdrop from the local library gives the flat
        // gradient some material. The pick rotates per job, and a missing
        // texture simply means no overlay.
        $texture = null;

        foreach (app(\App\Services\MotionLibrary::class)->search(['category' => 'background'] + $assetQuery) as $asset) {
            $manifestPath = (string) ($asset['_path'] ?? '');
            $absolute = str_replace('\\', '/', dirname($manifestPath).'/'.(string) ($asset['file'] ?? ''));

            if ($manifestPath === '' || ! is_file($absolute)) {
                continue;
            }

            $relative = ltrim(substr($absolute, strlen(str_replace('\\', '/', public_path()))), '/');
            $texture = ['url' => $origin.'/'.$relative, 'alpha' => 0.12];
            break;
        }

        $payload = [
            'job' => $narration->id,
            'title' => DisplayTitle::clean((string) ($meta['title'] ?? $narration->title ?? '')),
            'language' => $language,
            'text' => (string) $narration->text,
            'labels' => $labels,
            'brand' => [
                'name' => (string) $brand['name'],
                'initials' => (string) $brand['initials'],
                'primary' => (string) $brand['primary'],
                'secondary' => (string) $brand['secondary'],
                'accent' => (string) $brand['accent'],
                'logo' => $brand['logo'],
            ],
            'plan' => $plan,
            'look' => [
                'theme' => (string) ($plan['art_direction'] ?? ''),
                'palette' => $lookPalette,
            ],
            'donation' => $donation,
            'texture' => $texture,
            'object' => $object,
            'audio_url' => $origin.'/media/audio/'.basename($narration->audio_path),
            'avatar' => [
                'id' => $avatar['id'],
                'label' => $avatar['label'],
                'load_url' => $rooted($avatar['load_url']),
                'cover_url' => $rooted($avatar['cover_url']),
            ],
            'facts' => [
                'company' => (string) ($meta['company'] ?? ''),
                'location' => (string) ($meta['location'] ?? ''),
                'contract' => (string) ($meta['contract_type'] ?? ''),
                'salary' => (string) ($meta['salary'] ?? ''),
            ],
            'sections' => array_values(array_filter(array_map(
                static fn ($section) => is_string($section) ? trim($section) : '',
                (array) ($meta['sections'] ?? [])
            ))),
            'outro_seconds' => (float) config('video.outro_seconds', 1.5),
            'fps' => (int) config('video.fps', 60),
            'width' => $width,
            'height' => $height,
            'avatar_canvas' => [
                'width' => (int) round($height * 0.8333),
                'height' => (int) round($height * 1.25),
            ],
            'engine' => 'livliv',
        ];

        return view('render', [
            'appJson' => json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'livlivUrls' => array_map($rooted, $this->livliv->distUrls()),
            'width' => $payload['width'],
            'height' => $payload['height'],
            'avatarWidth' => $payload['avatar_canvas']['width'],
            'avatarHeight' => $payload['avatar_canvas']['height'],
        ]);
    }
}
