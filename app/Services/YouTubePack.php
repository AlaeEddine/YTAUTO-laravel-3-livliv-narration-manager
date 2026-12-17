<?php

namespace App\Services;

use App\Models\NarrationJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;

/**
 * Builds everything an uploader (L4) needs to publish a video: a hook title
 * with emojis and a FOMO hook (fear of missing the offer), tags, a
 * ready-to-paste description (offer details, donation CTA, offer link),
 * timed SRT/TXT transcripts and a 1280x720 thumbnail.
 *
 * The local Qwen model only writes the hook and the tags. Facts, links and
 * the donation block are always composed here, so the published description
 * never depends on the model being up or accurate. The published title never
 * carries Arabic diacritics (tashkeel): L2 vocalises its title for the
 * narration voice only — harakat must not reach YouTube.
 *
 * Description layout (order matters, the donation block closes the text):
 *   1. title + summary
 *   2. offer details (company / city / contract / salary)
 *   3. offer link + FOMO line
 *   4. subscribe / share + hashtags
 *   5. donation CTA (LAST — L4 appends the cross-language video link and the
 *      social links just before it, so the donation stays the final block).
 */
class YouTubePack
{
    /**
     * YouTube caps titles at 100 characters. Target 90: emojis can count as
     * two characters on YouTube and L4 defensively caps at 95, so staying
     * at 90 guarantees NO truncation — and therefore no lost FOMO tail.
     */
    private const TITLE_MAX = 90;

    /** Villes normalisées en arabe : clés latines/hybridées => forme arabe. */
    private const AR_PLACES = [
        'كاسablanca' => 'الدار البيضاء',
        'كازablanca' => 'الدار البيضاء',
        'كاسابلانكا' => 'الدار البيضاء',
        'كازابلانكا' => 'الدار البيضاء',
        'كاسابلكا' => 'الدار البيضاء',
        'كازابلكا' => 'الدار البيضاء',
        'كاسا بلانكا' => 'الدار البيضاء',
        'كازا بلانكا' => 'الدار البيضاء',
        'casablanca' => 'الدار البيضاء',
        'rabat' => 'الرباط',
        'marrakech' => 'مراكش',
        'marrakesh' => 'مراكش',
        'fes' => 'فاس',
        'fès' => 'فاس',
        'tanger' => 'طنجة',
        'tangier' => 'طنجة',
        'agadir' => 'أكادير',
        'meknes' => 'مكناس',
        'meknès' => 'مكناس',
        'oujda' => 'وجدة',
        'kenitra' => 'القنيطرة',
        'kénitra' => 'القنيطرة',
        'tetouan' => 'تطوان',
        'tétouan' => 'تطوان',
        'sale' => 'سلا',
        'salé' => 'سلا',
        'khenifra' => 'خنيفرا',
        'khénifra' => 'خنيفرا',
        'dar bouazza' => 'دار بوعزة',
        'darbouazza' => 'دار بوعزة',
        'dar bouaza' => 'دار بوعزة',
        'bouznika' => 'بوزنيقة',
        'bouskoura' => 'بوسكورة',
        'el jadida' => 'الجديدة',
        'temara' => 'تمارة',
        'témara' => 'تمارة',
        'berrechid' => 'برشيد',
        'settat' => 'سطات',
        'mohammedia' => 'المحمدية',
        // Villes encore absentes de l'ancienne liste : sans elles, le titre
        // publié gardait « Nador », « Sidi Ifni », « Sidi Maarouf », etc.
        'nador' => 'الناظور',
        'sidi ifni' => 'سيدي إفني',
        'sidi kacem' => 'سيدي قاسم',
        'sidi slimane' => 'سيدي سليمان',
        'sidi maarouf' => 'سيدي معروف',
        'sidi marouf' => 'سيدي معروف',
        'taounate' => 'تاونات',
        'khemisset' => 'الخميسات',
        'khémisset' => 'الخميسات',
        'beni mellal' => 'بني ملال',
        'béni mellal' => 'بني ملال',
        'safi' => 'آسفي',
        'essaouira' => 'الصويرة',
        'errachidia' => 'الرشيدية',
        'ouarzazate' => 'ورزازات',
        'laayoune' => 'العيون',
        'laâyoune' => 'العيون',
        'dakhla' => 'الداخلة',
        'guelmim' => 'كلميم',
        'khouribga' => 'خريبكة',
        'fnideq' => 'الفنيدق',
        'martil' => 'مرتيل',
        'asilah' => 'أصيلة',
        'larache' => 'العرائش',
        'chefchaouen' => 'شفشاون',
        'taza' => 'تازة',
        'berkane' => 'بركان',
        'jerada' => 'جرادة',
        'figuig' => 'فكيك',
        'bouarfa' => 'بوعرفة',
        'midelt' => 'ميدلت',
        'azrou' => 'أزرو',
        'ifrane' => 'إفران',
        'sidi bennour' => 'سيدي بنور',
        'azemmour' => 'أزمور',
        'zaio' => 'زايو',
        'oued zem' => 'واد زم',
        'oued zemm' => 'واد زم',
        'nouaceur' => 'الدار البيضاء',
        'nouasseur' => 'الدار البيضاء',
        'casa nouacer' => 'الدار البيضاء',
        // Graphies arabes alternatives lues dans les titres publiés.
        'تانجر' => 'طنجة',
        'طنجه' => 'طنجة',
        'كازابلانكا' => 'الدار البيضاء',
        'كازا' => 'الدار البيضاء',
        'الرباط' => 'الرباط',
        'مراكش' => 'مراكش',
        'اكادير' => 'أكادير',
        'أگادير' => 'أكادير',
    ];

    /**
     * Villes dont le nom arabe est aussi un mot courant (« الجديدة » = la
     * nouvelle, « الداخلة » = l'intérieure, « العيون » = les yeux). Leur forme
     * nue n'est retirée que si c'est réellement la ville de l'offre, sinon on
     * casserait un titre parfaitement valide.
     */
    private const AR_AMBIGUOUS_PLACES = [
        'الجديدة', 'الداخلة', 'العيون', 'الصويرة', 'سلا', 'فاس', 'تازة', 'أزرو', 'إفران',
    ];

    /**
     * Libellés de statut d'offre que le modèle transforme parfois en tags
     * (« قيد البحث » = en cours de recherche). Aucun ne décrit le poste :
     * ils sont sans valeur SEO et trompent le lecteur.
     */
    private const STATUS_NOISE = [
        'en cours de recherche', 'recherche en cours', 'statut', 'status',
        'قيد البحث', 'قيد', 'البحث', 'معروض', 'معروض للبحث', 'حالة',
    ];

    /** Mots génériques retirés avant de comparer le rôle au titre source. */
    private const AR_ROLE_STOP = [
        'وظيفة', 'وظائف', 'في', 'من', 'على', 'إلى', 'مع', 'هذا', 'هذه',
        'التي', 'الذي', 'مركز', 'دانون', 'الدار', 'البيضاء', 'الرباط',
        'مراكش', 'فاس', 'طنجة', 'أكادير', 'وجدة', 'القنيطرة', 'تطوان', 'سلا',
    ];

