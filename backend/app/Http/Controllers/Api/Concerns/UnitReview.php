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

    private const UNIT_MIN_PAGES = 3;

    private const UNIT_EN_NUMBERS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15,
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
        // A named page or a named example/exercise is an exact-page request:
        // it wins over the full-unit review (Tesfa's exact-page rule).
        if ($this->parsePageRequest($question) !== null || $this->parseItemRef($question) !== null) {
            return null;
        }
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

        // Every page is looked at (a unit can start on page 7), but table-of-contents pages are recognised and kept apart.
        $stmt = $db->prepare('SELECT page_number, SUBSTR(content, 1, 1500) AS head FROM textbook_pages WHERE grade = ? AND subject = ? ORDER BY page_number');
        $stmt->execute([$grade, $book]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }

        $cands = [];    // unit number => [[page, title], ...] every page whose top announces that unit
        $weak = [];     // unit number => [page, ...] heading-like mentions near a page top (fill only)
        $openers = [];  // pages with an Amharic unit-opener outcomes block ("ከምዕራፉ የሚጠበቅ ውጤት")
        $tocPages = [];
        foreach ($rows as $row) {
            $head = (string) $row['head'];
            $page = (int) $row['page_number'];
            // Some contents pages are one flowing line of text ("ማውጫ ገጽ ምዕራፍ አንድ ጓደኝነት 1 ምዕራፍ ሁለት … 14"),
            // which the line-based contents check cannot see; the flowing parse recognises them.
            $isToc = $this->unitLooksLikeContents($head)
                || ($page <= 12 && count($this->unitFlowingContents($head)) >= 3);
            if ($isToc) {
                $tocPages[] = $page;
                continue;
            }
            $n = $this->unitNumberAtTop($head, $title);
            if ($n !== null && $n >= 1 && $n <= 40) {
                $cands[$n][] = [$page, $title];
            }
            $hasOpener = $this->unitIsOpener($head);
            $wn = $this->unitWeakHeading($head, $hasOpener);
            if ($wn !== null) {
                $weak[$wn][] = $page;
            }
            if ($hasOpener) {
                $openers[] = $page;
            }
        }
        [$starts, $titles] = $this->unitPickStarts($cands);

        $lastBookPage = (int) end($rows)['page_number'];
        $starts = $this->unitApplyContents($db, (int) $grade, (string) $book, $starts, $tocPages, $lastBookPage);
        $starts = $this->unitFillFromOpeners($starts, $openers, $weak);
        $starts = $this->unitFillFromWeak($starts, $weak, $lastBookPage);

        if (!isset($starts[$unit])) {
            return null;
        }

        $first = $starts[$unit];
        $next = null;
        foreach ($starts as $n => $page) {
            if ($n > $unit && $page > $first) { $next = $page; break; }
        }
        $end = $next !== null ? $next - 1 : $lastBookPage;
        $capped = false;
        if ($end - $first + 1 > self::UNIT_MAX_PAGES) {
            $end = $first + self::UNIT_MAX_PAGES - 1;
            $capped = true;
        }

        return ['grade' => $grade, 'subject' => $book, 'unit' => $unit, 'first' => $first, 'last' => $end, 'title' => $titles[$unit] ?? '', 'capped' => $capped];
    }

    /**
     * One start page per unit: rising order, and a unit must not be squeezed into fewer than UNIT_MIN_PAGES pages
     * by the next unit's first candidate (that is a contents page listing "UNIT 1", "UNIT 2" one after the other,
     * not the real opener pages).
     */
    private function unitPickStarts(array $cands): array
    {
        ksort($cands);
        $nums = array_keys($cands);
        $starts = [];
        $titles = [];
        $prev = 0;
        $lastN = 0;
        foreach ($nums as $n) {
            if ($n > $lastN + 3) {
                continue;
            }
            foreach ($cands[$n] as [$page, $title]) {
                if ($page <= $prev) {
                    continue;
                }
                $squeezed = false;
                foreach ($nums as $m) {
                    if ($m <= $n) { continue; }
                    $nextPage = null;
                    foreach ($cands[$m] as [$pm]) {
                        if ($pm > $page) { $nextPage = $pm; break; }
                    }
                    if ($nextPage !== null) {
                        $squeezed = $nextPage - $page < self::UNIT_MIN_PAGES;
                        break;
                    }
                }
                if ($squeezed) {
                    continue;
                }
                $starts[$n] = $page;
                $titles[$n] = $title;
                $prev = $page;
                $lastN = $n;
                break;
            }
        }

        return [$starts, $titles];
    }

    /**
     * Unit => printed page from the text of a contents page. The page number may sit on the unit line
     * ("ምዕራፍ አንድ ጓደኝነት ..... 1") or alone on the next line.
     *
     * @return array<int,int>
     */
    private function unitContentsEntries(string $content, string $num): array
    {
        $out = [];
        if (!preg_match_all('/(?:^|\n)[\s\W\d_]{0,8}(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእ]ራፍ)\s*(' . $num . ')\b([^\n]*)(?=(?:\n([^\n]*))?(?:\n([^\n]*))?)/u', $content, $all, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($all as $m) {
            $n = $this->unitNumberFromToken($m[1]);
            if ($n === null || isset($out[$n])) {
                continue;
            }
            $page = null;
            if (preg_match('/(?<![\d.])(\d{1,3})[ \t]*$/u', rtrim($m[2]), $pm)) {
                $page = (int) $pm[1];
            } elseif (isset($m[3]) && preg_match('/^[\s.·…_-]*(\d{1,3})[\s.]*$/u', $m[3], $pm)) {
                $page = (int) $pm[1];
            } elseif (isset($m[4]) && isset($m[3]) && trim($m[3]) !== '' && !preg_match('/(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእ]ራፍ)/u', $m[3]) && preg_match('/^[\s.·…_-]*(\d{1,3})[\s.]*$/u', $m[4], $pm)) {
                $page = (int) $pm[1];
            }
            if ($page !== null && $page > 0) {
                $out[$n] = $page;
            }
        }

        return $out;
    }

    /** A unit number from digits, an Amharic word or an English word ("3", "ሦስት", "THREE"). */
    private function unitNumberFromToken(string $token): ?int
    {
        if (ctype_digit($token)) {
            return (int) $token;
        }

        return self::UNIT_AM_NUMBERS[$token] ?? self::UNIT_EN_NUMBERS[mb_strtolower($token)] ?? null;
    }

    private function unitNumberPattern(): string
    {
        return '\d{1,2}|(?i:' . implode('|', array_keys(self::UNIT_EN_NUMBERS)) . ')|' . implode('|', array_keys(self::UNIT_AM_NUMBERS));
    }

    /** The unit number if the TOP of a page announces a unit ("UNIT 3", "UNIT THREE", "Chapter 3", "ምዕራፍ ሦስት"). */
    private function unitNumberAtTop(string $head, ?string &$title = null): ?int
    {
        $title = null;
        $top = mb_substr($head, 0, 300);
        $num = $this->unitNumberPattern();
        if (preg_match('/(?:^|\n)[\s\W_]{0,6}((?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእ]ራፍ)\s*(' . $num . ')\b[^\n]{0,80})/u', $top, $m)) {
            $n = $this->unitNumberFromToken($m[2]);
            if ($n !== null) {
                $title = trim(preg_replace('/\s+/u', ' ', $m[1]));

                return $n;
            }
        }
        // A running title such as "Mathematics:Grade7 Chapter1 Unit Basic Concepts of Sets Learning Outcomes".
        if (preg_match('/(Chapter\s*(\d{1,2})\s+Unit\b[^\n]{0,80})/i', mb_substr($head, 0, 200), $m)) {
            $title = trim(preg_replace('/\s+/u', ' ', $m[1]));

            return (int) $m[2];
        }

        return null;
    }

    /** A page that lists several units (or whose unit line ends in a page number) is a table of contents, not a unit start. */
    private function unitLooksLikeContents(string $head): bool
    {
        $num = $this->unitNumberPattern();
        $found = [];
        if (preg_match_all('/(?:^|\n)[\s\W\d_]{0,8}(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእ]ራፍ)\s*(' . $num . ')\b/u', $head, $m)) {
            foreach ($m[1] as $token) {
                $n = $this->unitNumberFromToken($token);
                if ($n !== null) {
                    $found[$n] = true;
                }
            }
        }
        if (count($found) >= 2) {
            return true;
        }
        // A page of lines that end in page numbers ("1.1 Atoms ........ 3") is a contents page.
        if (preg_match_all('/^[^\n]{3,90}?(?:\.{2,}|\s)\d{1,3}[ \t]*$/mu', mb_substr($head, 0, 1500), $mm) >= 4) {
            return true;
        }
        // One unit line that ends with a page number: "ምዕራፍ አንድ ጓደኝነት 1", "Unit 1 Numbers .... 1".
        if (preg_match('/(?:^|\n)[\s\W_]{0,6}(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእ]ራፍ)\s*(?:' . $num . ')\b([^\n]{0,80})/u', mb_substr($head, 0, 300), $m)
            && preg_match('/(?:\.{2,}|[\s·…]{2,}|\s)\d{1,3}\s*$/u', rtrim($m[1]))) {
            return true;
        }

        return false;
    }

    /**
     * Fix and complete the unit starts with the book's table of contents:
     *  - a unit whose title page was not recognised is placed from its printed page in the contents;
     *  - a title page that is far away from where the contents put the unit is replaced.
     * printed page -> scan page uses an offset taken from units that WERE found (or the known book offset map).
     */
    private function unitApplyContents(\PDO $db, int $grade, string $book, array $starts, array $tocPages, int $lastBookPage): array
    {
        if (!$tocPages) {
            return $starts;
        }

        $toc = [];  // unit => printed page
        $num = $this->unitNumberPattern();
        $stmt = $db->prepare('SELECT content FROM textbook_pages WHERE grade = ? AND subject = ? AND page_number = ?');
        foreach (array_slice($tocPages, 0, 8) as $pn) {
            $stmt->execute([$grade, $book, $pn]);
            $content = (string) $stmt->fetchColumn();
            foreach ($this->unitContentsEntries($content, $num) as $n => $printed) {
                if (!isset($toc[$n])) {
                    $toc[$n] = $printed;
                }
            }
            foreach ($this->unitFlowingContents($content) as $n => $printed) {
                if (!isset($toc[$n])) {
                    $toc[$n] = $printed;
                }
            }
        }
        // Printed pages must rise with the unit number, otherwise the line was misread.
        ksort($toc);
        $clean = [];
        $prev = 0;
        foreach ($toc as $n => $printed) {
            if ($printed > $prev) { $clean[$n] = $printed; $prev = $printed; }
        }
        $toc = $clean;
        if (count($toc) < 2) {
            return $starts;
        }

        // printed -> scan page offset: the value most found units agree on (plausible front matter: 0..30 pages).
        $votes = [];
        foreach ($starts as $n => $page) {
            if (isset($toc[$n])) {
                $off = $page - $toc[$n];
                if ($off >= 0 && $off <= 30) {
                    $votes[$off] = ($votes[$off] ?? 0) + 1;
                }
            }
        }
        $offset = null;
        if ($votes) {
            uksort($votes, fn ($a, $b) => ($votes[$b] <=> $votes[$a]) ?: ($a <=> $b));
            $offset = array_key_first($votes);
        } else {
            $printed = $this->printedByOffset($grade, $book, 60);
            if ($printed !== null && 60 - $printed >= 0) {
                $offset = 60 - $printed;
            }
        }
        if ($offset === null) {
            return $starts;
        }

        ksort($toc);
        foreach ($toc as $n => $printed) {
            $page = $printed + $offset;
            if ($page < 1 || $page > $lastBookPage) {
                continue;
            }
            if (isset($starts[$n]) && abs($starts[$n] - $page) <= 3) {
                continue; // the title page and the contents agree
            }
            // Never break the order: this unit must sit after the one before it and before the one after it.
            $before = array_filter($starts, fn ($p, $k) => $k < $n, ARRAY_FILTER_USE_BOTH);
            $after = array_filter($starts, fn ($p, $k) => $k > $n, ARRAY_FILTER_USE_BOTH);
            if (($before && $page <= max($before)) || ($after && $page >= min($after))) {
                continue;
            }
            $starts[$n] = $page;
        }
        ksort($starts);

        return $starts;
    }

    /**
     * Unit => printed page from a contents page written as flowing text, where the entries are not on
     * separate lines: "ምዕራፍ አንድ ጓደኝነት 1 ምዕራፍ ሁለት ጽዳትና ንጽህና 14 ምዕራፍ ሶስት ልማድ 30 …".
     * Only entries whose printed pages rise with the unit number are kept.
     *
     * @return array<int,int>
     */
    private function unitFlowingContents(string $content): array
    {
        $out = [];
        $num = $this->unitNumberPattern();
        $word = '(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእጽፅ]ራፍ)';
        if (!preg_match_all('/' . $word . '\s*(' . $num . ')\b[^0-9\n]{0,45}?(\d{1,3})(?=\s*(?:' . $word . '|\n|$))/u', $content, $all, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($all as $m) {
            $n = $this->unitNumberFromToken($m[1]);
            if ($n !== null && !isset($out[$n])) {
                $out[$n] = (int) $m[2];
            }
        }
        ksort($out);
        $clean = [];
        $prev = 0;
        foreach ($out as $n => $printed) {
            if ($printed > $prev) {
                $clean[$n] = $printed;
                $prev = $printed;
            }
        }

        return $clean;
    }

    /** An Amharic unit opener page: it carries the unit's expected-outcomes block near the top. */
    private function unitIsOpener(string $head): bool
    {
        return (bool) preg_match('/(?:ከ|የ)?ም[ዕእጽፅ]ራፉ\s+(?:የሚጠበቅ|የሚጠበቁ|የመማር)/u', mb_substr($head, 0, 1200));
    }

    /**
     * A heading-like unit mention near a page top, for books whose real heading sits lower than the strict
     * top check allows (running heads first, or the outcomes block before the title). Mentions inside a
     * sentence ("In Unit 4, you were introduced…"), summary/end-of-unit pages and glued references
     * ("በምዕራፍ አንድ") do not count.
     */
    private function unitWeakHeading(string $head, bool $hasOpener): ?int
    {
        $w = mb_substr($head, 0, 1000);
        if (mb_strpos($w, 'ማጠቃለያ') !== false) {
            return null;
        }
        $num = $this->unitNumberPattern();
        if (!preg_match_all('/(?:UNIT|Unit|CHAPTER|Chapter|ም[ዕእጽፅ]ራፍ)\s*(' . $num . ')\b/u', $w, $all, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($all[0] as $i => $full) {
            $charPos = mb_strlen(substr($w, 0, $full[1]));
            $n = $this->unitNumberFromToken($all[1][$i][0]);
            if ($n === null || $n < 1 || $n > 40) {
                continue;
            }
            if ($charPos > 0 && preg_match('/[\x{1200}-\x{137F}]/u', mb_substr($w, $charPos - 1, 1))) {
                continue; // glued to the previous word: a reference, not a heading
            }
            $endChar = $charPos + mb_strlen($full[0]);
            if (mb_strpos(mb_substr($w, $endChar, 14), 'ማጠቃለያ') !== false) {
                continue;
            }
            $before = mb_substr($w, max(0, $charPos - 40), min(40, $charPos));
            if (preg_match('/summary|review|exercises|answers|end\s+of|questions/i', $before)) {
                continue;
            }
            if (preg_match('/(\S+)\s*$/u', $before, $tm)) {
                $token = $tm[1];
                if (preg_match('/[a-z]/', $token)) {
                    continue; // a word before it ("In Unit 4"): a sentence mention
                }
                if (preg_match('/^[\x{1200}-\x{1368}]{2,}$/u', $token)) {
                    continue; // an Amharic word before it: a sentence mention (page numbers and Ge'ez numerals pass)
                }
            }
            $after = ltrim(mb_substr($w, $endChar, 3));
            if ($after !== '' && !preg_match('/^[A-Z\x{1200}-\x{137F}:\n]/u', $after)) {
                continue; // a heading is followed by its title, not by a comma and a sentence
            }
            if ($charPos <= 400 || $hasOpener) {
                return $n;
            }
        }

        return null;
    }

    /**
     * Fill units that are still missing from the book's opener pages. Openers are numbered by counting from
     * an anchor: an opener that coincides with a known start (or a weak heading) fixes its unit number, and
     * the others count from the nearest anchor. With no anchor at all, openers count from 1 only when no
     * weak heading contradicts that numbering.
     *
     * @param array<int,int> $starts
     * @param int[] $openers
     * @param array<int,int[]> $weak
     * @return array<int,int>
     */
    private function unitFillFromOpeners(array $starts, array $openers, array $weak): array
    {
        if (count($openers) < 2) {
            return $starts;
        }
        $anchors = []; // opener index => unit number
        foreach ($openers as $i => $page) {
            foreach ($starts as $n => $startPage) {
                if (abs($startPage - $page) <= 2) {
                    $anchors[$i] = $n;
                }
            }
            foreach ($weak as $n => $pages) {
                if (in_array($page, $pages, true)) {
                    $anchors[$i] = $n;
                }
            }
        }
        $assign = [];
        if ($anchors) {
            foreach ($openers as $i => $page) {
                if (isset($anchors[$i])) {
                    $assign[$i] = $anchors[$i];
                    continue;
                }
                $prev = null;
                $next = null;
                foreach ($anchors as $j => $n) {
                    if ($j < $i) { $prev = $j; }
                    if ($j > $i && $next === null) { $next = $j; }
                }
                if ($prev !== null) {
                    $assign[$i] = $anchors[$prev] + ($i - $prev);
                } elseif ($next !== null) {
                    $assign[$i] = $anchors[$next] - ($next - $i);
                }
            }
        } else {
            $contradicted = false;
            foreach ($openers as $i => $page) {
                foreach ($weak as $n => $pages) {
                    if (in_array($page, $pages, true) && $n !== $i + 1) {
                        $contradicted = true;
                    }
                }
            }
            if (!$contradicted && count($openers) >= 3) {
                foreach ($openers as $i => $page) {
                    $assign[$i] = $i + 1;
                }
            }
        }
        foreach ($openers as $i => $page) {
            $n = $assign[$i] ?? null;
            if ($n === null || $n < 1 || isset($starts[$n])) {
                continue;
            }
            foreach ($weak as $wn => $pages) {
                if ($wn !== $n && in_array($page, $pages, true)) {
                    continue 2; // a numbered heading on this page disagrees
                }
            }
            $before = array_filter($starts, fn ($p, $k) => $k < $n, ARRAY_FILTER_USE_BOTH);
            $after = array_filter($starts, fn ($p, $k) => $k > $n, ARRAY_FILTER_USE_BOTH);
            if (($before && $page <= max($before)) || ($after && $page >= min($after))) {
                continue;
            }
            if ($before && $page - max($before) < self::UNIT_MIN_PAGES) {
                continue;
            }
            $starts[$n] = $page;
        }
        ksort($starts);

        return $starts;
    }

    /**
     * Fill units that are still missing from weak headings, in rising order. A fill must sit after the
     * previous unit and before the next, near the units already known, and leave a plausible unit length.
     *
     * @param array<int,int> $starts
     * @param array<int,int[]> $weak
     * @return array<int,int>
     */
    private function unitFillFromWeak(array $starts, array $weak, int $lastBookPage): array
    {
        ksort($weak);
        $maxKnown = $starts ? max(array_keys($starts)) : 0;
        foreach ($weak as $n => $pages) {
            if (isset($starts[$n]) || $n > $maxKnown + 2) {
                continue;
            }
            $before = array_filter($starts, fn ($p, $k) => $k < $n, ARRAY_FILTER_USE_BOTH);
            $after = array_filter($starts, fn ($p, $k) => $k > $n, ARRAY_FILTER_USE_BOTH);
            foreach ($pages as $page) {
                if (($before && $page <= max($before)) || ($after && $page >= min($after))) {
                    continue;
                }
                if ($before && $page - max($before) < self::UNIT_MIN_PAGES) {
                    continue;
                }
                $end = $after ? min($after) - 1 : $lastBookPage;
                if ($end - $page + 1 < 6) {
                    continue;
                }
                $starts[$n] = $page;
                $maxKnown = max($maxKnown, $n);
                break;
            }
            ksort($starts);
        }

        return $starts;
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
