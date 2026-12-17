<?php

namespace App\Support;

/**
 * Removes letters of the wrong script that AI models sometimes slip into Amharic text
 * (for example a Greek zeta inside an Amharic word: "የζን ቁጥሮች").
 * Math symbols (∈ ∉ ≤ ...), Latin terms and a standalone Greek letter used as a math symbol (π, θ) are kept.
 */
class AmharicClean
{
    public static function strip(string $text): string
    {
        // Only text that really contains Amharic is touched.
        if ($text === '' || !preg_match('/\p{Ethiopic}/u', $text)) {
            return $text;
        }
        $before = $text;
        // Scripts that never belong in a student answer: Cyrillic, CJK, Hangul, Arabic, Hebrew, Indic, Thai.
        $text = preg_replace('/[\p{Cyrillic}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Hebrew}\p{Devanagari}\p{Thai}]+/u', '', $text) ?? $text;
        // Greek letters glued to an Amharic letter are a model slip; Greek next to Latin/digits/spaces is math.
        $text = preg_replace('/(?<=\p{Ethiopic})\p{Greek}+|\p{Greek}+(?=\p{Ethiopic})/u', '', $text) ?? $text;

        // A removed word must not leave a double space behind.
        return $text === $before ? $text : (preg_replace('/ {2,}/', ' ', $text) ?? $text);
    }
}