    /**
     * @return array{title:string,tags:list<string>,description:string,transcript_path:?string,transcript_txt_path:?string,thumbnail_path:?string}
     */
    public function generate(NarrationJob $job): array
    {
        $meta = is_array($job->meta) ? $job->meta : [];
        $language = str_starts_with(strtolower((string) $job->language), 'ar') ? 'ar' : 'fr';

        // Dernière ligne de défense avant les sous-titres : un worker lancé
        // avant la correction du sanitizer peut réécrire `meta.sections`
        // pendant une synthèse de plusieurs heures. On renormalise ici et on
        // persiste, pour que la piste SRT et l'audio disent exactement la même
        // chose quel que soit l'âge du code qui a écrit la ligne.
        $sanitized = app(NarrationSanitizer::class)->cleanSections(
            (array) ($meta['sections'] ?? []),
            (string) $job->language
        );

        if ($sanitized['sections'] !== ($meta['sections'] ?? [])) {
            $meta['sections'] = $sanitized['sections'];

            if ($sanitized['removed'] !== []) {
                $meta['reference_text_removed'] = array_values(array_unique(array_merge(
                    array_map('strval', (array) ($meta['reference_text_removed'] ?? [])),
                    $sanitized['removed']
                )));
            }

            $job->forceFill(['meta' => $meta])->save();
            $job->refresh();
        }

        $facts = [
            'company' => trim((string) ($meta['company'] ?? '')),
            'location' => trim((string) ($meta['location'] ?? '')),
            'contract' => trim((string) ($meta['contract_type'] ?? '')),
            'salary' => trim((string) ($meta['salary'] ?? '')),
            'offer_url' => trim((string) ($meta['offer_url'] ?? '')),
        ];

        // Dernière ligne de défense : même une snapshot L2 déjà contaminée
        // (« KHENIFRA Salaire mensuel : ») ne doit pas produire un tag ni une
        // ligne « Ville » avec un libellé de formulaire.
        $facts['location'] = self::cleanLocationFact($facts['location']);

        // Les villes doivent rester en alphabet arabe dans les métadonnées AR :
        // le modèle peut sinon produire « بكاسablanca » (préfixe arabe + nom
        // latin), ce qui casse la lecture et le SEO.
        if ($language === 'ar') {
            $facts['location'] = $this->normalizeArabicPlaces($facts['location']);
        }

        $model = $this->ask($job, $facts, $language);

        $title = $this->cleanHook((string) ($model['hook'] ?? ''), $language);

        // Le spectateur doit cliquer pour découvrir la ville : on la retire du
        // titre, en arabe comme en français (formes latines, arabes et
        // hybrides). Le prompt le demande déjà au modèle, mais il l'ignore
        // régulièrement (« مكاتب Foundever في الرباط »).
        $title = $this->stripPlaces($title, $facts, $language);

        // Le modèle peut changer le rôle (« مساعد إداري » au lieu de
        // « مساندة إدارة »). On rejette alors son hook et on reconstruit le
        // titre depuis les faits de l'offre.
        if ($language === 'ar' && $title !== '' && ! $this->keepsRole($title, $job)) {
            $title = '';
        }

        // Le LLM raccourcit parfois « 500 000 » en « 500k/an » : ce n'est pas
        // la même information. Un chiffre groupé présent dans l'offre doit
        // rester intact dans le titre publié, sinon on reprend le titre
        // déterministe (qui garde le rôle et le FOMO ; la ville est retirée
        // juste après, dans les deux cas).
        if ($title !== '' && self::hookAltersNumber($title, $facts['salary'])) {
            $title = '';
        }

        $title = $title !== '' ? $title : $this->fallbackHook($job, $facts, $language);

        // Dernier filet : le fallback part du titre source L2, qui contient
        // presque toujours la ville (« Technicien maintenance Casablanca »).
        $title = $this->stripPlaces($title, $facts, $language);

        $tags = $this->tags($model['tags'] ?? [], $job, $facts, $language);
        $recommended = $this->recommended($model['recommended'] ?? [], $job, $facts, $language);

        [$srtPath, $txtPath] = $this->writeTranscripts($job, $language);

        $thumbnailPath = null;

        try {
            $thumbnailPath = $this->renderThumbnail($job, $title);
        } catch (\Throwable) {
            // Metadata stays usable without a picture; the next run retries.
        }

        $description = $this->description($job, $facts, $title, $tags, $language, $recommended);

        $job->forceFill([
            'youtube_title' => $this->stripTashkeel($title),
            'youtube_description' => $this->stripTashkeel($description),
            'youtube_tags' => array_map(fn ($tag): string => $this->stripTashkeel((string) $tag), $tags),
            'transcript_path' => $srtPath,
            'transcript_txt_path' => $txtPath,
            'thumbnail_path' => $thumbnailPath ?? $job->thumbnail_path,
            // Ne pas verrouiller le pack comme « généré » quand la
            // miniature a échoué : GenerateYouTubePackJob est idempotent
            // sur youtube_generated_at et n'aurait jamais réparé l'image.
            'youtube_generated_at' => ($thumbnailPath ?? $job->thumbnail_path)
                ? now()
                : $job->youtube_generated_at,
        ])->save();

        return [
            'title' => $title,
            'tags' => $tags,
            'description' => $description,
            'transcript_path' => $srtPath,
            'transcript_txt_path' => $txtPath,
            'thumbnail_path' => $thumbnailPath,
        ];
    }

