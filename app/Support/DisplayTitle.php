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
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]/u', ' ', $text) ?? $text;
        // Harakat / tashkeel / coranic marks: display titles are bare Arabic.
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;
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
