<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiRouterService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

/**
 * TextbookAiController
 * ─────────────────────────────────────────────────────────────────────────────
 * Handles all textbook-AI queries.
 *
 * Flow:
 *   1. Receive student question + selected grades/subjects
 *   2. Search local SQLite textbook database for relevant pages
 *   3. Build a teaching prompt with the found content
 *   4. Send to Ollama (local AI) and stream response back
 *   5. Include page image references in the response
 */
class TextbookAiController extends Controller
{
    use Concerns\PhotoHelp;
    use Concerns\RootFinder;
    use Concerns\UnitReview;
    use Concerns\TrackPages;

    // ── Config ──────────────────────────────────────────────────────────────
    private string $dbPath;
    private string $ollamaUrl;
    private string $ollamaModel;
    private string $imagesBasePath;
    private AiRouterService $aiRouter;
    private bool $exactMatched = false;
    private ?array $offsetMap = null;

    public function __construct(AiRouterService $aiRouter)
    {
        $this->aiRouter     = $aiRouter;
        $this->dbPath       = base_path('../textbook_ai/data/textbooks.db');
        $this->ollamaUrl    = config('services.ollama.url', 'http://localhost:11434');
        $this->ollamaModel  = config('services.ollama.model', 'qwen2.5:0.5b');
        $this->imagesBasePath = base_path('../textbook_ai/data/page_images');
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  POST /api/ai/textbook — Main query endpoint
    // ─────────────────────────────────────────────────────────────────────────
    public function query(Request $request): JsonResponse
    {
        $response = $this->runQuery($request);
        $data = $response->getData(true);
        if (is_array($data) && isset($data['response']) && is_string($data['response'])) {
            $data['response'] = \App\Support\AnswerTidy::tidy($data['response']);
            $response->setData($data);
        }

        return $response;
    }

    private function runQuery(Request $request): JsonResponse
    {
        // Allow long Ollama responses — PHP default 60s is too short
        set_time_limit(300);

        $request->validate([
            'question'   => 'required|string|max:1000',
            'grades'     => 'required|array|min:1',
            'grades.*'   => 'integer|between:1,17',
            'subjects'   => 'nullable|array',
            'subjects.*' => 'nullable|string|max:100',
            'language'   => 'nullable|string|in:en,am,om,ti',
            'deep_think' => 'nullable|boolean',
            'history'    => 'nullable|array|max:30',
            'history.*'         => 'array',
            'history.*.content' => 'required|string|min:1|max:30000',
            'history.*.role'    => 'required|string|in:user,assistant',
        ]);

        $question  = trim($request->input('question'));
        $grades    = $request->input('grades');    // e.g. [9] — UI selection wins
        $subjects  = $request->input('subjects', []); // e.g. ['Biology']
        $language  = $request->input('language', 'en');
        $deepThink = (bool) $request->input('deep_think', false);
        $history   = $request->input('history', []);

        // Auto-detect Amharic Ethiopic characters in question
        if (preg_match('/[\x{1200}-\x{137F}]/u', $question)) {
            $language = 'am';
        }

        // If the previous AI reply offered "Would you like a general explanation?" and the
        // student confirmed ("yes", "ok", "general explanation", "አዎ", "እሺ"), answer the
        // earlier question using General AI instead of looping back into an empty book search.
        $generalReply = $this->maybeHandleGeneralExplanationFollowup($question, is_array($history) ? $history : [], $grades, $language, $deepThink);
        if ($generalReply !== null) {
            return $generalReply;
        }

        // UI grade/subject selection wins. If the question names a
        // DIFFERENT grade (or a different subject than the selected chip),
        // tell the student to select the correct grade/subject first
        // instead of silently answering from the selected one.
        $selectedGrade = (int) ($grades[0] ?? 0);
        $questionGrade = null;
        if (preg_match('/(?i)grade\s*(\d{1,2})/', $question, $gMatch)
            || preg_match('/(\d{1,2})\s*(?:ኛ|th|st|nd|rd)?\s*(?:ክፍል|grade)/iu', $question, $gMatch)) {
            $questionGrade = (int) $gMatch[1];
        }
        if ($questionGrade !== null && $selectedGrade > 0
            && $questionGrade >= 1 && $questionGrade <= 12
            && !in_array($questionGrade, array_map('intval', $grades), true)) {
            $msg = $language === 'am'
                ? "⚠️ ይህ ጥያቄ የ{$questionGrade}ኛ ክፍል ነው፣ አንተ ግን **{$selectedGrade}ኛ ክፍል** መርጠሃል።\n\nእባክህ መጀመሪያ ከላይ **G{$questionGrade}** የሚለውን መርጠህ እንደገና ጠይቅ — ከዚያ ትክክለኛውን መልስ ከ{$questionGrade}ኛ ክፍል መጽሐፍ እሰጥሃለሁ።"
                : "⚠️ This question is for **Grade {$questionGrade}**, but you selected **Grade {$selectedGrade}**.\n\nPlease select **G{$questionGrade}** at the top first, then ask again — I will answer from the Grade {$questionGrade} textbook.";
            return response()->json([
                'success'           => true,
                'response'          => $msg,
                'provider'          => 'ፊደልሊንክ AI',
                'pages'             => [],
                'grades'            => $grades,
                'suggested_actions' => ['Explain more', 'Give example', 'Quiz me'],
            ]);
        }
        if (!empty($subjects[0])) {
            $selectedSubject = strtolower($subjects[0]);
            $subjectAliases = [
                'mathematics' => ['mathematics', 'maths', 'ሂሳብ'],
                'biology' => ['biology', 'ባዮሎጂ'],
                'chemistry' => ['chemistry', 'ኬሚስትሪ'],
                'physics' => ['physics', 'ፊዚክስ'],
                'english' => ['english', 'እንግሊዝኛ'],
                'amharic' => ['amharic', 'አማርኛ'],
                'history' => ['history', 'ታሪክ'],
                'geography' => ['geography', 'ጂኦግራፊ'],
                'economics' => ['economics', 'ኢኮኖሚክስ'],
                'citizenship' => ['citizenship', 'civics', 'ዜግነት'],
                'information technology' => ['information technology', 'ict'],
                'agriculture' => ['agriculture', 'ግብርና'],
                'arts' => ['arts'],
                'physical education' => ['physical education'],
                'general science' => ['general science', 'አጠቃላይ ሳይንስ'],
                'social studies' => ['social studies', 'ማህበራዊ'],
            ];
            $lowerQ = mb_strtolower($question);
            foreach ($subjectAliases as $key => $aliases) {
                if ($key === $selectedSubject) continue;
                foreach ($aliases as $alias) {
                    // Only warn when the student EXPLICITLY names another subject
                    // ("in chemistry", "physics unit 3"). A passing word such as
                    // "the history of the cell" must NOT block a Biology answer.
                    $q = preg_quote($alias, '/');
                    $explicit = preg_match('/\b(?:in|from|for|of|using)\s+(?:the\s+)?' . $q . '\b(?!\s+of\b)/iu', $lowerQ)
                        || preg_match('/\b' . $q . '\s+(?:unit|chapter|exercise|textbook|book|page|grade|lesson)\b/iu', $lowerQ);
                    if ($explicit) {
                        $selName = ucwords($selectedSubject);
                        $qName = ucwords($key);
                        $msg = $language === 'am'
                            ? "⚠️ ይህ ጥያቄ የ**{$qName}** ነው፣ አንተ ግን **{$selName}** መርጠሃል።\n\nእባክህ መጀመሪያ **{$qName}** የሚለውን መርጠህ እንደገና ጠይቅ።"
                            : "⚠️ This question is about **{$qName}**, but you selected **{$selName}**.\n\nPlease select **{$qName}** at the top first, then ask again.";
                        return response()->json([
                            'success'           => true,
                            'response'          => $msg,
                            'provider'          => 'ፊደልሊንክ AI',
                            'pages'             => [],
                            'grades'            => $grades,
                            'suggested_actions' => ['Explain more', 'Give example', 'Quiz me'],
                        ]);
                    }
                }
            }
        }

        // "Explain all of Unit 1": offer the full-unit review (every page of the unit) instead of answering from 2 pages.
        $unitIntro = $this->unitReviewIntro($question, (array) $grades, (array) $subjects, $language);
        if ($unitIntro !== null) {
            return $unitIntro;
        }

        // 1. Detect Intent
        $intent = $this->detectIntent($question);

        // 2. Resolve Conversation Context
        $context = $this->resolveContext($question, $history, $intent);
        $searchQuery   = $context['search_query'];
        $resolvedTopic = $context['resolved_topic'];

        // 2b. TUTOR MODE: "explain page 12", "I did not understand this part", "quiz me on this page".
        $lastPages = $this->sanitizeLastPages($request->input('last_pages', []));
        // Pages remembered from an earlier answer only count if they still match the current selection.
        $lastPages = array_values(array_filter($lastPages, function ($lp) use ($grades, $subjects) {
            return in_array($lp['grade'], array_map('intval', (array) $grades), true)
                && (empty($subjects[0]) || strcasecmp($lp['subject'], (string) $subjects[0]) === 0);
        }));
        $tutor = $this->detectTutorMode($question, $history, $lastPages);
        $presetPages = null;
        $focusPhrase = '';
        $forceFull = false;
        $tutorActions = null;

        if ($tutor['mode'] === 'page_explain') {
            $subj = trim((string) ($subjects[0] ?? ''));
            if ($subj === '') $subj = $this->inferSubjectFromQuestion($question, $grades);
            if ($subj === '') {
                $msg = $language === 'am'
                    ? "የትኛው የትምህርት ዓይነት **ገጽ {$tutor['start']}** እንደሆነ ንገረኝ። እባክህ ከላይ የትምህርት ዓይነቱን (ለምሳሌ Biology) መርጠህ እንደገና ላክ።"
                    : "Which subject is **page {$tutor['start']}** from? Please choose the subject at the top (for example Biology), then send your message again.";
                return response()->json([
                    'success' => true, 'response' => $msg, 'provider' => 'ፊደልሊንክ AI',
                    'pages' => [], 'grades' => $grades, 'suggested_actions' => [],
                ]);
            }
            $fetched = $this->fetchPrintedPages($grades, $subj, $tutor['start'], $tutor['end']);
            if (empty($fetched['pages'])) {
                $gl = (int) ($grades[0] ?? 0);
                $max = $fetched['maxPrinted'];
                $range = $max ? ($language === 'am' ? " ይህ መጽሐፍ ከገጽ 1 እስከ {$max} ያለው ነው።" : " This book has pages 1 to {$max}.") : '';
                $msg = $language === 'am'
                    ? "በ{$gl}ኛ ክፍል {$subj} መጽሐፍ ውስጥ **ገጽ {$tutor['start']}** አላገኘሁም።{$range}"
                    : "I could not find **page {$tutor['start']}** in the Grade {$gl} {$subj} book.{$range} Check the page number, grade and subject, then try again.";
                return response()->json([
                    'success' => true, 'response' => $msg, 'provider' => 'ፊደልሊንክ AI',
                    'pages' => [], 'grades' => $grades, 'suggested_actions' => [],
                ]);
            }
            $presetPages = $fetched['pages'];
            $intent = 'page_explain';
            $forceFull = true;
            $resolvedTopic = "page {$tutor['start']} of {$subj}";
            if (!empty($tutor['phrase'])) {
                $focusPhrase = $tutor['phrase'];
                $resolvedTopic .= " — focus on {$tutor['phrase']}";
                // The named item must actually be on the fetched pages; if it is
                // not (wrong page given, or it starts later), locate its exact
                // page inside the unit (or near the given page) and use that.
                $item = $tutor['item'] ?? null;
                if ($item !== null) {
                    $numRx = '/' . preg_quote($item['kind'], '/') . '\s*' . preg_quote($item['num'], '/') . '(?![\d.])/iu';
                    $present = false;
                    foreach ($presetPages as $pp) { if (preg_match($numRx, (string) ($pp['content_preview'] ?? ''))) { $present = true; break; } }
                    if (!$present) {
                        $g0 = (int) ($grades[0] ?? 0);
                        $range = null;
                        if (!empty($tutor['unit'])) $range = $this->unitRangePdf($g0, $subj, (int) $tutor['unit']);
                        if ($range === null) {
                            $pdf0 = $this->pdfPageFromPrinted($g0, $subj, (int) $tutor['start']);
                            $range = [max(1, $pdf0 - 3), $pdf0 + 10];
                        }
                        $itemPages = $this->findItemPages($g0, $subj, $item, $range[0], $range[1]);
                        if (!empty($itemPages)) {
                            $presetPages = $itemPages;
                            $resolvedTopic = "{$tutor['phrase']} of {$subj}";
                        }
                    }
                }
            }
            $nextPage = $tutor['end'] + 1;
            $tutorActions = ['I did not understand this part', 'Give an example', 'Quiz me on this page', "Explain page {$nextPage}"];
            if ($focusPhrase !== '') {
                array_unshift($tutorActions, 'Check my answer');
            }
        } elseif ($tutor['mode'] === 'item_lookup') {
            $subj = trim((string) ($subjects[0] ?? ''));
            if ($subj === '') $subj = $this->inferSubjectFromQuestion($question, $grades);
            $g0 = (int) ($grades[0] ?? 0);
            $range = ($subj !== '' && $g0 > 0) ? $this->unitRangePdf($g0, $subj, (int) $tutor['unit']) : null;
            $itemPages = $range !== null ? $this->findItemPages($g0, $subj, $tutor['item'], $range[0], $range[1]) : [];
            if (empty($itemPages)) {
                $msg = $language === 'am'
                    ? "በ{$g0}ኛ ክፍል {$subj} መጽሐፍ ምዕራፍ {$tutor['unit']} ውስጥ **{$tutor['phrase']}** አላገኘሁም። እባክህ የገጹን ቁጥር ጨምረህ እንደገና ጠይቅ (ለምሳሌ፦ ገፅ 37 {$tutor['phrase']})።"
                    : "I could not find **{$tutor['phrase']}** in Unit {$tutor['unit']} of the Grade {$g0} {$subj} book. Please add the page number (for example: page 37 {$tutor['phrase']}).";
                return response()->json([
                    'success' => true, 'response' => $msg, 'provider' => 'ፊደልሊንክ AI',
                    'pages' => [], 'grades' => $grades, 'suggested_actions' => [],
                ]);
            }
            $presetPages = $itemPages;
            $intent = 'page_explain';
            $forceFull = true;
            $focusPhrase = $tutor['phrase'];
            $resolvedTopic = "{$tutor['phrase']} of {$subj} (Unit {$tutor['unit']})";
            $tutorActions = ['I did not understand this part', 'Give an example', 'Quiz me on this page'];
        } elseif ($tutor['mode'] === 'followup_part') {
            $intent = 'followup_part';
            $focusPhrase = $tutor['phrase'];
            if (!empty($lastPages)) {
                $presetPages = $this->fetchPagesByRefs($lastPages);
                if (!empty($presetPages) && $focusPhrase !== '') {
                    $presetPages = $this->reorderPagesByPhrase($presetPages, $focusPhrase);
                    $low = mb_strtolower((string) ($presetPages[0]['content_preview'] ?? ''));
                    $hit = false;
                    foreach (preg_split('/\s+/u', mb_strtolower($focusPhrase)) as $w) {
                        $w = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
                        if (mb_strlen($w) >= 4 && mb_strpos($low, $w) !== false) { $hit = true; break; }
                    }
                    if (!$hit) {
                        // the confusing phrase is not on the pages shown before: look it up in the book
                        $extra = $this->searchTextbook($focusPhrase, $grades, $subjects, 'new_topic', '', 'or');
                        if (!empty($extra)) $presetPages = array_merge(array_slice($extra, 0, 2), $presetPages);
                    }
                }
                if (empty($presetPages)) $presetPages = null;
            }
            $searchQuery = $focusPhrase !== '' ? $focusPhrase : ($resolvedTopic !== '' ? $resolvedTopic : $question);
            $tutorActions = ['Explain it even simpler', 'Give an example', 'Quiz me on this page', 'Show textbook page'];
        } elseif ($tutor['mode'] === 'simplify') {
            $intent = 'simplify';
            $tutorActions = ['Explain it even simpler', 'Give an example', 'Quiz me', 'Show textbook page'];
        } elseif (!empty($lastPages)
            && (preg_match('/\b(this|that|the same|current)\s+(page|part|topic|lesson|chapter)\b/i', $question)
                || $intent === 'show_page'
                || ($intent !== 'new_topic' && $this->extractTopic($question) === ''))) {
            // "quiz me on this page", "give an example", "explain more": stay on the pages just shown
            // instead of searching again (a new search can drift to a different topic).
            $presetPages = $this->fetchPagesByRefs($lastPages) ?: null;
            if ($presetPages !== null && $this->extractTopic($question) === '') {
                $resolvedTopic = 'the textbook page(s) shown above';
            }
        }

        // Check if student is asking for Exercise solutions (e.g. "maths unit 1 exercise 1.2" or "help with exercise")
        if ($presetPages === null && (preg_match('/(?i)exercise/i', $question) || preg_match('/(?i)unit\s*\d+\s*exercise/i', $question))) {
            $exResponse = $this->handleGradePackExerciseRequest($question, $grades, $subjects, $language);
            if ($exResponse !== null) {
                return $exResponse;
            }
        }

        // 3. Search ONLY the selected grade (Tesfa's rule: UI grade wins).
        //    phrase -> AND -> OR -> topic, all inside the selected grade.
        //    No cross-grade fallback: another grade's pages must never
        //    answer a question asked for the selected grade.
        $pages = $presetPages ?? $this->searchTextbook($searchQuery, $grades, $subjects, $intent, $resolvedTopic, 'phrase');

        if (empty($pages)) {
            $pages = $this->searchTextbook($searchQuery, $grades, $subjects, $intent, $resolvedTopic, 'and');
        }

        // Broad OR fallback in selected grades
        if (empty($pages)) {
            $pages = $this->searchTextbook($searchQuery, $grades, $subjects, $intent, $resolvedTopic, 'or');
        }

        // If no pages match the search query, fallback to searching just the resolved topic
        if (empty($pages) && !empty($resolvedTopic) && $searchQuery !== $resolvedTopic) {
            $pages = $this->searchTextbook($resolvedTopic, $grades, $subjects, $intent, $resolvedTopic, 'or');
        }

        // Amharic question + English-medium book: FTS cannot match.
        // Ask Gemini for English search keywords, then search again.
        if (empty($pages) && preg_match('/[\x{1200}-\x{137F}]/u', $question)) {
            try {
                $kw = $this->aiRouter->ask(
                    "Translate this Ethiopian student question into 2-4 English textbook search keywords only, space separated, no explanation: {$question}",
                    ['language' => 'en', 'skip_ollama' => true]
                );
                if (($kw['success'] ?? false) && !str_contains($kw['provider'] ?? '', 'EduLink Educational AI')) {
                    $keywords = trim(preg_replace('/[^a-zA-Z0-9 ]/', ' ', $kw['response'] ?? ''));
                    if ($keywords !== '') {
                        $pages = $this->searchTextbook($keywords, $grades, $subjects, $intent, $resolvedTopic, 'and');
                        if (empty($pages)) {
                            $pages = $this->searchTextbook($keywords, $grades, $subjects, $intent, $resolvedTopic, 'or');
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Amharic keyword translation failed: ' . $e->getMessage());
            }
        }

        // English question + Amharic-medium book (e.g. Grade 6 Mathematics):
        // FTS cannot match English words in Amharic text. Ask Gemini for
        // Amharic textbook keywords (the concept, not the numbers), then search again.
        if (empty($pages) && !preg_match('/[\x{1200}-\x{137F}]/u', $question)) {
            try {
                $kw = $this->aiRouter->ask(
                    "Translate this Ethiopian student question into 2-4 Amharic textbook search keywords only, space separated, no explanation. Name the concept the question is about (for a calculation, name the operation, e.g. adding fractions -> \u{12A8}\u{12CDD}\u{120D}\u{134D}\u{12ED} \u{1218}\u{12F0}\u{1218}\u{122D}): {$question}",
                    ['language' => 'am', 'skip_ollama' => true]
                );
                if (($kw['success'] ?? false) && !str_contains($kw['provider'] ?? '', 'EduLink Educational AI')) {
                    $keywords = trim(preg_replace('/[^\x{1200}-\x{137F} ]/u', ' ', $kw['response'] ?? ''));
                    if ($keywords !== '') {
                        $pages = $this->searchTextbook($keywords, $grades, $subjects, $intent, $resolvedTopic, 'and');
                        if (empty($pages)) {
                            $pages = $this->searchTextbook($keywords, $grades, $subjects, $intent, $resolvedTopic, 'or');
                        }
                        // Amharic plurals (ቀለሞች) may miss the book's singular (ቀለም):
                        // fall back to searching each keyword word on its own.
                        if (empty($pages)) {
                            foreach (preg_split('/\s+/u', $keywords, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                                $pages = $this->searchTextbook($word, $grades, $subjects, $intent, $resolvedTopic, 'or');
                                if (!empty($pages)) break;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('English keyword translation failed: ' . $e->getMessage());
            }
        }

        // Student asked for a specific numbered item (Exercise 1.2 / Example 3 / Activity 2.1)
        // but only a loose keyword search matched: do NOT show unrelated pages as if they were it.
        $topicWordCount = count(preg_split('/\s+/u', $this->extractTopic($question), -1, PREG_SPLIT_NO_EMPTY));
        if ($presetPages === null && !empty($pages) && !$this->exactMatched && $topicWordCount <= 3
            && preg_match('/\b(exercise|example|activity)\s*(\d+(?:\.\d+)*)/i', $question, $nm)) {
            $what = ucfirst(strtolower($nm[1])) . ' ' . $nm[2];
            $gl = implode(', ', array_map('intval', $grades));
            $msg = $language === 'am'
                ? "ይቅርታ፣ **{$what}** በተመረጠው የ{$gl}ኛ ክፍል መጽሐፍ ውስጥ አላገኘሁትም።\n\nእባክህ የትምህርቱን ርዕስ በመጻፍ ጠይቅ፣ ወይም ክፍሉን/የትምህርት ዓይነቱን አረጋግጥ።"
                : "I could not find **{$what}** in the selected Grade {$gl} textbook, so I will not guess.\n\nTry asking by topic (for example \"explain osmosis\"), or double-check the grade and subject at the top.";
            return response()->json([
                'success' => true, 'response' => $msg, 'provider' => 'ፊደልሊንክ AI',
                'pages' => [], 'grades' => $grades,
                'suggested_actions' => ['Explain more', 'Give example', 'Quiz me'],
            ]);
        }

        if (empty($pages)) {
            return $this->fallbackResponse($question, $grades, $language);
        }

        $suggestedActions = $tutorActions ?? ['Explain more', 'Give 2 examples', 'Quiz me', 'Show textbook page'];

        // 3b. Check AI Response Cache first (0 tokens, works offline!)
        // Choice/reading questions use a versioned cache key so answers cached
        // before the letter-verification rule are not served again.
        $cacheKey = $this->buildCacheKey($question . '|topic:' . $resolvedTopic . '|intent:' . $intent . ($deepThink ? '|deep' : '') . ($this->looksLikeChoiceQuestion($question) ? '|choice-v2' : ''), $grades, $subjects, $language);
        // Tutor answers depend on the conversation and on the exact pages, so they are never cached.
        $useCache = $presetPages === null && !in_array($intent, ['page_explain', 'followup_part', 'simplify', 'check_answer'], true);
        $cached = $useCache ? $this->getCachedResponse($cacheKey) : null;
        // A cached answer cut off mid-sentence must not be served forever.
        if ($cached !== null && $intent === 'summarize' && mb_strlen(trim((string) $cached['response'])) < 500) {
            $cached = null;
        }
        if ($cached !== null) {
            return response()->json([
                'success'           => true,
                'response'          => $cached['response'],
                'provider'          => ($cached['provider'] ?? 'ፊደልሊንክ AI') . ' (Cached)',
                'pages'             => $intent === 'create_quiz' ? [] : $this->formatPageRefs($pages, $question, $resolvedTopic, (string) $cached['response']),
                'grades'            => $grades,
                'intent'            => $intent,
                'suggested_actions' => $suggestedActions,
            ]);
        }

        // 4. Build teaching prompt
        $conversation = $this->buildConversationBlock(is_array($history) ? $history : [], $question);
        $prompt = $this->buildTeachingPrompt($question, $pages, $grades, $language, $intent, $resolvedTopic, $deepThink, $conversation, $focusPhrase);

        // 5. Try Free Cloud AI Router FIRST (Gemini, Groq, Cohere, Mistral, HuggingFace)
        $routerOpts = [
            'language' => $language,
            'deep_think' => $deepThink,
            'skip_ollama' => !(bool) config('services.ollama.enabled'),
        ];
        // Let the AI SEE the real book page(s): diagrams, tables and formulas that OCR text loses.
        $wantsVision = $presetPages !== null || $deepThink || in_array($intent, ['page_explain', 'followup_part', 'simplify'], true);
        $maxVisionImages = ($deepThink && count($grades) > 1) ? 4 : 2;
        $images = $wantsVision ? $this->collectPageImages($pages, $maxVisionImages) : [];
        $routerResponse = $this->aiRouter->ask($prompt, $routerOpts + ['images' => $images]);
        if (!($routerResponse['success'] ?? false)) {
            // One retry with a smaller prompt (top 3 pages, shorter text). Big prompts are the
            // usual reason a provider times out or rate-limits.
            $compact = array_map(function ($p) {
                $p['content_preview'] = mb_substr((string) ($p['content_preview'] ?? ''), 0, 1800);
                return $p;
            }, array_slice($pages, 0, 3));
            $prompt2 = $this->buildTeachingPrompt($question, $compact, $grades, $language, $intent, $resolvedTopic, $deepThink, $conversation, $focusPhrase);
            $routerResponse = $this->aiRouter->ask($prompt2, $routerOpts);
        }
        if ($routerResponse['success'] && !str_contains($routerResponse['provider'] ?? '', 'EduLink Educational AI')) {
            $providerName = $routerResponse['provider'] ?? 'ፊደልሊንክ Cloud AI';
            // Only cache complete answers: a truncated summary (provider cut
            // off mid-word) would otherwise be served forever.
            $respLen = mb_strlen(trim((string) $routerResponse['response']));
            if ($useCache && $respLen >= ($intent === 'summarize' ? 500 : 200)) {
                $this->saveCachedResponse($cacheKey, $routerResponse['response'], $providerName);
            }
            $answerText = $this->injectSourceTags($intent, (string) $routerResponse['response'], count($pages));
            return response()->json([
                'success'           => true,
                'response'          => $answerText,
                'provider'          => $providerName,
                'pages'             => $intent === 'create_quiz' ? [] : $this->formatPageRefs($pages, $question . ' ' . $focusPhrase, $resolvedTopic, (string) $routerResponse['response'], $forceFull),
                'grades'            => $grades,
                'intent'            => $intent,
                'suggested_actions' => $suggestedActions,
            ]);
        }

        // 6. Optional Local Ollama fallback (only if USE_LOCAL_OLLAMA=true)
        if ((bool) config('services.ollama.enabled')) {
            $aiResponse = $this->callOllama($prompt);
            if ($aiResponse['success']) {
                return response()->json([
                    'success'           => true,
                    'response'          => $this->injectSourceTags($intent, (string) $aiResponse['text'], count($pages)),
                    'provider'          => 'ፊደልሊንክ AI (Local Ollama ' . $this->ollamaModel . ')',
                    'pages'             => $intent === 'create_quiz' ? [] : $this->formatPageRefs($pages, $question . ' ' . $focusPhrase, $resolvedTopic, (string) $aiResponse['text'], $forceFull),
                    'grades'            => $grades,
                    'intent'            => $intent,
                    'suggested_actions' => $suggestedActions,
                ]);
            }
        }

        // 7. Cloud & Ollama offline — return instant textbook database search result
        return $this->searchOnlyResponse($pages, $question, $intent, $resolvedTopic, $language);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/search — Search pages without AI
    // ─────────────────────────────────────────────────────────────────────────
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'q'       => 'required|string|max:300',
            'grades'  => ['nullable', 'string', 'max:60', 'regex:/^\d{1,2}(,\d{1,2})*$/'],
            'subject' => 'nullable|string|max:100',
        ]);

        $query    = trim($request->input('q'));
        $grades   = $request->input('grades') ? array_map('intval', explode(',', $request->input('grades'))) : [];
        $subject  = (string) $request->input('subject', '');

        $pages = $this->searchTextbook($query, $grades, $subject ? [$subject] : []);

        return response()->json([
            'success' => true,
            'results' => $this->formatPageRefs($pages),
            'count'   => count($pages),
        ]);
    }

    /** True when the page image really exists (local file or the GitHub raw copy). Cached per page. */
    private function pageImageExists(int $grade, string $subject, int $page): bool
    {
        $subjectDir = str_replace([' ', '&'], ['_', 'and'], $subject);
        $padPage = str_pad($page, 4, '0', STR_PAD_LEFT);
        if (file_exists($this->imagesBasePath . "/grade_{$grade}/{$subjectDir}/p{$padPage}.jpg")) {
            return true;
        }
        return $this->remotePageImageExists("grade_{$grade}/{$subjectDir}/p{$padPage}.jpg");
    }

    private function remotePageImageExists(string $cdnPath): bool
    {
        $key = 'pageimg:' . md5($cdnPath);
        $cached = \Illuminate\Support\Facades\Cache::get($key);
        if ($cached !== null) return (bool) $cached;
        try {
            $status = \Illuminate\Support\Facades\Http::timeout(4)
                ->head("https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/{$cdnPath}")
                ->status();
            $exists = $status === 200;
            \Illuminate\Support\Facades\Cache::put($key, $exists, now()->addDays(7));
            return $exists;
        } catch (\Throwable $e) {
            // GitHub unreachable: do not hide images because of a network blip.
            return true;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/page-image/{grade}/{subject}/{page}
    // ─────────────────────────────────────────────────────────────────────────
    public function pageImage(Request $request, int $grade, string $subject, int $page): mixed
    {
        // The subject goes into file paths: refuse anything that could escape the images folder.
        if ($subject === '' || preg_match('#[/\\\\]|\.\.|\x00#', $subject) || $page < 1 || $page > 5000) {
            return response()->json(['success' => false, 'message' => 'Invalid page request.'], 404);
        }
        $padPage = str_pad($page, 4, '0', STR_PAD_LEFT);
        $subjectDir = str_replace([' ', '&'], ['_', 'and'], $subject);
        $resolvedPath = null;
        $dbImagePath = null;

        // 1. Check SQLite database for stored image_path
        $db = $this->openDb();
        if ($db) {
            $stmt = $db->prepare("SELECT image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number = ? ORDER BY (subject = ?) DESC LIMIT 1");
            $stmt->execute([$grade, "%{$subject}%", $page, $subject]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!empty($row['image_path'])) {
                $dbImg = $row['image_path'];
                $dbImagePath = $dbImg;
                if (file_exists($dbImg)) {
                    $resolvedPath = $dbImg;
                } elseif (file_exists($this->imagesBasePath . '/' . $dbImg)) {
                    $resolvedPath = $this->imagesBasePath . '/' . $dbImg;
                }
            }
        }

        // 2. Direct path check
        if (!$resolvedPath) {
            $candidatePath = $this->imagesBasePath . "/grade_{$grade}/{$subjectDir}/p{$padPage}.jpg";
            if (file_exists($candidatePath)) {
                $resolvedPath = $candidatePath;
            }
        }

        // 3. (Removed) folder search fallback: it served another subject's page
        // when the requested subject had no image for that page number.

        if (!$resolvedPath || !file_exists($resolvedPath)) {
            // Hosted deployment (Render): the page images (1.75 GB) are not
            // inside the server image — they live in the GitHub repo.
            // Redirect to the raw file so the app still shows the exact
            // book page (zoom works on the loaded image).
            $cdnPath = $dbImagePath ?? "grade_{$grade}/{$subjectDir}/p{$padPage}.jpg";
            // Some indexed books have no uploaded page images yet (e.g. Grade 11
            // Economics/Geography/History/IT): answer 404 instead of redirecting
            // to a missing file, so the app shows its text fallback, not a broken image.
            if (!$this->remotePageImageExists($cdnPath)) {
                return response()->json(['success' => false, 'message' => 'Page image not available yet.'], 404);
            }
            // Serve the bytes through this host instead of redirecting: students
            // whose network reaches the API fine often time out on
            // raw.githubusercontent.com, which showed as "image not found".
            // The browser already holds this proxied image: answer 304 without fetching it again.
            $proxyEtag = '"' . md5($cdnPath) . '"';
            if ($request->headers->get('If-None-Match') === $proxyEtag) {
                return response('', 304, ['ETag' => $proxyEtag, 'Cache-Control' => 'public, max-age=604800']);
            }
            try {
                $img = \Illuminate\Support\Facades\Http::timeout(15)
                    ->get("https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/{$cdnPath}");
                if ($img->successful()) {
                    return response($img->body(), 200, [
                        'Content-Type'  => 'image/jpeg',
                        'Cache-Control' => 'public, max-age=604800',
                        'ETag'          => $proxyEtag,
                    ]);
                }
            } catch (\Throwable $e) {
                // fall through to the redirect below
            }
            return redirect("https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/{$cdnPath}")
                ->header('Cache-Control', 'public, max-age=86400');
        }

        $mtime = (int) @filemtime($resolvedPath);
        $size  = (int) @filesize($resolvedPath);
        $response = response()->file($resolvedPath, [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
        ]);
        // ETag from modified time + size (cheap, no file hashing): the browser can ask "changed?" and get a 304.
        $response->setEtag(md5($resolvedPath . '|' . $mtime . '|' . $size));
        $response->isNotModified($request);

        return $response;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/chapters/{grade}/{subject}
    // ─────────────────────────────────────────────────────────────────────────
    public function chapters(Request $request, int $grade, string $subject): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $subjectFilter = trim((string) $request->query('subject', $subject));
        $stmt = $db->prepare(
            "SELECT DISTINCT chapter, subject, MIN(page_number) as first_page, MAX(page_number) as last_page, COUNT(*) as page_count
             FROM textbook_pages
             WHERE grade = ? AND subject LIKE ?
               AND (chapter IS NOT NULL OR grade >= 13)
             GROUP BY COALESCE(chapter, subject), subject
             ORDER BY first_page"
        );
        $stmt->execute([$grade, "%{$subjectFilter}%"]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return response()->json(['success' => true, 'chapters' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/departments
    // ─────────────────────────────────────────────────────────────────────────
    public function departments(): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $rows = $db->query(
            "SELECT DISTINCT grade, subject, COUNT(*) as page_count
             FROM textbook_pages
             WHERE grade >= 13
             GROUP BY grade, subject
             ORDER BY subject ASC, grade ASC"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $departments = [];
        foreach ($rows as $row) {
            $rawSubject = (string) $row['subject'];
            $parts = explode(' - ', $rawSubject, 2);
            $deptKey = trim($parts[0]);
            $moduleTitle = isset($parts[1]) ? trim($parts[1]) : $deptKey;
            $level = ((int) $row['grade']) - 12;

            if (!isset($departments[$deptKey])) {
                $departments[$deptKey] = [
                    'key' => $deptKey,
                    'name' => str_replace(['_', '&'], [' ', ' & '], $deptKey),
                    'levels' => [],
                    'modules' => [],
                ];
            }
            if (!in_array((int) $row['grade'], $departments[$deptKey]['levels'], true)) {
                $departments[$deptKey]['levels'][] = (int) $row['grade'];
            }
            $departments[$deptKey]['modules'][] = [
                'grade' => (int) $row['grade'],
                'level' => $level,
                'subject' => $rawSubject,
                'title' => $moduleTitle,
                'page_count' => (int) $row['page_count'],
            ];
        }

        return response()->json([
            'success' => true,
            'departments' => array_values($departments),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/books?grade=9&department=
    // ─────────────────────────────────────────────────────────────────────────
    public function books(Request $request): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $grade = $request->query('grade');
        $department = trim((string) $request->query('department', ''));

        $sql = "SELECT grade, subject, COUNT(*) as total_pages, MIN(page_number) as first_page, MAX(page_number) as last_page,
                       SUM(LENGTH(COALESCE(content, ''))) as text_bytes
                FROM textbook_pages WHERE 1=1";
        $params = [];

        if ($grade !== null && $grade !== '') {
            $sql .= " AND grade = ?";
            $params[] = (int) $grade;
        }
        if ($department !== '' && strtolower($department) !== 'all') {
            $sql .= " AND subject LIKE ?";
            $params[] = "%{$department}%";
        }

        $sql .= " GROUP BY grade, subject ORDER BY grade ASC, subject ASC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $books = array_map(function ($r) {
            $sub = (string) $r['subject'];
            $parts = explode(' - ', $sub, 2);
            $g = (int) $r['grade'];
            $totalPages = (int) $r['total_pages'];
            $textBytes = (int) ($r['text_bytes'] ?? 0);
            // Actual JSON payload size for offline text + metadata (~140 B/page overhead)
            $downloadMb = max(0.1, round(($textBytes + $totalPages * 140) / 1048576, 1));
            return [
                'grade' => $g,
                'level_label' => $g >= 13 ? 'Level ' . ($g - 12) : 'Grade ' . $g,
                'subject' => $sub,
                'department' => $g >= 13 ? trim($parts[0]) : null,
                'title' => ($g >= 13 && isset($parts[1])) ? trim($parts[1]) : $sub,
                'total_pages' => $totalPages,
                'first_page' => (int) $r['first_page'],
                'last_page' => (int) $r['last_page'],
                'download_mb' => $downloadMb,
            ];
        }, $rows);

        return response()->json(['success' => true, 'books' => $books]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/download?grade=9&subject=Biology
    // ─────────────────────────────────────────────────────────────────────────
    public function downloadBook(Request $request): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $grade = (int) $request->query('grade', 0);
        $subject = trim((string) $request->query('subject', ''));

        if ($grade < 1 || $grade > 17 || $subject === '') {
            return response()->json(['success' => false, 'message' => 'grade and subject are required'], 422);
        }

        $stmt = $db->prepare(
            "SELECT page_number, chapter, content
             FROM textbook_pages
             WHERE grade = ? AND subject = ?
             ORDER BY page_number ASC"
        );
        $stmt->execute([$grade, $subject]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return response()->json(['success' => false, 'message' => 'Book not found'], 404);
        }

        $encodedSub = rawurlencode($subject);
        $pages = array_map(function ($r) use ($grade, $subject, $encodedSub) {
            $p = (int) $r['page_number'];
            return [
                'page_number' => $p,
                'printed_page_number' => $this->printedByOffset((int) $grade, (string) $subject, $p),
                'chapter' => $r['chapter'],
                'content' => $r['content'] ?? '',
                'image_url' => url("/api/ai/textbook/page-image/{$grade}/{$encodedSub}/{$p}"),
            ];
        }, $rows);

        return response()->json([
            'success' => true,
            'book' => [
                'grade' => $grade,
                'subject' => $subject,
                'total_pages' => count($pages),
                'pages' => $pages,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/page?grade=9&subject=Biology&page=1
    // ─────────────────────────────────────────────────────────────────────────
    public function page(Request $request): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $grade = (int) $request->query('grade', 9);
        $subject = trim((string) $request->query('subject', ''));
        $pageNum = (int) $request->query('page', 1);

        if ($subject === '') {
            return response()->json(['success' => false, 'message' => 'subject is required'], 422);
        }

        $stmt = $db->prepare(
            "SELECT grade, subject, page_number, printed_page_number, chapter, content, image_path
             FROM textbook_pages
             WHERE grade = ? AND subject = ? AND page_number = ?
             LIMIT 1"
        );
        $stmt->execute([$grade, $subject, $pageNum]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            // Fallback to LIKE match if exact subject didn't match
            $stmt = $db->prepare(
                "SELECT grade, subject, page_number, printed_page_number, chapter, content, image_path
                 FROM textbook_pages
                 WHERE grade = ? AND subject LIKE ? AND page_number = ?
                 LIMIT 1"
            );
            $stmt->execute([$grade, "%{$subject}%", $pageNum]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        }

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Page not found'], 404);
        }

        $boundsStmt = $db->prepare(
            "SELECT MIN(page_number) as min_p, MAX(page_number) as max_p, COUNT(*) as total_p
             FROM textbook_pages WHERE grade = ? AND subject = ?"
        );
        $boundsStmt->execute([(int) $row['grade'], $row['subject']]);
        $bounds = $boundsStmt->fetch(\PDO::FETCH_ASSOC);

        $minP = (int) ($bounds['min_p'] ?? 1);
        $maxP = (int) ($bounds['max_p'] ?? $pageNum);

        return response()->json([
            'success' => true,
            'page' => [
                'grade' => (int) $row['grade'],
                'subject' => $row['subject'],
                'page_number' => (int) $row['page_number'],
                'printed_page_number' => $this->printedByOffset((int) $row['grade'], (string) $row['subject'], (int) $row['page_number']) ?? ($row['printed_page_number'] ?? null),
                'chapter' => $row['chapter'],
                'content' => $row['content'] ?? '',
                'image_url' => '/api/ai/textbook/page-image/' . $row['grade'] . '/' . rawurlencode($row['subject']) . '/' . $row['page_number'],
                'total_pages' => (int) ($bounds['total_p'] ?? 0),
                'min_page' => $minP,
                'max_page' => $maxP,
                'prev_page' => $pageNum > $minP ? $pageNum - 1 : null,
                'next_page' => $pageNum < $maxP ? $pageNum + 1 : null,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/status — Check if DB and Ollama are ready
    // ─────────────────────────────────────────────────────────────────────────
    public function status(): JsonResponse
    {
        $inspect     = $this->inspectDb();
        $dbReady     = false;
        $ollamaReady = false;
        $pageCount   = 0;
        $gradesCovered = [];

        if ($inspect === 'ok') {
            $db = $this->openDb();
            if ($db) {
                try {
                    $row = $db->query("SELECT COUNT(*) as c FROM textbook_pages")->fetch(\PDO::FETCH_ASSOC);
                    $pageCount = (int) ($row['c'] ?? 0);
                    $gradesCovered = $db->query("SELECT DISTINCT grade FROM textbook_pages ORDER BY grade")
                        ->fetchAll(\PDO::FETCH_COLUMN);
                    $dbReady = true;
                } catch (\Throwable $e) {
                    $inspect = 'no_table'; // a SQLite file, but not the textbook database
                }
            } else {
                $inspect = 'unreadable';
            }
        }
        $lfsPointer = $inspect === 'lfs_pointer';

        if (config('services.ollama.enabled')) {
            try {
                $ollamaReady = Http::timeout(3)->get($this->ollamaUrl . '/api/tags')->successful();
            } catch (\Exception $e) {
                $ollamaReady = false;
            }
        }

        return response()->json([
            'db_ready'       => $dbReady,
            'db_is_lfs_pointer' => $lfsPointer,
            'db_state'       => $inspect, // ok | missing | lfs_pointer | not_sqlite | no_table | unreadable
            'db_pages'       => $pageCount,
            'grades_covered' => $gradesCovered,
            'ollama_ready'   => $ollamaReady,
            'ollama_model'   => $this->ollamaModel,
            'message'        => match (true) {
                $lfsPointer                => '❌ textbooks.db is a Git LFS pointer — run "git lfs pull" on the server.',
                $inspect === 'not_sqlite'  => '❌ textbooks.db is not a SQLite database (damaged or wrong file).',
                $inspect === 'no_table'    => '❌ textbooks.db has no textbook_pages table.',
                $inspect === 'unreadable'  => '❌ textbooks.db could not be opened — see the server log.',
                $dbReady                   => $pageCount > 0 ? "✅ {$pageCount} pages indexed. Ready!" : "⚠️ Database empty — run setup.bat",
                default                    => "❌ Database not found — run setup.bat",
            },
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Look at the real bytes of textbooks.db (not its size):
     *   ok          – starts with the SQLite header "SQLite format 3\0"
     *   lfs_pointer – a text file that starts with the Git LFS pointer line
     *   not_sqlite  – exists but is neither (damaged, HTML error page, ...)
     *   missing     – no file
     */
    private function inspectDb(): string
    {
        if (!is_file($this->dbPath)) {
            return 'missing';
        }
        $head = @file_get_contents($this->dbPath, false, null, 0, 256);
        if ($head === false || $head === '') {
            return 'not_sqlite';
        }
        if (strncmp($head, "SQLite format 3\0", 16) === 0) {
            return 'ok';
        }
        if (strncmp($head, 'version https://git-lfs.github.com/spec/v1', 42) === 0) {
            return 'lfs_pointer';
        }

        return 'not_sqlite';
    }

    private function openDb(): ?\PDO
    {
        $state = $this->inspectDb();
        if ($state !== 'ok') {
            if ($state !== 'missing') {
                Log::error("TextbookAI: textbooks.db is unusable ({$state})" . ($state === 'lfs_pointer' ? ' — run git lfs pull.' : '.'));
            }
            return null;
        }
        try {
            $pdo = new \PDO('sqlite:' . $this->dbPath, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->query("SELECT 1 FROM sqlite_master LIMIT 1"); // fails fast if not a real SQLite file
            return $pdo;
        } catch (\Exception $e) {
            Log::error('TextbookAI: DB open failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Sanitize a user query for safe use in SQLite FTS5 MATCH.
     * FTS5 treats chars like ?, ", *, (, ), ^, - as special operators.
     * We strip them and wrap each word in double-quotes for exact matching.
     */
    private function sanitizeFtsQuery(string $query, string $mode = 'or'): string
    {
        // 1. Extract any English terms inside or outside parentheses (e.g. "Osmosis", "Diffusion")
        preg_match_all('/[a-zA-Z][a-zA-Z0-9]+/', $query, $latinMatches);
        $latinWords = array_unique(array_map('strtolower', $latinMatches[0] ?? []));

        // 2. Amharic search term to English textbook keyword mapping
        $amharicKeywordMap = [
            'ኦስሞሲስ' => 'osmosis',
            'ዲፊዩዥን' => 'diffusion',
            'አተም' => 'atom',
            'ሴል' => 'cell',
            'ሕዋስ' => 'cell',
            'ስብስብ' => 'set',
            'እኩልዮሽ' => 'equation',
            'ቪሎሲቲ' => 'velocity',
            'አክሰለሬሽን' => 'acceleration',
            'ኃይል' => 'force',
            'ሉሲ' => 'lucy',
            'ድንቅነሽ' => 'lucy',
            'ታሪክ' => 'history',
            'እጥረት' => 'scarcity',
            'ደብተር' => 'notebook',
            'ራም' => 'ram',
            'ሮም' => 'rom',
            'ዲሞክራሲ' => 'democracy',
            'ሕግ' => 'law',
            'ውሃ' => 'water',
            'ዑደት' => 'cycle',
            'አየር' => 'air',
            'ፀሐይ' => 'sun',
            'ተክል' => 'plant',
            'ተክሎች' => 'plants',
            'ሙቀት' => 'heat',
            'ጉልበት' => 'energy',
            'መሬት' => 'earth',
            'ደም' => 'blood',
            'ልብ' => 'heart',
            'ሳንባ' => 'lung',
            'ቁስ' => 'matter',
            'ብርሃን' => 'light',
            'ድምፅ' => 'sound',
            'ኤሌክትሪክ' => 'electricity',
            'ማግኔት' => 'magnet',
            'ፍጥነት' => 'speed',
        ];

        $mappedWords = [];
        foreach ($amharicKeywordMap as $am => $en) {
            if (mb_strpos($query, $am) !== false) {
                $mappedWords[] = $en;
            }
        }

        $allKeywords = array_unique(array_merge($latinWords, $mappedWords));

        $stopWords = ['a', 'an', 'and', 'are', 'about', 'by', 'do', 'does',
            'explain', 'for', 'help', 'how', 'i', 'in', 'is', 'it', 'me',
            'of', 'on', 'please', 'tell', 'that', 'the', 'this', 'to', 'was',
            'what', 'when', 'where', 'which', 'with', 'would', 'you',
            'at', 'be', 'as', 'or', 'my', 'we', 'us', 'if', 'so', 'can', 'give', 'show',
            'some', 'more', 'why', 'does', 'did', 'has', 'have', 'from', 'into'];

        $filteredWords = array_filter($allKeywords, fn($w) => !in_array(strtolower($w), $stopWords, true));

        if ($mode === 'or') {
            $expand = [
                'ph'  => ['acid', 'acids', 'alkaline', 'indicator'],
                'co2' => ['carbon', 'dioxide'],
                'dna' => ['nucleic', 'gene'],
                'atp' => ['energy', 'respiration'],
            ];
            foreach ($expand as $short => $more) {
                if (in_array($short, array_map('strtolower', $filteredWords), true)) {
                    $filteredWords = array_values(array_unique(array_merge($filteredWords, $more)));
                }
            }
        }

        if (!empty($filteredWords)) {
            if ($mode === 'phrase' && count($filteredWords) > 1) {
                return '"' . implode(' ', $filteredWords) . '"';
            }
            if ($mode === 'and' && count($filteredWords) > 1) {
                return implode(' AND ', array_map(fn($w) => '"' . $w . '"', $filteredWords));
            }
            return implode(' OR ', array_map(fn($w) => '"' . $w . '"', $filteredWords));
        }

        // Fallback: keep only alphanumeric letters
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $clean = preg_replace('/\s+/', ' ', trim($clean));
        return '"' . str_replace('"', '', $clean) . '"';
    }

    private function searchTextbook(string $query, array $grades, array $subjects, string $intent = 'new_topic', string $resolvedTopic = '', string $searchMode = 'or'): array
    {
        $this->exactMatched = false;
        $db = $this->openDb();
        if (!$db) return [];

        $gradePlaceholders = implode(',', array_fill(0, count($grades), '?'));
        $hasSectionsTable = (bool) $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='textbook_sections'")->fetchColumn();

        // 1. Check for specific Unit / Exercise / Example numbers in the query
        preg_match('/(?i)unit\s*(\d+)/', $query, $uMatch);
        preg_match('/(?i)exercise\s*([\d\.]+)/', $query, $eMatch);
        preg_match('/(?i)example\s*([\d\.]+)/', $query, $exMatch);

        $unitNum = $uMatch[1] ?? null;
        $exNum   = $eMatch[1] ?? null;
        $exampleNum = $exMatch[1] ?? null;

        // 1a0. Unit SUMMARY: each selected grade contributes its own unit pages.
        // Primary-school books are Amharic-medium, so match the Amharic unit
        // markers (ምዕራፍ አንድ ማጠቃለያ = Unit One Summary) as well as English.
        if ($intent === 'summarize' && $unitNum) {
            $amNums = [1=>'አንድ',2=>'ሁለት',3=>'ሦስት',4=>'አራት',5=>'አምስት',6=>'ስድስት',7=>'ሰባት',8=>'ስምንት',9=>'ዘጠኝ',10=>'አሥር'];
            $amWord = $amNums[(int) $unitNum] ?? '';
            $collected = [];
            $seenPg = [];
            $subLike = !empty($subjects) ? '%' . $subjects[0] . '%' : '%';
            foreach ($grades as $g) {
                $rows = [];
                try {
                    $stmt = $db->prepare("SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) as content_preview, image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number > 8 AND (content LIKE ? OR content LIKE ? OR content LIKE ? OR content LIKE ?) ORDER BY page_number ASC LIMIT 2");
                    $stmt->execute([(int) $g, $subLike, "%ምዕራፍ {$amWord}%", "%ምዕራፍ {$unitNum}%", "%Unit {$unitNum}%", "%UNIT {$unitNum}%"]);
                    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                    if (empty($rows) && (int) $unitNum === 1) {
                        // Unit 1 starts at the book's first teaching pages.
                        $stmt = $db->prepare("SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) as content_preview, image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number > 8 AND LENGTH(content) > 300 ORDER BY page_number ASC LIMIT 2");
                        $stmt->execute([(int) $g, $subLike]);
                        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                    }
                } catch (\Exception $e) {
                    Log::warning('Unit summary per-grade search warning: ' . $e->getMessage());
                }
                foreach ($rows as $row) {
                    $key = "{$row['grade']}|{$row['subject']}|{$row['page_number']}";
                    if (!isset($seenPg[$key])) { $seenPg[$key] = true; $collected[] = $row; }
                }
            }
            if (!empty($collected)) {
                $this->exactMatched = true;
                return $collected;
            }
        }

        // 1a. Use indexed textbook_sections for exact Exercise, Example, or Unit lookup
        if ($hasSectionsTable && ($exNum || $exampleNum || $unitNum)) {
            $itemType = $exNum ? 'exercise' : ($exampleNum ? 'example' : 'unit');
            $itemNum  = $exNum ?? ($exampleNum ?? $unitNum);

            $secSql = "
                SELECT ts.grade, ts.subject, ts.page_number, ts.end_page_number
                FROM textbook_sections ts
                WHERE ts.grade IN ({$gradePlaceholders})
                  AND ts.item_type = ?
                  AND (ts.item_number = ? OR ts.item_number LIKE ?)
            ";
            $secParams = [...$grades, $itemType, $itemNum, "{$itemNum}%"];

            if (!empty($subjects)) {
                $subConds = implode(' OR ', array_fill(0, count($subjects), 'ts.subject LIKE ?'));
                $secSql .= " AND ({$subConds})";
                foreach ($subjects as $s) { $secParams[] = "%{$s}%"; }
            }

            if ($itemType === 'unit') {
                // Skip table-of-contents rows (unit listed on page ~4)
                $secSql .= " AND ts.page_number > 10";
            }

            try {
                if ($itemType === 'unit' && count($grades) > 1) {
                    // Multi-grade unit summary: take EACH selected grade's own unit
                    // start, not the 3 lowest pages across all grades (which showed
                    // only Grade 3/4 pages for a Grades 1-6 request).
                    $secRows = [];
                    $perGradeSql = str_replace("ts.grade IN ({$gradePlaceholders})", 'ts.grade = ?', $secSql)
                        . " ORDER BY ts.page_number ASC LIMIT 1";
                    $stmt = $db->prepare($perGradeSql);
                    foreach ($grades as $g) {
                        $stmt->execute([(int) $g, $itemType, $itemNum, "{$itemNum}%", ...array_slice($secParams, count($grades) + 3)]);
                        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                        if ($row) $secRows[] = $row;
                    }
                    if (!empty($secRows)) {
                        $this->exactMatched = true;
                        return $this->fetchPagesWithAdjacent($db, $secRows, max(4, count($secRows) * 2));
                    }
                } else {
                    $secSql .= " ORDER BY ts.page_number ASC LIMIT 3";
                    $stmt = $db->prepare($secSql);
                    $stmt->execute($secParams);
                    $secRows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                    if (!empty($secRows)) {
                        $this->exactMatched = true;
                        return $this->fetchPagesWithAdjacent($db, $secRows, 4);
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Indexed section search warning: ' . $e->getMessage());
            }
        }

        // 1b. Multiple Examples request ("give me examples", "2 examples", etc.)
        if ($hasSectionsTable && ($intent === 'give_example' || preg_match('/\bexamples?\b/i', $query))) {
            $topicTerm = trim($resolvedTopic ?: preg_replace('/\b(give|me|some|two|three|many|more|examples?|of|for|about|please)\b/i', '', $query));
            $ftsEx = $this->sanitizeFtsQuery($topicTerm ?: $query);
            try {
                // Find pages matching the topic that also contain indexed examples
                $exSql = "
                    SELECT DISTINCT tp.grade, tp.subject, tp.page_number, (tp.page_number + 1) as end_page_number
                    FROM textbook_fts fts
                    JOIN textbook_pages tp ON fts.rowid = tp.id
                    JOIN textbook_sections ts ON ts.grade = tp.grade AND ts.subject = tp.subject AND ts.page_number = tp.page_number
                    WHERE textbook_fts MATCH " . $db->quote($ftsEx) . "
                      AND tp.grade IN ({$gradePlaceholders})
                      AND ts.item_type = 'example'
                ";
                $exParams = [...$grades];
                if (!empty($subjects)) {
                    $subConds = implode(' OR ', array_fill(0, count($subjects), 'tp.subject LIKE ?'));
                    $exSql .= " AND ({$subConds})";
                    foreach ($subjects as $s) { $exParams[] = "%{$s}%"; }
                }
                $exSql .= " ORDER BY rank LIMIT 3";
                $stmt = $db->prepare($exSql);
                $stmt->execute($exParams);
                $exRows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                if (count($exRows) >= 1) {
                    return $this->fetchPagesWithAdjacent($db, $exRows, 5);
                }
            } catch (\Exception $e) {
                Log::warning('Multi-example search warning: ' . $e->getMessage());
            }
        }

        // 1c. Direct exact match fallback in textbook_pages
        if ($unitNum || $exNum) {
            $exactSql = "
                SELECT tp.grade, tp.subject, tp.page_number, tp.chapter,
                       SUBSTR(tp.content, 1, 4000) as content_preview,
                       tp.image_path
                FROM textbook_pages tp
                WHERE tp.grade IN ({$gradePlaceholders})
            ";
            $exactParams = [...$grades];

            if (!empty($subjects)) {
                $subConds = implode(' OR ', array_fill(0, count($subjects), 'tp.subject LIKE ?'));
                $exactSql .= " AND ({$subConds})";
                foreach ($subjects as $s) { $exactParams[] = "%{$s}%"; }
            }

            if ($unitNum) {
                $exactSql .= " AND (tp.chapter LIKE ? OR tp.content LIKE ?)";
                $exactParams[] = "%Unit {$unitNum}%";
                $exactParams[] = "%Unit {$unitNum}%";
            }

            if ($exNum) {
                $exactSql .= " AND tp.content LIKE ?";
                $exactParams[] = "%Exercise {$exNum}%";
            }

            $exactSql .= " ORDER BY tp.page_number ASC LIMIT 12";

            try {
                $stmt = $db->prepare($exactSql);
                $stmt->execute($exactParams);
                $exactResults = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                // LIKE '%Unit 1%' also matches Unit 10-19 and 'Exercise 1.2' matches 1.20 —
                // keep only exact numbers.
                $exactResults = array_values(array_filter($exactResults, function ($r) use ($unitNum, $exNum) {
                    $hay = ($r['chapter'] ?? '') . "\n" . ($r['content_preview'] ?? '');
                    if ($unitNum && !preg_match('/\bUnit\s*' . preg_quote($unitNum, '/') . '(?!\d)/i', $hay)) return false;
                    if ($exNum && !preg_match('/\bExercise\s*' . preg_quote(rtrim($exNum, '.'), '/') . '(?![\d])/i', $hay)) return false;
                    return true;
                }));
                if (!empty($exactResults)) {
                    $this->exactMatched = true;
                    return $this->expandAdjacentPages($db, $exactResults, 4);
                }
            } catch (\Exception $e) {
                Log::warning('Exact unit/exercise search warning: ' . $e->getMessage());
            }
        }

        // 2. Sanitize query for FTS5 according to searchMode ('phrase', 'and', or 'or')
        $ftsQuery = $this->sanitizeFtsQuery($query, $searchMode);
        $ftsModes = [$ftsQuery];

        foreach ($ftsModes as $ftsQuery) {
            try {
                if (count($grades) > 1) {
                    // When multiple levels/grades are selected (e.g. College L1-L4),
                    // gather top matches from EACH selected grade so L1 (Access), L2, L3 (SQL), L4 are all represented.
                    $results = [];
                    $perGradeLimit = count($grades) <= 5 ? 2 : 1;
                    foreach ($grades as $g) {
                        $gSql = "
                            SELECT tp.grade, tp.subject, tp.page_number, tp.chapter,
                                   SUBSTR(tp.content, 1, 4000) as content_preview,
                                   tp.image_path
                            FROM textbook_fts fts
                            JOIN textbook_pages tp ON fts.rowid = tp.id
                            WHERE textbook_fts MATCH " . $db->quote($ftsQuery) . "
                              AND tp.grade = ?
                        ";
                        $gParams = [(int) $g];
                        if (!empty($subjects)) {
                            $subjectConditions = implode(' OR ', array_fill(0, count($subjects), 'tp.subject LIKE ?'));
                            $gSql .= " AND ({$subjectConditions})";
                            foreach ($subjects as $s) {
                                $gParams[] = "%{$s}%";
                            }
                        }
                        $gSql .= " ORDER BY CASE WHEN tp.page_number > 12 AND tp.content NOT LIKE '%Table of Contents%' AND tp.content NOT LIKE '%Acknowledg%' AND tp.content NOT LIKE '%Preface%' AND tp.content NOT LIKE '%Foreword%' THEN 0 ELSE 1 END ASC, rank LIMIT {$perGradeLimit}";
                        $gStmt = $db->prepare($gSql);
                        $gStmt->execute($gParams);
                        foreach ($gStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                            $results[] = $row;
                        }
                    }
                    if (!empty($results)) {
                        return $this->expandAdjacentPages($db, $results, 10);
                    }
                } else {
                    $sql = "
                        SELECT tp.grade, tp.subject, tp.page_number, tp.chapter,
                               SUBSTR(tp.content, 1, 4000) as content_preview,
                               tp.image_path
                        FROM textbook_fts fts
                        JOIN textbook_pages tp ON fts.rowid = tp.id
                        WHERE textbook_fts MATCH " . $db->quote($ftsQuery) . "
                          AND tp.grade IN ({$gradePlaceholders})
                    ";
                    $params = [...$grades];

                    if (!empty($subjects)) {
                        $subjectConditions = implode(' OR ', array_fill(0, count($subjects), 'tp.subject LIKE ?'));
                        $sql .= " AND ({$subjectConditions})";
                        foreach ($subjects as $s) {
                            $params[] = "%{$s}%";
                        }
                    }

                    $sql .= " ORDER BY CASE WHEN tp.page_number > 12 AND tp.content NOT LIKE '%Table of Contents%' AND tp.content NOT LIKE '%Acknowledg%' AND tp.content NOT LIKE '%Preface%' AND tp.content NOT LIKE '%Foreword%' THEN 0 ELSE 1 END ASC, rank LIMIT 4";

                    $stmt = $db->prepare($sql);
                    $stmt->execute($params);
                    $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

                    if (!empty($results)) {
                        return $this->expandAdjacentPages($db, $results, 5);
                    }
                }
            } catch (\Exception $e) {
                Log::error('TextbookAI search error: ' . $e->getMessage());
            }
        }

        if ($searchMode !== 'or') {
            return [];
        }

        // Fallback to LIKE search if FTS returns nothing
        return $this->expandAdjacentPages($db, $this->likeSearch($db, $query, $grades, $subjects), 5);
    }

    /**
     * Fetch matched section pages plus their adjacent N+1 page so split exercises/examples are complete.
     */
    private function fetchPagesWithAdjacent(\PDO $db, array $sectionRows, int $maxTotal = 5): array
    {
        $collected = [];
        $seen = [];

        $stmt = $db->prepare("
            SELECT grade, subject, page_number, chapter,
                   SUBSTR(content, 1, 4000) as content_preview, image_path
            FROM textbook_pages
            WHERE grade = ? AND subject = ? AND page_number IN (?, ?)
            ORDER BY page_number ASC
        ");

        foreach ($sectionRows as $sec) {
            $p1 = (int) $sec['page_number'];
            $p2 = (int) ($sec['end_page_number'] ?? ($p1 + 1));
            $stmt->execute([$sec['grade'], $sec['subject'], $p1, $p2]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $key = "{$row['grade']}|{$row['subject']}|{$row['page_number']}";
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $collected[] = $row;
                    if (count($collected) >= $maxTotal) {
                        return $collected;
                    }
                }
            }
        }

        return $collected;
    }

    /**
     * Ensure the primary matched page also includes its adjacent next page (N+1) if available.
     */
    private function expandAdjacentPages(\PDO $db, array $pages, int $maxTotal = 5): array
    {
        if (empty($pages)) return [];

        $collected = [];
        $seen = [];
        foreach ($pages as $p) {
            $key = "{$p['grade']}|{$p['subject']}|{$p['page_number']}";
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $collected[] = $p;
            }
        }

        $first = $pages[0];
        $nextPageNum = (int) $first['page_number'] + 1;
        $nextKey = "{$first['grade']}|{$first['subject']}|{$nextPageNum}";

        if (!isset($seen[$nextKey]) && count($collected) < $maxTotal) {
            $stmt = $db->prepare("
                SELECT grade, subject, page_number, chapter,
                       SUBSTR(content, 1, 4000) as content_preview, image_path
                FROM textbook_pages
                WHERE grade = ? AND subject = ? AND page_number = ?
                LIMIT 1
            ");
            $stmt->execute([$first['grade'], $first['subject'], $nextPageNum]);
            $nextRow = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($nextRow) {
                array_splice($collected, 1, 0, [$nextRow]);
            }
        }

        return array_slice($collected, 0, $maxTotal);
    }

    private function handleGradePackExerciseRequest(string $question, array $grades, array $subjects, string $language): ?JsonResponse
    {
        $isAmharic = ($language === 'am' || preg_match('/[\x{1200}-\x{137F}]/u', $question));

        // 1. Grades: respect ALL selected grades (not just $grades[0]).
        $selectedGrades = array_values(array_unique(array_map('intval', $grades)));
        if (empty($selectedGrades)) $selectedGrades = [9];
        $gradeNum = $selectedGrades[0];

        // 2. Exercise number (e.g. 3.2); unit derives from it when absent.
        if (!preg_match('/(?i)exercise\s*([\d]+\.[\d]+|[\d]+)/', $question, $exMatch)) {
            return null; // no specific exercise -> general textbook search
        }
        $exSubNum = $exMatch[1];
        preg_match('/(?i)unit\s*(\d+)/', $question, $uMatch);
        $unitNum = isset($uMatch[1]) ? (int) $uMatch[1] : (int) explode('.', $exSubNum)[0];

        // 3. Subject detection (UI chip first, then question text; null means search all subjects).
        $subjectKey = null;
        $subjectMap = [
            'mathematics' => ['mathematics', 'maths', 'math', 'ሂሳብ'],
            'biology'     => ['biology', 'bio', 'ባዮሎጂ'],
            'chemistry'   => ['chemistry', 'chem', 'ኬሚስትሪ'],
            'physics'     => ['physics', 'ፊዚክስ'],
            'english'     => ['english', 'እንግሊዝኛ'],
            'amharic'     => ['amharic', 'አማርኛ'],
            'history'     => ['history', 'ታሪክ'],
            'geography'   => ['geography', 'ጂኦግራፊ'],
            'citizenship' => ['civics', 'citizenship', 'ዜግነት'],
            'economics'   => ['economics', 'ኢኮኖሚክስ'],
            'agriculture' => ['agriculture', 'ግብርና'],
            'information technology' => ['information technology', 'ict'],
            'general science' => ['general science', 'አጠቃላይ ሳይንስ'],
            'social studies' => ['social studies', 'ማህበራዊ'],
        ];
        if (!empty($subjects[0])) {
            $subjectKey = strtolower($subjects[0]);
        } else {
            $lowerQ = mb_strtolower($question);
            foreach ($subjectMap as $key => $aliases) {
                foreach ($aliases as $alias) {
                    if (mb_strpos($lowerQ, $alias) !== false) {
                        $subjectKey = $key;
                        break 2;
                    }
                }
            }
        }
        $subjectName = $subjectKey ? ucwords(str_replace('_', ' ', $subjectKey)) : '';

        // 4. Locate the exercise across ALL selected grades in textbook_sections.
        $db = $this->openDb();
        if (!$db) return null;
        $targetPageNum = null;
        $targetEndPageNum = null;
        try {
            $gradePh = implode(',', array_fill(0, count($selectedGrades), '?'));
            if ($subjectKey !== null) {
                $secStmt = $db->prepare("
                    SELECT grade, page_number, end_page_number, subject
                    FROM textbook_sections
                    WHERE grade IN ({$gradePh}) AND subject LIKE ? AND item_type = 'exercise'
                      AND item_number = ?
                    ORDER BY grade ASC, page_number ASC LIMIT 1
                ");
                $secStmt->execute([...$selectedGrades, "%{$subjectKey}%", $exSubNum]);
                $secFound = $secStmt->fetch(\PDO::FETCH_ASSOC);
            } else {
                // No subject specified: check if multiple subjects share this exercise number.
                $secStmt = $db->prepare("
                    SELECT grade, page_number, end_page_number, subject
                    FROM textbook_sections
                    WHERE grade IN ({$gradePh}) AND item_type = 'exercise'
                      AND item_number = ?
                    GROUP BY grade, subject
                    ORDER BY grade ASC, page_number ASC LIMIT 5
                ");
                $secStmt->execute([...$selectedGrades, $exSubNum]);
                $matches = $secStmt->fetchAll(\PDO::FETCH_ASSOC);
                if (count($matches) > 1) {
                    $options = array_map(fn($m) => "Grade {$m['grade']} {$m['subject']}", $matches);
                    $listStr = implode(', ', $options);
                    $msg = $isAmharic
                        ? "**Exercise {$exSubNum}** በብዙ መጽሐፎች ውስጥ ተገኝቷል ({$listStr})። እባክህ ከላይ የትምህርት ዓይነቱን ምረጥ ወይም በጥያቄህ ውስጥ ጥቀስ።"
                        : "**Exercise {$exSubNum}** appears in multiple books ({$listStr}). Please pick a subject at the top or name it in your question so I open the right book.";
                    return response()->json([
                        'success' => true,
                        'response' => $msg,
                        'provider' => 'ፊደልሊንክ AI',
                        'pages' => [],
                        'grades' => $selectedGrades,
                        'suggested_actions' => ['Explain more', 'Give example', 'Quiz me'],
                    ]);
                }
                $secFound = $matches[0] ?? null;
            }
            if ($secFound) {
                $gradeNum = (int) $secFound['grade'];
                $targetPageNum = (int) $secFound['page_number'];
                $targetEndPageNum = (int) ($secFound['end_page_number'] ?? ($targetPageNum + 1));
                $subjectName = (string) $secFound['subject'];
                $subjectKey = strtolower($subjectName);
            }
        } catch (\Exception $e) {
            Log::warning('Exercise section lookup warning: ' . $e->getMessage());
        }
        if ($targetPageNum === null) {
            return null; // unknown exercise -> general textbook search
        }

        // 5. Page refs for the exercise pages (Grades 1-12 images are all hosted in repo).
        $pagesRef = [];
        try {
            $stmt = $db->prepare("
                SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 300) as content_preview, image_path
                FROM textbook_pages
                WHERE grade = ? AND subject = ? AND page_number IN (?, ?)
                ORDER BY page_number ASC
            ");
            $stmt->execute([$gradeNum, $subjectName, $targetPageNum, $targetEndPageNum]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $pagesRef = $this->formatPageRefs($rows);
        } catch (\Exception $e) {
            Log::warning('Exercise page lookup error: ' . $e->getMessage());
        }

        // 6. Solve the REAL textbook questions with Gemini.
        $solved = $this->solveExerciseFromTextbook(
            $gradeNum, $subjectName, $subjectKey, $exSubNum,
            $targetPageNum, $targetEndPageNum, $isAmharic, $language
        );
        $providerName = 'ፊደልሊንክ AI Textbook Tutor';
        $bodyMarkdown = $solved;

        // 7. NO grade-pack fallback: pack items do not map to textbook
        //    exercise numbers and produced wrong-question answers
        //    (Exercise 2.1 answered with GCF/LCM). Honest fallback below.
        if ($bodyMarkdown === null) {
            // Exercise located but AI solving failed: show the real exercise
            // page image(s) with an honest note instead of wrong answers.
            $bodyMarkdown = $isAmharic
                ? "የExercise {$exSubNum} ጥያቄዎች ከታች ባለው የመጽሐፉ ገጽ ስዕል ላይ ይገኛሉ። መልሶቹን አሁን ማዘጋጀት አልተቻለም — እባክህ እንደገና ጠይቅ።"
                : "The Exercise {$exSubNum} questions are in the textbook page image below. I could not prepare the worked solutions right now — please ask again.";
            $providerName = 'ፊደልሊንክ AI Textbook Tutor';
        }

        // 8. Crop each exercise page to the exercise block only.
        $croppedPages = [];
        foreach ($pagesRef as $p) {
            if (!empty($p['has_image'])) {
                $crop = $this->locateExerciseCrop(
                    $gradeNum, $subjectName, $exSubNum,
                    (int) $p['page_number'],
                    (int) $p['page_number'] > $targetPageNum
                );
                if ($crop !== null) {
                    if (empty($crop['found'])) {
                        if ((int) $p['page_number'] !== $targetPageNum) {
                            continue; // exercise does not continue here
                        }
                    } else {
                        $p['crop_top']    = $crop['top'];
                        $p['crop_bottom'] = $crop['bottom'];
                    }
                }
            }
            $croppedPages[] = $p;
        }
        if (!empty($croppedPages)) {
            $pagesRef = $croppedPages;
        }

        $primaryPrintedPage = $this->printedByOffset((int) $gradeNum, (string) $subjectName, (int) $targetPageNum) ?? $targetPageNum;
        $header = $isAmharic
            ? "### 📝 {$gradeNum}ኛ ክፍል {$subjectName} — Exercise {$exSubNum} መልሶች\n"
              . "#### 🖼️ Exercise {$exSubNum} — የመጽሐፉ ገጽ ስዕል ከታች (ገጽ {$primaryPrintedPage})\n"
            : "### 📝 Grade {$gradeNum} {$subjectName} — Exercise {$exSubNum} Worked Solutions\n"
              . "#### 🖼️ Exercise {$exSubNum} — textbook page image below (Grade {$gradeNum} {$subjectName}, Page {$primaryPrintedPage})\n";

        return response()->json([
            'success'           => true,
            'response'          => $header . "\n" . $bodyMarkdown,
            'provider'          => $providerName,
            'pages'             => $pagesRef,
            'suggested_actions' => ['Explain more', 'Give 2 examples', 'Quiz me', 'Show textbook page'],
        ]);
    }

    private function solveExerciseFromTextbook(
        int $grade, string $subjectName, string $subjectKey, string $exNum,
        int $targetPage, int $endPage, bool $isAmharic, string $language
    ): ?string {
        $cacheKey = 'exsolve:' . hash('sha256', "{$grade}|{$subjectKey}|{$exNum}|{$language}");
        $cached = $this->getCachedResponse($cacheKey);
        if ($cached && !empty($cached['response'])) {
            return $cached['response'];
        }

        $db = $this->openDb();
        if (!$db) return null;

        try {
            $stmt = $db->prepare(
                "SELECT page_number, content FROM textbook_pages
                 WHERE grade = ? AND subject LIKE ? AND page_number BETWEEN ? AND ?
                 ORDER BY page_number ASC"
            );
            $stmt->execute([$grade, "%{$subjectKey}%", $targetPage, max($targetPage, $endPage)]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            Log::warning('Exercise textbook text lookup failed: ' . $e->getMessage());
            return null;
        }
        if (empty($rows)) return null;

        $pageText = '';
        foreach ($rows as $row) {
            $pageText .= "\n\n--- Textbook page {$row['page_number']} ---\n"
                . mb_substr($row['content'] ?? '', 0, 6000);
        }
        if (mb_strlen(trim($pageText)) < 100) return null;

        $langInstruction = $isAmharic
            ? 'Write the explanations in Amharic (keep math symbols and numbers as they are).'
            : 'Write in clear simple English.';
        $prompt = "You are a Grade {$grade} {$subjectName} teacher. Below is raw text extracted from the Ethiopian Grade {$grade} {$subjectName} textbook pages containing Exercise {$exNum}.\n"
            . "TASK: Find ONLY the questions that belong to Exercise {$exNum} and solve them. "
            . "IMPORTANT: the 'Exercise {$exNum}' heading itself is often MISSING from extracted text (colored banner) — the numbered questions on these pages ARE the exercise questions even without a visible heading. "
            . "Ignore lesson explanation text, Examples (with solutions), Activities, and questions belonging to a different exercise number. "
            . "The exercise may continue onto the next page.\n"
            . "Solve EACH question of Exercise {$exNum} completely and correctly. {$langInstruction}\n"
            . "Use exactly this markdown format for each question:\n"
            . "#### 🔹 Question N\n**<question text exactly as in the book>**\n"
            . "**✅ Correct Answer**:\n<final answer>\n"
            . "**🧮 Formula / Working**: `<working>`\n"
            . "**📝 Step-by-Step Explanation**:\n<short clear steps>\n---\n"
            . "If a question has lettered options (A/B/C/D) or True/False choices, solve it silently first, then give the LETTER plus the EXACT option text copied word-for-word, and verify the letter truly belongs to that text (check every number, e.g. 6 to 15 is not 6 to 16) before writing the answer. If the book text prints a duplicated or missing option label, say so and give the correct option text with its intended letter by position. "
            . "Do not invent questions. Do not add questions from other exercises. "
            . "Only if there are NO numbered exercise questions at all in the text below, reply with exactly: NOT_FOUND\n\n"
            . "TEXTBOOK TEXT:{$pageText}";

        try {
            $resp = $this->aiRouter->ask($prompt, [
                'language'    => $language,
                'skip_ollama' => !(bool) config('services.ollama.enabled'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Exercise textbook solve failed: ' . $e->getMessage());
            return null;
        }

        if (empty($resp['success']) || empty($resp['response'])) return null;
        if (str_contains($resp['provider'] ?? '', 'EduLink Educational AI')) return null;
        $answer = trim($resp['response']);
        if (str_contains($answer, 'NOT_FOUND') || mb_strlen($answer) < 200) {
            Log::warning("Exercise textbook solve rejected for ex={$exNum}: " . substr($answer, 0, 120));
            return null;
        }

        $this->saveCachedResponse($cacheKey, $answer, $resp['provider'] ?? 'gemini-exercise-solve');
        return $answer;
    }

    /**
     * Locate the Exercise block on one page image using Gemini vision.
     * Returns ['found' => bool, 'top' => float, 'bottom' => float] with
     * top/bottom as fractions of page height, or null when it cannot be
     * determined (app then shows the full page). Results are cached in
     * ai_cache so each exercise page is located only once.
     */
    private function locateExerciseCrop(int $grade, string $subject, string $exNum, int $page, bool $isContinuation = false): ?array
    {
        $cacheKey = 'crop3:' . hash('sha256', "{$grade}|{$subject}|{$exNum}|{$page}|" . ($isContinuation ? 'cont' : 'start'));
        $cached = $this->getCachedResponse($cacheKey);
        if ($cached && !empty($cached['response'])) {
            $decoded = json_decode($cached['response'], true);
            if (is_array($decoded) && array_key_exists('found', $decoded)) {
                return $decoded;
            }
        }

        $apiKey = config('services.gemini.api_key');
        if (!$apiKey) return null;

        // Page image bytes: local file when present, else the GitHub copy.
        $imageBytes = null;
        $db = $this->openDb();
        $imagePath = null;
        if ($db) {
            try {
                $stmt = $db->prepare("SELECT image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number = ? LIMIT 1");
                $stmt->execute([$grade, "%{$subject}%", $page]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                $imagePath = $row['image_path'] ?? null;
            } catch (\Exception $e) {
                // fall through to constructed path
            }
        }
        if (!$imagePath) {
            $subjectDir = str_replace([' ', '&'], ['_', 'and'], $subject);
            $imagePath = "grade_{$grade}/{$subjectDir}/p" . str_pad($page, 4, '0', STR_PAD_LEFT) . ".jpg";
        }
        $localFile = $this->imagesBasePath . '/' . $imagePath;
        if (file_exists($localFile)) {
            $imageBytes = @file_get_contents($localFile);
        } else {
            try {
                $resp = Http::timeout(20)->get(
                    "https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/{$imagePath}"
                );
                if ($resp->successful()) {
                    $imageBytes = $resp->body();
                } else {
                    Log::warning("Exercise crop image HTTP {$resp->status()}: {$imagePath}");
                }
            } catch (\Throwable $e) {
                Log::warning('Exercise crop image download failed: ' . $e->getMessage());
            }
        }
        if (!$imageBytes) return null;

        if ($isContinuation) {
            // Exercise started on the previous page and continues here:
            // no heading on this page, numbered questions at the top.
            $prompt = "This textbook page CONTINUES 'Exercise {$exNum}' from the previous page. "
                . "There is NO exercise heading on this page. The numbered questions at the TOP of the page belong to Exercise {$exNum}. "
                . "Return the bounding box of those continuation questions only: from the first question at the top "
                . "to the end of the last exercise question, stopping before the next section heading, Activity, Example, or Theorem. "
                . "Only reply found = false if the top of the page clearly starts a new section with no exercise questions. "
                . "Coordinates use the 0-1000 scale: box_2d = [ymin, xmin, ymax, xmax]. "
                . "Reply with ONLY this JSON, no other text: {\"found\": true, \"box_2d\": [80, 0, 380, 1000]}";
        } else {
        $prompt = "Locate the exercise block 'Exercise {$exNum}' on this textbook page image. "
            . "Its heading is often a colored box or banner with the text 'Exercise {$exNum}', followed by numbered questions. "
            . "The heading may also be absent and the numbered exercise questions may start directly, sometimes at the very top of the page. "
            . "Return the bounding box of the WHOLE exercise block: from the top of the heading to the end of the LAST question, "
            . "stopping before the next lesson/section heading. "
            . "If the page top continues exercise questions from the previous page (no heading), the box starts at the very top (ymin = 0) "
            . "and ends where those questions end. "
            . "If this page contains no part of Exercise {$exNum}, reply found = false. "
            . "The box must TIGHTLY bound only the exercise block — never return the whole page [0,0,1000,1000]. "
            . "Coordinates use the 0-1000 scale: box_2d = [ymin, xmin, ymax, xmax]. "
            . "Reply with ONLY this JSON, no other text: {\"found\": true, \"box_2d\": [100, 0, 420, 1000]}";
        }

        try {
            // Same model candidates as AiRouterService::callGemini — the
            // configured model name alone may not resolve.
            $primary = config('services.gemini.model', 'gemini-2.5-flash');
            $candidates = ['gemini-2.5-flash', 'gemini-flash-latest', 'gemini-flash-lite-latest'];
            if ($primary && !str_starts_with($primary, 'gemini-1.5') && !in_array($primary, $candidates, true)) {
                $candidates[] = $primary;
            }
            $response = null;
            foreach ($candidates as $model) {
                $response = Http::withHeaders([
                    'X-goog-api-key' => $apiKey,
                    'Content-Type'   => 'application/json',
                ])->timeout(30)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                    [
                        'contents' => [[
                            'role'  => 'user',
                            'parts' => [
                                ['text' => $prompt],
                                ['inline_data' => [
                                    'mime_type' => 'image/jpeg',
                                    'data'      => base64_encode($imageBytes),
                                ]],
                            ],
                        ]],
                        'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 200, 'responseMimeType' => 'application/json'],
                    ]
                );
                if ($response->successful()) break;
                Log::warning("Exercise crop vision call failed ({$model}): HTTP " . $response->status());
            }
            if (!$response || !$response->successful()) {
                return null;
            }
            $rawText = $response->json('candidates.0.content.parts.0.text') ?? '';
            $rawText = trim(str_replace(['```json', '```'], '', $rawText));
            // Extract the first JSON object even if the model added prose.
            if (preg_match('/\{.*\}/s', $rawText, $jsonMatch)) {
                $rawText = $jsonMatch[0];
            }
            $decoded = json_decode($rawText, true);
            if (!is_array($decoded) || !array_key_exists('found', $decoded)) {
                Log::warning('Exercise crop vision unparseable reply: ' . substr($rawText, 0, 200));
                return null;
            }
            Log::info("Exercise crop raw: grade={$grade} subject={$subject} ex={$exNum} page={$page} reply="
                . substr(json_encode($decoded), 0, 160));
            if (empty($decoded['found'])) {
                $result = ['found' => false, 'top' => 0.0, 'bottom' => 1.0];
            } else {
                if (!empty($decoded['box_2d']) && is_array($decoded['box_2d']) && count($decoded['box_2d']) >= 3) {
                    // Gemini grounding format: [ymin, xmin, ymax, xmax], 0-1000.
                    $top    = ((float) $decoded['box_2d'][0]) / 1000.0;
                    $bottom = ((float) $decoded['box_2d'][2]) / 1000.0;
                } else {
                    $top    = (float) ($decoded['top'] ?? 0);
                    $bottom = (float) ($decoded['bottom'] ?? 1);
                    if ($top > 1.0 || $bottom > 1.0) { // percent scale
                        $top /= 100.0;
                        $bottom /= 100.0;
                    }
                }
                $top    = max(0.0, min(0.95, $top));
                $bottom = max(0.05, min(1.0, $bottom));
                if ($bottom < $top) {
                    [$top, $bottom] = [$bottom, $top];
                }
                // Small safety margins so nothing is cut off.
                $top    = max(0.0, $top - 0.02);
                $bottom = min(1.0, $bottom + 0.02);
                if ($bottom - $top < 0.05) {
                    Log::warning("Exercise crop band too thin: top={$top} bottom={$bottom}");
                    return null;
                }
                if ($bottom - $top > 0.85) {
                    // Vision returned (nearly) the whole page — not a real
                    // location. Reject without caching so the next ask retries.
                    Log::warning("Exercise crop band too large: top={$top} bottom={$bottom}");
                    return null;
                }
                $result = ['found' => true, 'top' => round($top, 3), 'bottom' => round($bottom, 3)];
            }
            Log::info("Exercise crop located: grade={$grade} subject={$subject} ex={$exNum} page={$page} found="
                . (!empty($result['found']) ? 'yes' : 'no')
                . ' top=' . ($result['top'] ?? '-') . ' bottom=' . ($result['bottom'] ?? '-'));
            // Cache only positive locations; a wrong "not found" must not
            // stick — retry on the next ask.
            if (!empty($result['found'])) {
                $this->saveCachedResponse($cacheKey, json_encode($result), 'gemini-vision-crop');
            }
            return $result;
        } catch (\Throwable $e) {
            Log::warning('Exercise crop locate failed: ' . $e->getMessage());
            return null;
        }
    }

    private function likeSearch(\PDO $db, string $query, array $grades, array $subjects): array
    {
        $gradePlaceholders = implode(',', array_fill(0, count($grades), '?'));

        // Filter to meaningful words only (length >= 2, strip punctuation)
        $rawWords = explode(' ', preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query));
        $stopWords = ['a', 'an', 'and', 'are', 'about', 'by', 'do', 'does',
            'explain', 'for', 'help', 'how', 'i', 'in', 'is', 'it', 'me',
            'of', 'on', 'please', 'tell', 'that', 'the', 'this', 'to', 'was',
            'what', 'when', 'where', 'which', 'with', 'would', 'you'];
        $words = array_values(array_filter($rawWords,
            fn($w) => mb_strlen(trim($w)) >= 3 && !in_array(mb_strtolower(trim($w)), $stopWords, true)));
        $words = array_slice($words, 0, 5);

        if (empty($words)) {
            // No usable words — return empty rather than SQL error
            return [];
        }

        $conditions = implode(' AND ', array_map(fn($w) => "content LIKE ?", $words));

        $sql = "SELECT grade, subject, page_number, chapter,
                       SUBSTR(content, 1, 1500) as content_preview, image_path
                FROM textbook_pages
                WHERE grade IN ({$gradePlaceholders})
                  AND ({$conditions})";

        $params = [...$grades, ...array_map(fn($w) => "%{$w}%", $words)];

        if (!empty($subjects)) {
            $subjectConds = implode(' OR ', array_fill(0, count($subjects), 'subject LIKE ?'));
            $sql .= " AND ({$subjectConds})";
            foreach ($subjects as $s) {
                $params[] = "%{$s}%";
            }
        }

        $sql .= " ORDER BY CASE WHEN page_number > 10 AND content NOT LIKE '%Table of Contents%' THEN 0 ELSE 1 END ASC, page_number ASC LIMIT 4";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (!empty($rows) || count($words) <= 1) {
            return $rows;
        }

        // OR fallback if strict AND found nothing (e.g. "Newton laws of motion")
        $orConditions = implode(' OR ', array_map(fn($w) => "content LIKE ?", $words));
        $orSql = "SELECT grade, subject, page_number, chapter,
                         SUBSTR(content, 1, 1500) as content_preview, image_path
                  FROM textbook_pages
                  WHERE grade IN ({$gradePlaceholders})
                    AND ({$orConditions})";
        $orParams = [...$grades, ...array_map(fn($w) => "%{$w}%", $words)];
        if (!empty($subjects)) {
            $subjectConds = implode(' OR ', array_fill(0, count($subjects), 'subject LIKE ?'));
            $orSql .= " AND ({$subjectConds})";
            foreach ($subjects as $s) {
                $orParams[] = "%{$s}%";
            }
        }
        $orSql .= " ORDER BY CASE WHEN page_number > 10 AND content NOT LIKE '%Table of Contents%' THEN 0 ELSE 1 END ASC, page_number ASC LIMIT 4";
        $orStmt = $db->prepare($orSql);
        $orStmt->execute($orParams);
        return $orStmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function buildCacheKey(string $question, array $grades, array $subjects, string $language): string
    {
        $g = $grades;
        sort($g);
        $s = array_map('strtolower', $subjects);
        sort($s);
        $normQ = strtolower(trim(preg_replace('/\s+/', ' ', $question)));
        return hash('sha256', implode('|', [$normQ, implode(',', $g), implode(',', $s), $language]));
    }

    private function getCachedResponse(string $cacheKey): ?array
    {
        $db = $this->openDb();
        if (!$db) return null;
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS ai_cache (cache_key TEXT PRIMARY KEY, response TEXT NOT NULL, provider TEXT, created_at TEXT DEFAULT (datetime('now')))");
            $stmt = $db->prepare("SELECT response, provider FROM ai_cache WHERE cache_key = ? LIMIT 1");
            $stmt->execute([$cacheKey]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Exception $e) {
            return null;
        }
    }

    private function saveCachedResponse(string $cacheKey, string $response, string $provider): void
    {
        $db = $this->openDb();
        if (!$db || trim($response) === '') return;
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS ai_cache (cache_key TEXT PRIMARY KEY, response TEXT NOT NULL, provider TEXT, created_at TEXT DEFAULT (datetime('now')))");
            $stmt = $db->prepare("INSERT OR REPLACE INTO ai_cache (cache_key, response, provider, created_at) VALUES (?, ?, ?, datetime('now'))");
            $stmt->execute([$cacheKey, $response, $provider]);
        } catch (\Exception $e) {
            Log::warning('AI cache write warning: ' . $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  TUTOR MODE: "explain page 12", "I did not understand this part", memory
    // ─────────────────────────────────────────────────────────────────────────

    /** "page 12", "p. 12", "pages 12-14", "12th page", "ገጽ 12" => ['start'=>12,'end'=>12] */
    private function parsePageRequest(string $q): ?array
    {
        $patterns = [
            '/\b(?:pages?|pgs?|p)\.?\s*(?:no\.?|number|num\.?|#)?\s*(\d{1,4})(?:\s*(?:-|\x{2013}|to|and|&)\s*(\d{1,4}))?(?!\d)/iu',
            '/ገ[ጽፅ]\s*(?:ቁጥር\s*)?(\d{1,4})(?:\s*(?:-|\x{2013}|እስከ)\s*(\d{1,4}))?/u',
            '/\b(\d{1,4})\s*(?:st|nd|rd|th)\s+page\b/iu',
            '/(\d{1,4})\s*ኛ?\s*ገ[ጽፅ]/u',
        ];
        foreach ($patterns as $pat) {
            if (preg_match($pat, $q, $m)) {
                $start = (int) $m[1];
                $end = (isset($m[2]) && $m[2] !== '') ? (int) $m[2] : $start;
                if ($start < 1 || $start > 2000) continue;
                if ($end < $start) $end = $start;
                if ($end - $start > 2) $end = $start + 2; // at most 3 pages at once
                return ['start' => $start, 'end' => $end];
            }
        }
        return null;
    }

    /** "ምሳሌ 1", "example 2", "መልመጃ 2.1", "exercise 3" => ['kind'=>..., 'num'=>'1', 'label'=>'ምሳሌ 1'] */
    private function parseItemRef(string $q): ?array
    {
        if (preg_match('/(ምሳሌ|መልመጃ|ተግባር|example|exercise|activity)\s*(\d{1,2}(?:\.\d{1,2})?)/iu', $q, $m)) {
            return ['kind' => mb_strtolower($m[1]), 'num' => $m[2], 'label' => $m[1] . ' ' . $m[2]];
        }
        return null;
    }

    /** "ምዕራፍ 2", "ምዕራፍ ሁለት", "Unit 3", "Chapter 4" => unit number */
    private function parseUnitRef(string $q): ?int
    {
        $amWords = ['አንድ' => 1, 'ሁለት' => 2, 'ሶስት' => 3, 'ሦስት' => 3, 'አራት' => 4, 'አምስት' => 5, 'ስድስት' => 6, 'ሰባት' => 7, 'ስምንት' => 8, 'ዘጠኝ' => 9, 'አስር' => 10, 'አሥር' => 10];
        if (preg_match('/ምዕራፍ\s*(\d{1,2})/u', $q, $m)) return (int) $m[1];
        if (preg_match('/ምዕራፍ\s*(' . implode('|', array_keys($amWords)) . ')/u', $q, $m)) return $amWords[$m[1]];
        if (preg_match('/\b(?:unit|chapter)\s*(\d{1,2})\b/iu', $q, $m)) return (int) $m[1];
        return null;
    }

    /** PDF page range [start,end] of a unit, from unit-start markers in page text. */
    private function unitRangePdf(int $grade, string $subject, int $unitNum): ?array
    {
        $db = $this->openDb();
        if (!$db) return null;
        $stmt = $db->prepare("SELECT page_number, SUBSTR(content, 1, 1200) AS c FROM textbook_pages WHERE grade = ? AND subject LIKE ? ORDER BY page_number");
        $stmt->execute([$grade, "%{$subject}%"]);
        $amWords = [1 => 'አንድ', 2 => 'ሁለት', 3 => 'ሶስት', 4 => 'አራት', 5 => 'አምስት', 6 => 'ስድስት', 7 => 'ሰባት', 8 => 'ስምንት', 9 => 'ዘጠኝ', 10 => 'አስር'];
        $enWords = [1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR', 5 => 'FIVE', 6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE', 10 => 'TEN', 11 => 'ELEVEN', 12 => 'TWELVE'];
        $starts = [];
        $maxPage = 0;
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $pn = (int) $row['page_number'];
            $maxPage = max($maxPage, $pn);
            $head = (string) $row['c'];
            foreach ($amWords as $n => $w) {
                if (isset($starts[$n])) continue;
                if (preg_match('/ምዕራፍ\s*' . $w . '\b/u', $head) || preg_match('/ምዕራፍ\s*' . $n . '(?!\d)/u', $head)) { $starts[$n] = $pn; break; }
            }
            foreach ($enWords as $n => $w) {
                if (isset($starts[$n])) continue;
                if (preg_match('/\b(?:UNIT|Unit|CHAPTER|Chapter)\s+' . $w . '\b/', $head) || preg_match('/\b(?:UNIT|Unit|CHAPTER|Chapter)\s+' . $n . '(?!\d)/', $head)) { $starts[$n] = $pn; break; }
            }
            // Amharic unit opener page: "የምዕራፉ የመማር" without a number — next unclaimed unit in order.
            if (mb_strpos($head, 'የምዕራፉ የመማር') !== false) {
                $next = 1;
                while (isset($starts[$next])) $next++;
                if (!in_array($pn, $starts, true)) $starts[$next] = $pn;
            }
        }
        if (!isset($starts[$unitNum])) return null;
        $start = $starts[$unitNum];
        $end = $maxPage;
        foreach ($starts as $n => $s) { if ($s > $start && $s - 1 < $end) $end = $s - 1; }
        return [$start, $end];
    }

    /** Find the page whose text contains the item heading, within a PDF range. Returns page row + next page row. */
    private function findItemPages(int $grade, string $subject, array $item, int $fromPdf, int $toPdf): array
    {
        $db = $this->openDb();
        if (!$db) return [];
        $kind = $item['kind'];
        $num = preg_quote($item['num'], '/');
        $kindAlt = $kind === 'ምሳሌ' ? 'ምሳሌ' : ($kind === 'መልመጃ' ? 'መልመጃ' : ($kind === 'ተግባር' ? 'ተግባር' : '(?:example|exercise|activity)'));
        $rx = '/' . $kindAlt . '\s*' . $num . '(?![\d.])/iu';
        $stmt = $db->prepare("SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) AS content_preview, image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number BETWEEN ? AND ? ORDER BY page_number");
        $stmt->execute([$grade, "%{$subject}%", $fromPdf, $toPdf]);
        $found = null;
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            if (preg_match($rx, (string) $row['content_preview'])) { $found = $row; break; }
        }
        if (!$found) return [];
        $pages = [$found];
        $nx = $db->prepare("SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) AS content_preview, image_path FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number = ? LIMIT 1");
        $nx->execute([$grade, "%{$subject}%", (int) $found['page_number'] + 1]);
        $next = $nx->fetch(\PDO::FETCH_ASSOC);
        if ($next) $pages[] = $next;
        return $pages;
    }

    /** "page 12 Biology" typed with the subject chip on All: find the subject in the sentence. */
    private function inferSubjectFromQuestion(string $question, array $grades): string
    {
        $db = $this->openDb();
        if (!$db) return '';
        $gList = array_values(array_unique(array_map('intval', $grades)));
        if (empty($gList)) return '';
        $ph = implode(',', array_fill(0, count($gList), '?'));
        $stmt = $db->prepare("SELECT DISTINCT subject FROM textbook_pages WHERE grade IN ({$ph})");
        $stmt->execute($gList);
        $subjects = array_map(fn($r) => (string) $r['subject'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        usort($subjects, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // longest name first
        $low = mb_strtolower($question);
        foreach ($subjects as $sub) {
            if ($sub !== '' && mb_strpos($low, mb_strtolower($sub)) !== false) return $sub;
        }
        if (preg_match('/\\bmaths?\\b/i', $question)) {
            foreach ($subjects as $sub) if (stripos($sub, 'math') !== false) return $sub;
        }
        return '';
    }

    /** Pull the quoted / referenced sentence out of "when you say '...' I didn't understand". */
    private function extractFocusPhrase(string $q): string
    {
        if (preg_match('/[\x{201C}"\x{2018}\x{00AB}]([^\x{201D}"\x{2019}\x{00BB}\n]{3,200})[\x{201D}"\x{2019}\x{00BB}]/u', $q, $m)) {
            return trim($m[1]);
        }
        if (preg_match('/(?:when you (?:say|said|mention(?:ed)?|write|wrote)|you (?:said|mentioned|wrote)|the part (?:about|where|that says|that|of)|ያልከው|ያልሽው)\s*[:,\-]?\s*(.{3,200}?)(?:[.?!]|\s+(?:i|I)\s+(?:did|do|don|can)|$)/iu', $q, $m)) {
            $phrase = trim($m[1], " \t,-:");
            return $phrase;
        }
        return '';
    }

    /**
     * Decide whether this message is a tutor-style request.
     * Returns ['mode' => page_explain|followup_part|simplify|null, ...]
     */
    private function detectTutorMode(string $question, array $history, array $lastPages): array
    {
        $page = $this->parsePageRequest($question);
        $item = $this->parseItemRef($question);
        $unit = $this->parseUnitRef($question);
        if ($page !== null) {
            // "ገፅ 37 ምሳሌ 1": the named example/exercise may start on the next
            // printed page, so include it and focus the answer on that item.
            $phrase = '';
            if ($item !== null) {
                $phrase = $item['label'];
                $page['end'] = min($page['end'] + 1, $page['start'] + 2);
            }
            return ['mode' => 'page_explain', 'start' => $page['start'], 'end' => $page['end'], 'phrase' => $phrase, 'unit' => $unit, 'item' => $item];
        }
        if ($unit !== null && $item !== null) {
            // "ምዕራፍ 2 ምሳሌ 1" without a page: find that exact item inside that unit.
            return ['mode' => 'item_lookup', 'unit' => $unit, 'item' => $item, 'phrase' => $item['label']];
        }

        $confused = (bool) preg_match(
            '/(?:didn.?t|did not|don.?t|do not|can.?t|cannot|couldn.?t|not able to)\s+(?:really\s+)?(?:understand|get|follow)|confus|not clear|unclear|too (?:hard|difficult|complex)|simpler|simple words|more simply|easier|explain (?:it )?again|once more|አልገባኝም|አይገባኝም|ግልጽ አይደለም|በቀላሉ|እንደገና አስረዳ/iu',
            $question
        );
        $partRef = (bool) preg_match(
            '/when you (?:say|said|mention(?:ed)?|write|wrote)|you (?:said|mentioned|wrote)|this part|that part|the part|this line|that line|this sentence|this word|that word|this step|that step|this one|that one|ይህ ክፍል|ይህ ቃል|ያልከው|ያልሽው/iu',
            $question
        );

        $hasPrev = !empty($lastPages);
        if (!$hasPrev) {
            foreach (array_reverse($history) as $m) {
                if (($m['role'] ?? '') === 'assistant' && trim((string) ($m['content'] ?? '')) !== '') { $hasPrev = true; break; }
            }
        }

        $topicWords = preg_split('/\s+/u', $this->extractTopic($question), -1, PREG_SPLIT_NO_EMPTY);
        if ($hasPrev && ($partRef || ($confused && count($topicWords) === 0))) {
            return ['mode' => 'followup_part', 'phrase' => $this->extractFocusPhrase($question)];
        }
        if ($confused && $this->extractTopic($question) !== '') {
            return ['mode' => 'simplify', 'phrase' => ''];
        }
        return ['mode' => null, 'phrase' => ''];
    }

    private function sanitizeLastPages($raw): array
    {
        $out = [];
        $seen = [];
        foreach (array_slice(is_array($raw) ? $raw : [], 0, 6) as $r) {
            if (!is_array($r)) continue;
            $g = (int) ($r['grade'] ?? 0);
            $subj = trim((string) ($r['subject'] ?? ''));
            $pg = (int) ($r['page_number'] ?? 0);
            if ($g < 1 || $g > 17 || $subj === '' || $pg < 1 || $pg > 5000 || preg_match('#[/\\\\]|\.\.#', $subj)) continue;
            $k = "{$g}|{$subj}|{$pg}";
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = ['grade' => $g, 'subject' => $subj, 'page_number' => $pg];
        }
        return $out;
    }

    private function pdfPageFromPrinted(int $grade, string $subject, int $printed): int
    {
        $map = $this->loadOffsetMap();
        return $printed + ($map[$grade . '|' . mb_strtolower($subject)] ?? 0);
    }

    /** Load the page(s) the student typed as BOOK page numbers (e.g. "page 12"). */
    private function fetchPrintedPages(array $grades, string $subject, int $startPrinted, int $endPrinted): array
    {
        $result = ['pages' => [], 'maxPrinted' => null];
        $db = $this->openDb();
        if (!$db) return $result;
        $gList = array_values(array_unique(array_map('intval', $grades)));
        if (empty($gList)) return $result;

        $stmt = $db->prepare(
            "SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) AS content_preview, image_path
             FROM textbook_pages WHERE grade = ? AND subject LIKE ? AND page_number = ?
             ORDER BY (subject = ?) DESC LIMIT 1"
        );
        $mx = $db->prepare("SELECT MAX(page_number) AS m FROM textbook_pages WHERE grade = ? AND subject LIKE ?");

        foreach ($gList as $grade) {
            for ($pr = $startPrinted; $pr <= $endPrinted; $pr++) {
                $pdf = $this->pdfPageFromPrinted($grade, $subject, $pr);
                $stmt->execute([$grade, "%{$subject}%", $pdf, $subject]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                if ($row) $result['pages'][] = $row;
            }
            if ($result['maxPrinted'] === null) {
                $mx->execute([$grade, "%{$subject}%"]);
                $m = $mx->fetch(\PDO::FETCH_ASSOC);
                if ($m && $m['m'] !== null) {
                    $off = $this->loadOffsetMap()[$grade . '|' . mb_strtolower($subject)] ?? 0;
                    $result['maxPrinted'] = max(1, (int) $m['m'] - $off);
                }
            }
            if (!empty($result['pages'])) break;
        }
        return $result;
    }

    /** Re-load pages the previous answer used (exact grade/subject/page from the client). */
    private function fetchPagesByRefs(array $refs): array
    {
        $db = $this->openDb();
        if (!$db || empty($refs)) return [];
        $stmt = $db->prepare(
            "SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 4000) AS content_preview, image_path
             FROM textbook_pages WHERE grade = ? AND subject = ? AND page_number = ? LIMIT 1"
        );
        $pages = [];
        foreach ($refs as $r) {
            $stmt->execute([$r['grade'], $r['subject'], $r['page_number']]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row) $pages[] = $row;
        }
        return $pages;
    }

    /** Put the page that contains the confusing phrase first. */
    private function reorderPagesByPhrase(array $pages, string $phrase): array
    {
        if ($phrase === '' || count($pages) < 2) return $pages;
        $words = [];
        foreach (preg_split('/\s+/u', mb_strtolower($phrase)) as $w) {
            $w = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
            if (mb_strlen($w) >= 3) $words[$w] = true;
        }
        $words = array_keys($words);
        $scored = [];
        foreach ($pages as $i => $p) {
            $low = mb_strtolower((string) ($p['content_preview'] ?? ''));
            $sc = 0;
            foreach ($words as $w) if (mb_strpos($low, $w) !== false) $sc++;
            $scored[] = [$sc, $i, $p];
        }
        usort($scored, fn($a, $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
        return array_map(fn($x) => $x[2], $scored);
    }

    /** Base64 JPEG of a textbook page (local file, or the GitHub copy on hosted servers). */
    private function loadPageImageBase64(array $p): ?string
    {
        $grade = (int) $p['grade'];
        $subject = (string) $p['subject'];
        $page = (int) $p['page_number'];
        $key = 'pgimg:' . $grade . ':' . md5($subject) . ':' . $page;
        try {
            $c = Cache::get($key);
            if (is_string($c) && $c !== '') return $c;
        } catch (\Throwable $e) {
            // cache unavailable: continue without it
        }

        $pad = str_pad((string) $page, 4, '0', STR_PAD_LEFT);
        $subjectDir = str_replace([' ', '&'], ['_', 'and'], $subject);
        $rel = ltrim(str_replace('\\', '/', (string) ($p['image_path'] ?? '')), '/');
        $candidates = [];
        if ($rel !== '' && !str_contains($rel, '..')) {
            $candidates[] = $rel;
            $pos = strpos($rel, 'page_images/');
            if ($pos !== false) $candidates[] = substr($rel, $pos + 12);
        }
        $candidates[] = "grade_{$grade}/{$subjectDir}/p{$pad}.jpg";
        $candidates = array_values(array_unique($candidates));

        $bytes = null;
        foreach ($candidates as $c) {
            $path = $this->imagesBasePath . '/' . $c;
            if (is_file($path)) { $bytes = @file_get_contents($path); break; }
        }
        if ($bytes === null || $bytes === false) {
            $bytes = null;
            foreach ($candidates as $c) {
                try {
                    $url = 'https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/'
                        . implode('/', array_map('rawurlencode', explode('/', $c)));
                    $r = Http::timeout(12)->get($url);
                    if ($r->successful() && strlen($r->body()) > 2000) { $bytes = $r->body(); break; }
                } catch (\Throwable $e) {
                    // try next candidate
                }
            }
        }
        if ($bytes === null || strlen($bytes) > 4500000) return null;

        $b64 = base64_encode($bytes);
        try {
            if (strlen($b64) < 900000) Cache::put($key, $b64, 86400);
        } catch (\Throwable $e) {
            // ignore cache write failure
        }
        return $b64;
    }

    private function collectPageImages(array $pages, int $max = 2): array
    {
        $images = [];
        foreach (array_slice($pages, 0, $max) as $p) {
            $b64 = $this->loadPageImageBase64($p);
            if ($b64 !== null) $images[] = ['mime' => 'image/jpeg', 'data' => $b64];
        }
        return $images;
    }

    /** Last few turns, so the AI "remembers" what was already explained. */
    private function buildConversationBlock(array $history, string $question): string
    {
        $turns = [];
        $items = array_slice($history, -7);
        $n = count($items);
        foreach ($items as $i => $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'Tutor' : 'Student';
            $text = trim((string) ($m['content'] ?? ''));
            if ($text === '') continue;
            // the current question is sent again as the last history item: skip it
            if ($i === $n - 1 && $role === 'Student' && strcasecmp($text, trim($question)) === 0) continue;
            $text = preg_replace('/\[\[SOURCE:\d+\]\]/', '', $text);
            $text = preg_replace('/\s+/u', ' ', $text);
            $limit = $role === 'Tutor' ? 2500 : 400;
            if (mb_strlen($text) > $limit) $text = mb_substr($text, 0, $limit) . '…';
            $turns[] = "{$role}: {$text}";
        }
        return implode("\n", $turns);
    }

    /** Tutor answers get their page images from the app, not from tags the AI may forget. */
    private function injectSourceTags(string $intent, string $text, int $pageCount): string
    {
        if (!in_array($intent, ['page_explain', 'followup_part', 'simplify'], true) || $pageCount < 1) {
            return $text;
        }
        $text = trim(preg_replace('/\[\[SOURCE:\d+\]\]/', '', $text));
        if ($intent === 'page_explain') {
            $tags = '';
            for ($i = 1; $i <= min(3, $pageCount); $i++) $tags .= "[[SOURCE:{$i}]]\n";
            return $tags . "\n" . $text;
        }
        return $text . "\n\n[[SOURCE:1]]";
    }

    private function detectIntent(string $question): string
    {
        $q = mb_strtolower(trim($question));

        if (str_contains($q, 'check my answer') || str_contains($q, 'my answer is') || str_contains($q, 'መልሴን')) {
            return 'check_answer';
        }
        if (str_contains($q, 'quiz') || str_contains($q, 'test me') || str_contains($q, 'practice question') || str_contains($q, 'ፈትነኝ')) {
            return 'create_quiz';
        }
        if (str_contains($q, 'short note') || str_contains($q, 'note on') || str_contains($q, 'notes on') || str_contains($q, 'ማስታወሻ')) {
            return 'short_note';
        }
        if (str_contains($q, 'difference between') || str_contains($q, 'compare') || str_contains($q, 'ልዩነት')) {
            return 'compare';
        }
        if (str_contains($q, 'formula') || str_contains($q, 'ቀመር')) {
            return 'formula';
        }
        if (str_contains($q, 'define') || str_contains($q, 'definition') || str_contains($q, 'meaning of') || str_contains($q, 'ትርጉም')) {
            return 'definition';
        }
        if (str_contains($q, 'explain') || str_contains($q, 'tell me more') || str_contains($q, 'details') || str_contains($q, 'deeper') || str_contains($q, 'expand')) {
            return 'explain_more';
        }
        if (str_contains($q, 'example') || str_contains($q, 'instance') || str_contains($q, 'sample') || str_contains($q, 'ምሳሌ')) {
            return 'give_example';
        }
        if ((str_contains($q, 'show') && str_contains($q, 'page')) || str_contains($q, 'view page') || str_contains($q, 'display page')) {
            return 'show_page';
        }
        if (str_contains($q, 'summarize') || str_contains($q, 'summary') || str_contains($q, 'brief') || str_contains($q, 'አጠቃልል') || str_contains($q, 'ማጠቃለያ')) {
            return 'summarize';
        }
        if (str_contains($q, 'why') || str_contains($q, 'reason')) {
            return 'why_question';
        }

        return 'new_topic';
    }

    /**
     * Extract the real topic words from a message (removes question/intent filler).
     * Returns '' when the message is a pure follow-up like "explain more" / "quiz me".
     */
    private function extractTopic(string $text): string
    {
        $t = preg_replace('/\b(unit|chapter|exercise|example)\s*\d+(\.\d+)*/i', ' ', $text);
        $filler = 'what|whats|is|are|was|were|the|a|an|of|on|in|to|for|about|me|my|i|you|please|pls|'
            . 'define|definition|meaning|explain|explanation|tell|more|details?|detail|deeper|deep|expand|'
            . 'give|show|some|two|three|four|five|\d+|example|examples|instance|sample|quiz|test|practice|questions?|'
            . 'short|notes?|summary|summarize|summarise|brief|formula|formulas|compare|difference|between|'
            . 'why|does|do|did|how|reason|page|view|display|think|step|by|in|depth|and|it|this|that|these|those|'
            . 'again|also|can|could|would|want|need|help|with|from|textbook|book|grade|think|verify|every|detail|thorough|structured|'
            . 'make|made|let|lets|try|then|just|so|but|still|now|too|sorry|teacher|sir|miss|yes|no|you|even|very|much|bit|little|slowly|slower|clearly|plain|plainly|understand|understood|confused|confusing|clear|unclear|simpler|simple|easier|easy|once|really|didnt|didn|dont|don|cant|not|part|say|said|says|mention|mentioned|hard|difficult|words?|line|sentence|steps|thanks|thank|okay|ok|ምሳሌ|ስጠኝ|ስጠኝ|አብራራ|አስረዳኝ|ተጨማሪ|ፈትነኝ|ማስታወሻ|አጠቃልል|ማጠቃለያ|ቀመር|ትርጉም|ልዩነት|ለምን|እባክህ|እባክሽ|ምንድን|ነው|ንገረኝ|አሳየኝ|ገጽ';
        $t = preg_replace('/\b(?:' . $filler . ')\b/iu', ' ', $t);
        $t = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $t);
        $t = trim(preg_replace('/\s+/u', ' ', $t));
        // Needs at least one real word (2+ chars)
        return preg_match('/[\p{L}\p{N}]{2,}/u', $t) ? $t : '';
    }

    private function resolveContext(string $question, array $history, string $intent): array
    {
        // 1) Topic written in THIS question always wins over chat history.
        $ownTopic = $this->extractTopic($question);

        // 2) Otherwise this is a follow-up ("explain more", "quiz me"): use the most
        //    recent earlier USER message that carried a real topic.
        $historyTopic = '';
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $msg = $history[$i] ?? [];
            if (($msg['role'] ?? '') !== 'user') continue;
            $userText = trim((string) ($msg['content'] ?? ''));
            if ($userText === '' || strcasecmp($userText, trim($question)) === 0) continue; // skip the current question
            $topic = $this->extractTopic($userText);
            if ($topic !== '') { $historyTopic = $topic; break; }
        }

        $resolvedTopic = $ownTopic !== '' ? $ownTopic : $historyTopic;

        if ($ownTopic !== '') {
            // Keep unit/exercise numbers in the search text so exact lookups still work.
            $searchQuery = $intent === 'new_topic' ? $question : trim($question . ' ' . $ownTopic);
            if (in_array($intent, ['short_note', 'definition', 'formula', 'compare', 'summarize'], true)) {
                $searchQuery = $ownTopic;
                // extractTopic strips "unit 1"; unit summaries need the number
                // so the per-grade unit lookup can run.
                if ($intent === 'summarize' && preg_match('/\bunit\s*(\d+)/i', $question, $um)) {
                    $searchQuery = trim($ownTopic . ' unit ' . $um[1]);
                }
            }
        } else {
            $searchQuery = $historyTopic !== '' ? $historyTopic : $question;
        }

        return [
            'resolved_topic' => $resolvedTopic,
            'search_query'   => $searchQuery,
        ];
    }

    /**
     * True when the student is asking the AI to answer lettered-choice,
     * True/False, fill-in-the-blank, or textbook reading/exercise questions.
     * Such answers need the letter-verification rule (and a versioned cache
     * key), because a correct text with a wrong letter misleads the student.
     */
    private function looksLikeChoiceQuestion(string $question): bool
    {
        $q = mb_strtolower($question);
        $signals = [
            'true or false', 'true/false', "'true'", 'choose the', 'most appropriate alternative',
            'multiple choice', 'post-reading', 'while-reading', 'pre-reading',
            'complete the following summary', 'fill in the blank', 'fill in the blanks',
            'እውነት', 'ሐሰት', 'ምረጥ',
        ];
        foreach ($signals as $s) {
            if (str_contains($q, $s)) return true;
        }
        // Lettered options in the question itself, e.g. "A. ... B. ... C. ... D. ..."
        if (preg_match('/\bA\.\s.+\bB\.\s.+\bC\.\s/s', $question)) return true;
        // Numbered blanks to complete, e.g. "1...... 2.........."
        if (preg_match('/\d\s*\.{3,}/', $question)) return true;
        return false;
    }

    private function buildTeachingPrompt(string $question, array $pages, array $grades, string $language, string $intent = 'new_topic', string $resolvedTopic = '', bool $deepThink = false, string $conversation = '', string $focusPhrase = ''): string
    {
        $gradeLabels = array_map(fn($g) => ((int) $g >= 13) ? ('College Level ' . ((int) $g - 12)) : "Grade {$g}", $grades);
        $gradeStr    = implode(' & ', $gradeLabels);
        $contextParts = [];

        foreach ($pages as $i => $page) {
            // Top pages keep full text; Deep Think / multi-grade keeps extra context per grade.
            $limit = $deepThink ? ($i < 6 ? 3500 : 2000) : ($i < 3 ? 4000 : 1500);
            $page['content_preview'] = mb_substr((string) ($page['content_preview'] ?? ''), 0, $limit);
            $pgGrade = (int) $page['grade'];
            $pgLabel = $pgGrade >= 13 ? ('College Level ' . ($pgGrade - 12)) : "Grade {$pgGrade}";
            // Students quote the number PRINTED in the book, not the PDF file index.
            $printed = $this->printedPageFor($page, (string) ($page['content_preview'] ?? ''));
            $bookPg = $printed !== null ? $printed : $page['page_number'];
            $contextParts[] = sprintf(
                "[Source %d] %s — %s, BOOK PAGE %s (file page %d) (%s):\n%s",
                $i + 1,
                $page['subject'],
                $pgLabel,
                $bookPg,
                $page['page_number'],
                $page['chapter'] ?? 'General',
                $page['content_preview']
            );
        }

        $context = implode("\n\n", $contextParts);

        $intentInstruction = match($intent) {
            'explain_more' => "The student wants a deeper, step-by-step detailed breakdown of '{$resolvedTopic}'. Provide clear numbered points explaining mechanisms, components, and key biological/scientific processes.",
            'why_question' => "The student is asking WHY: '{$question}'. Focus directly on explaining the scientific reason/cause using facts from the textbook sources.",
            'give_example' => "The student asked for EXAMPLES regarding '{$resolvedTopic}'. Provide AT LEAST 2 distinct, concrete worked examples directly from the textbook pages above (e.g. Example 1 and Example 2), citing each page number clearly.",
            'check_answer' => "The student wants to check their answer to the \"Now you try\" question in CONVERSATION SO FAR. If they wrote an answer, check it kindly: say whether it is right, and if not show where it went wrong in short numbered steps. If they wrote no answer, show the full solution of that practice question in short numbered steps. Keep it short.",
            'create_quiz'  => "The student typed 'Quiz me'. Generate 3 practice quiz questions (MCQ + Short Answer) directly grounded in the textbook sources below, including an Answer Key with page citations.",
            'page_explain' => "The student says they did NOT understand the textbook page(s) shown below. Act like a patient, kind teacher, but do NOT narrate the page line by line. Find the 3-5 ideas that matter most on the page and teach those: what each means in plain words, why it works, and one small worked example taken from the page. Mention a figure or table only when it is needed to understand an idea.",
            'followup_part' => "The student did NOT understand one part of your previous explanation (see CONVERSATION SO FAR). Re-explain ONLY that part, much simpler and slower than before, in different words, with a fresh everyday analogy from Ethiopian daily life. If no specific part is named, re-explain your previous answer in 4 very short, simple steps and then ask which sentence or word is still unclear. Never repeat your earlier wording.",
            'simplify'     => "The student says they did not understand '{$resolvedTopic}'. Teach it from zero in very simple words: what it is, why it matters, an everyday analogy, a small worked example, and where it is in the book.",
            'show_page'    => "The student asked to see the page. Direct them to the page number and summarize what is on that page.",
            'short_note'   => "The student wants a SHORT NOTE on '{$resolvedTopic}' for revision. Give compact bullet-point notes: key definition, main points, important terms/formulas, one example. Keep it short enough to copy into a notebook. Cite page numbers.",
            'definition'   => "The student wants a DEFINITION of '{$resolvedTopic}'. Give the textbook definition first (quote or close paraphrase with page citation), then a simple explanation and one example.",
            'formula'      => "The student wants a FORMULA related to '{$resolvedTopic}'. Give the formula clearly, define every symbol, and show one worked example from the textbook pages with page citation. If the formula is not in the sources, say so plainly.",
            'compare'      => "The student wants a COMPARISON: '{$question}'. Present similarities and differences in a clear table or paired bullet points, grounded only in the textbook sources, with page citations.",
            'summarize'    => "The student wants a SUMMARY of '{$resolvedTopic}'. Summarize the main ideas from the textbook pages in order, short and clear, with page citations."
                . (count($grades) > 1 ? " The student selected several grades (" . implode(', ', $gradeLabels) . "): give EACH grade its own short headed section using only that grade's pages above; if a selected grade has no page in the sources, say plainly that its pages were not found instead of skipping it silently. Do not merge different grades into one explanation." : ''),
            default        => "Automatically detect the topic or exercise in the student's question. Provide a thorough, step-by-step explanation grounded in the textbook pages above, include any worked examples or exercise solutions found on those pages, and cite each page number clearly.",
        };

        $langInstruction = match($language) {
            'am' => "IMPORTANT: Write in natural, clear, everyday Ethiopian Amharic (ቀላልና ግልጽ የኢትዮጵያ አማርኛ). NEVER invent awkward, obscure, or literal machine-translated Amharic words. Keep technical IT, database, and scientific terms (e.g., Database, DBMS, MS Access, SQL, Table, Query, Primary Key, Record, Field) in English with clear Amharic explanations.",
            'om' => "IMPORTANT: The student prefers Afaan Oromo. Respond in Afaan Oromo where possible.",
            'ti' => "IMPORTANT: The student prefers Tigrinya. Respond in Tigrinya where possible.",
            default => "Respond in clear, simple English.",
        };

        $isTutor = in_array($intent, ['page_explain', 'followup_part', 'simplify'], true);
        $formatRule = match ($intent) {
            'page_explain' => "Format your response like this (short, easy to read on a phone):\n   ### 🎯 The big idea (2 sentences)\n   ### The key points (3-5 numbered points; each: the idea in one plain sentence, then a tiny example; new terms in **bold**)\n   ### 🔍 Worked example (one example from the page, solved in short numbered steps, one line per step)\n   ### ✅ Try it (1-2 short questions; put the answers at the very end)\n   Finish with one line: \"Which part is still confusing? Tell me the sentence or word.\"",
            'followup_part', 'simplify' => "Format your response with these sections:\n   ### In simple words\n   ### Think of it like this (one everyday Ethiopian analogy)\n   ### Small example (step by step)\n   ### Where it is in your book (book page number)\n   ### Quick check (one short question)\n   Finish with: \"Still unclear? Tell me which word or sentence and I will explain just that.\"",
            default => "Format your response into these sections:\n   ### Short Answer\n   ### Explanation (numbered steps & examples)\n   ### Textbook References",
        };
        // The student asked about ONE named item ("Example 1", "Exercise 2.3"): answer just that, briefly.
        if ($intent === 'page_explain' && $focusPhrase !== '') {
            $intentInstruction = "The student did not understand ONE thing in the book: \"{$focusPhrase}\". Answer ONLY about that item. Do not explain the rest of the page. Be brief and concrete: the student wants to see how it is solved, not a lecture.";
            $formatRule = "Use exactly this short format (a phone screen, no long text):\n   ### 📌 The question\n   (copy the item's question or task from the page in one or two lines, with its exact numbers)\n   ### 🪜 Step by step\n   (3-6 numbered steps. Each step is ONE short line: what you do, then WHY in a few words. Show every calculation on its own line.)\n   ### 💡 The rule behind it\n   (the one rule or idea used, in one or two plain sentences, and the book page where it is taught if the sources show it)\n   ### ✏️ Now you try\n   (one similar question with different numbers. Do NOT write its answer or its solution, the student must try first. End with exactly one line: \"Write your answer, or tap Check my answer.\")\n   Do not add other sections. Total length: about 150-250 words.";
        }
        $mathRule = "\n10. WRITING MATH: the phone cannot show LaTeX. Never use \$, \\frac, \\sqrt, ^ or _ . Write powers with superscripts (x², 10³, 2⁻¹), roots as √9, simple fractions as ½ or (a)/(b) with brackets, and use × ÷ ± ≤ ≥ ≠ ≈ ∈ ∉ ∪ ∩ π. Put each calculation step on its own line. Write numbers exactly as in the book.";
        $citeRule = $isTutor
            ? "Cite pages as \"Grade X Subject, book page Z\" using the BOOK PAGE numbers shown above. Do NOT write any [[SOURCE:n]] tags: the app shows the real book page image by itself."
            : "Cite relevant sources as \"Grade X / College Level Y Subject, page Z\" (use the BOOK PAGE number). Right after explaining a level, definition, question, or worked example from a source, place its exact inline image tag on its own line as [[SOURCE:1]], [[SOURCE:2]], etc. (matching [Source 1], [Source 2] above) so the app displays that cropped textbook section right below your explanation.";
        $conversationSection = $conversation !== '' ? "CONVERSATION SO FAR (keep continuity, never repeat yourself word for word):\n{$conversation}\n\n" : '';
        $focusSection = $focusPhrase !== '' ? "THE STUDENT DID NOT UNDERSTAND THIS PART: \"{$focusPhrase}\"\n\n" : '';

        $choiceRule = $this->looksLikeChoiceQuestion($question)
            ? "\n8. CHOICE / READING-QUESTION CHECK — FOLLOW EXACTLY: The student is asking you to answer multiple-choice, True/False, fill-in-the-blank, or textbook reading/exercise questions. First solve every item silently from the sources above. Then, for EACH item, write the answer as LETTER + the EXACT option text copied word-for-word from the question or book (never the letter alone), and before writing it verify that the letter truly belongs to that text — check every number and word (for example, \"6 to 15\" is NOT \"6 to 16\"). Quote the short passage words that prove each answer. If a blank asks what a person replies, says, or calls out, choose the EXACT word used in the passage; you may add its meaning afterwards, but do not pick the meaning instead of the word, and do not pick an earlier reply that belongs to a different moment in the passage. For True/False, check who does the action and words like continue/stop before/after — a swapped subject makes the statement False. If the book or OCR prints a duplicated or missing option label (for example two options both labelled B), say so plainly, give the correct option TEXT, and name the intended letter by its position. If an item needs arithmetic, compute it silently first; the final value must match one option exactly — if none matches, recheck your working instead of forcing a letter."
            : '';

        $deepThinkBlock = $deepThink
            ? "\n9. DEEP THINK MODE IS ON: Give a thorough, step-by-step structured explanation covering exact definitions, how concepts differ or build across ALL selected levels/modules (e.g., Level 1 vs Level 2 vs Level 3/SQL if present in the sources), concrete examples/commands from the sources, and exact citations."
            : '';

        return <<<PROMPT
You are ፊደልሊንክ AI (FidelLink AI) — a powerful, expert study assistant for Ethiopian school and college students.

STUDENT PROFILE:
- {$gradeStr} student
- Active Topic: {$resolvedTopic}

INTENT TASK:
{$intentInstruction}

{$conversationSection}{$focusSection}TEXTBOOK CONTENT & MULTIPLE PAGE REFERENCES FOUND:
{$context}

TEACHING RULES — FOLLOW STRICTLY:
1. Use ONLY the textbook sources above for facts, questions, numbers, and page citations. Never invent a question, value, quotation, or reference.
2. {$formatRule}
3. The page text comes from OCR and may be messy or cut off. Read it carefully before deciding something is missing. If the topic is clearly on the pages, ANSWER from them. If one small detail (for example a formula whose symbols were garbled by OCR) is unreadable but is standard for this grade level, you may state it and mark it "(standard formula, check your book)". Only if the topic is truly not in the sources say: "I could not find enough information in your selected textbook. Would you like a general explanation?"
4. {$citeRule}
5. {$langInstruction}
6. If page images are attached, LOOK at them carefully: describe every figure, table and diagram, and read formulas and numbers exactly from the image. The OCR text may contain mistakes, so trust the image when they differ.
7. Talk like a kind teacher to a student: short sentences, simple words, one idea at a time.{$choiceRule}{$deepThinkBlock}{$mathRule}

STUDENT QUESTION: {$question}

YOUR GROUNDED STEP-BY-STEP RESPONSE:
PROMPT;
    }

    private function callOllama(string $prompt): array
    {
        try {
            // Quick 2-second check to see if Ollama server is running
            $ping = Http::timeout(2)->get($this->ollamaUrl . '/api/tags');
            if (!$ping->successful()) {
                return ['success' => false, 'error' => 'Ollama not running'];
            }

            $response = Http::timeout(180)
                ->post($this->ollamaUrl . '/api/generate', [
                    'model'  => $this->ollamaModel,
                    'prompt' => $prompt,
                    'stream' => false,
                    'options' => [
                        'temperature' => 0.5,
                        'top_p'       => 0.9,
                        'num_predict' => 900,
                    ],
                ]);

            if ($response->successful()) {
                $data = $response->json();
                return ['success' => true, 'text' => $data['response'] ?? ''];
            }

            return ['success' => false, 'error' => 'Ollama returned ' . $response->status()];
        } catch (\Exception $e) {
            Log::warning('Ollama not available: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Estimate which vertical slice of the page image holds the answer.
     * No word coordinates are stored, so we score windows of lines on the FULL page text
     * using: numbered item (Example 2), topic words, formulas (F = ma) and words that the
     * AI answer itself reused from the page. The best window's character offset becomes
     * the vertical position. Returns [top, bottom, confident]; not confident => full page.
     */
    private function computeSmartCrop(string $content, string $question, string $resolvedTopic, string $answer = ''): array
    {
        $content = trim($content);
        $total = mb_strlen($content);
        if ($total < 250) {
            return [0.0, 1.0, false];
        }

        $stop = ['what','which','explain','define','definition','about','from','with','give','example','examples','question','questions',
                 'textbook','page','show','more','please','tell','does','this','that','have','between','difference',
                 'is','of','in','on','to','me','my','it','an','as','at','be','by','do','if','or','so','we','us','are','the','and','for',
                 'short','answer','explanation','references','reference','source','grade','steps','step','following','students','student',
                 'because','called','known','their','there','these','those','which','would','could','should','using','used','where','when'];

        $topicNeedles = [];
        foreach (preg_split('/\s+/u', mb_strtolower(trim($resolvedTopic . ' ' . $question))) as $w) {
            $w = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
            if (mb_strlen($w) >= 2 && !in_array($w, $stop, true)) $topicNeedles[$w] = true;
        }
        $topicNeedles = array_keys($topicNeedles);

        $answerNeedles = [];
        if ($answer !== '') {
            $plain = mb_strtolower(preg_replace('/\[\[SOURCE:\d+\]\]|[#*_`>|]/u', ' ', $answer));
            foreach (preg_split('/\s+/u', $plain) as $w) {
                $w = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
                if (mb_strlen($w) >= 5 && !in_array($w, $stop, true)) $answerNeedles[$w] = true;
                if (count($answerNeedles) >= 80) break;
            }
        }
        $answerNeedles = array_keys($answerNeedles);

        // Formulas such as "F = ma", "a^2 + b^2 = c^2", "v = u + at" (compared with spaces removed)
        $formulas = [];
        if (preg_match_all('/[A-Za-z][A-Za-z0-9]{0,3}\s*=\s*[A-Za-z0-9][A-Za-z0-9\s\*\/\+\-\^\(\)]{0,14}/u', $answer . ' ' . $question, $fm)) {
            foreach ($fm[0] as $f) {
                $n = mb_strtolower(preg_replace('/\s+/', '', $f));
                if (mb_strlen($n) >= 3) $formulas[$n] = true;
                if (count($formulas) >= 8) break;
            }
        }
        $formulas = array_keys($formulas);

        $numbered = null;
        if (preg_match('/\b(example|exercise|activity|question|unit|chapter)\s*#?\s*(\d+(?:\.\d+)*)/i', $question, $m)) {
            $numbered = '/' . preg_quote(mb_strtolower($m[1] . ' ' . $m[2]), '/') . '(?!\d)/iu';
        }

        $lines = preg_split('/\r?\n/', $content);
        $scores = [];
        $offsets = [];
        $off = 0;
        foreach ($lines as $i => $line) {
            $low = mb_strtolower($line);
            $squashed = preg_replace('/\s+/', '', $low);
            $sc = 0;
            if ($numbered !== null && preg_match($numbered, $low)) $sc += 50;
            foreach ($topicNeedles as $n) {
                if (mb_strpos($low, $n) !== false) { $sc += 2; if (mb_strlen($line) <= 90) $sc += 1; }
            }
            foreach ($answerNeedles as $n) {
                if (mb_strpos($low, $n) !== false) $sc += 1;
            }
            foreach ($formulas as $f) {
                if (mb_strpos($squashed, $f) !== false) $sc += 6;
            }
            $scores[$i] = $sc;
            $offsets[$i] = $off;
            $off += mb_strlen($line) + 1;
        }

        $n = count($lines);
        $win = 5;
        $bestI = null;
        $best = 0;
        for ($i = 0; $i < $n; $i++) {
            $sum = 0;
            for ($j = $i; $j < min($n, $i + $win); $j++) $sum += $scores[$j];
            if ($sum > $best) { $best = $sum; $bestI = $i; }
        }

        if ($bestI === null || $best < 3) {
            return [0.0, 1.0, false];
        }
        // Ties favour the earliest window, which may start on lines that matched nothing.
        // Start at the first line that actually matched.
        for ($j = $bestI; $j < min($n, $bestI + $win); $j++) {
            if ($scores[$j] > 0) { $bestI = $j; break; }
        }

        $center = $offsets[$bestI] / max(1, $total);
        $top = max(0.0, round($center - 0.05, 2));
        $bottom = min(1.0, round($top + 0.45, 2));
        if ($bottom - $top < 0.45) {
            $top = max(0.0, round($bottom - 0.45, 2));
        }
        return [$top, $bottom, true];
    }

    /**
     * Printed page number shown in the book. The offset between PDF page and printed number
     * differs per book (verified: G9 Biology 7, G9 Chemistry 7, G10 Maths 9, G12 Physics 6).
     * Extra books can be listed in textbook_ai/data/page_offsets.json
     * (generate it with textbook_ai/compute_page_offsets.py). Unknown book => null, and the
     * app then shows the PDF page number instead of a WRONG printed number.
     */
    private function printedByOffset(int $grade, string $subject, int $pdfPage): ?int
    {
        $map = $this->loadOffsetMap();
        $key = $grade . '|' . mb_strtolower($subject);
        if (!isset($map[$key])) return null;
        $v = $pdfPage - $map[$key];
        return $v >= 1 ? $v : null;
    }

    private function loadOffsetMap(): array
    {
        if ($this->offsetMap === null) {
            $this->offsetMap = [
                '9|biology' => 7, '9|chemistry' => 7, '10|mathematics' => 9, '12|physics' => 6,
            ];
            $file = base_path('../textbook_ai/data/page_offsets.json');
            if (is_file($file)) {
                $j = json_decode((string) file_get_contents($file), true);
                if (is_array($j)) {
                    foreach ($j as $k => $v) {
                        $this->offsetMap[mb_strtolower((string) $k)] = (int) $v;
                    }
                }
            }
        }
        return $this->offsetMap;
    }

    private function printedPageFor(array $p, string $full): ?int
    {
        $pn = (int) $p['page_number'];
        $byMap = $this->printedByOffset((int) $p['grade'], (string) $p['subject'], $pn);
        if ($byMap !== null) return $byMap;
        if (isset($this->loadOffsetMap()[((int) $p['grade']) . '|' . mb_strtolower((string) $p['subject'])])) {
            return null; // known book, but this is front matter (cover / contents)
        }

        // Unknown book: trust a lone page number printed at the very top/bottom of the page text.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $full)), fn($l) => $l !== ''));
        $cands = array_merge(array_slice($lines, 0, 2), array_slice($lines, -2));
        foreach ($cands as $l) {
            if (preg_match('/^[\-\x{2013}\x{2014}\s]*(\d{1,3})[\-\x{2013}\x{2014}\s]*$/u', $l, $m)) {
                $n = (int) $m[1];
                $off = $pn - $n;
                if ($n >= 1 && $off >= 0 && $off <= 30) return $n;
            }
        }
        return null;
    }

    private function formatPageRefs(array $pages, string $question = '', string $resolvedTopic = '', string $answer = '', bool $forceFull = false): array
    {
        $db = $this->openDb();
        $fullStmt = $db
            ? $db->prepare("SELECT content FROM textbook_pages WHERE grade = ? AND subject = ? AND page_number = ? LIMIT 1")
            : null;

        $out = [];
        foreach (array_values($pages) as $idx => $p) {
            // Hosted servers (Render) do not hold the 1.75 GB image folder locally. The
            // page-image endpoint redirects to the repo copy, so an indexed page ALWAYS
            // has an image URL.
            $full = (string) ($p['content_preview'] ?? '');
            if ($fullStmt) {
                try {
                    $fullStmt->execute([$p['grade'], $p['subject'], $p['page_number']]);
                    $row = $fullStmt->fetch(\PDO::FETCH_ASSOC);
                    if ($row && isset($row['content'])) $full = (string) $row['content'];
                } catch (\Exception $e) {
                    // keep preview
                }
            }
            if ($forceFull) {
                [$cropTop, $cropBottom, $confident] = [0.0, 1.0, false];
            } else {
                [$cropTop, $cropBottom, $confident] = $this->computeSmartCrop($full, $question, $resolvedTopic, $answer);
            }
            $printed = $this->printedPageFor($p, $full);

            $out[] = [
                'source_id'           => $idx + 1,
                'grade'               => $p['grade'],
                'subject'             => $p['subject'],
                'page_number'         => $p['page_number'],
                'printed_page_number' => $printed,
                'chapter'             => $p['chapter'],
                'preview'             => $p['content_preview'],
                'crop_top'            => $cropTop,
                'crop_bottom'         => $cropBottom,
                'crop_confident'      => $confident,
                'show_full'           => $forceFull,
                'has_image'           => $this->pageImageExists((int) $p['grade'], (string) $p['subject'], (int) $p['page_number']),
                'image_url'           => url('/api/ai/textbook/page-image/' . $p['grade'] . '/' . rawurlencode((string) $p['subject']) . '/' . $p['page_number']),
            ];
        }
        return $out;
    }

    private function maybeHandleGeneralExplanationFollowup(string $question, array $history, array $grades, string $language, bool $deepThink): ?JsonResponse
    {
        if (empty($history)) return null;
        $q = mb_strtolower(trim($question));
        $isConfirm = (bool) preg_match(
            '/^(?:yes|yeah|yep|yup|ok|okay|sure|please|go ahead|yes please|yes,?\s*general explanation|general|general explanation|give me a general explanation|አዎ|እሺ|አዎ እባክህ|አዎ[፣,]?\s*አጠቃላይ ማብራሪያ|አጠቃላይ ማብራሪያ)[.!?,፣\s]*$/iu',
            $q
        );
        if (!$isConfirm) return null;

        // Check if the most recent assistant message offered a general explanation.
        $lastAssistant = '';
        $prevUserQuestion = '';
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $m = $history[$i] ?? [];
            $role = $m['role'] ?? '';
            $content = trim((string) ($m['content'] ?? ''));
            if ($content === '') continue;
            if ($lastAssistant === '' && $role === 'assistant') {
                $lastAssistant = $content;
                continue;
            }
            if ($lastAssistant !== '' && $role === 'user' && strcasecmp($content, trim($question)) !== 0) {
                $prevUserQuestion = $content;
                break;
            }
        }

        if ($prevUserQuestion === '' || !preg_match('/would you like a general explanation|አጠቃላይ ማብራሪያ/iu', $lastAssistant)) {
            return null;
        }

        $gradeLabels = array_map(fn($g) => ((int) $g >= 13) ? ('College Level ' . ((int) $g - 12)) : "Grade {$g}", $grades);
        $gradeStr = implode(', ', $gradeLabels);
        $prompt = "The student ({$gradeStr} in Ethiopia) asked: \"{$prevUserQuestion}\".\n"
            . "This topic was not found in their selected textbook, and they asked for a clear general explanation.\n"
            . "Start with a short one-line note that this is a general explanation (outside the selected textbook), then teach it clearly step-by-step with a concrete example.";

        $res = $this->aiRouter->ask($prompt, [
            'language' => $language,
            'deep_think' => $deepThink,
            'skip_ollama' => !(bool) config('services.ollama.enabled'),
        ]);

        if (!($res['success'] ?? false) || trim((string) ($res['response'] ?? '')) === '') {
            return null;
        }

        return response()->json([
            'success'           => true,
            'response'          => $res['response'],
            'provider'          => ($res['provider'] ?? 'ፊደልሊንክ AI') . ' (General)',
            'pages'             => [],
            'grades'            => $grades,
            'intent'            => 'general_explanation',
            'suggested_actions' => ['Explain simpler', 'Give example', 'Quiz me'],
        ]);
    }

    private function fallbackResponse(string $question, array $grades, string $language): JsonResponse
    {
        $gradeStr = implode(', ', $grades);
        $msg = $language === 'am'
            ? "በተመረጠው የ{$gradeStr}ኛ ክፍል መጽሐፍ ውስጥ በቂ መረጃ አላገኘሁም። አጠቃላይ ማብራሪያ ትፈልጋለህ?"
            : "I could not find enough information in your selected Grade {$gradeStr} textbook. Would you like a general explanation?";
        return response()->json([
            'success'           => true,
            'response'          => $msg,
            'provider'          => 'ፊደልሊንክ AI',
            'pages'             => [],
            'grades'            => $grades,
            'suggested_actions' => $language === 'am'
                ? ['አዎ፣ አጠቃላይ ማብራሪያ', 'Explain more', 'Quiz me']
                : ['Yes, general explanation', 'Explain more', 'Quiz me'],
        ]);
    }

    private function searchOnlyResponse(array $pages, string $question, string $intent = 'new_topic', string $resolvedTopic = '', string $language = 'en'): JsonResponse
    {
        if (empty($pages)) {
            return $this->fallbackResponse($question, [9], $language);
        }

        // Quiz: AI-generated from the pages, no book image needed.
        if ($intent === 'create_quiz') {
            return response()->json([
                'success'           => true,
                'response'          => $this->generateQuizFromPages($pages, $resolvedTopic ?: 'this topic'),
                'provider'          => 'ፊደልሊንክ AI Textbook Tutor',
                'pages'             => [],
                'intent'            => $intent,
                'suggested_actions' => ['Explain more', 'Give example', 'Quiz me', 'Show textbook page'],
            ]);
        }

        // The AI providers are down/busy. Do not leave the student with nothing: show the most
        // relevant lines straight from the textbook page (real book text, not invented).
        $first = $pages[0];
        if ($intent === 'page_explain') {
            $excerpt = trim((string) ($first['content_preview'] ?? ''));
            if (mb_strlen($excerpt) > 1800) $excerpt = mb_substr($excerpt, 0, 1800) . '…';
        } else {
            $excerpt = $this->extractExcerpt((string) ($first['content_preview'] ?? ''), $question . ' ' . $resolvedTopic);
        }
        $printed = $this->printedPageFor($first, (string) ($first['content_preview'] ?? ''));
        $pgLabel = $printed !== null ? "page {$printed}" : "PDF page {$first['page_number']}";
        $msg = $language === 'am'
            ? "⏳ AI አሁን ስራ በዝቶበታል፣ ስለዚህ ከ{$first['grade']}ኛ ክፍል {$first['subject']} መጽሐፍ ({$pgLabel}) በጣም ተዛማጅ የሆነውን ጽሑፍ ከዚህ በታች አሳይቻለሁ።\n\n> " . str_replace("\n", "\n> ", $excerpt) . "\n\nትክክለኛውን ገጽ ከታች ይመልከቱ። ከጥቂት ጊዜ በኋላ እንደገና ከጠየቁ ሙሉ ማብራሪያ ይሰጣል።"
            : "⏳ The AI helper is busy right now, so here is the most relevant text straight from your Grade {$first['grade']} {$first['subject']} textbook ({$pgLabel}):\n\n> " . str_replace("\n", "\n> ", $excerpt) . "\n\nOpen the page below to see it in the book. Ask again in a minute for a full explanation.";
        return response()->json([
            'success'           => true,
            'response'          => $this->injectSourceTags($intent, $msg, count($pages)),
            'provider'          => 'ፊደልሊንክ AI (Textbook text)',
            'pages'             => $this->formatPageRefs($pages, $question, $resolvedTopic, '', $intent === 'page_explain'),
            'grades'            => array_values(array_unique(array_map(fn($p) => (int) $p['grade'], $pages))),
            'intent'            => $intent,
            'suggested_actions' => ['Explain more', 'Give example', 'Quiz me', 'Show textbook page'],
        ]);
    }

    /** Pick the few lines of a page that best match the question (plain keyword scoring). */
    private function extractExcerpt(string $content, string $query): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $content)), fn($l) => $l !== ''));
        if (empty($lines)) return '';
        $words = [];
        foreach (preg_split('/\s+/u', mb_strtolower($query)) as $w) {
            $w = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
            if (mb_strlen($w) >= 3) $words[$w] = true;
        }
        $words = array_keys($words);
        $bestI = 0; $best = -1;
        foreach ($lines as $i => $l) {
            $low = mb_strtolower($l);
            $sc = 0;
            foreach ($words as $w) if (mb_strpos($low, $w) !== false) $sc++;
            if ($sc > $best) { $best = $sc; $bestI = $i; }
        }
        $chunk = array_slice($lines, $bestI, 7);
        $text = implode("\n", $chunk);
        return mb_strlen($text) > 900 ? mb_substr($text, 0, 900) . '…' : $text;
    }

    /** Fill-in-the-blank questions built from sentences of the page text (works without any AI). */
    private function offlineQuiz(array $pages): string
    {
        $items = [];
        foreach (array_slice($pages, 0, 3) as $p) {
            $bookPg = $this->printedPageFor($p, (string) ($p['content_preview'] ?? '')) ?? $p['page_number'];
            $text = preg_replace('/\s+/u', ' ', (string) ($p['content_preview'] ?? ''));
            foreach (preg_split('/(?<=[.?!])\s+/u', $text) as $sent) {
                $sent = trim($sent);
                $len = mb_strlen($sent);
                if ($len < 50 || $len > 220 || substr_count($sent, ' ') < 6) continue;
                if (!preg_match_all('/\b[A-Za-z]{7,}\b/', $sent, $m) || empty($m[0])) continue;
                $word = $m[0][0];
                foreach ($m[0] as $w) if (strlen($w) > strlen($word)) $word = $w;
                $blank = preg_replace('/\b' . preg_quote($word, '/') . '\b/', '_______', $sent, 1);
                $items[] = [$blank, $word, $bookPg];
                if (count($items) >= 5) break 2;
            }
        }
        if (count($items) < 2) return '';
        $q = "Fill in the missing word (from your textbook):\n\n";
        $a = "\n### 💡 Answer Key\n";
        foreach ($items as $i => [$blank, $word, $pg]) {
            $n = $i + 1;
            $q .= "{$n}. {$blank}\n\n";
            $a .= "{$n}. **{$word}** (book page {$pg})\n";
        }
        return $q . $a;
    }

    private function generateQuizFromPages(array $pages, string $topic): string
    {
        $first = $pages[0];
        $grade = $first['grade'];
        $subject = $first['subject'];

        $contextParts = [];
        foreach ($pages as $i => $page) {
            $bookPg = $this->printedPageFor($page, (string) ($page['content_preview'] ?? '')) ?? $page['page_number'];
            $contextParts[] = sprintf(
                "[Source %d] Grade %d %s, book page %s:\n%s",
                $i + 1, $page['grade'], $page['subject'], $bookPg,
                $page['content_preview'] ?? ''
            );
        }
        $context = implode("\n\n", $contextParts);

        $prompt = "You are ፊደልሊንክ AI. Create a practice quiz for a Grade {$grade} {$subject} student "
            . "ONLY from the textbook pages below. Topic: {$topic}.\n"
            . "Format exactly:\n### 📝 Practice Quiz — Grade {$grade} {$subject} ({$topic})\n"
            . "Then 5 questions (mix of Multiple Choice with A-D options, Short Answer, True or False), "
            . "numbered, each grounded in the pages. Then '### 💡 Answer Key & Explanations:' with the correct "
            . "answer and page citation for each. Never invent facts not in the pages.\n\n{$context}";

        try {
            $res = $this->aiRouter->ask($prompt, ['language' => 'en', 'skip_ollama' => true]);
            if (($res['success'] ?? false)
                && !str_contains($res['provider'] ?? '', 'EduLink Educational AI')
                && mb_strlen($res['response'] ?? '') >= 300) {
                return $res['response'];
            }
        } catch (\Exception $e) {
            Log::warning('Quiz generation failed: ' . $e->getMessage());
        }

        // AI is busy: build a fill-in-the-blank quiz straight from the real page text.
        $offline = $this->offlineQuiz($pages);
        if ($offline !== '') {
            return "### 📝 Practice Quiz — Grade {$grade} {$subject} ({$topic})\n\n" . $offline;
        }
        $pageList = implode(', ', array_map(fn($pg) => 'page ' . ($this->printedPageFor($pg, (string) ($pg['content_preview'] ?? '')) ?? $pg['page_number']), $pages));
        return "### 📝 Practice Quiz — Grade {$grade} {$subject} ({$topic})\n\n"
            . "I found the right textbook pages ({$pageList}) but could not prepare the quiz questions right now. "
            . "Please ask again in a moment.";
    }

    private function formatQuestionStatement(string $q): string
    {
        // 1. Detect if it is multiple choice / choose question (e.g. a) ... b) ... c) ... d) ...)
        if (preg_match('/[a-f]\)|[a-f]\./i', $q)) {
            // Replace "a)" or "a." with a newline and indented bullet
            $formatted = preg_replace('/(?:\s+|\b)([a-f])(?:[\)\.])\s*/i', "\n  - **$1)** ", $q);
            return trim($formatted);
        }

        // 2. Detect if it is matching question with Column A / Column B
        if (preg_match('/(?i)match|column/u', $q)) {
            $lines = explode("\n", $q);
            $tableLines = [];
            $hasMatchingItems = false;
            
            foreach ($lines as $line) {
                if (preg_match('/^([a-zA-Z\d\.\)]+)\s+(.+)$/u', trim($line))) {
                    $hasMatchingItems = true;
                }
            }
            
            if ($hasMatchingItems) {
                $tableLines[] = "| Column A | Column B |";
                $tableLines[] = "| --- | --- |";
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if (empty($trimmed)) continue;
                    $parts = preg_split('/\s{2,}|\t|  | \-\> /', $trimmed);
                    if (count($parts) >= 2) {
                        $tableLines[] = "| " . trim($parts[0]) . " | " . trim($parts[1]) . " |";
                    } else {
                        $tableLines[] = "| " . $trimmed . " | |";
                    }
                }
                return implode("\n", $tableLines);
            }
        }

        return $q;
    }
}
