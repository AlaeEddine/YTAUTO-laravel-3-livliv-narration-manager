<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Local art direction: Qwen (Ollama) reads the final narration and returns
 * a small structured plan that the Livliv scene consumes (palette, pattern,
 * icon, transition, energy, keywords). Laravel validates every field and
 * falls back to a deterministic plan when the model is down or answers
 * outside the allowed vocabulary.
 *
 * Qwen is only asked for creative choices. No command, path, browser or
 * code ever reaches it, and nothing from its answer is executed.
 */
class CreativeDirector
{
    private const ICONS = [
        'briefcase', 'truck', 'factory', 'wrench', 'chef', 'shield',
        'broom', 'cash', 'megaphone', 'hammer', 'car', 'stethoscope',
    ];

    private const PATTERNS = ['grid', 'dots', 'diagonal', 'waves', 'none'];

    private const TRANSITIONS = ['wipe', 'slide', 'fade'];

    private const MOODS = ['energetic', 'calm', 'premium', 'urgent'];

    /**
     * Creative families understood by the render scene (public/assets/render.js).
     * The plan only names one; the look itself lives in the scene.
     */
    public const ART_DIRECTIONS = [
        'cinematic_luxury',
        'premium_product',
        'futuristic_technology',
        'editorial',
        'corporate',
        'dynamic_commercial',
        'industrial',
        'architectural_minimal',
        'financial_motion',
        'fashion_beauty',
    ];

    private const PALETTES = [
        ['bg1' => '#070D1A', 'bg2' => '#0E2233', 'primary' => '#19C6B5', 'accent' => '#F0B429', 'text' => '#EAF2FB'],
        ['bg1' => '#0A0F1F', 'bg2' => '#1A1033', 'primary' => '#7C6CFF', 'accent' => '#FFB703', 'text' => '#F3F0FF'],
        ['bg1' => '#07130F', 'bg2' => '#102A22', 'primary' => '#2BD9A6', 'accent' => '#FFD166', 'text' => '#ECFFF8'],
        ['bg1' => '#120A0A', 'bg2' => '#2A1212', 'primary' => '#FF6B6B', 'accent' => '#FFC857', 'text' => '#FFF1F1'],
        ['bg1' => '#080F1C', 'bg2' => '#0B2436', 'primary' => '#4FB3FF', 'accent' => '#FF9F1C', 'text' => '#F0F8FF'],
        ['bg1' => '#0B0B12', 'bg2' => '#1B1B2E', 'primary' => '#E2C275', 'accent' => '#7FD1C1', 'text' => '#FAF7EF'],
    ];

    /**
     * @return array<string,mixed>
     */
    public function plan(string $title, string $text, array $meta, string $language, bool $allowModel = true): array
    {
        $facts = [
            'company' => (string) ($meta['company'] ?? ''),
            'location' => (string) ($meta['location'] ?? ''),
            'contract' => (string) ($meta['contract_type'] ?? ''),
            'salary' => (string) ($meta['salary'] ?? ''),
        ];

        $seed = sha1($language.'|'.$title.'|'.implode('|', $facts).'|'.mb_substr($text, 0, 4000));
        $cacheDir = (string) config('creative.cache_dir', storage_path('app/creative'));
        $cacheFile = rtrim($cacheDir, '\\/').DIRECTORY_SEPARATOR.$seed.'.json';

        if (is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);

            // Only model answers are cached: a fallback plan produced while
            // Ollama was down is deterministic and must not pin the video
            // to the default palette once the model is back.
            if (is_array($cached) && isset($cached['palette']) && ($cached['source'] ?? '') === 'qwen') {
                return $cached;
            }
        }

        $plan = null;

        if ($allowModel && (bool) config('creative.enabled', true)) {
            try {
                $plan = $this->ask($title, $text, $facts, $language);
            } catch (\Throwable) {
                $plan = null;
            }
        }

        $source = $plan !== null ? 'qwen' : 'fallback';
        $plan ??= $this->fallback($title, $text, $facts, $seed);
        $plan = $this->normalize($plan, $text, $facts, $seed);
        $plan['source'] = $source;
        $plan['version'] = 1;
        $plan['model'] = $source === 'qwen' ? (string) config('creative.model', '') : null;

