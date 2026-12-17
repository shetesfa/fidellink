<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Full-unit review.
 *
 * A student who says "I did not understand all of Unit 1 Maths" used to get an answer from about 2 pages.
 * Now the whole unit is located (first page of the unit up to the page before the next unit), cut into parts of
 * 6 pages, and each part is explained from ALL of its pages: ideas and formulas, the book's own examples step by
 * step, what to do with each exercise, common mistakes and a short self-check.
 *
 * Two endpoints keep every call short enough for a phone and the web host:
 *   POST /api/ai/textbook/unit/outline  no AI: where the unit is and its parts
 *   POST /api/ai/textbook/unit/part     AI: the review of one part (cached, so a repeat costs nothing)
 *
 * Needs: openDb(), printedPageFor() and $aiRouter from TextbookAiController.
 */
trait UnitReview
{
    private const UNIT_PART_PAGES = 6;      // pages explained in one AI call
    private const UNIT_MAX_PAGES  = 90;     // a "unit" longer than this is probably a wrong range
    private const UNIT_AM_NUMBERS = [
        'አንድ' => 1, 'ሁለት' => 2, 'ሦስት' => 3, 'ሶስት' => 3, 'አራት' => 4, 'አምስት' => 5, 'ስድስት' => 6,
        'ሰባት' => 7, 'ስምንት' => 8, 'ዘጠኝ' => 9, 'አሥር' => 10, 'አስር' => 10,
    ];