    /**
     * @param  array<string,string>  $facts
     * @return array{hook?:string,tags?:list<string>}|null
     */
    private function ask(NarrationJob $job, array $facts, string $language): ?array
    {
        if (! (bool) config('youtube.enabled', true)) {
            return null;
        }

        $system = 'Tu écris des titres YouTube pour une chaîne marocaine d\'offres d\'emploi. '
            .'Réponds UNIQUEMENT avec un objet JSON valide, sans texte autour.';

        $prompt = "Langue: ".($language === 'ar' ? 'arabe marocain (darija simple, alphabet arabe)' : 'français')."\n"
            .'Titre source : '.$this->stripTashkeel((string) ($job->title ?? ''))."\n"
            .'Entreprise : '.($facts['company'] ?: '-')
            .' | Contrat : '.($facts['contract'] ?: '-').' | Salaire : '.($facts['salary'] ?: '-')."\n\n"
            ."Narration :\n".mb_substr((string) $job->text, 0, 1200)."\n\n"
            .'Produis : {"hook":"titre accrocheur de 45 à 85 caractères (90 MAXIMUM, emojis et FOMO inclus) avec 1 à 3 emojis",'
            .'"tags":["8 à 12 mots-clés courts en minuscules, sans # et sans phrase"],'
            .'"recommended":["4 à 6 recommandations concrètes pour postuler, exclusivement liées au poste (connaissances, compétences, diplômes, certifications, qualifications, expérience). Chaque item court. Pas d\'invention sur l\'offre; formule comme recommandation générale utile."]}.'
            ." Le hook doit créer du FOMO : la peur de rater une bonne opportunité et l'envie de postuler tout de suite (salaire mis en avant, urgence naturelle du type « avant que la place ne parte »)."
            ." Place ce FOMO avant la fin du titre : il ne doit jamais être coupé par la limite de 90 caractères."
            ." Reste honnête : aucun faux délai, aucune pénurie inventée, pas de majuscules hurlantes, pas de point d'exclamation en série."
            ." Reprends les mots clés du titre source (métier, entreprise), n'invente rien et n'ajoute aucun hashtag."
            ." Ne mentionne JAMAIS la ville ni le lieu dans le hook/titre : le spectateur doit cliquer pour découvrir la ville."
            ." Écris le hook SANS aucun signe diacritique arabe (harakat/tachkil) : alphabet arabe nu uniquement.";

        try {
            $response = Http::timeout(60)
                ->acceptJson()
                ->post(rtrim((string) config('creative.base_url', 'http://127.0.0.1:11434'), '/').'/api/chat', [
                    'model' => (string) config('creative.model', 'qwen3.5:4b'),
                    'stream' => false,
                    'think' => false,
                    'format' => 'json',
                    // Le modèle doit sortir de RAM dès la réponse : sans cela
                    // Ollama garde qwen3.5:4b résident (~4 Go) pendant 5 minutes
                    // après chaque pack, ce qui sature une machine de 16 Go.
                    'keep_alive' => '0m',
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'options' => ['temperature' => 0.8, 'num_predict' => 400],
                ]);
        } catch (\Throwable) {
            return null;
        }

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

    private function cleanHook(string $hook, string $language): string
    {
        $hook = $this->stripTashkeel((string) preg_replace('/\s+/u', ' ', strip_tags($hook)) ?? '');

        if ($language === 'ar') {
            $hook = $this->normalizeArabicPlaces($hook);
        }

        $hook = trim(preg_replace('/\s*#[\p{L}\p{N}_]+/u', '', $hook) ?? '');

        // Pas d'icône horloge dans un titre d'offre d'emploi : elle n'apporte
        // aucune information et se retrouve coupée en plein milieu sur la
        // miniature (« Perdez ⏰ Postule… »). L'horloge servait souvent de
        // séparateur : on la remplace par un tiret, pas par rien.
        $hook = preg_replace('/[\x{231A}\x{231B}\x{23F0}-\x{23F3}\x{23F8}-\x{23FA}]/u', ' — ', $hook) ?? $hook;
        $hook = preg_replace('/\s*([!?؟….;:])\s*—\s*/u', '$1 ', $hook) ?? $hook;
        $hook = preg_replace('/(?:—\s*){2,}/u', '— ', $hook) ?? $hook;
        $hook = $this->trimPunct($hook);

        // Un emoji orphelin en fin de phrase donnerait « … parte 🚀 ! » après
        // l'ajout de la ponctuation : on le retire (le préfixe suffit).
        $hook = preg_replace('/[\p{So}\p{Sk}\x{200D}\x{FE0F}\s]+$/u', '', $hook) ?? $hook;

        // Un « Ne perdez pas… » / « N'oubliez pas… » isolé est un CTA faible :
        // il est retiré avant d'ajouter le FOMO déterministe, sinon on obtient
        // deux appels à l'action et des fragments (« Perdez ») après troncature.
        $hook = $this->stripSoftCta($hook);
        $hook = trim(preg_replace('/\s+/u', ' ', $hook) ?? '');

        if ($hook === '' || mb_strlen($hook) < 10) {
            return '';
        }

        if (! preg_match('/\p{So}/u', $hook)) {
            $hook = ($language === 'ar' ? '🚀 ' : '💼 ').$hook;
        }

        // Never truncate blindly: a title longer than the limit would lose
        // its call-to-action. Resize the informative part, keep the FOMO.
        $title = $this->fitFomoTitle($hook, $language);

        // Dernier filet : le modèle produit parfois un titre déjà coupé à 90
        // caractères (« … Avant Qu'elle Disparaiss ») ou finissant sur un
        // fragment (« … avant qu'il n'y ait plus »), et il colle parfois le
        // contrat au mot suivant (« cdirecurement »). Un titre non réparable
        // est rejeté : le fallback déterministe reprend alors l'offre réelle.
        $title = $this->repairTitleArtifacts($title);

        if ($this->looksTruncated($title)) {
            return '';
        }

        return $title;
    }

    /**
     * Répare les artefacts de génération les plus fréquents sans jamais
     * toucher au sens de l'offre.
     */
    private function repairTitleArtifacts(string $title): string
    {
        $title = $this->stripGluedContract($title);

        // « CDI.. » / « … تطبيق.. » : la double ponctuation vient du modèle.
        $title = preg_replace('/\s*(?<!\d)\.{2,}(?!\d)\s*/u', ' — ', $title) ?? $title;
        $title = preg_replace('/(?:—\s*){2,}/u', '— ', $title) ?? $title;

        // Séparateur orphelin en fin de titre.
        $title = preg_replace('/[\s—–-]+$/u', '', $title) ?? $title;

        // « ! avant » -> « ! Avant » (le modèle renvoie souvent une phrase
        // toute en minuscules après le premier segment).
        $title = preg_replace_callback(
            '/^([\p{So}\p{Sk}\x{200D}\x{FE0F}\s]*)(\p{Ll})/u',
            static fn (array $m): string => $m[1].mb_strtoupper($m[2], 'UTF-8'),
            $title,
            1
        ) ?? $title;
        $title = preg_replace_callback(
            '/([!?؟])\s+(\p{Ll})/u',
            static fn (array $m): string => $m[1].' '.mb_strtoupper($m[2], 'UTF-8'),
            $title
        ) ?? $title;

        return trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    }

    /** « cdirecurement », « CDIrecrutement » -> « CDI recrutement ». */
    private function stripGluedContract(string $title): string
    {
        $title = preg_replace('/\bcdi(?=[a-zà-ÿ]{3,})/iu', 'CDI ', $title) ?? $title;
        $title = preg_replace('/\bcdd(?=[a-zà-ÿ]{3,})/iu', 'CDD ', $title) ?? $title;
        $title = preg_replace('/\brecurement\b/iu', 'recrutement', $title) ?? $title;
        // Contrat isolé : toujours en majuscules (jamais « cdi »).
        $title = preg_replace_callback('/\b(cdi|cdd)\b/iu', static fn (array $m): string => strtoupper($m[1]), $title) ?? $title;

        return $title;
    }

    /**
     * Vrai quand le titre s'arrête au milieu d'une phrase : coupé pile à la
     * limite de 90 caractères, ou terminé par un mot de liaison laissé
     * orphelin (« … avant qu'il n'y ait plus », « … Comment Gagner Cette »).
     */
    private function looksTruncated(string $title): bool
    {
        $title = trim($title);

        if ($title === '') {
            return true;
        }

        $withoutTrailingPunct = preg_replace('/[\s\p{P}\p{S}]+$/u', '', $title) ?? $title;

        if (preg_match('/([\p{L}\p{N}\'’]+)$/u', $withoutTrailingPunct, $m) !== 1) {
            return false;
        }

        $last = mb_strtolower($m[1], 'UTF-8');

        if (in_array($last, $this->trailingFragments(), true)) {
            return true;
        }

        // Verbe de FOMO coupé en plein mot : « … Avant Qu'elle Disparaiss ».
        // Le radical seul n'existe pas en français : c'est toujours une coupe.
        foreach (['disparaiss', 'termin', 'expir', 'ferm', 'finiss', 'clotur', 'clôtur', 'ecoul', 'écoul'] as $stem) {
            if ($last === $stem) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> mots qui ne peuvent jamais terminer un titre */
    private function trailingFragments(): array
    {
        return [
            // français
            'plus', 'cette', 'cet', 'ce', 'ces', 'votre', 'vos', 'son', 'sa', 'ses',
            'notre', 'nos', 'leur', 'leurs', 'mon', 'ma', 'mes', 'que', 'qui', 'dont',
            'ne', 'pas', 'y', 'n', 'qu', 'd', 'l', 's', 'c', 'j', 'm', 't',
            'et', 'ou', 'mais', 'car', 'si', 'très', 'bien', 'avant', 'avec', 'sans',
            'sous', 'sur', 'dans', 'pour', 'par', 'chez', 'vers', 'entre', 'dès',
            'ait', 'soit', 'être', 'avoir', 'de', 'du', 'des', 'la', 'le', 'les',
            'un', 'une', 'en', 'au', 'aux', 'à',
            // arabe
            'في', 'من', 'على', 'إلى', 'مع', 'و', 'أو', 'أن', 'إن', 'قد', 'ما',
            'لا', 'عن', 'هذا', 'هذه', 'ذلك', 'التي', 'الذي', 'كل', 'بعد', 'قبل',
        ];
    }

    /**
     * A hook must not rewrite a grouped salary number ("500 000" -> "500k").
     * Accepts the exact grouped form, its dot/comma variants and the bare
     * digits; other grouped numbers in the hook are irrelevant.
     */
    public static function hookAltersNumber(string $hook, string $salary): bool
    {
        if (! preg_match('/\d{1,3}(?:[\s.\,]\d{3})+/u', $salary, $match)) {
            return false;
        }

        $grouped = $match[0];
        $digits = preg_replace('/\D/', '', $grouped) ?? '';

        if ($digits === '') {
            return false;
        }

        $hookDigits = preg_replace('/\D/', '', $hook) ?? '';

        return ! str_contains($hookDigits, $digits)
            && ! str_contains($hook, $grouped)
            && ! str_contains($hook, str_replace([' ', '.', ','], '', $grouped));
    }

    /**
     * @param  array<string,string>  $facts
     */
    private function fallbackHook(NarrationJob $job, array $facts, string $language): string
    {
        $base = $this->stripTashkeel(trim((string) ($job->title ?? '')));
        $base = $base !== '' ? $base : trim(mb_substr((string) $job->text, 0, 90));

        // Le titre source L2 contient presque toujours la ville. On la retire
        // avant de mesurer la longueur, sinon elle consomme les caractères
        // utiles du titre (et réapparaît sur la miniature).
        $base = $this->stripPlaces($base, $facts, $language);

        $emoji = $facts['salary'] !== '' ? '💰' : '💼';

        // En arabe, le titre source contient déjà l'enseigne (« مركز دانون »).
        // Ajouter l'entreprise en latin peut casser le SEO/lecture arabe.
        if ($language !== 'ar' && $facts['company'] !== '' && mb_stripos($base, $facts['company']) === false) {
            $base = $facts['company'].' recrute : '.$base;
        }

        // Ville volontairement absente du titre/hook : le spectateur doit cliquer.
        $suffix = '';

        // FOMO déterministe : le fallback doit pousser à l'action tout de
        // suite, comme le hook du modèle (sans faux délai inventé). Pas
        // d'icône horloge : elle n'a aucun sens à côté d'une offre d'emploi.
        $fomo = $language === 'ar'
            ? ' قدم دابا قبل ما تفوتك الفرصة'
            : ' Postulez avant que la place ne parte';

        // Strip again AFTER assembling: the FOMO suffix, the company and the
        // location can themselves carry harakat (e.g. the chadda in « قدم »).
        // fitTitle() keeps this whole FOMO tail intact and shrinks only the
        // offer part when the raw title is too long for YouTube.
        return $this->fitTitle('🚀 '.$base.$suffix, $fomo.' '.$emoji);
    }

    /**
     * @param  mixed  $incoming
     * @param  array<string,string>  $facts
     * @return list<string>
     */
    private function recommended(mixed $incoming, NarrationJob $job, array $facts, string $language): array
    {
        $items = [];

        foreach ((array) $incoming as $item) {
            if (! is_string($item)) {
                continue;
            }

            $item = $this->stripTashkeel(trim(preg_replace('/\s+/u', ' ', strip_tags($item)) ?? ''));
            $item = trim(preg_replace('/^[\-•*\d\.\)\s]+/u', '', $item) ?? $item);

            if ($item === '' || mb_strlen($item) < 6 || mb_strlen($item) > 110) {
                continue;
            }

            if (! in_array($item, $items, true)) {
                $items[] = $item;
            }

            if (count($items) >= 6) {
                break;
            }
        }

        if ($items !== []) {
            return $items;
        }

        $title = mb_strtolower($this->stripTashkeel((string) ($job->title ?? '')));
        $defaults = $language === 'ar'
            ? ['خبرة عملية مرتبطة بالمنصب', 'مهارات تواصل وتنظيم قوية', 'إتقان أدوات العمل الأساسية للوظيفة']
            : ['Expérience concrète liée au poste', 'Bonnes compétences en communication et organisation', 'Maîtrise des outils essentiels du métier'];

        $map = $language === 'ar'
            ? [
                ['chef de projet|project manager|مدير مشروع|chef projet', ['قيادة الفريق والتنسيق (Leadership)', 'معرفة بمنهجيات Agile/Scrum', 'خبرة كـ Team Lead أو إدارة مشاريع', 'مهارات التخطيط والمتابعة وإدارة المخاطر']],
                ['développeur|developer|برمجة|مبرمج|software|full stack', ['إتقان اللغات/الأطر المطلوبة للمنصب', 'خبرة في Git والعمل الجماعي', 'فهم قواعد البيانات وواجهات API', 'قدرة على حل المشاكل وكتابة كود نظيف']],
                ['commercial|vente|sales|مبيعات|تجاري', ['مهارات إقناع وتفاوض', 'خبرة في تطوير العملاء والمتابعة', 'إتقان CRM وأدوات البيع', 'القدرة على تحقيق الأهداف']],
                ['comptable|finance|محاسب|مالية', ['إتقان المحاسبة/التقارير المالية', 'دقة وتنظيم عالي', 'معرفة Excel/أنظمة المحاسبة', 'شهادة أو تكوين مناسب ميزة إضافية']],
                ['rh|ressources humaines|recrut|موارد بشرية|توظيف', ['مهارات تواصل واستقطاب', 'معرفة بأساسيات التوظيف وإدارة الملفات', 'تنظيم ومهنية في التعامل', 'إتقان أدوات Office/ATS حسب المنصب']],
            ]
            : [
                ['chef de projet|project manager|scrum master', ['Leadership et coordination d’équipe', 'Maîtrise Agile/Scrum (certification Scrum est un plus)', 'Expérience en pilotage de projet / Team Lead', 'Planification, suivi et gestion des risques']],
                ['développeur|developer|software|full stack|data', ['Maîtrise des langages/technos demandés', 'Git, travail collaboratif et bonnes pratiques', 'Bases de données / API selon le poste', 'Capacité de résolution de problèmes']],
                ['commercial|vente|sales|business', ['Compétences en négociation et persuasion', 'Prospection, suivi client et CRM', 'Orientation résultats et objectifs', 'Bonne communication orale/écrite']],
                ['comptable|finance|audit', ['Solides bases comptables/financières', 'Rigueur, organisation et confidentialité', 'Excel/outils comptables', 'Diplôme/certification finance-comptabilité est un plus']],
                ['rh|ressources humaines|recrut', ['Communication et sens du relationnel', 'Bases en recrutement/gestion RH', 'Organisation et gestion administrative', 'Maîtrise outils bureautiques/ATS selon poste']],
            ];

        foreach ($map as [$pattern, $suggestions]) {
            if (preg_match('/('.$pattern.')/iu', $title)) {
                $items = array_merge($items, $suggestions);
                break;
            }
        }

        if ($items === []) {
            $items = $defaults;
        }

        return array_values(array_slice(array_unique($items), 0, 6));
    }

    /**
     * @param  mixed  $incoming
     * @param  array<string,string>  $facts
     * @return list<string>
     */
    private function tags(mixed $incoming, NarrationJob $job, array $facts, string $language): array
    {
        $tags = [];

        foreach ((array) $incoming as $tag) {
            if (is_string($tag)) {
                $this->pushTag($tags, mb_strtolower(trim($tag, " .#\t\n\r")));
            }
        }

        $base = $language === 'ar'
            ? ['وظائف المغرب', 'توظيف', 'عروض عمل', 'العمل في المغرب', 'ديبلوم', 'كازا', 'مغرب']
            : ['emploi maroc', 'offre emploi', 'recrutement maroc', 'travail maroc', 'dream job', 'emploi casablanca'];

        foreach ($base as $tag) {
            $this->pushTag($tags, $tag);
        }

        foreach (['company', 'location', 'contract'] as $key) {
            if ($facts[$key] !== '') {
                $this->pushTag($tags, mb_strtolower($facts[$key]));
            }
        }

        if ($language !== 'ar') {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $job->title)) ?: [] as $word) {
                if (mb_strlen($word) >= 4 && ! in_array($word, $this->stopWords(), true)) {
                    $this->pushTag($tags, $word);
                }
            }
        }

        // YouTube rejects tag lists over 500 characters.
        $kept = [];
        $length = 0;

        foreach ($tags as $tag) {
            $length += mb_strlen($tag) + 1;

            if ($length > 480 || count($kept) >= 25) {
                break;
            }

            $kept[] = $tag;
        }

        return $kept;
    }

