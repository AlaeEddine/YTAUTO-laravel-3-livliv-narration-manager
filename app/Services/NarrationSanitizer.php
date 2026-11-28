<?php

namespace App\Services;

/**
 * Last line of defence against reference-text contamination.
 *
 * F5-TTS can recite the tail of its reference when the reference is too long
 * or when a fixed batch duration is forced. The engines are already fixed at
 * the source (short clean reference, no forced duration), but this pass also
 * removes a reference sentence if it somehow made it into the script from L2
 * or from an older job. It is applied to both languages: Realistic-Air has a
 * French reference too.
 */
class NarrationSanitizer
{
    /** @return array{text:string,removed:list<string>} */
    public function clean(string $text, string $language): array
    {
        $removed = [];
        $arabic = str_starts_with(strtolower($language), 'ar');

        // The exact phrase that used to leak from the old 21 s AR sample.
        $afterArPattern = preg_replace(
            '/\s*خذ\s*وقتك\s*[،,؛]?\s*فأنا\s*بجانبك\s*دائما\s*[.؟!]?\s*/u',
            ' ',
            $text
        ) ?? $text;
        $arPhraseRemoved = $afterArPattern !== $text;
        $text = $afterArPattern;

        foreach ($this->referenceSentences() as $sentence) {
            if (mb_strlen($sentence) < 24) {
                continue;
            }

            $quoted = preg_quote($sentence, '/');
            $cleaned = preg_replace('/\s*'.$quoted.'\s*[.?!]?\s*/iu', ' ', $text) ?? $text;

            if ($cleaned !== $text) {
                $removed[] = $sentence;
                $text = $cleaned;
            }
        }

        // L'écriture inclusive « Chargé(e) » fait prononcer les parenthèses par
        // les moteurs locaux. La forme masculine générique se lit correctement
        // et garde le sens de l'offre ; on retire uniquement le suffixe entre
        // parenthèses, jamais le mot lui-même.
        $inclusive = preg_replace('/(?<=\p{L})\s*\((?:e|es|E|ES)\)(?:s|S)?/u', '', $text) ?? $text;
        if ($inclusive !== $text) {
            $removed[] = 'écriture inclusive (e)';
            $text = $inclusive;
        }

        // Habibi MAR prononce mal les tokens latins/acronymes mélangés à l'arabe.
        // Normalisation TTS-only pour scripts AR : préserve le sens, évite les
        // coupures/artefacts sur HRBP, AXA, PDF, noms de ville/entreprise, etc.
        if ($arabic) {
            $normalized = $this->normalizeArabicLatinTokens($text);
            if ($normalized['text'] !== $text) {
                $removed = array_merge($removed, $normalized['removed']);
                $text = $normalized['text'];
            }
        }

        // Normalise spacing left by the removals without touching paragraphs.
        $text = preg_replace('/[ \t]{2,}/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        $text = trim($text);

        if ($arPhraseRemoved) {
            $removed[] = 'phrase de référence AR (خذ وقتك...)';
        }

        return ['text' => $text, 'removed' => array_values(array_unique($removed))];
    }

    /**
     * The transcript/subtitle pack reads `meta.sections`, not `text`. Cleaning
     * only `text` makes the audio say « Chargé » while the SRT still says
     * « Chargé(e) ». Every section goes through the same pass and the caller
     * persists the result, so audio and captions always share one script.
     *
     * @param  list<mixed>  $sections
     * @return array{sections:list<string>,removed:list<string>}
     */
    public function cleanSections(array $sections, string $language): array
    {
        $clean = [];
        $removed = [];

        foreach ($sections as $section) {
            if (! is_string($section)) {
                $clean[] = (string) $section;
                continue;
            }

            $result = $this->clean($section, $language);
            $clean[] = $result['text'];
            foreach ($result['removed'] as $item) {
                if (! in_array($item, $removed, true)) {
                    $removed[] = $item;
                }
            }
        }

        return ['sections' => $clean, 'removed' => $removed];
    }

    /** Display-safe clean: no AR latin transliteration, only ref/inclusive cleanup. */
    public function cleanForDisplay(string $text, string $language): array
    {
        // Reuse clean() but strip latin-normalization effects for AR display.
        $result = $this->clean($text, $language);
        if (! str_starts_with(strtolower($language), 'ar')) {
            return $result;
        }
        // clean() already normalized AR for TTS; for display, re-run without latin normalization by temporarily bypassing.
        return $this->cleanWithoutLatinNormalization($text, $language);
    }

    /** @param list<mixed> $sections @return array{sections:list<string>,removed:list<string>} */
    public function cleanSectionsForDisplay(array $sections, string $language): array
    {
        $clean = []; $removed = [];
        foreach ($sections as $section) {
            if (! is_string($section)) { $clean[] = (string) $section; continue; }
            $result = $this->cleanForDisplay($section, $language);
            $clean[] = $result['text'];
            foreach ($result['removed'] as $item) {
                if (! in_array($item, $removed, true)) { $removed[] = $item; }
            }
        }
        return ['sections' => $clean, 'removed' => $removed];
    }

    /** @return array{text:string,removed:list<string>} */
    private function cleanWithoutLatinNormalization(string $text, string $language): array
    {
        $removed = [];
        $afterArPattern = preg_replace('/\s*خذ\s*وقتك\s*[،,؛]?\s*فأنا\s*بجانبك\s*دائما\s*[.؟!]?\s*/u', ' ', $text) ?? $text;
        $arPhraseRemoved = $afterArPattern !== $text;
        $text = $afterArPattern;
        foreach ($this->referenceSentences() as $sentence) {
            if (mb_strlen($sentence) < 24) { continue; }
            $quoted = preg_quote($sentence, '/');
            $cleaned = preg_replace('/\s*'.$quoted.'\s*[.?!]?\s*/iu', ' ', $text) ?? $text;
            if ($cleaned !== $text) { $removed[] = $sentence; $text = $cleaned; }
        }
        $inclusive = preg_replace('/(?<=\p{L})\s*\((?:e|es|E|ES)\)(?:s|S)?/u', '', $text) ?? $text;
        if ($inclusive !== $text) { $removed[] = 'écriture inclusive (e)'; $text = $inclusive; }
        $text = preg_replace('/[ 	]{2,}/u', ' ', $text) ?? $text;
        $text = preg_replace('/
{3,}/u', "

", $text) ?? $text;
        $text = trim($text);
        if ($arPhraseRemoved) { $removed[] = 'phrase de référence AR (خذ وقتك...)'; }
        return ['text' => $text, 'removed' => array_values(array_unique($removed))];
    }

    /** @return list<string> */
    private function referenceSentences(): array
    {
        $dir = rtrim((string) config('tts.habibi.voices_dir', ''), '\\/');

        if ($dir === '') {
            return [];
        }

        $sentences = [];

        foreach (glob($dir.DIRECTORY_SEPARATOR.'*.txt') ?: [] as $file) {
            $body = (string) file_get_contents($file);
            $body = preg_replace('/\s+/u', ' ', $body) ?? $body;

            foreach (preg_split('/[.!؟?]+/u', $body) ?: [] as $sentence) {
                $sentence = trim($sentence);

                if ($sentence !== '') {
                    $sentences[] = $sentence;
                }
            }
        }

        return array_values(array_unique($sentences));
    }

    /**
     * Normalize Latin tokens for Arabic/Habibi TTS only.
     * @return array{text:string,removed:list<string>}
     */
    private function normalizeArabicLatinTokens(string $text): array
    {
        $removed = [];
        $map = [
            'HRBP' => 'إتش آر بي بي',
            'HR' => 'الموارد البشرية',
            'AXA' => 'أكسا',
            'PDF' => 'بي دي إف',
            'STAR' => 'ستار',
            'KPI' => 'كي بي آي',
            'KPIS' => 'كي بي آي',
            'CV' => 'سي في',
            'RH' => 'الموارد البشرية',
            'IT' => 'آي تي',
            'CEO' => 'سي إي أو',
            'SIDI IFNI' => 'سيدي إفني',
            'NADOR' => 'الناظور',
            'Fès' => 'فاس', 'FES' => 'فاس', 'Fes' => 'فاس',
            'Casablanca' => 'الدار البيضاء', 'CASABLANCA' => 'الدار البيضاء',
            'Tanger' => 'طنجة', 'Tangier' => 'طنجة',
            'Rabat' => 'الرباط', 'Kenitra' => 'القنيطرة', 'Kénitra' => 'القنيطرة',
            'Marrakech' => 'مراكش', 'Agadir' => 'أكادير', 'Oujda' => 'وجدة',
            'Tetouan' => 'تطوان', 'Tétouan' => 'تطوان', 'Mohammedia' => 'المحمدية',
            'Khenifra' => 'خنيفرة', 'Khénifra' => 'خنيفرة',
            'Midis Group' => 'ميديس غروب', 'Foundever' => 'فاونديفر',
            'Capgemini' => 'كابجيميني', 'Teleperformance' => 'تيليبيرفورمانس',
            'Renault Group' => 'مجموعة رونو', 'Renault' => 'رونو',
            'Maroc' => 'المغرب', 'Morocco' => 'المغرب',
            'Services' => 'سيرفيسز', 'Group' => 'غروب',
        ];

        uksort($map, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($map as $from => $to) {
            $flags = preg_match('/[A-Z]{2,}/', $from) ? 'u' : 'iu';
            $pattern = '/(?<!\pL)'.preg_quote($from, '/').'(?!\pL)/'.$flags;
            $replaced = preg_replace($pattern, $to, $text);
            if (is_string($replaced) && $replaced !== $text) {
                $removed[] = "latin:$from";
                $text = $replaced;
            }
        }

        // Acronym fallback: ABCD -> spelled Arabic letters.
        $text = preg_replace_callback('/(?<!\pL)([A-Z]{2,6})(?!\pL)/u', function ($m) use (&$removed) {
            $letters = ['A'=>'أ','B'=>'بي','C'=>'سي','D'=>'دي','E'=>'إي','F'=>'إف','G'=>'جي','H'=>'إتش','I'=>'آي','J'=>'جاي','K'=>'كي','L'=>'إل','M'=>'إم','N'=>'إن','O'=>'أو','P'=>'بي','Q'=>'كيو','R'=>'آر','S'=>'إس','T'=>'تي','U'=>'يو','V'=>'في','W'=>'دبليو','X'=>'إكس','Y'=>'واي','Z'=>'زد'];
            $parts = [];
            foreach (str_split($m[1]) as $ch) { $parts[] = $letters[$ch] ?? $ch; }
            $removed[] = 'acronym:'.$m[1];
            return implode(' ', $parts);
        }, $text) ?? $text;

        // Remaining Latin words: rough transliteration for TTS intelligibility.
        $text = preg_replace_callback('/[A-Za-zÀ-ÿ][A-Za-zÀ-ÿ\'\-]{1,}/u', function ($m) use (&$removed) {
            $w = $m[0];
            $tr = $this->transliterateLatinToArabic($w);
            if ($tr === '' || $tr === $w) { return $w; }
            $removed[] = 'latinword:'.$w;
            return $tr;
        }, $text) ?? $text;

        return ['text' => $text, 'removed' => array_values(array_unique($removed))];
    }

    private function transliterateLatinToArabic(string $word): string
    {
        $lower = mb_strtolower($word, 'UTF-8');
        $map = [
            'tion'=>'سيون','ch'=>'ش','kh'=>'خ','gh'=>'غ','ou'=>'و','oo'=>'و','ei'=>'اي','ai'=>'اي','ay'=>'اي',
            'ph'=>'ف','th'=>'ث','sh'=>'ش',
            'a'=>'ا','b'=>'ب','c'=>'ك','d'=>'د','e'=>'','é'=>'ي','è'=>'ي','ê'=>'ي','ë'=>'ي',
            'f'=>'ف','g'=>'غ','h'=>'ه','i'=>'ي','î'=>'ي','ï'=>'ي','j'=>'ج','k'=>'ك','l'=>'ل','m'=>'م','n'=>'ن','o'=>'و','ô'=>'و','p'=>'ب','q'=>'ق','r'=>'ر','s'=>'س','t'=>'ت','u'=>'و','ù'=>'و','û'=>'و','v'=>'ف','w'=>'و','x'=>'كس','y'=>'ي','z'=>'ز','à'=>'ا','â'=>'ا','ç'=>'س'
        ];
        $out = ''; $i = 0; $len = mb_strlen($lower, 'UTF-8');
        while ($i < $len) {
            $four = mb_substr($lower, $i, 4, 'UTF-8');
            $three = mb_substr($lower, $i, 3, 'UTF-8');
            $two = mb_substr($lower, $i, 2, 'UTF-8');
            if (mb_strlen($four,'UTF-8')===4 && isset($map[$four])) { $out .= $map[$four]; $i += 4; continue; }
            if (mb_strlen($three,'UTF-8')===3 && isset($map[$three])) { $out .= $map[$three]; $i += 3; continue; }
            if (mb_strlen($two,'UTF-8')===2 && isset($map[$two])) { $out .= $map[$two]; $i += 2; continue; }
            $ch = mb_substr($lower, $i, 1, 'UTF-8');
            $out .= $map[$ch] ?? $ch;
            $i++;
        }
        $out = preg_replace('/[^\p{Arabic}\pN\s\-]/u', '', $out) ?? $out;
        $out = preg_replace('/\s+/u', ' ', trim($out)) ?? trim($out);
        return $out;
    }
}
