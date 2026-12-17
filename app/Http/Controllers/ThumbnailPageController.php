<?php

namespace App\Http\Controllers;

use App\Models\NarrationJob;
use App\Services\LivlivAssets;
use App\Support\DisplayTitle;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 1280x720 thumbnail scene captured by video-renderer/thumbnail.mjs.
 * Hidden behind a signed URL like the video scene: the job text and the
 * avatar files stay private.
 */
class ThumbnailPageController
{
    public function __construct(private readonly LivlivAssets $livliv) {}

    public function show(Request $request, int $job): View
    {
        // Même marge que la scène vidéo : la capture de miniature tourne
        // pendant les rendus et ne doit pas être tuée par la limite PHP de
        // 30 s de l'hôte web.
        @set_time_limit(300);

        $narration = NarrationJob::findOrFail($job);
        $meta = is_array($narration->meta) ? $narration->meta : [];
        $language = str_starts_with(strtolower((string) $narration->language), 'ar') ? 'ar' : 'fr';

        $avatar = null;
        $wanted = $narration->avatar ?: ($meta['avatar'] ?? null);

        foreach ($this->livliv->characters() as $character) {
            if ($wanted !== null && $character['id'] === $wanted) {
                $avatar = $character;
                break;
            }
        }

        $avatar ??= $this->livliv->characters()[0] ?? null;
        $origin = $request->getSchemeAndHttpHost();
        $rooted = static function (?string $url) use ($origin): ?string {
            if ($url === null || $url === '') {
                return null;
            }

            $path = parse_url($url, PHP_URL_PATH);

            return is_string($path) && $path !== '' ? $origin.$path : $url;
        };

        $plan = is_array($meta['creative_plan'] ?? null) ? $meta['creative_plan'] : [];
        $palette = is_array($plan['palette'] ?? null) ? $plan['palette'] : [];
        $look = is_array($meta['render_theme'] ?? null) ? $meta['render_theme'] : [];
        $pinned = config('theme.palettes.'.(string) ($look['palette'] ?? ''));

        if (is_array($pinned)) {
            $palette = [
                'bg1' => $pinned['bg1'] ?? '#0A0F1F',
                'bg2' => $pinned['bg2'] ?? '#12243A',
                'primary' => $pinned['primary'] ?? '#19C6B5',
                'accent' => $pinned['accent'] ?? '#F0B429',
                'text' => '#F4F8FF',
            ];
        }

        $palette += [
            'bg1' => '#070D1A',
            'bg2' => '#122A3E',
            'primary' => '#19C6B5',
            'accent' => '#F0B429',
            'text' => '#F4F8FF',
        ];

        $logo = null;
        $logoFile = public_path('assets/dream-job-logo.png');

        if (is_file($logoFile)) {
            $logo = 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile));
        }

        // Priorité au hook YouTube généré par YouTubePack (passé dans l'URL
        // signée) : c'est celui que verront les spectateurs, avec le CTA.
        // Le titre source L2 est le dernier recours, pas la source par défaut.
        $title = trim((string) $request->query('title', ''));

        if ($title === '') {
            $title = trim((string) ($narration->youtube_title ?? ''));
        }

        if ($title === '') {
            $title = trim((string) ($meta['title'] ?? $narration->title ?? ''));
        }

        $title = DisplayTitle::clean($title);

        if ($title === '') {
            $title = DisplayTitle::clean((string) ($meta['title'] ?? $narration->title ?? ''));
        }

        // Le titre est désormais le seul texte de la miniature : on peut se
        // permettre une police beaucoup plus grande sans sacrifier la lisibilité.
        $title = DisplayTitle::clamp(
            $title !== '' ? $title : ($language === 'ar' ? 'فرصة عمل جديدة' : "Nouvelle offre d'emploi"),
            $language === 'ar' ? 58 : 66
        );

        $length = mb_strlen($title);
        $titleFont = $language === 'ar'
            ? ($length <= 24 ? 92 : ($length <= 40 ? 80 : 68))
            : ($length <= 32 ? 104 : ($length <= 50 ? 88 : 74));

        $data = [
            'language' => $language,
            'title' => $title,
            'titleFont' => $titleFont,
            'logo' => $logo,
            'palette' => $palette,
            'avatar' => $avatar['cover_url'] ?? null,
            'width' => (int) config('youtube.thumbnail.width', 1280),
            'height' => (int) config('youtube.thumbnail.height', 720),
        ];

        $data['avatar'] = $rooted($data['avatar']);

        return view('thumbnail', ['data' => $data]);
    }
}