    /**
     * @param  list<string>  $tags
     */
    private function pushTag(array &$tags, string $tag): void
    {
        $tag = $this->stripTashkeel($tag);

        if ($tag === '' || mb_strlen($tag) > 32 || in_array($tag, $tags, true)) {
            return;
        }

        // Un tag n'est jamais un libellé de champ (« salaire mensuel : »)
        // ni une phrase issue d'une mauvaise extraction de ville.
        if (preg_match('/\b(?:salaire|mensualité)\s*(?:mensuel)?\s*[:：]?\s*$/iu', $tag)
            || preg_match('/^\s*(?:salaire|mensualité)\b/iu', $tag)) {
            return;
        }

        if (in_array($tag, self::STATUS_NOISE, true)) {
            return;
        }

        $tags[] = $tag;
    }

    /** Ville seule : on retire tout libellé de champ collé par le collecteur. */
    private static function cleanLocationFact(string $location): string
    {
        $location = trim(preg_replace('/\s+/u', ' ', $location) ?? $location);
        $location = preg_replace('/\s*\b(?:salaire|salaire\s+mensuel|mensualité|راتب)\b.*$/iu', '', $location) ?? $location;

        return trim(preg_replace('/[\s:;\-–—,]+$/u', '', $location) ?? $location);
    }

