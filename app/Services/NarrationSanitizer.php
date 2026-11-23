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
        $original = $text;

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
            $cleaned = preg_replace('/\s*'.$quoted.'\s*[.؟!]?\s*/iu', ' ', $text) ?? $text;

            if ($cleaned !== $text) {
                $removed[] = $sentence;
                $text = $cleaned;
            }
        }

        // L'écriture inclusive « Chargé(e) » fait prononcer les parenthèses par
        // les moteurs locaux. La forme masculine générique se lit correctement
        // et garde le sens de l'offre ; on retire uniquement le suffixe entre
        // parenthèses, jamais le mot lui-même. On le consigne dans `removed`
        // pour que l'appelant persiste le texte épuré : les sous-titres et
        // l'audio doivent dire exactement la même chose.
        $inclusive = preg_replace('/(?<=\p{L})\s*\((?:e|es|E|ES)\)(?:s|S)?/u', '', $text) ?? $text;

        if ($inclusive !== $text) {
            $removed[] = 'écriture inclusive (e)';
            $text = $inclusive;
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

            foreach (preg_split('/[.!?؟؛]+/u', $body) ?: [] as $sentence) {
                $sentence = trim($sentence);

                if ($sentence !== '') {
                    $sentences[] = $sentence;
                }
            }
        }

        return array_values(array_unique($sentences));
    }
}
