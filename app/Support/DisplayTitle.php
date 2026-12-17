<?php

namespace App\Support;

/**
 * Titles from L2/YouTube carry emoji and hashtags for the platform, not for
 * the video frame or the thumbnail. Strip them at display time and cut long
 * titles on a word boundary so no scene shows half a word.
 *
 * Arabic diacritics (tashkeel/harakat) are stripped too: L2 vocalises its
 * title for the narration voice only — a scene, a thumbnail or any display
 * surface must never show the harakat.
 */
class DisplayTitle
{
    public static function clean(string $title): string
    {
        $text = html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~https?://\S+~u', ' ', $text) ?? $text;
        $text = preg_replace('~#[\p{L}\p{N}_-]+~u', ' ', $text) ?? $text;
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{231A}-\x{231B}\x{23E9}-\x{23FA}\x{FE0F}\x{200D}]/u', ' ', $text) ?? $text;
        // Harakat / tashkeel / coranic marks: display titles are bare Arabic.
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;

        // Defensive: mixed Arabic-prefix+Latin city artifacts must never reach
        // thumbnails/scene titles. A thumbnail must not announce the city (the
        // viewer has to click), so cities are removed, never translated.
        // Earlier versions replaced « Casablanca » with « الدار البيضاء »,
        // which is why the city stayed visible on the cover.
        $text = preg_replace('/ب?كَ?ا?س?\s*ablanca/iu', ' ', $text) ?? $text;

        $latinPlaces = [
            'casablanca', 'dar bouazza', 'rabat', 'marrakech', 'marrakesh', 'tanger', 'tangier',
            'agadir', 'meknes', 'meknès', 'oujda', 'kenitra', 'kénitra', 'tetouan', 'tétouan',
            'fes', 'fès', 'sale', 'salé', 'nador', 'safi', 'el jadida', 'temara', 'témara',
            'berrechid', 'settat', 'mohammedia', 'khenifra', 'khénifra', 'beni mellal',
            'béni mellal', 'essaouira', 'errachidia', 'ouarzazate', 'laayoune', 'laâyoune',
            'dakhla', 'guelmim', 'khouribga', 'taza', 'berkane', 'sidi kacem', 'sidi slimane',
            'sidi ifni', 'taounate', 'khemisset', 'khémisset', 'fnideq', 'martil', 'asilah',
            'larache', 'chefchaouen', 'azrou', 'ifrane', 'sidi bennour', 'azemmour', 'zaio',
            'oued zem', 'nouaceur', 'bouarfa', 'midelt', 'jerada', 'figuig', 'sidi maarouf',
            'sidi marouf',
        ];

        usort($latinPlaces, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($latinPlaces as $place) {
            $quoted = preg_quote($place, '~');
            $text = preg_replace(
                '~(?<![\p{L}])(?:à|a|de|du|des|sur|vers|près\s+de|près\s+d[\'’])?\s*'.$quoted.'(?![\p{L}])~iu',
                ' ',
                $text
            ) ?? $text;
        }

        $arabicPlaces = [
            'الدار البيضاء', 'الرباط', 'مراكش', 'طنجة', 'تانجر', 'أكادير', 'مكناس', 'وجدة',
            'القنيطرة', 'تطوان', 'فاس', 'سلا', 'الناظور', 'آسفي', 'الجديدة', 'تمارة', 'برشيد',
            'سطات', 'المحمدية', 'خنيفرا', 'بني ملال', 'الصويرة', 'الرشيدية', 'ورزازات', 'العيون',
            'الداخلة', 'كلميم', 'خريبكة', 'تازة', 'بركان', 'تاونات', 'الخميسات', 'الفنيدق',
            'مرتيل', 'أصيلة', 'العرائش', 'شفشاون', 'أزرو', 'إفران', 'سيدي قاسم', 'سيدي سليمان',
            'سيدي إفني', 'وادي زم', 'سيدي معروف',
        ];

        usort($arabicPlaces, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($arabicPlaces as $place) {
            $quoted = preg_quote($place, '~');
            $text = preg_replace(
                '~(?<![\p{Arabic}])(?:و|ف)?(?:في|ب|من|إلى|على)?\s*'.$quoted.'(?![\p{Arabic}])~u',
                ' ',
                $text
            ) ?? $text;
        }

        // Fragment de CTA coupé (« … sans délai ! Perdez ») : jamais sur une
        // miniature, même si un ancien titre en base le contient encore.
        $text = preg_replace('/\s*(?:ne\s+)?perd(?:ez|s|re)?\b.*$/iu', '', $text) ?? $text;
        $text = preg_replace('/\s*(?:n[\'’])?oubliez\b.*$/iu', '', $text) ?? $text;
        $text = preg_replace('/\s*(?:ne\s+)?ratez\b.*$/iu', '', $text) ?? $text;
        $text = preg_replace('/\s*(?:ne\s+)?manquez\b.*$/iu', '', $text) ?? $text;

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = preg_replace('~[\s\-–—•|,;:]+$~u', '', trim($text)) ?? $text;

        return trim($text);
    }

    public static function clamp(string $title, int $maxChars): string
    {
        if (mb_strlen($title) <= $maxChars) {
            return $title;
        }

        $cut = mb_substr($title, 0, $maxChars);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false && $space >= (int) ($maxChars * 0.55)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t\n\r\0\x0B.,;:-–—").'…';
    }
}
