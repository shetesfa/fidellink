<?php

namespace App\Support;

/** Last clean-up of an answer before it leaves the API: no [[SOURCE:n]] markers and no raw HTML tags. */
class AnswerTidy
{
    public static function tidy(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        // Page citations stay in the "pages" array; the marker text itself is never shown.
        $text = preg_replace('/[ \t]*\[\[SOURCE:\s*\d+\s*\]\][ \t]*/i', '', $text) ?? $text;

        // Code is left alone.
        $parts = preg_split('/(```.*?```|`[^`\n]*`)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $part = preg_replace('/<br\s*\/?>/i', "\n", $part) ?? $part;
                $part = preg_replace('/<(b|strong)>(.*?)<\/\1>/is', '**$2**', $part) ?? $part;
                $part = preg_replace('/<(i|em)>(.*?)<\/\1>/is', '*$2*', $part) ?? $part;
                $part = preg_replace('/<\/?(?:b|strong|i|em|u|p|span|div|font|sup|sub|small|big|mark)\b[^>]*>/i', '', $part) ?? $part;
                $parts[$i] = $part;
            }
        }
        $text = implode('', $parts);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}
