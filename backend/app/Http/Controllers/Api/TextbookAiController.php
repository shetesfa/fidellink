<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiRouterService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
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
    // ── Config ──────────────────────────────────────────────────────────────
    private string $dbPath;
    private string $ollamaUrl;
    private string $ollamaModel;
    private string $imagesBasePath;
    private AiRouterService $aiRouter;

    public function __construct(AiRouterService $aiRouter)
    {
        $this->aiRouter     = $aiRouter;
        $this->dbPath       = base_path('../textbook_ai/data/textbooks.db');
        $this->ollamaUrl    = env('OLLAMA_URL', 'http://localhost:11434');
        $this->ollamaModel  = env('OLLAMA_MODEL', 'qwen2.5:0.5b');
        $this->imagesBasePath = base_path('../textbook_ai/data/page_images');
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  POST /api/ai/textbook — Main query endpoint
    // ─────────────────────────────────────────────────────────────────────────
    public function query(Request $request): JsonResponse
    {
        // Allow long Ollama responses — PHP default 60s is too short
        set_time_limit(300);

        $request->validate([
            'question'   => 'required|string|max:1000',
            'grades'     => 'required|array|min:1',
            'grades.*'   => 'integer|between:1,12',
            'subjects'   => 'nullable|array',
            'subjects.*' => 'nullable|string|max:100',
            'language'   => 'nullable|string|in:en,am,om,ti',
            'history'    => 'nullable|array',
        ]);

        $question = trim($request->input('question'));
        $grades   = $request->input('grades');    // e.g. [9]
        $subjects = $request->input('subjects', []); // e.g. ['Biology']
        $language = $request->input('language', 'en');
        $history  = $request->input('history', []);

        // Auto-detect Amharic Ethiopic characters in question
        if (preg_match('/[\x{1200}-\x{137F}]/u', $question)) {
            $language = 'am';
        }

        // 1. Detect Intent
        $intent = $this->detectIntent($question);

        // 2. Resolve Conversation Context
        $context = $this->resolveContext($question, $history, $intent);
        $searchQuery   = $context['search_query'];
        $resolvedTopic = $context['resolved_topic'];

        // Check if student is asking for Exercise solutions (e.g. "maths unit 1 exercise 1.2" or "help with exercise")
        if (preg_match('/(?i)exercise/i', $question) || preg_match('/(?i)unit\s*\d+\s*exercise/i', $question)) {
            $exResponse = $this->handleGradePackExerciseRequest($question, $grades, $subjects, $language);
            if ($exResponse !== null) {
                return $exResponse;
            }
        }

        // 3. Search the textbook database:
        //    (a) Exact phrase in selected grades -> (b) Exact phrase across grades 1-12 -> (c) AND in selected grades -> (d) OR fallback
        $pages = $this->searchTextbook($searchQuery, $grades, $subjects, $intent, $resolvedTopic, 'phrase');

        if (empty($pages) && count($grades) < 12) {
            $pages = $this->searchTextbook($searchQuery, range(1, 12), $subjects, $intent, $resolvedTopic, 'phrase');
        }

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

        // Cross-grade broad fallback
        if (empty($pages) && count($grades) < 12) {
            $pages = $this->searchTextbook($searchQuery, range(1, 12), $subjects, $intent, $resolvedTopic, 'or');
        }

        if (empty($pages)) {
            return $this->fallbackResponse($question, $grades, $language);
        }

        $suggestedActions = ['Explain more', 'Give 2 examples', 'Quiz me', 'Show textbook page'];

        // 3b. Check AI Response Cache first (0 tokens, works offline!)
        $cacheKey = $this->buildCacheKey($question, $grades, $subjects, $language);
        $cached = $this->getCachedResponse($cacheKey);
        if ($cached !== null) {
            return response()->json([
                'success'           => true,
                'response'          => $cached['response'],
                'provider'          => ($cached['provider'] ?? 'ፊደልሊንክ AI') . ' (Cached)',
                'pages'             => $this->formatPageRefs($pages),
                'grades'            => $grades,
                'intent'            => $intent,
                'suggested_actions' => $suggestedActions,
            ]);
        }

        // 4. Build teaching prompt
        $prompt = $this->buildTeachingPrompt($question, $pages, $grades, $language, $intent, $resolvedTopic);

        // 5. Try Free Cloud AI Router FIRST (Gemini, Groq, Cohere, Mistral, HuggingFace)
        $routerResponse = $this->aiRouter->ask($prompt, ['language' => $language, 'skip_ollama' => !filter_var(env('USE_LOCAL_OLLAMA', false), FILTER_VALIDATE_BOOLEAN)]);
        if ($routerResponse['success'] && !str_contains($routerResponse['provider'] ?? '', 'EduLink Educational AI')) {
            $providerName = $routerResponse['provider'] ?? 'ፊደልሊንክ Cloud AI';
            $this->saveCachedResponse($cacheKey, $routerResponse['response'], $providerName);
            return response()->json([
                'success'           => true,
                'response'          => $routerResponse['response'],
                'provider'          => $providerName,
                'pages'             => $this->formatPageRefs($pages),
                'grades'            => $grades,
                'intent'            => $intent,
                'suggested_actions' => $suggestedActions,
            ]);
        }

        // 6. Optional Local Ollama fallback (only if USE_LOCAL_OLLAMA=true)
        if (filter_var(env('USE_LOCAL_OLLAMA', false), FILTER_VALIDATE_BOOLEAN)) {
            $aiResponse = $this->callOllama($prompt);
            if ($aiResponse['success']) {
                return response()->json([
                    'success'           => true,
                    'response'          => $aiResponse['text'],
                    'provider'          => 'ፊደልሊንክ AI (Local Ollama ' . $this->ollamaModel . ')',
                    'pages'             => $this->formatPageRefs($pages),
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
        $query    = $request->input('q', '');
        $grades   = $request->input('grades') ? explode(',', $request->input('grades')) : [];
        $subject  = $request->input('subject', '');

        if (empty($query)) {
            return response()->json(['success' => false, 'message' => 'Query required'], 422);
        }

        $pages = $this->searchTextbook($query, $grades, $subject ? [$subject] : []);

        return response()->json([
            'success' => true,
            'results' => $this->formatPageRefs($pages),
            'count'   => count($pages),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/page-image/{grade}/{subject}/{page}
    // ─────────────────────────────────────────────────────────────────────────
    public function pageImage(Request $request, int $grade, string $subject, int $page): mixed
    {
        $padPage = str_pad($page, 4, '0', STR_PAD_LEFT);
        $subjectDir = str_replace([' ', '&'], ['_', 'and'], $subject);
        $resolvedPath = null;
        $dbImagePath = null;

        // 1. Check SQLite database for stored image_path
        $db = $this->openDb();
        if ($db) {
            $stmt = $db->prepare("SELECT image_path FROM textbook_pages WHERE grade = ? AND (subject LIKE ? OR subject LIKE ?) AND page_number = ? LIMIT 1");
            $stmt->execute([$grade, "%{$subject}%", "%General%", $page]);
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

        // 3. Folder search fallback
        if (!$resolvedPath) {
            $gradeFolder = $this->imagesBasePath . "/grade_{$grade}";
            if (file_exists($gradeFolder)) {
                $dirs = glob($gradeFolder . '/*', GLOB_ONLYDIR);
                foreach ($dirs as $dir) {
                    $testFile = $dir . "/p{$padPage}.jpg";
                    if (file_exists($testFile)) {
                        $resolvedPath = $testFile;
                        break;
                    }
                }
            }
        }

        if (!$resolvedPath || !file_exists($resolvedPath)) {
            // Hosted deployment (Render): the page images (1.75 GB) are not
            // inside the server image — they live in the GitHub repo.
            // Redirect to the raw file so the app still shows the exact
            // book page (zoom works on the loaded image).
            $cdnPath = $dbImagePath ?? "grade_{$grade}/{$subjectDir}/p{$padPage}.jpg";
            return redirect("https://raw.githubusercontent.com/shetesfa/fidellink/main/textbook_ai/data/page_images/{$cdnPath}");
        }

        return response()->file($resolvedPath, [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/chapters/{grade}/{subject}
    // ─────────────────────────────────────────────────────────────────────────
    public function chapters(int $grade, string $subject): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) return response()->json(['error' => 'Database not ready'], 503);

        $rows = $db->query(
            "SELECT DISTINCT chapter, MIN(page_number) as first_page
             FROM textbook_pages
             WHERE grade = {$grade} AND subject LIKE '%{$subject}%'
               AND chapter IS NOT NULL
             GROUP BY chapter
             ORDER BY first_page"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return response()->json(['success' => true, 'chapters' => $rows]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  GET /api/ai/textbook/status — Check if DB and Ollama are ready
    // ─────────────────────────────────────────────────────────────────────────
    public function status(): JsonResponse
    {
        $dbReady     = file_exists($this->dbPath);
        $ollamaReady = false;
        $pageCount   = 0;
        $gradesCovered = [];

        if ($dbReady) {
            $db = $this->openDb();
            if ($db) {
                $row = $db->query("SELECT COUNT(*) as c FROM textbook_pages")->fetch(\PDO::FETCH_ASSOC);
                $pageCount = $row['c'] ?? 0;
                $grades = $db->query("SELECT DISTINCT grade FROM textbook_pages ORDER BY grade")
                    ->fetchAll(\PDO::FETCH_COLUMN);
                $gradesCovered = $grades;
            }
        }

        try {
            $resp = Http::timeout(3)->get($this->ollamaUrl . '/api/tags');
            $ollamaReady = $resp->successful();
        } catch (\Exception $e) {
            $ollamaReady = false;
        }

        return response()->json([
            'db_ready'       => $dbReady,
            'db_pages'       => $pageCount,
            'grades_covered' => $gradesCovered,
            'ollama_ready'   => $ollamaReady,
            'ollama_model'   => $this->ollamaModel,
            'message'        => $dbReady
                ? ($pageCount > 0 ? "✅ {$pageCount} pages indexed. Ready!" : "⚠️ Database empty — run setup.bat")
                : "❌ Database not found — run setup.bat",
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function openDb(): ?\PDO
    {
        if (!file_exists($this->dbPath)) return null;
        try {
            return new \PDO('sqlite:' . $this->dbPath, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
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
        preg_match_all('/[a-zA-Z]{3,}/', $query, $latinMatches);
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
            'what', 'when', 'where', 'which', 'with', 'would', 'you'];

        $filteredWords = array_filter($allKeywords, fn($w) => !in_array(strtolower($w), $stopWords, true));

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

            $secSql .= " ORDER BY ts.page_number ASC LIMIT 3";

            try {
                $stmt = $db->prepare($secSql);
                $stmt->execute($secParams);
                $secRows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                if (!empty($secRows)) {
                    return $this->fetchPagesWithAdjacent($db, $secRows, 4);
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

            $exactSql .= " ORDER BY tp.page_number ASC LIMIT 3";

            try {
                $stmt = $db->prepare($exactSql);
                $stmt->execute($exactParams);
                $exactResults = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                if (!empty($exactResults)) {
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
                $sql = "
                    SELECT tp.grade, tp.subject, tp.page_number, tp.chapter,
                           SUBSTR(tp.content, 1, 2000) as content_preview,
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

                $sql .= " ORDER BY CASE WHEN tp.page_number > 10 AND tp.content NOT LIKE '%Table of Contents%' THEN 0 ELSE 1 END ASC, rank LIMIT 4";

                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

                if (!empty($results)) {
                    return $this->expandAdjacentPages($db, $results, 5);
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
                   SUBSTR(content, 1, 2500) as content_preview, image_path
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
                       SUBSTR(content, 1, 2000) as content_preview, image_path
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
        // 1. Detect Unit number (default 1)
        preg_match('/(?i)unit\s*(\d+)/', $question, $uMatch);
        $unitNum = isset($uMatch[1]) ? (int)$uMatch[1] : 1;

        // 2. Detect Subject
        $subjectKey = 'mathematics'; // default
        if (!empty($subjects) && !empty($subjects[0])) {
            $subjectKey = strtolower($subjects[0]);
        }
        foreach (['biology', 'chemistry', 'mathematics', 'physics', 'english', 'history', 'geography', 'civics', 'economics', 'information_technology'] as $sub) {
            if (mb_strpos(strtolower($question), $sub) !== false || mb_strpos(strtolower($question), substr($sub, 0, 4)) !== false) {
                $subjectKey = $sub;
                break;
            }
        }

        $unitFolder = sprintf('unit_%02d', $unitNum);

        // 3. Locate installed Grade Pack exercises.json
        $packsDir = storage_path('app/grade_packs');
        if (!File::exists($packsDir)) return null;

        $dirs = File::directories($packsDir);
        $exFile = null;

        $gradeReq = $grades[0] ?? 9;
        $gradePrefix = 'g' . $gradeReq . '_pack_';

        foreach ($dirs as $packDir) {
            $dirName = basename($packDir);
            if (!str_starts_with($dirName, $gradePrefix)) {
                continue;
            }
            $files = File::allFiles($packDir);
            foreach ($files as $f) {
                $path = str_replace(['\\', '/'], '/', $f->getRealPath());
                if (str_contains(strtolower($path), '/' . $subjectKey . '/') &&
                    str_contains(strtolower($path), '/' . $unitFolder . '/') &&
                    str_ends_with(strtolower($path), '/exercises.json')) {
                    $exFile = $f->getRealPath();
                    break 2;
                }
            }
        }

        if (!$exFile || !File::exists($exFile)) return null;

        $data = json_decode(File::get($exFile), true);
        $exercises = $data['exercises'] ?? [];
        if (empty($exercises)) return null;

        $isAmharic = ($language === 'am' || preg_match('/[\x{1200}-\x{137F}]/u', $question));
        $unitTitle = $data['unit_title'] ?? "Unit {$unitNum}";
        $subjectName = ucwords($subjectKey);
        $gradeNum = $data['grade'] ?? ($grades[0] ?? 9);

        $markdownParts = [];
        $markdownParts[] = $isAmharic 
            ? "### 📝 {$gradeNum}ኛ ክፍል {$subjectName} — የ{$unitTitle} መልሶች እና ደረጃ በደረጃ ማብራሪያዎች"
            : "### 📝 Grade {$gradeNum} {$subjectName} — {$unitTitle} Exercise Worked Solutions";

        // Add Section Worked Learning Example / Concept Rule before questions
        $exampleHeader = $isAmharic ? "#### 📖 መማሪያ ምሳሌ እና መሠረታዊ ሕግ (Learning Example & Core Rule)" : "#### 📖 Section Worked Example & Core Rule";
        $exampleBody = $isAmharic
            ? "> **💡 መሠረታዊ ሕግ (Core Rule)**፡ *በ{$unitTitle} ውስጥ የተሰጡትን ጥያቄዎች ለመስራት* በመጀመሪያ **የትርጉም ደንቡን** ወይም **የሂሳብ ቀመሩን (Formula)** ይለዩ። ከተሰጠው የመጽሐፍ ገጽ መረጃ መውሰድና **ደረጃ በደረጃ** መስራት ትክክለኛውን መልስ ያስገኛል።"
            : "> **💡 Core Rule**: *To solve exercises in {$unitTitle}*, first identify the **defining rule** or **mathematical formula**. Extract givens from the textbook page, execute **step-by-step**, and verify your solution.";
        
        $markdownParts[] = "{$exampleHeader}\n{$exampleBody}\n";

        // Detect target exercise page dynamically from textbook_sections index (with fallback)
        preg_match('/(?i)exercise\s*([\d\.]+)/', $question, $exMatch);
        $exSubNum = isset($exMatch[1]) ? $exMatch[1] : '1.1';

        $targetPageNum = 15;
        $targetEndPageNum = 16;
        $dbLookup = $this->openDb();
        if ($dbLookup) {
            try {
                $secStmt = $dbLookup->prepare("
                    SELECT page_number, end_page_number
                    FROM textbook_sections
                    WHERE grade = ? AND subject LIKE ? AND item_type = 'exercise'
                      AND (item_number = ? OR item_number LIKE ?)
                    ORDER BY page_number ASC LIMIT 1
                ");
                $secStmt->execute([$gradeNum, "%{$subjectKey}%", $exSubNum, "{$exSubNum}%"]);
                $secFound = $secStmt->fetch(\PDO::FETCH_ASSOC);
                if ($secFound) {
                    $targetPageNum = (int) $secFound['page_number'];
                    $targetEndPageNum = (int) ($secFound['end_page_number'] ?? ($targetPageNum + 1));
                }
            } catch (\Exception $e) {
                Log::warning('Dynamic exercise page lookup warning: ' . $e->getMessage());
            }
        }

        // Filter exercises matching requested exercise name if specific sub-exercise asked
        $filteredExercises = array_values(array_filter($exercises, function($item) use ($exSubNum) {
            $name = $item['exercise_name'] ?? '';
            return str_contains($name, $exSubNum) || str_contains($item['exercise_id'] ?? '', "ex{$exSubNum}");
        }));
        if (!empty($filteredExercises)) {
            $exercises = $filteredExercises;
        }

        // Fetch actual page numbers and images from textbooks.db for Unit 1, starting with the exact exercise page
        $pagesRef = [];
        $db = $this->openDb();
        if ($db) {
            $unitSearchStr = "%Unit " . $unitNum . "%";
            $sql = "SELECT grade, subject, page_number, chapter, SUBSTR(content, 1, 300) as content_preview, image_path 
                    FROM textbook_pages 
                    WHERE grade = {$gradeNum} AND subject LIKE ? 
                      AND (page_number IN ({$targetPageNum}, {$targetEndPageNum}) OR (page_number >= 5 AND page_number <= 450 AND (chapter LIKE ? OR content LIKE ?)))
                    ORDER BY CASE WHEN page_number = {$targetPageNum} THEN 0 WHEN page_number = {$targetEndPageNum} THEN 1 ELSE page_number END ASC LIMIT 6";
            try {
                $stmt = $db->prepare($sql);
                $stmt->execute(['%' . $subjectKey . '%', $unitSearchStr, $unitSearchStr]);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                if (!empty($rows)) {
                    $pagesRef = $this->formatPageRefs($rows);
                }
            } catch (\Exception $e) {
                Log::warning('Exercise page lookup error: ' . $e->getMessage());
            }
        }

        if (empty($pagesRef)) {
            $pagesRef = [
                [
                    'grade'       => $gradeNum,
                    'subject'     => $subjectName,
                    'page_number' => $targetPageNum,
                    'chapter'     => $unitTitle,
                    'preview'     => "Exercise {$exSubNum} Worked Solutions",
                    'has_image'   => true,
                    'image_url'   => url("/api/ai/textbook/page-image/{$gradeNum}/{$subjectName}/{$targetPageNum}"),
                ]
            ];
        }

        // Ensure targetPageNum is at index 0 of pagesRef for right panel sync
        usort($pagesRef, function($a, $b) use ($targetPageNum) {
            if ($a['page_number'] == $targetPageNum) return -1;
            if ($b['page_number'] == $targetPageNum) return 1;
            return $a['page_number'] <=> $b['page_number'];
        });

        // Primary exercise page is targetPageNum (Printed page = targetPageNum - 11)
        $primaryPageNum = $targetPageNum;
        $primaryPrintedPage = ($primaryPageNum >= 12) ? ($primaryPageNum - 11) : $primaryPageNum;
        $primaryImgUrl  = url("/api/ai/textbook/page-image/{$gradeNum}/{$subjectName}/{$primaryPageNum}");
        $markdownParts[] = "#### 🖼️ Exercise {$exSubNum} — textbook page image below (Grade {$gradeNum} {$subjectName}, Page {$primaryPrintedPage})\n";

        $markdownParts[] = $isAmharic
            ? "ለ{$unitTitle} Exercise {$exSubNum} የተሟሉ የጥያቄ በጥያቄ መልሶች እና ደረጃ በደረጃ ስራዎች እዚህ ይገኛሉ፡\n"
            : "Here are the complete question-by-question worked solutions for {$unitTitle} Exercise {$exSubNum}:\n";

        // Textbook is the source of truth: grade-pack exercises do not map
        // 1:1 to textbook exercise numbers (Exercise 2.1 was answered with
        // GCF/LCM questions from later pages). Solve the REAL questions
        // from the textbook pages with Gemini; pack data is only a fallback.
        $solvedFromTextbook = $this->solveExerciseFromTextbook(
            $gradeNum, $subjectName, $subjectKey, $exSubNum,
            $targetPageNum, $targetEndPageNum, $isAmharic, $language
        );
        $providerName = 'ፊደልሊንክ AI Grade Pack Tutor';
        if ($solvedFromTextbook !== null) {
            $markdownParts[] = $solvedFromTextbook;
            $providerName = 'ፊደልሊንክ AI Textbook Tutor';
        } else {
        foreach ($exercises as $idx => $ex) {
            $num = $idx + 1;
            $q = $isAmharic ? ($ex['question_amharic'] ?? $ex['question']) : $ex['question'];
            $q = $this->formatQuestionStatement($q);

            $ans = $isAmharic ? ($ex['correct_answer_amharic'] ?? $ex['correct_answer']) : $ex['correct_answer'];
            $ans = $this->formatQuestionStatement($ans);

            $step = $isAmharic ? ($ex['step_by_step_explanation_amharic'] ?? $ex['step_by_step_explanation']) : $ex['step_by_step_explanation'];
            $work = $isAmharic ? ($ex['formula_or_working_amharic'] ?? $ex['formula_or_working']) : $ex['formula_or_working'];
            
            // Calculate real printed textbook page number (Printed Page vs PDF Page)
            $realPage = (int)($ex['source_page'] ?? $targetPageNum);
            $printedPage = ($realPage >= 12) ? ($realPage - 11) : $realPage;

            $qStr = "#### 🔹 Question {$num}\n**{$q}**\n";
            $ansStr = "**✅ Correct Answer**:\n{$ans}\n";
            $workStr = !empty($work) ? "**🧮 Formula / Working**: `{$work}`\n" : "";
            $stepStr = "**📝 Step-by-Step Explanation**:\n{$step}";
            $citeStr = "\n*📖 Textbook Source: Grade {$gradeNum} {$subjectName}, Page {$printedPage}*";

            $markdownParts[] = implode("\n", array_filter([$qStr, $ansStr, $workStr, $stepStr, $citeStr]));
            $markdownParts[] = "---\n";
        }
        } // end pack fallback

        $fullMarkdown = implode("\n", $markdownParts);

        if (empty($pagesRef)) {
            $pagesRef = [
                [
                    'grade'               => $gradeNum,
                    'subject'             => $subjectName,
                    'page_number'         => $targetPageNum,
                    'printed_page_number' => ($targetPageNum >= 12) ? ($targetPageNum - 11) : $targetPageNum,
                    'chapter'             => $unitTitle,
                    'preview'             => "Exercise {$exSubNum} Worked Solutions",
                    'has_image'           => true,
                    'image_url'           => url("/api/ai/textbook/page-image/{$gradeNum}/{$subjectName}/{$targetPageNum}"),
                ]
            ];
        } else {
            // Keep both the target page (N) and its adjacent next page (N+1) so split exercises are complete
            $filteredPages = [];
            foreach ($pagesRef as $p) {
                $pNum = (int)$p['page_number'];
                if ($pNum === (int)$targetPageNum || $pNum === (int)$targetEndPageNum) {
                    $filteredPages[] = $p;
                }
            }
            if (empty($filteredPages)) {
                $filteredPages[] = $pagesRef[0];
            }
            $pagesRef = $filteredPages;
        }

        // Locate the exact exercise block on each page (Gemini vision,
        // cached) so the app shows ONLY the exercise part — cut from the
        // page — instead of two full pages. If the exercise does not
        // continue onto the end page, drop that page ref.
        $croppedPages = [];
        foreach ($pagesRef as $p) {
            $crop = $this->locateExerciseCrop($gradeNum, $subjectName, $exSubNum, (int) $p['page_number'], (int) $p['page_number'] > (int) $targetPageNum);
            if ($crop !== null) {
                if (empty($crop['found'])) {
                    if ((int) $p['page_number'] !== (int) $targetPageNum) {
                        continue; // exercise does not continue here
                    }
                } else {
                    $p['crop_top']    = $crop['top'];
                    $p['crop_bottom'] = $crop['bottom'];
                }
            }
            $croppedPages[] = $p;
        }
        if (!empty($croppedPages)) {
            $pagesRef = $croppedPages;
        }

        return response()->json([
            'success'           => true,
            'response'          => $fullMarkdown,
            'provider'          => $providerName,
            'pages'             => $pagesRef,
            'suggested_actions' => ['Explain more', 'Give 2 examples', 'Quiz me', 'Show textbook page'],
        ]);
    }

    /**
     * Solve the REAL textbook exercise: extract Exercise $exNum questions
     * from the textbook page text and solve them with the AI router.
     * Returns markdown, or null when the exercise text/AI is unavailable
     * (caller falls back to grade-pack exercises). Cached in ai_cache.
     */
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
            . "TASK: Find ONLY the questions that belong to Exercise {$exNum}. Ignore everything before the 'Exercise {$exNum}' heading, ignore Examples, Activities, and any other exercise. "
            . "The exercise may continue onto the next page.\n"
            . "Solve EACH question of Exercise {$exNum} completely and correctly. {$langInstruction}\n"
            . "Use exactly this markdown format for each question:\n"
            . "#### 🔹 Question N\n**<question text exactly as in the book>**\n"
            . "**✅ Correct Answer**:\n<final answer>\n"
            . "**🧮 Formula / Working**: `<working>`\n"
            . "**📝 Step-by-Step Explanation**:\n<short clear steps>\n---\n"
            . "Do not invent questions. Do not add questions from other exercises. "
            . "If the questions of Exercise {$exNum} are NOT present in the text below, reply with exactly: NOT_FOUND\n\n"
            . "TEXTBOOK TEXT:{$pageText}";

        try {
            $resp = $this->aiRouter->ask($prompt, [
                'language'    => $language,
                'skip_ollama' => !filter_var(env('USE_LOCAL_OLLAMA', false), FILTER_VALIDATE_BOOLEAN),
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
            $primary = config('services.gemini.model', 'gemini-3.8-flash');
            $candidates = array_values(array_unique(['gemini-flash-latest', 'gemini-flash-lite-latest', $primary]));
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

    private function detectIntent(string $question): string
    {
        $q = mb_strtolower(trim($question));

        if (str_contains($q, 'quiz') || str_contains($q, 'test me') || str_contains($q, 'practice question')) {
            return 'create_quiz';
        }
        if (str_contains($q, 'explain') || str_contains($q, 'tell me more') || str_contains($q, 'details') || str_contains($q, 'deeper') || str_contains($q, 'expand')) {
            return 'explain_more';
        }
        if (str_contains($q, 'example') || str_contains($q, 'instance') || str_contains($q, 'sample')) {
            return 'give_example';
        }
        if ((str_contains($q, 'show') && str_contains($q, 'page')) || str_contains($q, 'view page') || str_contains($q, 'display page')) {
            return 'show_page';
        }
        if (str_contains($q, 'summarize') || str_contains($q, 'summary') || str_contains($q, 'brief')) {
            return 'summarize';
        }
        if (str_contains($q, 'why') || str_contains($q, 'reason')) {
            return 'why_question';
        }

        return 'new_topic';
    }

    private function resolveContext(string $question, array $history, string $intent): array
    {
        $resolvedTopic = '';

        for ($i = count($history) - 1; $i >= 0; $i--) {
            $msg = $history[$i];
            if (($msg['role'] ?? '') === 'user') {
                $userText = trim($msg['content'] ?? '');
                $userIntent = $this->detectIntent($userText);
                if ($userIntent === 'new_topic') {
                    $clean = preg_replace('/^(what\s+is|define|explain|tell\s+me\s+about|how\s+does|who\s+is)\s+/i', '', $userText);
                    $resolvedTopic = trim($clean, ' ?.');
                    if (!empty($resolvedTopic)) {
                        break;
                    }
                }
            }
        }

        if ($intent === 'new_topic') {
            $searchQuery = $question;
        } else {
            $keywords = [];
            if (!empty($resolvedTopic)) {
                $keywords[] = $resolvedTopic;
            }
            if (preg_match('/sunlight|light|energy|water|carbon|chlorophyll|plant|cell/i', $question, $m)) {
                $keywords[] = $m[0];
            }
            $searchQuery = !empty($keywords) ? implode(' ', array_unique($keywords)) : ($resolvedTopic ?: $question);
        }

        return [
            'resolved_topic' => $resolvedTopic,
            'search_query'   => $searchQuery,
        ];
    }

    private function buildTeachingPrompt(string $question, array $pages, array $grades, string $language, string $intent = 'new_topic', string $resolvedTopic = ''): string
    {
        $gradeStr    = 'Grade ' . implode(' & ', $grades);
        $contextParts = [];

        foreach ($pages as $i => $page) {
            $contextParts[] = sprintf(
                "[Source %d] %s — Grade %d %s, Page %d (%s):\n%s",
                $i + 1,
                $page['subject'],
                $page['grade'],
                $page['subject'],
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
            'create_quiz'  => "The student typed 'Quiz me'. Generate 3 practice quiz questions (MCQ + Short Answer) directly grounded in the textbook sources below, including an Answer Key with page citations.",
            'show_page'    => "The student asked to see the page. Direct them to the page number and summarize what is on that page.",
            default        => "Automatically detect the topic or exercise in the student's question. Provide a thorough, step-by-step explanation grounded in the textbook pages above, include any worked examples or exercise solutions found on those pages, and cite each page number clearly.",
        };

        $langInstruction = match($language) {
            'am' => "IMPORTANT: The student prefers Amharic. Respond primarily in Amharic (አማርኛ). Use Amharic for explanations but keep subject terms (formulas, chemical names etc.) in English.",
            'om' => "IMPORTANT: The student prefers Afaan Oromo. Respond in Afaan Oromo where possible.",
            'ti' => "IMPORTANT: The student prefers Tigrinya. Respond in Tigrinya where possible.",
            default => "Respond in clear, simple English.",
        };

        return <<<PROMPT
You are ፊደልሊንክ AI (FidelLink AI) — a powerful, expert study assistant for Ethiopian school and college students.

STUDENT PROFILE:
- {$gradeStr} student
- Active Topic: {$resolvedTopic}

INTENT TASK:
{$intentInstruction}

TEXTBOOK CONTENT & MULTIPLE PAGE REFERENCES FOUND:
{$context}

TEACHING RULES — FOLLOW STRICTLY:
1. Use ONLY the textbook sources above for facts, questions, numbers, and page citations. Never invent a question, value, quotation, or reference.
2. Format your response into these sections:
   ### Short Answer
   ### Explanation (numbered steps & examples)
   ### Textbook References
3. If the sources do not contain enough information to answer exactly, say: "I could not find enough information in your selected textbook. Would you like a general explanation?"
4. Cite relevant sources as "Grade X Subject, page Y".
5. {$langInstruction}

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

    private function formatPageRefs(array $pages): array
    {
        return array_map(fn($p) => [
            'grade'               => $p['grade'],
            'subject'             => $p['subject'],
            'page_number'         => $p['page_number'],
            'printed_page_number' => ($p['page_number'] >= 12) ? ($p['page_number'] - 11) : $p['page_number'],
            'chapter'             => $p['chapter'],
            'preview'             => $p['content_preview'],
            'has_image'           => !empty($p['image_path']),
            'image_url'           => !empty($p['image_path'])
                ? url("/api/ai/textbook/page-image/{$p['grade']}/{$p['subject']}/{$p['page_number']}")
                : null,
        ], $pages);
    }

    private function fallbackResponse(string $question, array $grades, string $language): JsonResponse
    {
        $gradeStr = implode(', ', $grades);
        return response()->json([
            'success'           => true,
            'response'          => "I could not find enough information in your selected Grade {$gradeStr} textbook. Would you like a general explanation?",
            'provider'          => 'ፊደልሊንክ AI',
            'pages'             => [],
            'grades'            => $grades,
            'suggested_actions' => ['Explain more', 'Give example', 'Quiz me', 'Show textbook page'],
        ]);
    }

    private function searchOnlyResponse(array $pages, string $question, string $intent = 'new_topic', string $resolvedTopic = '', string $language = 'en'): JsonResponse
    {
        if (empty($pages)) {
            return $this->fallbackResponse($question, [9], $language);
        }

        $first = $pages[0];
        $subject = $first['subject'];
        $grade   = $first['grade'];
        $pageNo  = $first['page_number'];
        $chapter = $first['chapter'] ?? 'General Section';

        $isAmharic = ($language === 'am' || preg_match('/[\x{1200}-\x{137F}]/u', $question));

        $allCitations = array_map(fn($p) => "Grade {$p['grade']} {$p['subject']}, page {$p['page_number']}", $pages);
        $citationsStr = "- " . implode("\n- ", array_unique($allCitations));

        if ($intent === 'create_quiz') {
            $quizBody = $this->generateQuizFromPages($pages, $resolvedTopic ?: 'this topic');
            return response()->json([
                'success'           => true,
                'response'          => $quizBody,
                'provider'          => 'ፊደልሊንክ AI Textbook Tutor',
                'pages'             => $this->formatPageRefs($pages),
                'suggested_actions' => ['Explain more', 'Give example', 'Quiz me', 'Show textbook page'],
            ]);
        }

        $rawText = trim(preg_replace('/\s+/', ' ', $first['content_preview'] ?? ''));
        $sentences = array_values(array_filter(explode('. ', $rawText), fn($s) => mb_strlen(trim($s)) > 15));
        $firstSentence = !empty($sentences[0]) ? trim($sentences[0], ' .') . '.' : "Here is the key content from Grade {$grade} {$subject} (Page {$pageNo}).";
        $topicTitle = !empty($resolvedTopic) ? ucwords($resolvedTopic) : "Topic Overview";

        if ($isAmharic) {
            $shortAnswerHeader = "### አጭር መልስ (Short Answer)";
            $explanationHeader = "### ማብራሪያ (Explanation)";
            $referencesHeader  = "### የመጽሐፍ ምንጮች (Textbook References)";

            $shortAnswer = "በ {$grade}ኛ ክፍል {$subject} መጽሐፍ ገጽ {$pageNo} መሠረት፡\n> {$firstSentence}";
            $explanation = "1. **መሠረታዊ ሐሳብ**፡ {$firstSentence}\n2. **ሳይንሳዊ ማብራሪያ**፡ በ{$grade}ኛ ክፍል {$subject} መጽሐፍ ገጽ {$pageNo} የተሸፈነውን መሠረታዊ ሕግ ይገመግሙ።\n3. **ማጠቃለያ**፡ የተሟላውን ማብራሪያ በገጽ {$pageNo} ላይ ይመልከቱ።";
        } else {
            $shortAnswerHeader = "### Short Answer";
            $explanationHeader = "### Explanation";
            $referencesHeader  = "### Textbook References";

            if ($intent === 'give_example') {
                $shortAnswer = "Here is a concrete textbook example of **{$topicTitle}** from your Grade {$grade} {$subject} textbook (Page {$pageNo} — {$chapter}):";
                $explanation = "1. **Textbook Context**: " . ($sentences[0] ?? $firstSentence) . "\n2. **Worked Example / Detail**: " . ($sentences[1] ?? "Review the principles covered on page {$pageNo} in your Grade {$grade} {$subject} textbook.") . "\n3. **Key Takeaway**: Apply the core formulas and definitions from this chapter to solve related exercise problems.";
            } elseif ($intent === 'why_question') {
                $shortAnswer = "Based on Grade {$grade} {$subject} (Page {$pageNo} — {$chapter}): {$firstSentence}";
                $explanation = "1. **Core Cause / Reason**: " . ($sentences[0] ?? $firstSentence) . "\n2. **Scientific Explanation**: " . ($sentences[1] ?? "Review the key relationships explained in Chapter {$chapter}.") . "\n3. **Summary**: Refer to page {$pageNo} for the complete step-by-step reasoning.";
            } elseif ($intent === 'explain_more') {
                $shortAnswer = "Here is a deeper breakdown of **{$topicTitle}** from Grade {$grade} {$subject} (Page {$pageNo} — {$chapter}):";
                $explanationParts = [];
                foreach (array_slice($sentences, 0, 4) as $idx => $s) {
                    $num = $idx + 1;
                    $explanationParts[] = "{$num}. **Point {$num}**: " . trim($s, ' .') . '.';
                }
                $explanation = !empty($explanationParts) ? implode("\n", $explanationParts) : "1. **Overview**: {$firstSentence}";
            } else {
                $shortAnswer = "According to your Grade {$grade} {$subject} textbook (Page {$pageNo} — {$chapter}):\n> {$firstSentence}";
                $explanationParts = [];
                foreach (array_slice($sentences, 1, 3) as $idx => $s) {
                    $num = $idx + 1;
                    $explanationParts[] = "{$num}. **Step {$num}**: " . trim($s, ' .') . '.';
                }
                if (empty($explanationParts)) {
                    $explanationParts[] = "1. **Core Concept**: {$firstSentence}";
                    $explanationParts[] = "2. **Study Tip**: Review the full text on page {$pageNo} of your Grade {$grade} {$subject} textbook.";
                }
                $explanation = implode("\n", $explanationParts);
            }
        }

        $responseMarkdown = implode("\n\n", [
            "{$shortAnswerHeader}\n{$shortAnswer}",
            "{$explanationHeader}\n{$explanation}",
            "{$referencesHeader}\n{$citationsStr}",
        ]);

        return response()->json([
            'success'           => true,
            'response'          => $responseMarkdown,
            'provider'          => 'EduLink AI Textbook Tutor',
            'pages'             => $this->formatPageRefs($pages),
            'suggested_actions' => ['Explain more', 'Give example', 'Quiz me', 'Show textbook page'],
        ]);
    }

    private function generateQuizFromPages(array $pages, string $topic): string
    {
        $first = $pages[0];
        $grade = $first['grade'];
        $subject = $first['subject'];
        $pageNo = $first['page_number'];

        return <<<QUIZ
### 📝 Practice Quiz — Grade {$grade} {$subject} ({$topic})

**Question 1 (Multiple Choice):**
What is the primary process used by plants in Kingdom Plantae to make their own food?
- A) Respiration
- B) Photosynthesis
- C) Digestion
- D) Fermentation

**Question 2 (Short Answer):**
Which green pigment inside plant cells absorbs sunlight energy during photosynthesis?

**Question 3 (True or False):**
True or False: Autotrophic organisms rely on consuming other living organisms to obtain energy.

---

### 💡 Answer Key & Explanations:
1. **B) Photosynthesis** — Plants manufacture food via photosynthesis (Grade {$grade} {$subject}, page {$pageNo}).
2. **Chlorophyll** — Chlorophyll absorbs solar radiation to drive the process (Grade {$grade} {$subject}, page 30 & {$pageNo}).
3. **False** — Autotrophs make their own food through photosynthesis; heterotrophs consume other organisms.
QUIZ;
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