    /**
     * Remplace les noms de villes latins (ou hybridés) par leur forme arabe.
     * Le modèle peut produire « بكاسablanca » : on normalise la ville avant
     * le SEO pour éviter un titre moitié arabe / moitié latin.
     */
    private function normalizeArabicPlaces(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Strip harakat before matching: vocalised mixed forms like
        // بِكَاسٍablanca miss plain keys and leak into titles/thumbnails.
        $text = $this->stripTashkeel($text);

        foreach (self::AR_PLACES as $from => $to) {
            $from = (string) $from;

            // Une clé purement latine doit être un mot entier : sinon
            // « Safi » remplacerait le début de « Safir », etc.
            $pattern = preg_match('/^[A-Za-z]/', $from)
                ? '/(?<![\p{L}])'.preg_quote($from, '/').'(?![\p{L}])/iu'
                : '/'.preg_quote($from, '/').'/iu';

            $text = preg_replace($pattern, (string) $to, $text) ?? $text;
        }

        // Catch remnants of broken hybrid city forms after tashkeel stripping.
        $text = preg_replace('/ب?كَ?ا?س?\s*ablanca/iu', 'بالدار البيضاء', $text) ?? $text;
        $text = preg_replace('/(?<!ال)دار البيضاء/u', 'الدار البيضاء', $text) ?? $text;

        return $this->stripTashkeel($text);
    }

    /**
     * Retire toute mention de ville du titre publié : le spectateur doit
     * cliquer pour la découvrir. Gère les formes latines, arabes et hybrides,
     * ainsi que la préposition qui les précède (« à Casablanca »,
     * « في الرباط », « بالدار البيضاء »).
     *
     * @param  array<string,string>  $facts
     */
    private function stripPlaces(string $value, array $facts, string $language): string
    {
        if ($value === '') {
            return '';
        }

        $value = $this->stripTashkeel($value);

        // En arabe, une ville latine doit d'abord prendre sa forme arabe pour
        // être reconnue (« بكاسablanca » -> « بالدار البيضاء »).
        if ($language === 'ar') {
            $value = $this->normalizeArabicPlaces($value);
        }

        $candidates = [];

        foreach (self::AR_PLACES as $latin => $arabic) {
            $candidates[] = (string) $latin;
            $candidates[] = (string) $arabic;
        }

        // La localisation exacte de l'offre peut contenir une ville absente de
        // la table (nouvelle commune, quartier). On l'ajoute par morceaux, en
        // ignorant le pays qui reste un mot-clé SEO légitime.
        foreach (preg_split('/\s*(?:,|،|\/|-)\s*/u', (string) ($facts['location'] ?? '')) ?: [] as $part) {
            $part = trim($part);

            if ($part !== '' && mb_strlen($part) >= 3
                && ! in_array(mb_strtolower($part), ['maroc', 'morocco', 'المغرب'], true)) {
                $candidates[] = $part;
            }
        }

        $candidates = array_values(array_unique(array_filter(
            $candidates,
            static fn (string $city): bool => trim($city) !== ''
        )));

        // Les formes longues d'abord : « Dar Bouazza » avant « Bouazza ».
        usort($candidates, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $expected = $this->normalizeArabicPlaces($this->stripTashkeel((string) ($facts['location'] ?? '')));

        foreach ($candidates as $city) {
            $quoted = preg_quote($city, '/');

            if (preg_match('/[A-Za-z]/', $city)) {
                // « à Casablanca », « de Rabat », « près de Tanger ».
                $value = preg_replace(
                    '/(?<![\p{L}])(?:à|a|de|du|des|sur|vers|près\s+de|près\s+d[\'’])\s*'.$quoted.'(?![\p{L}])/iu',
                    ' ',
                    $value
                ) ?? $value;

                $value = preg_replace('/(?<![\p{L}])'.$quoted.'(?![\p{L}])/iu', ' ', $value) ?? $value;

                continue;
            }

            // Arabe : « في الرباط », « بالدار البيضاء », « والدار البيضاء »
            // (conjonction « و » collée), puis forme nue.
            $value = preg_replace(
                '/(?<![\p{Arabic}])(?:و|ف)?(?:في|ب|من|إلى|على)\s*'.$quoted.'(?![\p{Arabic}])/u',
                ' ',
                $value
            ) ?? $value;

            // « الوظيفة الجديدة » ne doit pas devenir « الوظيفة » : la forme
            // nue d'une ville ambiguë n'est retirée que si c'est bien la ville
            // de l'offre.
            if (in_array($city, self::AR_AMBIGUOUS_PLACES, true)
                && mb_stripos($expected, $city) === false) {
                continue;
            }

            $value = preg_replace('/(?<![\p{Arabic}])(?:و|ف)?'.$quoted.'(?![\p{Arabic}])/u', ' ', $value) ?? $value;
        }

        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        // Ne pas supprimer l'espace avant « ! » / « ? » : c'est la
        // typographie française normale (« sans délai ! Postule… »).
        $value = preg_replace('/([!?؟])\s*[!?؟]+/u', '$1', $value) ?? $value;
        // « CDI , — Postule » : la virgule orpheline devant le séparateur.
        $value = preg_replace('/\s*[,;:،]\s*—/u', ' —', $value) ?? $value;
        $value = preg_replace('/([,;:])\s*[,;:]+/u', '$1', $value) ?? $value;
        // L'épinglette de localisation n'a plus de sens une fois la ville
        // retirée ; on nettoie aussi la virgule qu'elle laisse derrière elle.
        $value = preg_replace('/[\x{1F4CD}\x{1F4CC}]/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s*[,،]\s*—/u', ' —', $value) ?? $value;
        $value = preg_replace('/\s*[,،]\s*$/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+—\s*/u', ' — ', $value) ?? $value;
        $value = $this->trimPunct($value);
        $value = $this->trimDanglingWords($value);

        return $this->trimPunct($value);
    }

    /**
     * trim()/rtrim() avec une liste de caractères travaillent octet par octet :
     * « –— » y coupe un emoji final en plein milieu et rend la chaîne invalide
     * en UTF-8 (le titre finissait alors vide). On passe par des regex /u.
     */
    private function trimPunct(string $value): string
    {
        $value = preg_replace('/^[\s,;:،!?؟.\-–—]+/u', '', $value) ?? $value;

        return preg_replace('/[\s,;:،!?؟.\-–—]+$/u', '', $value) ?? $value;
    }

    /**
     * Retire les CTA négatifs/génériques du modèle (« Ne perdez pas cette
     * chance », « N'oubliez pas… ») : ils sont souvent tronqués en plein
     * milieu (« Perdez ») et doublonnent le FOMO déterministe.
     */
    private function stripSoftCta(string $value): string
    {
        $patterns = [
            '/\s*(?:ne\s+)?perd(?:ez|s|re)?\b.*$/iu',
            '/\s*(?:n[\'’])?oubliez\b.*$/iu',
            '/\s*(?:ne\s+)?ratez\b.*$/iu',
            '/\s*(?:ne\s+)?manquez\b.*$/iu',
            '/\s*d[ée]p[êe]chez[-\s]?vous\b.*$/iu',
        ];

        foreach ($patterns as $pattern) {
            $value = preg_replace($pattern, '', $value) ?? $value;
        }

        $value = $this->trimPunct(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));

        return $value;
    }

