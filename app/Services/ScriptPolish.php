<?php

namespace App\Services;

/**
 * Deterministic editorial guard rails for new narrations:
 * - the video always opens with the greeting "Salam alaykoum" / السلام عليكم;
 * - it always closes with the subscribe + share call to action.
 *
 * The script writer (L2) already asks for them; this pass guarantees the
 * result even when the model forgets or shortens them. It never removes or
 * rewrites existing facts.
 */
class ScriptPolish
{
    public function apply(string $text, array $sections, string $language): array
    {
        $arabic = str_starts_with(strtolower($language), 'ar');

        $clean = [];
        foreach ($sections as $section) {
            if (is_string($section) && trim($section) !== '') {
                $clean[] = trim($section);
            }
        }

        if ($clean === []) {
            $clean[] = trim($text);
        }

        $clean = array_values(array_filter($clean, static fn (string $s): bool => $s !== ''));

        if ($clean === []) {
            return ['text' => '', 'sections' => [], 'changed' => false];
        }

        $salutation = $arabic ? 'السلام عليكم' : 'Salam alaykoum';
        $cta = $arabic
            ? 'لا تنس الاشتراك ليصلك جديد العروض، وشارك الفيديو لتساعد الآخرين على إيجاد العمل.'
            : "N'oublie pas de t'abonner pour recevoir les dernières offres et partage pour aider les autres à trouver les emplois.";

        $changed = false;

        if ($arabic) {
            $first = $clean[0];

            if (mb_stripos($first, 'السلام عليكم') === false) {
                $first = preg_replace('/^\s*سلام\s*[،,!.؟]?\s*/u', 'السلام عليكم، ', $first, 1) ?? $first;

                if (mb_stripos($first, 'السلام عليكم') === false) {
                    $first = $salutation.'، '.$first;
                }

                $clean[0] = $first;
                $changed = true;
            }
        } else {
            $first = $clean[0];

            if (mb_stripos($first, 'salam alaykoum') === false) {
                if (preg_match('/^\s*salam\s*[,!.]?\s*/iu', $first)) {
                    $clean[0] = preg_replace('/^\s*salam\s*[,!.]?\s*/iu', 'Salam alaykoum, ', $first, 1) ?? $first;
                } else {
                    $clean[0] = 'Salam alaykoum ! '.$first;
                }

                $changed = true;
            }
        }

        $joined = implode(' ', $clean);
        $hasCta = $arabic
            ? (mb_stripos($joined, 'اشترك') !== false || mb_stripos($joined, 'اشتراك') !== false)
            : (mb_stripos($joined, 'abonn') !== false);

        if (! $hasCta) {
            $last = count($clean) - 1;
            $clean[$last] = rtrim($clean[$last]).' '.$cta;
            $changed = true;
        }

        return [
            'text' => implode("\n\n", $clean),
            'sections' => $clean,
            'changed' => $changed,
        ];
    }
}