    // ─────────────────────────────────────────────────────────────────────────
    //  POST /api/ai/textbook/unit/outline
    // ─────────────────────────────────────────────────────────────────────────
    public function unitOutline(Request $request): JsonResponse
    {
        $data = $request->validate([
            'grade'    => 'required|integer|between:1,12',
            'subject'  => 'required|string|max:100',
            'unit'     => 'required|integer|between:1,40',
            'language' => 'nullable|in:am,en',
        ]);

        $unit = $this->unitLocate((int) $data['grade'], $data['subject'], (int) $data['unit']);
        if ($unit === null) {
            return response()->json([
                'success' => false,
                'message' => ($data['language'] ?? 'am') === 'en'
                    ? "I could not find Unit {$data['unit']} in the Grade {$data['grade']} {$data['subject']} book."
                    : "በ{$data['grade']}ኛ ክፍል {$data['subject']} መጽሐፍ ውስጥ ምዕራፍ {$data['unit']} አላገኘሁም።",
            ], 404);
        }

        return response()->json(['success' => true, 'data' => $this->unitOutlinePayload($unit)]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  POST /api/ai/textbook/unit/part
    // ─────────────────────────────────────────────────────────────────────────
    public function unitPart(Request $request): JsonResponse
    {
        set_time_limit(180);

        $data = $request->validate([
            'grade'    => 'required|integer|between:1,12',
            'subject'  => 'required|string|max:100',
            'unit'     => 'required|integer|between:1,40',
            'part'     => 'required|integer|between:1,40',
            'language' => 'nullable|in:am,en',
        ]);
        $language = $data['language'] ?? 'am';

        $unit = $this->unitLocate((int) $data['grade'], $data['subject'], (int) $data['unit']);
        if ($unit === null) {
            return response()->json(['success' => false, 'message' => 'Unit not found.'], 404);
        }
        $parts = $this->unitParts($unit);
        $index = (int) $data['part'] - 1;
        if (!isset($parts[$index])) {
            return response()->json(['success' => false, 'message' => 'This unit has no such part.'], 404);
        }
        $part = $parts[$index];

        $cacheKey = sprintf('unitpart:v1:%d:%s:%d:%d:%s', $unit['grade'], md5($unit['subject']), $unit['unit'], $part['part'], $language);
        $review = Cache::get($cacheKey);
        $cached = $review !== null;

        if ($review === null) {
            $review = $this->unitAskReview($unit, $part, count($parts), $language, $request->user()?->id);
            if ($review === null) {
                return response()->json([
                    'success' => false,
                    'message' => $language === 'en'
                        ? 'The AI is busy right now. Please try this part again in a minute.'
                        : 'AI አሁን ተጠምዷል። እባክህ ከአንድ ደቂቃ በኋላ ይህን ክፍል እንደገና ሞክር።',
                ], 503);
            }
            Cache::put($cacheKey, $review, now()->addDays(14));
        }

        return response()->json([
            'success' => true,
            'data' => [
                'unit'        => $unit['unit'],
                'part'        => $part['part'],
                'total_parts' => count($parts),
                'has_next'    => isset($parts[$index + 1]),
                'pages'       => $part['pages'],
                'examples'    => $part['examples'],
                'exercises'   => $part['exercises'],
                'review'      => $review,
                'cached'      => $cached,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Used by query(): "explain the whole of unit 1" → offer the full review.
    // ─────────────────────────────────────────────────────────────────────────

    /** The unit number when the student asks about a whole unit, else null (exercise/example/page asks stay as they were). */
    private function unitRequestedNumber(string $question): ?int
    {
        if (preg_match('/\b(?:exercise|example|activity|page|problem)\b|ልምምድ|ምሳሌ|ገጽ/iu', $question)) {
            return null;
        }
        if (preg_match('/\b(?:unit|chapter)\s*#?\s*(\d{1,2})\b/i', $question, $m)
            || preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:unit|chapter)\b/i', $question, $m)
            || preg_match('/ምዕራፍ\s*(\d{1,2})(?!\d)/u', $question, $m)) {
            return (int) $m[1];
        }
        $words = implode('|', array_keys(self::UNIT_AM_NUMBERS));
        if (preg_match('/ምዕራፍ\s*(' . $words . ')/u', $question, $m)) {
            return self::UNIT_AM_NUMBERS[$m[1]];
        }

        return null;
    }

    /** A chat answer that introduces the full review (no AI call), or null when this is not a whole-unit ask. */
    private function unitReviewIntro(string $question, array $grades, array $subjects, string $language): ?JsonResponse
    {
        $unitNumber = $this->unitRequestedNumber($question);
        if ($unitNumber === null || empty($grades)) {
            return null;
        }
        $grade = (int) $grades[0];
        $subject = trim((string) ($subjects[0] ?? ''));
        if ($subject === '') {
            $subject = $this->inferSubjectFromQuestion($question, [$grade]);
        }
        if ($subject === '') {
            $msg = $language === 'am'
                ? "የትኛው የትምህርት ዓይነት **ምዕራፍ {$unitNumber}** እንደሆነ ንገረኝ። ከላይ የትምህርት ዓይነቱን (ለምሳሌ Mathematics) መርጠህ እንደገና ላክ።"
                : "Which subject is **Unit {$unitNumber}**? Please choose the subject at the top (for example Mathematics) and send it again.";

            return response()->json(['success' => true, 'response' => $msg, 'provider' => 'ፊደልሊንክ AI', 'pages' => [], 'grades' => $grades, 'suggested_actions' => []]);
        }

        $unit = $this->unitLocate($grade, $subject, $unitNumber);
        if ($unit === null) {
            return null; // not found with the safe method: let the normal search answer instead
        }
        $payload = $this->unitOutlinePayload($unit);

        $lines = [];
        foreach ($payload['parts'] as $p) {
            $extra = [];
            if (!empty($p['examples'])) $extra[] = ($language === 'am' ? 'ምሳሌ ' : 'Example ') . implode(', ', $p['examples']);
            if (!empty($p['exercises'])) $extra[] = ($language === 'am' ? 'ልምምድ ' : 'Exercise ') . implode(', ', $p['exercises']);
            $lines[] = "{$p['part']}. " . ($language === 'am' ? 'ገጽ ' : 'Pages ') . "{$p['pages']['from_label']}–{$p['pages']['to_label']}"
                . ($extra ? ' — ' . implode(' · ', $extra) : '');
        }
        $partsText = implode("\n", $lines);

        $msg = $language === 'am'
            ? "📘 **{$grade}ኛ ክፍል {$unit['subject']} — ምዕራፍ {$unitNumber} ሙሉ ክለሳ**\n\n"
              . "ምዕራፉ ከገጽ **{$payload['pages']['from_label']}** እስከ **{$payload['pages']['to_label']}** ነው ({$payload['page_count']} ገጾች)። ሁሉንም ገጾች አንብቤ በ{$payload['total_parts']} ክፍል አብራራለሁ፦ ዋና ሃሳቦች፣ የመጽሐፉ ምሳሌዎች ደረጃ በደረጃ፣ ልምምዶችን እንዴት እንደምትሠራ፣ የተለመዱ ስህተቶች፣ እና ራስህን የምትፈትሽባቸው ጥያቄዎች።\n\n{$partsText}\n\n👇 **ክለሳውን ጀምር** ን ተጫን።"
            : "📘 **Grade {$grade} {$unit['subject']} — Unit {$unitNumber} full review**\n\n"
              . "The unit runs from page **{$payload['pages']['from_label']}** to **{$payload['pages']['to_label']}** ({$payload['page_count']} pages). I will read every page and explain it in {$payload['total_parts']} parts: the main ideas, the book's examples step by step, how to work each exercise, common mistakes and a short self-check.\n\n{$partsText}\n\n👇 Tap **Start the review**.";

        return response()->json([
            'success'           => true,
            'response'          => $msg,
            'provider'          => 'ፊደልሊንክ AI',
            'pages'             => [],
            'grades'            => $grades,
            'suggested_actions' => [],
            'unit_review'       => ['grade' => $grade, 'subject' => $unit['subject'], 'unit' => $unitNumber, 'total_parts' => $payload['total_parts']],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Finding the unit
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Where Unit N starts and ends in one book.
     * A unit starts on the first teaching page whose TOP shows "Unit N" / "Chapter N" / "ምዕራፍ N"; a mention of
     * "Unit 3" in the middle of another unit's text does not count. Units are accepted in rising order only.
     * It ends on the page before the next unit starts (or at the end of the book, at most UNIT_MAX_PAGES).
     */
    private function unitLocate(int $grade, string $subject, int $unit): ?array
    {
        $db = $this->openDb();
        if (!$db) {
            return null;
        }

        $stmt = $db->prepare('SELECT subject FROM textbook_pages WHERE grade = ? AND subject LIKE ? GROUP BY subject ORDER BY (subject = ?) DESC, COUNT(*) DESC LIMIT 1');
        $stmt->execute([$grade, '%' . $subject . '%', $subject]);
        $book = $stmt->fetchColumn();
        if (!$book) {
            return null;
        }

        $stmt = $db->prepare('SELECT page_number, SUBSTR(content, 1, 400) AS head FROM textbook_pages WHERE grade = ? AND subject = ? AND page_number > 8 ORDER BY page_number');
        $stmt->execute([$grade, $book]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }

        $starts = [];   // unit number => first page
        $titles = [];   // unit number => title line
        $last = 0;
        foreach ($rows as $row) {
            $n = $this->unitNumberAtTop((string) $row['head'], $title);
            if ($n !== null && $n > $last && !isset($starts[$n]) && $n <= $last + 3) {
                $starts[$n] = (int) $row['page_number'];
                $titles[$n] = $title;
                $last = $n;
            }
        }
        if (!isset($starts[$unit])) {
            return null;
        }

        $first = $starts[$unit];
        $lastBookPage = (int) end($rows)['page_number'];
        $next = null;
        foreach ($starts as $n => $page) {
            if ($n > $unit) { $next = $page; break; }
        }
        $end = $next !== null ? $next - 1 : $lastBookPage;
        $capped = false;
        if ($end - $first + 1 > self::UNIT_MAX_PAGES) {
            $end = $first + self::UNIT_MAX_PAGES - 1;
            $capped = true;
        }

        return ['grade' => $grade, 'subject' => $book, 'unit' => $unit, 'first' => $first, 'last' => $end, 'title' => $titles[$unit] ?? '', 'capped' => $capped];
    }

    /** The unit number if the TOP of a page announces a unit ("UNIT 3", "Chapter 3", "ምዕራፍ ሦስት"). */
    private function unitNumberAtTop(string $head, ?string &$title = null): ?int
    {
        $title = null;
        $words = implode('|', array_keys(self::UNIT_AM_NUMBERS));
        $top = mb_substr($head, 0, 300);
        if (preg_match('/(?:^|\n)[\s\W_]{0,6}((?:UNIT|Unit|CHAPTER|Chapter|ምዕራፍ)\s*(\d{1,2}|' . $words . ')\b[^\n]{0,80})/u', $top, $m)) {
            $title = trim(preg_replace('/\s+/u', ' ', $m[1]));

            return ctype_digit($m[2]) ? (int) $m[2] : (self::UNIT_AM_NUMBERS[$m[2]] ?? null);
        }

        return null;
    }

    /** The unit cut into parts of UNIT_PART_PAGES pages, with the examples and exercises found on each. */
    private function unitParts(array $unit): array
    {
        $pages = $this->unitPages($unit);
        $parts = [];
        foreach (array_chunk($pages, self::UNIT_PART_PAGES) as $i => $chunk) {
            $examples = [];
            $exercises = [];
            foreach ($chunk as $p) {
                if (preg_match_all('/\b(?:Worked\s+)?Example\s+(\d+(?:\.\d+)?)/i', $p['content'], $m)) $examples = array_merge($examples, $m[1]);
                if (preg_match_all('/\b(?:Review\s+)?Exercise\s+(\d+(?:\.\d+)?)/i', $p['content'], $m)) $exercises = array_merge($exercises, $m[1]);
            }
            $first = $chunk[0];
            $lastPage = end($chunk);
            $parts[] = [
                'part'      => $i + 1,
                'pages'     => [
                    'from' => $first['page_number'], 'to' => $lastPage['page_number'],
                    'from_label' => $first['printed'] ?? $first['page_number'], 'to_label' => $lastPage['printed'] ?? $lastPage['page_number'],
                ],
                'examples'  => array_values(array_unique($examples)),
                'exercises' => array_values(array_unique($exercises)),
                'chunk'     => $chunk,
            ];
        }

        return $parts;
    }

    private function unitPages(array $unit): array
    {
        $db = $this->openDb();
        if (!$db) {
            return [];
        }
        $stmt = $db->prepare('SELECT grade, subject, page_number, content, image_path FROM textbook_pages WHERE grade = ? AND subject = ? AND page_number BETWEEN ? AND ? ORDER BY page_number');
        $stmt->execute([$unit['grade'], $unit['subject'], $unit['first'], $unit['last']]);
        $pages = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($pages as &$p) {
            $p['content'] = (string) $p['content'];
            $p['printed'] = $this->printedPageFor($p, $p['content']);
        }
        unset($p);

        return $pages;
    }

    private function unitOutlinePayload(array $unit): array
    {
        $parts = $this->unitParts($unit);
        $firstLabel = $parts[0]['pages']['from_label'] ?? $unit['first'];
        $lastLabel = end($parts)['pages']['to_label'] ?? $unit['last'];

        return [
            'grade'       => $unit['grade'],
            'subject'     => $unit['subject'],
            'unit'        => $unit['unit'],
            'title'       => $unit['title'],
            'capped'      => $unit['capped'],
            'page_count'  => $unit['last'] - $unit['first'] + 1,
            'pages'       => ['from' => $unit['first'], 'to' => $unit['last'], 'from_label' => $firstLabel, 'to_label' => $lastLabel],
            'total_parts' => count($parts),
            'parts'       => array_map(fn ($p) => [
                'part' => $p['part'], 'pages' => $p['pages'], 'examples' => $p['examples'], 'exercises' => $p['exercises'],
            ], $parts),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  The AI review of one part
    // ─────────────────────────────────────────────────────────────────────────

    private function unitAskReview(array $unit, array $part, int $totalParts, string $language, ?int $userId): ?string
    {
        $text = '';
        foreach ($part['chunk'] as $p) {
            $label = $p['printed'] !== null ? "book page {$p['printed']}" : "scan page {$p['page_number']}";
            $text .= "\n===== PAGE ({$label}) =====\n" . mb_substr($p['content'], 0, 9000) . "\n";
        }

        $lang = $language === 'am'
            ? 'Write in clear, simple Ethiopian Amharic that a student can follow. Keep technical terms and symbols in English. Use only Ethiopic and Latin letters plus normal math/science symbols.'
            : 'Write in clear, simple English.';
        $examples = $part['examples'] ? 'Examples found here: ' . implode(', ', $part['examples']) . '.' : 'No numbered examples were detected on these pages.';
        $exercises = $part['exercises'] ? 'Exercises found here: ' . implode(', ', $part['exercises']) . '.' : 'No numbered exercises were detected on these pages.';

        $prompt = "You are a patient teacher helping a Grade {$unit['grade']} {$unit['subject']} student in Ethiopia who did not understand Unit {$unit['unit']}.\n"
            . "You are reviewing PART {$part['part']} of {$totalParts} of the unit. The FULL text of every page of this part is below. {$examples} {$exercises}\n"
            . "{$lang}\n\n"
            . "RULES\n"
            . "- Use ONLY what the pages below say. Do not add topics from outside these pages. If the page text looks garbled (scan errors), say that plainly for that spot instead of guessing.\n"
            . "- Say which book page each idea comes from, using the page labels shown (for example 'page 14').\n"
            . "- Write the review in exactly these sections, with these markdown headings:\n"
            . "## 1. Big picture\n2-3 sentences: what this part teaches and why it matters.\n"
            . "## 2. Main ideas\nEvery definition, rule and formula on these pages, each explained in simple words with a tiny everyday or numeric illustration.\n"
            . "## 3. The book's examples, step by step\nWalk through EVERY example of these pages: state it, then solve it one small step at a time, saying why each step is done. If a page has no example, make one short example that uses only the ideas of these pages and label it 'extra example'.\n"
            . "## 4. Exercises: how to work them\nFor each exercise listed above: what skill it trains, the first move, and one worked solution for its first question. Leave the other questions for the student, with a hint for each kind. Do not write a long answer list.\n"
            . "## 5. Common mistakes\n2-4 mistakes students make with these ideas and how to avoid each.\n"
            . "## 6. Check yourself\n3 short questions on this part. Put their answers at the very end under the line '**Answers (try first!)**'.\n"
            . "- Finish every section; do not stop mid-sentence.\n\n"
            . "TEXTBOOK PAGES OF THIS PART:\n{$text}";

        $started = microtime(true);
        $review = null;
        for ($try = 0; $try < 2; $try++) {
            $result = $this->aiRouter->ask($prompt, [
                'language' => $language, 'skip_ollama' => true, 'first_timeout' => 55, 'user_id' => $userId,
            ]);
            if (empty($result['success'])) {
                continue;
            }
            $candidate = trim((string) $result['response']);
            // A review that stopped early (no "Check yourself" section) is not a finished review.
            if (mb_strlen($candidate) > 400 && preg_match('/##\s*6\b/u', $candidate)) {
                $review = $candidate;
                break;
            }
            $review = $review ?? $candidate;
        }
        Log::warning('UnitReview part seconds: ' . round(microtime(true) - $started, 1) . " (unit {$unit['unit']}, part {$part['part']})");

        return $review !== null && mb_strlen($review) > 200 ? (string) preg_replace($this->unitStrayLetters(), '', $review) : null;
    }

    private function unitStrayLetters(): string
    {
        return '/[^\p{Latin}\p{Ethiopic}\p{Greek}\p{Common}\p{Inherited}]+|\x{FFFD}+/u';
    }
}