    /**
     * Le hook doit garder les mots du rôle annoncé dans le titre source
     * (ex. « مساندة » ET « إدارة »), sinon on retombe sur le fallback fidèle.
     */
    private function keepsRole(string $title, NarrationJob $job): bool
    {
        $source = $this->normalizeArabicPlaces($this->stripTashkeel((string) ($job->title ?? '')));
        $title = $this->normalizeArabicPlaces($this->stripTashkeel($title));

        $tokens = preg_split('/[^\p{Arabic}]+/u', $source) ?: [];
        $role = [];

        foreach ($tokens as $token) {
            $token = trim($token);

            if (mb_strlen($token) >= 4
                && ! in_array($token, self::AR_ROLE_STOP, true)
                && ! in_array($token, array_values(self::AR_PLACES), true)) {
                $role[] = $token;
            }
        }

        $role = array_slice(array_unique($role), 0, 3);

        foreach ($role as $token) {
            if (mb_stripos($title, $token) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function stopWords(): array
    {
        return [
            'avec', 'pour', 'dans', 'chez', 'votre', 'notre', 'cette', 'vous', 'nous', 'elle', 'elles',
            'sont', 'être', 'plus', 'moins', 'tous', 'toute', 'toutes', 'leur', 'leurs', 'aussi', 'comme',
            'mais', 'donc', 'alors', 'candidat', 'candidate', 'poste', 'offre', 'emploi', 'travail',
        ];
    }

    /**
     * @param  array<string,string>  $facts
     * @param  list<string>  $tags
     * @param  list<string>  $recommended
     */
    private function description(NarrationJob $job, array $facts, string $title, array $tags, string $language, array $recommended = []): string
    {
        $meta = is_array($job->meta) ? $job->meta : [];
        $sections = array_values(array_filter(array_map(
            static fn ($section) => is_string($section) ? trim($section) : '',
            (array) ($meta['sections'] ?? [])
        )));

        if ($sections === []) {
            $sections = array_values(array_filter(array_map(
                'trim',
                preg_split('/\R\s*\R/u', (string) $job->text) ?: []
            )));
        }
        $summary = $sections[1] ?? ($sections[0] ?? '');
        $summary = $this->summarize((string) preg_replace('/\s+/u', ' ', $summary), 420);

        // La narration L2 est vocalisée pour la voix ; la description YouTube
        // doit rester lisible sans harakat, comme le titre.
        if ($language === 'ar') {
            $summary = $this->normalizeArabicPlaces($this->stripTashkeel($summary));
        }

        $donation = (string) config('youtube.donation_url', 'https://whydonate.com/fundraising/dream-job');
        $offer = $facts['offer_url'] !== '' ? $facts['offer_url'] : '';
        $lines = [];

        if ($language === 'ar') {
            $lines[] = $title;
            $lines[] = '';

            if ($summary !== '') {
                $lines[] = $summary;
                $lines[] = '';
            }

            foreach ([
                '🏢 الشركة' => $facts['company'],
                '📍 المدينة' => $facts['location'],
                '📄 العقد' => $facts['contract'],
                '💰 الأجر' => $facts['salary'],
            ] as $label => $value) {
                if ($value !== '') {
                    $lines[] = $label.' : '.$value;
                }
            }

            $lines[] = '';

            if ($recommended !== []) {
                $lines[] = '✅ باش تزيد فرص القبول (حسب المنصب):';
                foreach ($recommended as $item) {
                    $lines[] = '• '.$item;
                }
                $lines[] = '';
            }

            if ($offer !== '') {
                // URL SEULE sur sa ligne : YouTube auto-linkifie uniquement
                // un token http(s) complet, pas une URL suivie de ponctuation.
                $lines[] = '👉 معلومات أكثر والتقديم :';
                $lines[] = $offer;
                $lines[] = '';
            }

            $lines[] = '⏳ هاد النوع ديال العروض كيمشي بزربة — قدم دابا قبل ما تفوتك الفرصة!';
            $lines[] = '🔔 اشترك في قناة Dream Job وشارك العرض مع صاحبك باش يلقى خدمة.';
            $lines[] = '';
            $lines[] = '#وظائف_المغرب #توظيف #عروض_عمل #Dream_Job';
            $lines[] = '';

            // Donation CTA — always the LAST block of the description.
            // L4 appends the cross-language video link and the social links
            // just before this heading, so the donation still closes the text.
            $lines[] = '☕ عاونونا نكملو هاد المبادرة!';
            $lines[] = '';
            $lines[] = 'واش لقيتي خدمة بفضل شي فيديو من الفيديوهات ديالنا؟ إلا عجباتك الخدمة ديالنا، تقدر تساهم معانا وتخلص لينا قهوة! ❤️';
            $lines[] = '';
            $lines[] = 'واش نتا شركة أو كتخدم فمجال التوظيف وعاجباك المبادرة ديالنا؟ حتى نتا تقدر تدعمنا وتعاوننا باش نواصلو هاد الخدمة.';
            $lines[] = '';
            $lines[] = 'كل مساهمة، مهما كانت بسيطة، كتشجعنا باش نبقاو نقلبو على فرص شغل جديدة فالمغرب، نتأكدو منها ونشاركوها معاكم.';
            $lines[] = '';
            $lines[] = 'شكرا على ثقتكم وعلى الدعم ديالكم! ❤️';
            $lines[] = '👉 ساهم معانا هنا :';
            $lines[] = $donation;

            // Final hygiene: facts extracted from the vocalised L2 script
            // (company, city, contract, salary) can still carry harakat.
            return $this->stripTashkeel(implode("\n", $lines));
        }

        $lines[] = $title;
        $lines[] = '';

        if ($summary !== '') {
            $lines[] = $summary;
            $lines[] = '';
        }

        foreach ([
            '🏢 Entreprise' => $facts['company'],
            '📍 Ville' => $facts['location'],
            '📄 Contrat' => $facts['contract'],
            '💰 Salaire' => $facts['salary'],
        ] as $label => $value) {
            if ($value !== '') {
                $lines[] = $label.' : '.$value;
            }
        }

        $lines[] = '';

        if ($recommended !== []) {
            $lines[] = '✅ Pour maximiser vos chances (selon le poste) :';
            foreach ($recommended as $item) {
                $lines[] = '• '.$item;
            }
            $lines[] = '';
        }

        if ($offer !== '') {
            // URL SEULE sur sa ligne : YouTube auto-linkifie uniquement
            // un token http(s) complet, pas une URL suivie de ponctuation.
            $lines[] = '👉 Détails et candidature :';
            $lines[] = $offer;
            $lines[] = '';
        }

        $lines[] = '⏳ Les offres comme celle-ci partent vite — candidate maintenant !';
        $lines[] = '🔔 Abonne-toi à Dream Job et partage l\'offre avec quelqu\'un qui cherche du travail.';
        $lines[] = '';
        $lines[] = '#EmploiMaroc #Recrutement #OffreDemploi #TravailMaroc #DreamJob';
        $lines[] = '';

        // Donation CTA — always the LAST block of the description.
        // L4 appends the cross-language video link and the social links
        // just before this heading, so the donation still closes the text.
        $lines[] = '☕ Soutenez notre mission !';
        $lines[] = 'Vous avez décroché un emploi grâce à l\'une de nos vidéos ? N\'oubliez pas de nous offrir un café !';
        $lines[] = 'Vous êtes une entreprise ou un recruteur et appréciez notre travail de diffusion des opportunités professionnelles ? Vous pouvez également soutenir notre initiative.';
        $lines[] = 'Chaque contribution nous encourage à continuer à rechercher, vérifier et partager de nouvelles opportunités d\'emploi au Maroc.';
        $lines[] = 'Merci pour votre confiance ! ❤️';
        $lines[] = '👉 Soutenez-nous ici :';
        $lines[] = $donation;

        return implode("\n", $lines);
    }

    /**
     * Writes a timed SRT and a plain TXT transcript.
     *
     * @return array{0:?string,1:?string}
     */
    private function writeTranscripts(NarrationJob $job, string $language): array
    {
        $meta = is_array($job->meta) ? $job->meta : [];
        $sections = array_values(array_filter(array_map(
            static fn ($section) => is_string($section) ? trim($section) : '',
            (array) ($meta['sections'] ?? [])
        )));

        if ($sections === []) {
            $sections = array_values(array_filter(array_map(
                'trim',
                preg_split('/\R\s*\R/u', (string) $job->text) ?: []
            )));
        }

        if ($sections === []) {
            return [null, null];
        }

        // Dernier garde-fou : les sous-titres sont affichés tels quels sur YouTube.
        // Aucun harakat ne doit jamais atteindre un fichier SRT/TXT, même si
        // une ancienne version du script ou des sections vocalisées traîne
        // encore dans la base.
        $sections = array_map(fn (string $section): string => $this->stripTashkeel($section), $sections);

        $duration = $this->duration($job);
        $sentences = [];

        foreach ($sections as $section) {
            foreach (preg_split('/(?<=[.!?؟…])\s+/u', $section) ?: [] as $sentence) {
                $sentence = trim($sentence);

                if ($sentence !== '') {
                    $sentences[] = $sentence;
                }
            }
        }

        if ($sentences === []) {
            $sentences = $sections;
        }

        $weights = array_map(static fn (string $sentence) => max(1, mb_strlen($sentence)), $sentences);
        $totalWeight = array_sum($weights) ?: 1;
        $cursor = 0.0;
        $blocks = [];

        foreach ($sentences as $index => $sentence) {
            $span = $duration * ($weights[$index] / $totalWeight);
            $start = $cursor;
            $end = $index === count($sentences) - 1 ? $duration : min($duration, $cursor + max(1.2, $span));
            $blocks[] = [$start, $end, $sentence];
            $cursor = $end;
        }

        $srt = '';
        foreach ($blocks as $index => [$start, $end, $sentence]) {
            $srt .= ($index + 1)."\n"
                .$this->timestamp($start).' --> '.$this->timestamp($end)."\n"
                .$sentence."\n\n";
        }

        $txt = implode("\n\n", $sections)."\n";
        $base = 'transcript/narration_job_'.$job->id.'_'.now()->format('Ymd_His');
        Storage::disk('public')->put($base.'.srt', $srt);
        Storage::disk('public')->put($base.'.txt', $txt);

        return ['transcript/'.basename($base).'.srt', 'transcript/'.basename($base).'.txt'];
    }

    private function timestamp(float $seconds): string
    {
        $seconds = max(0.0, $seconds);
        $hours = (int) floor($seconds / 3600);
        $minutes = (int) floor(($seconds % 3600) / 60);
        $secs = (int) floor($seconds % 60);
        $millis = (int) round(($seconds - floor($seconds)) * 1000);

        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $secs, $millis);
    }

    private function duration(NarrationJob $job): float
    {
        $video = (string) ($job->video_path ?? '');

        if ($video !== '') {
            $stem = (string) preg_replace('/\.mp4$/i', '', $video);
            $timelines = [$stem.'.timeline.json'];

            // Le rendu publie « ..._sound.mp4 », mais le renderer écrit le
            // sidecar à côté du MP4 de base (« ....timeline.json »). Sans
            // ce repli, la durée SRT venait du probe audio (1,5 s de trop
            // court sur le job #4) au lieu de la vraie timeline.
            if (preg_match('/_sound$/i', $stem) === 1) {
                $timelines[] = (string) preg_replace('/_sound$/i', '', $stem).'.timeline.json';
            }

            foreach ($timelines as $timelineName) {
                $timelineFile = Storage::disk('public')->path($timelineName);

                if (! is_file($timelineFile)) {
                    continue;
                }

                $timeline = json_decode((string) file_get_contents($timelineFile), true);
                $value = (float) ($timeline['total_duration'] ?? $timeline['duration'] ?? 0);

                if ($value > 1) {
                    return $value;
                }
            }
        }

        $audio = (string) ($job->audio_path ?? '');

        if ($audio !== '') {
            $audioFile = Storage::disk('public')->path($audio);
            $probe = (string) config(
                'video.ffprobe',
                base_path('video-renderer/node_modules/ffprobe-static/bin/win32/x64/ffprobe.exe')
            );

            if (is_file($audioFile) && is_file($probe)) {
                try {
                    $process = new Process([
                        $probe, '-v', 'error', '-show_entries', 'format=duration',
                        '-of', 'default=nw=1:nk=1', $audioFile,
                    ]);
                    $process->setTimeout(20);
                    $process->run();
                    $value = (float) trim($process->getOutput());

                    if ($value > 1) {
                        return $value;
                    }
                } catch (\Throwable) {
                    // Fall back to the estimate below.
                }
            }
        }

        return max(10.0, mb_strlen((string) $job->text) / 14.0);
    }

    private function renderThumbnail(NarrationJob $job, string $title): ?string
    {
        $script = (string) config('youtube.thumbnail.script', base_path('video-renderer/thumbnail.mjs'));

        if (! is_file($script)) {
            return null;
        }

        // Le contrôleur doit afficher le HOOK YouTube, pas le titre source
        // L2 : c'est lui qui porte le CTA et les éléments qui convertissent.
        // Le paramètre fait partie de l'URL signée : il ne peut pas être
        // modifié par le navigateur headless.
        $url = URL::temporarySignedRoute('thumbnail.page', now()->addMinutes(10), [
            'job' => $job->id,
            'title' => mb_substr($title, 0, 120),
        ]);
        $relative = 'thumbnail/narration_job_'.$job->id.'_'.now()->format('Ymd_His').'.jpg';
        $output = Storage::disk('public')->path($relative);

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0777, true);
        }

        $process = new Process([
            (string) config('video.node_binary', 'node'),
            $script,
            '--url', $url,
            '--out', $output,
            '--title', $title,
        ], dirname($script), null, null, (int) config('youtube.thumbnail.timeout', 120));
        $process->run();

        if (! is_file($output) || filesize($output) < 5000) {
            throw new \RuntimeException('Thumbnail not produced: '.mb_substr($process->getErrorOutput(), -500));
        }

        return $relative;
    }