        if ($source === 'qwen') {
            if (! is_dir($cacheDir)) {
                @mkdir($cacheDir, 0777, true);
            }

            @file_put_contents($cacheFile, json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return $plan;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function ask(string $title, string $text, array $facts, string $language): ?array
    {
        $system = 'Tu es directeur artistique pour une chaîne YouTube marocaine d\'offres d\'emploi. '
            .'Tu réponds UNIQUEMENT avec un objet JSON valide, sans texte autour, sans code, sans commande, sans chemin.';

        $prompt = "Langue de la vidéo: {$language}\n"
            ."Titre: {$title}\n"
            .'Entreprise: '.($facts['company'] ?: '-').' | Ville: '.($facts['location'] ?: '-')
            .' | Contrat: '.($facts['contract'] ?: '-').' | Salaire: '.($facts['salary'] ?: '-')."\n\n"
            ."Narration:\n".mb_substr($text, 0, 2400)."\n\n"
            ."Produis cette direction artistique:\n"
            .'{"art_direction":"cinematic_luxury|premium_product|futuristic_technology|editorial|corporate|'
            .'dynamic_commercial|industrial|architectural_minimal|financial_motion|fashion_beauty",'
            .'"palette":{"bg1":"#0A0F1F","bg2":"#12243A","primary":"#19C6B5","accent":"#F0B429","text":"#EAF2FB"},'
            .'"pattern":"grid|dots|diagonal|waves|none",'
            .'"icon":"briefcase|truck|factory|wrench|chef|shield|broom|cash|megaphone|hammer|car|stethoscope",'
            .'"transition":"wipe|slide|fade",'
            .'"mood":"energetic|calm|premium|urgent",'
            .'"energy":0.0,'
            .'"focus":"salary|location|company|job",'
            .'"assets":{"sector":"finance|technology|luxury|retail|industrial|generic","tags":["1 à 3 mots d\'objet"]},'
            .'"keywords":["mot copié du texte","autre mot"]}'."\n\n"
            ."Règles: art_direction = famille visuelle qui sert le SECTEUR et le métier (finance, tech, "
            ."industrie, mode/luxe, corporate…); ne choisis jamais la même famille deux fois de suite par "
            ."habitude, un style différent par campagne. assets.sector = secteur de la marque, assets.tags = "
            ."objets concrets qu'on verrait dans une pub de ce métier (camion, casque, ordinateur, ticket…), "
            ."en minuscules, sans phrase. Fond sombre, contraste élevé; energy entre 0.3 et 1; "
            .'3 ou 4 keywords MAXIMUM, chacun copié mot pour mot depuis la narration (noms communs courts, '
            ."pas de phrase); icon = métier principal. Ne produis rien d'autre que le JSON.";

        $response = Http::timeout((int) config('creative.timeout', 240))
            ->acceptJson()
            ->post(rtrim((string) config('creative.base_url'), '/').'/api/chat', [
                'model' => (string) config('creative.model', 'qwen3.5:4b'),
                'stream' => false,
                'think' => false,
                'format' => 'json',
                // Libérer la RAM immédiatement : ce modèle pèse ~4 Go et
                // Ollama le garderait sinon 5 minutes après chaque plan.
                'keep_alive' => '0m',
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'options' => ['temperature' => 0.6, 'num_predict' => 600],
            ]);

        if (! $response->successful()) {
            return null;
        }

        $content = (string) ($response->json('message.content') ?? '');
        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($content, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string,mixed>
     */
    private function fallback(string $title, string $text, array $facts, string $seed): array
    {
        $palette = self::PALETTES[hexdec(substr($seed, 0, 4)) % count(self::PALETTES)];

        return [
            'palette' => $palette,
            'pattern' => self::PATTERNS[hexdec(substr($seed, 4, 2)) % 4],
            'icon' => $this->guessIcon($title.' '.$text),
            'transition' => self::TRANSITIONS[hexdec(substr($seed, 6, 2)) % count(self::TRANSITIONS)],
            'mood' => 'energetic',
            'energy' => 0.7,
            'focus' => $facts['salary'] !== '' ? 'salary' : 'job',
            'art_direction' => $this->pickArtDirection('energetic', $title.' '.$text, $seed),
            'keywords' => $this->factKeywords($facts, $title),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function normalize(array $plan, string $text, array $facts, string $seed): array
    {
        $fallback = self::PALETTES[hexdec(substr($seed, 0, 4)) % count(self::PALETTES)];
        $incoming = is_array($plan['palette'] ?? null) ? $plan['palette'] : [];
        $palette = [];

        foreach (['bg1', 'bg2', 'primary', 'accent', 'text'] as $key) {
            $value = (string) ($incoming[$key] ?? '');
            $palette[$key] = preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtoupper($value) : $fallback[$key];
        }

        $icon = strtolower(trim((string) ($plan['icon'] ?? '')));
        $pattern = strtolower(trim((string) ($plan['pattern'] ?? '')));
        $transition = strtolower(trim((string) ($plan['transition'] ?? '')));
        $mood = strtolower(trim((string) ($plan['mood'] ?? '')));
        $focus = strtolower(trim((string) ($plan['focus'] ?? '')));
        $art = strtolower(trim((string) ($plan['art_direction'] ?? '')));
        $incomingAssets = is_array($plan['assets'] ?? null) ? $plan['assets'] : [];
        $assetSector = strtolower(trim((string) ($incomingAssets['sector'] ?? '')));
        $assetTags = [];

        foreach ((array) ($incomingAssets['tags'] ?? []) as $tag) {
            if (! is_string($tag)) {
                continue;
            }

            $tag = mb_strtolower(trim($tag));

            if ($tag !== '' && mb_strlen($tag) <= 24 && ! in_array($tag, $assetTags, true)) {
                $assetTags[] = $tag;
            }
        }
        $energy = (float) ($plan['energy'] ?? 0.7);

        $keywords = [];

        foreach ((array) ($plan['keywords'] ?? []) as $keyword) {
            if (! is_string($keyword)) {
                continue;
            }

            $keyword = trim(preg_replace('/\s+/u', ' ', $keyword) ?? '', " \t\n\r\0\x0B.,;:!?\"'«»");

            if ($keyword === '' || mb_strlen($keyword) < 3 || mb_strlen($keyword) > 24) {
                continue;
            }

            if (mb_stripos($text, $keyword) === false) {
                continue;
            }

            $dup = false;
            foreach ($keywords as $existing) {
                if (mb_strtolower($existing) === mb_strtolower($keyword)) {
                    $dup = true;
                }
            }

            if (! $dup) {
                $keywords[] = $keyword;
            }
        }

        if (count($keywords) < 2) {
            foreach ($this->factKeywords($facts, '') as $keyword) {
                if (mb_stripos($text, $keyword) !== false && ! in_array($keyword, $keywords, true)) {
                    $keywords[] = $keyword;
                }
            }
        }

        return [
            'palette' => $palette,
            'pattern' => in_array($pattern, self::PATTERNS, true) ? $pattern : 'grid',
            'icon' => in_array($icon, self::ICONS, true) ? $icon : $this->guessIcon($text),
            'transition' => in_array($transition, self::TRANSITIONS, true) ? $transition : 'wipe',
            'mood' => in_array($mood, self::MOODS, true) ? $mood : 'energetic',
            'energy' => round(min(1.0, max(0.3, $energy)), 2),
            'focus' => in_array($focus, ['salary', 'location', 'company', 'job'], true) ? $focus : 'job',
            'art_direction' => in_array($art, self::ART_DIRECTIONS, true) ? $art : $this->pickArtDirection($mood, $text, $seed),
            'assets' => [
                'sector' => in_array($assetSector, self::SECTORS, true) ? $assetSector : $this->guessSector($text),
                'tags' => array_slice($assetTags, 0, 4),
            ],
            'keywords' => array_slice($keywords, 0, 4),
        ];
    }

    /**
     * Plans stored before the art-direction field existed still need a family:
     * derive one from the sector and the job text instead of forcing a single
     * default look on every archived plan.
     *
     * @param  array<string,mixed>  $plan
     * @return array<string,mixed>
     */
    public function ensureArtDirection(array $plan, string $text = '', string $title = ''): array
    {
        if (! is_array($plan['assets'] ?? null)) {
            $plan['assets'] = [
                'sector' => $this->guessSector($text.' '.$title),
                'tags' => [],
            ];
        }

        if (in_array($plan['art_direction'] ?? '', self::ART_DIRECTIONS, true)) {
            return $plan;
        }

        $seed = substr(sha1($text.'|'.$title.'|'.(string) ($plan['mood'] ?? '')), 0, 12);
        $plan['art_direction'] = $this->pickArtDirection(
            strtolower((string) ($plan['mood'] ?? 'energetic')),
            $text.' '.$title,
            $seed
        );

        return $plan;
    }

    /**
     * Deterministic family choice when the planner is silent: the sector drives
     * the shortlist and the job seed rotates inside it, so consecutive videos
     * never share the same look by default.
     */
    /**
     * Sector vocabulary shared by the art-direction fallback and the asset
     * hints, so a plan without model input still asks the library for the
     * right kind of object.
     */
    private const SECTOR_WORDS = [
        'finance' => ['banque', 'bank', 'finance', 'assurance', 'comptab', 'audit', 'crédit', 'credit'],
        'technology' => ['informatique', 'développeur', 'developpeur', 'data', 'réseau', 'reseau', 'logiciel', 'digital', 'technicien'],
        'industrial' => ['usine', 'industriel', 'chauffeur', 'poids lourd', 'logistique', 'maintenance', 'frigoriste', 'chantier'],
        'luxury' => ['mode', 'beauté', 'beaute', 'cosmétique', 'cosmetique', 'parfum', 'luxe', 'spa'],
        'retail' => ['vente', 'commerce', 'boutique', 'caissier', 'vendeur', 'retail', 'magasin'],
    ];

    public const SECTORS = ['finance', 'technology', 'luxury', 'retail', 'industrial', 'generic'];

    private function guessSector(string $text): string
    {
        $haystack = mb_strtolower($text);

        foreach (self::SECTOR_WORDS as $sector => $words) {
            foreach ($words as $word) {
                if (mb_stripos($haystack, $word) !== false) {
                    return $sector;
                }
            }
        }

        return 'generic';
    }

    private function pickArtDirection(string $mood, string $text, string $seed): string
    {
        $families = match ($this->guessSector($text)) {
            'finance' => ['financial_motion', 'corporate', 'premium_product'],
            'technology' => ['futuristic_technology', 'premium_product', 'editorial'],
            'industrial' => ['industrial', 'corporate', 'dynamic_commercial'],
            'luxury' => ['fashion_beauty', 'cinematic_luxury', 'editorial'],
            'retail' => ['dynamic_commercial', 'premium_product', 'corporate'],
            default => ['premium_product', 'corporate', 'dynamic_commercial', 'editorial'],
        };

        if ($mood === 'premium') {
            array_unshift($families, 'cinematic_luxury');
        } elseif ($mood === 'calm') {
            array_unshift($families, 'architectural_minimal');
        }

        $families = array_values(array_unique($families));

        return $families[hexdec(substr($seed, 8, 2)) % count($families)];
    }

    /**
     * @return array<int,string>
     */
    private function factKeywords(array $facts, string $title): array
    {
        $keywords = [];

        foreach (['salary', 'location', 'company', 'contract'] as $key) {
            $value = trim((string) ($facts[$key] ?? ''));

            if ($value !== '') {
                $keywords[] = $value;
            }
        }

        if ($keywords === [] && $title !== '') {
            $keywords[] = trim(Str::limit($title, 24, ''));
        }

        return array_slice($keywords, 0, 3);
    }

    private function guessIcon(string $haystack): string
    {
        $lower = mb_strtolower($haystack);
        $map = [
            'truck' => ['chauffeur', 'camion', 'livreur', 'conducteur', 'transport'],
            'factory' => ['usine', 'ouvrier', 'production', 'industri'],
            'wrench' => ['technicien', 'maintenance', 'mécanicien', 'frigoriste', 'électricien'],
            'chef' => ['cuisinier', 'chef', 'restaurant', 'pâtissier'],
            'shield' => ['sécurité', 'gardien', 'surveillance', 'agent de sécurité'],
            'broom' => ['ménage', 'nettoyage', 'femme de ménage', 'agent d\'entretien'],
            'stethoscope' => ['infirmier', 'santé', 'aide-soignant', 'pharmacie'],
            'hammer' => ['maçon', 'chantier', 'btp', 'construction'],
            'car' => ['permis', 'véhicule', 'taxi'],
            'megaphone' => ['commercial', 'vente', 'conseiller'],
            'cash' => ['caissier', 'caisse', 'banque'],
        ];

        foreach ($map as $icon => $words) {
            foreach ($words as $word) {
                if (mb_stripos($lower, $word) !== false) {
                    return $icon;
                }
            }
        }

        return 'briefcase';
    }
}
