<?php

namespace App\Support;

/**
 * The app shows plain text/markdown, not LaTeX. Models still write "$x^2$", "\frac{1}{2}" or "x^2" now and then.
 * This turns the common cases into readable Unicode (x², ½, √9, ×, ≤) and leaves everything else (code blocks) alone.
 */
class MathText
{
    private const SUP = ['0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹', '+' => '⁺', '-' => '⁻', 'n' => 'ⁿ'];
    private const SUB = ['0' => '₀', '1' => '₁', '2' => '₂', '3' => '₃', '4' => '₄', '5' => '₅', '6' => '₆', '7' => '₇', '8' => '₈', '9' => '₉'];
    private const SYMBOLS = [
        '\\times' => '×', '\\div' => '÷', '\\cdot' => '·', '\\pm' => '±', '\\leq' => '≤', '\\le' => '≤', '\\geq' => '≥', '\\ge' => '≥',
        '\\neq' => '≠', '\\ne' => '≠', '\\approx' => '≈', '\\infty' => '∞', '\\pi' => 'π', '\\theta' => 'θ', '\\alpha' => 'α', '\\beta' => 'β',
        '\\in' => '∈', '\\notin' => '∉', '\\cup' => '∪', '\\cap' => '∩', '\\subset' => '⊂', '\\subseteq' => '⊆', '\\emptyset' => '∅',
        '\\Rightarrow' => '⇒', '\\rightarrow' => '→', '\\to' => '→', '\\degree' => '°', '\\circ' => '°', '\\%' => '%', '\\ldots' => '…', '\\dots' => '…',
        '\\left' => '', '\\right' => '', '\\,' => ' ', '\\;' => ' ', '\\!' => '',
    ];

    public static function clean(string $text): string
    {
        if ($text === '' || !preg_match('/[\\\\$^_]/', $text)) {
            return $text;
        }
        // JSON answers (photo reading, quizzes, root finder) must stay valid: never touch them.
        if (preg_match('/^\s*[\[{]/', $text) || str_contains($text, '```json') || str_contains($text, '\\\\') || preg_match('/"\w+"\s*:/', $text)) {
            return $text;
        }
        // Fenced and inline code is never touched.
        $parts = preg_split('/(```.*?```|`[^`\n]*`)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = self::fix($part);
            }
        }

        return implode('', $parts);
    }

    private static function fix(string $t): string
    {
        // $...$ and $$...$$ wrappers (only when they hold math-looking text, so "$5 and $10" stays).
        $t = preg_replace_callback('/\$\$(.+?)\$\$|\$([^$\n]*[\\\\^_=+\-*\/<>][^$\n]*)\$/s', fn ($m) => $m[1] !== '' ? $m[1] : $m[2], $t) ?? $t;

        // \frac{a}{b}, \dfrac, \sqrt{x}, \text{..} (repeat for nesting)
        for ($i = 0; $i < 3; $i++) {
            $t = preg_replace_callback('/\\\\d?frac\{([^{}]*)\}\{([^{}]*)\}/', function ($m) {
                $half = ['1/2' => '½', '1/3' => '⅓', '2/3' => '⅔', '1/4' => '¼', '3/4' => '¾'];
                $key = trim($m[1]) . '/' . trim($m[2]);

                return $half[$key] ?? '(' . trim($m[1]) . ')/(' . trim($m[2]) . ')';
            }, $t) ?? $t;
            $t = preg_replace('/\\\\sqrt\{([^{}]*)\}/', '√($1)', $t) ?? $t;
            $t = preg_replace('/\\\\(?:text|mathrm|mathbf|textbf)\{([^{}]*)\}/', '$1', $t) ?? $t;
        }
        $t = preg_replace_callback('/\\\\([A-Za-z]+|[%,;!])/', function ($m) {
            return self::SYMBOLS['\\' . $m[1]] ?? $m[0];
        }, $t) ?? $t;
        $t = preg_replace('/√\(([0-9a-zA-Z]+)\)/', '√$1', $t) ?? $t;

        // x^2, x^{-1}, 10^{3}, x_1
        $t = preg_replace_callback('/(?<=[\w\)\]])\^(\{[^{}]*\}|[+\-]?\d+|n)/', fn ($m) => self::map(trim($m[1], '{}'), self::SUP, '^'), $t) ?? $t;
        $t = preg_replace_callback('/(?<=[A-Za-z\)])_(\{\d+\}|\d)/', fn ($m) => self::map(trim($m[1], '{}'), self::SUB, '_'), $t) ?? $t;

        return $t;
    }

    private static function map(string $chars, array $table, string $fallbackPrefix): string
    {
        $out = '';
        foreach (mb_str_split($chars) as $c) {
            if (!isset($table[$c])) {
                return $fallbackPrefix . '(' . $chars . ')';
            }
            $out .= $table[$c];
        }

        return $out;
    }
}