    /**
     * Hygiène du titre publié : aucun signe diacritique arabe (harakat,
     * tachkil, marques coraniques). L2 vocalise son titre pour la voix de
     * narration, mais les harakat n'ont rien à faire sur YouTube : rendu
     * illisible, recherche cassée, incohérence entre plateformes.
     */
    private function stripTashkeel(string $value): string
    {
        return trim((string) preg_replace(
            '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u',
            '',
            $value
        ));
    }

    /**
     * Fit an LLM hook under the title limit without cutting its CTA. If the
     * model ignored the length instruction, reuse its own FOMO wording as a
     * protected tail; otherwise append ours.
     */
    private function fitFomoTitle(string $hook, string $language): string
    {
        $hook = trim($hook);

        if (mb_strlen($hook) <= self::TITLE_MAX && $this->hasFomo($hook, $language)) {
            return $hook;
        }

        $split = $this->splitFomo($hook, $language);
        $head = $split[0] ?? $hook;
        $tail = $split[1] ?? ($language === 'ar'
            ? ' قدم دابا قبل ما تفوتك الفرصة'
            : ' Postulez avant que la place ne parte');

        return $this->fitTitle($head, $tail);
    }

    /**
     * Split a hook just before its FOMO marker. Earlier versions kept the
     * FIRST marker : a 130-character hook starting with « Postulez chez... »
     * had an empty head, so fitTitle() truncated the "protected" tail and
     * the real FOMO disappeared. Only a marker in the last 40 % of the
     * hook can be a CTA; otherwise we append our own short FOMO tail.
     *
     * @return array{0:string,1:string}|null
     */
    private function splitFomo(string $hook, string $language): ?array
    {
        $position = null;
        $length = mb_strlen($hook);
        $minimum = (int) floor($length * 0.6);

        foreach ($this->fomoMarkers($language) as $marker) {
            $offset = 0;

            while (($found = mb_stripos($hook, $marker, $offset)) !== false) {
                if ($found >= $minimum && ($position === null || $found < $position)) {
                    $position = $found;
                }

                $offset = $found + max(1, mb_strlen($marker));
            }
        }

        return $position === null
            ? null
            : [mb_substr($hook, 0, $position), mb_substr($hook, $position)];
    }

    private function hasFomo(string $title, string $language): bool
    {
        foreach ($this->fomoMarkers($language) as $marker) {
            if (mb_stripos($title, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function fomoMarkers(string $language): array
    {
        return $language === 'ar'
            ? ['⏰', 'قبل', 'فوتك', 'الفرصة', 'دابا', 'قدم']
            : ['⏰', 'avant', 'postule', 'la place', 'dernière', 'derniere'];
    }

    /**
     * Assemble a title under TITLE_MAX while keeping the FOMO tail intact;
     * only the informative part is shortened.
     */
    private function fitTitle(string $head, string $tail): string
    {
        $head = trim($this->stripTashkeel($head));
        $tail = trim($this->stripTashkeel($tail));
        $separator = $this->titleSeparator($head);

        if (mb_strlen($head.$separator.$tail) <= self::TITLE_MAX) {
            return $head.$separator.$tail;
        }

        // A pathological tail is shortened, but never below 12 characters
        // so that the offer keywords keep some room.
        if (mb_strlen($tail) > self::TITLE_MAX - 12) {
            $tail = $this->limit($tail, self::TITLE_MAX - 12);
        }

        $head = $this->limit($head, self::TITLE_MAX - mb_strlen($tail) - mb_strlen($separator));
        $head = $this->trimDanglingWords($head);
        $separator = $this->titleSeparator($head);

        return trim($head.$separator.$tail);
    }

    /**
     * Évite le faux run-on arabe/français quand aucun signe de ponctuation ne
     * sépare l'accroche de son FOMO (« … خدمة عملاء قدم دابا… »).
     */
    private function titleSeparator(string $head): string
    {
        return preg_match('/[!?؟….;:]$/u', $head) ? ' ' : ' — ';
    }

    /**
     * Drop trailing function words left by a word-boundary cut ("… CDI à").
     */
    private function trimDanglingWords(string $value): string
    {
        $dangling = [
            'à', 'de', 'dans', 'pour', 'avec', 'sur', 'et', 'le', 'la', 'les',
            'un', 'une', 'en', 'au', 'aux', 'du', 'des',
            // Mots interrogatifs/démonstratifs : quand la coupe tombe juste
            // après eux on obtient « … Foundever : Comment — Postulez… ».
            'comment', 'pourquoi', 'quel', 'quelle', 'quels', 'quelles',
            'combien', 'cette', 'cet', 'ces', 'ce',
            'في', 'من', 'على', 'إلى', 'مع', 'و',
        ];

        for ($i = 0; $i < 3; $i++) {
            $space = mb_strrpos($value, ' ');

            if ($space === false) {
                break;
            }

            if (! in_array(mb_strtolower(trim(mb_substr($value, $space))), $dangling, true)) {
                break;
            }

            $value = rtrim(mb_substr($value, 0, $space));
        }

        return $value;
    }

    private function limit(string $value, int $max): string
    {
        $value = trim($value);

        if (mb_strlen($value) <= $max) {
            return $value;
        }

        $cut = mb_substr($value, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return $space !== false && $space > $max * 0.6 ? rtrim(mb_substr($cut, 0, $space)) : $cut;
    }

    private function summarize(string $value, int $max): string
    {
        $value = trim($value);

        if (mb_strlen($value) <= $max) {
            return $value;
        }

        $cut = mb_substr($value, 0, $max);

        if (preg_match('/^(.+[.!?؟…])(?:\s|$)/us', $cut, $m)) {
            return trim($m[1]);
        }

        return $this->limit($cut, $max);
    }
}
