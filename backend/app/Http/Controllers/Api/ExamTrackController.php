<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ExamTracks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Exam tracks (Ministry 5-6, Ministry 7-8, Matric 9-12) and matching a student's question to a real past-exam question.
 *
 *   GET  /api/exam-tracks            the three tracks and how much exam material each has
 *   GET  /api/exam-tracks/me         the signed-in student's track
 *   POST /api/exam-tracks/join       choose a track
 *   POST /api/ai/textbook/exam-match find the same question in past exams: official answer, no AI, no tokens
 */
class ExamTrackController extends Controller
{
    private string $examDbPath;

    public function __construct()
    {
        $this->examDbPath = base_path('../exam/data/exams.db');
    }

    public function index(): JsonResponse
    {
        $db = $this->openExamDb();
        $tracks = [];
        foreach (ExamTracks::all() as $track) {
            $row = ['exams' => 0, 'questions' => 0, 'real' => 0, 'model' => 0];
            if ($db) {
                try {
                    $stmt = $db->prepare('SELECT COUNT(*) AS exams, COALESCE(SUM(total_questions), 0) AS questions,
                        COALESCE(SUM(exam_type = \'real\'), 0) AS real, COALESCE(SUM(exam_type = \'model\'), 0) AS model
                        FROM exams WHERE grade = ?');
                    $stmt->execute([$track['exam_grade']]);
                    $row = array_map('intval', $stmt->fetch(\PDO::FETCH_ASSOC) ?: $row);
                } catch (\Throwable $e) {
                    Log::warning('ExamTracks index: ' . $e->getMessage());
                }
            }
            $tracks[] = $track + ['exam_material' => $row];
        }

        return response()->json(['success' => true, 'data' => ['tracks' => $tracks]]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['track' => ExamTracks::find($request->user()->exam_track)]]);
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['track' => ['required', 'string', 'in:' . implode(',', array_keys(ExamTracks::all()))]]);
        $request->user()->forceFill(['exam_track' => $data['track']])->save();

        return response()->json(['success' => true, 'data' => ['track' => ExamTracks::find($data['track'])]]);
    }

    public function examMatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question' => 'required|string|min:8|max:3000',
            'track'    => 'nullable|string|in:' . implode(',', array_keys(ExamTracks::all())),
            'language' => 'nullable|in:am,en',
        ]);
        $language = $data['language'] ?? 'am';
        $track = ExamTracks::find($data['track'] ?? $request->user()->exam_track);

        $matches = $this->findMatches($data['question'], $track ? [$track['exam_grade']] : []);

        return response()->json(['success' => true, 'data' => [
            'found'   => $matches !== [],
            'matches' => $matches,
            'note'    => $matches === [] ? null : ($language === 'am'
                ? 'ይህ ጥያቄ በቀድሞ ፈተና ላይ ተገኝቷል። መልሱ ከፈተናው የመልስ ቁልፍ ነው፤ "ሞዴል" ማለት የእውነተኛ ፈተና ሳይሆን የሞዴል ፈተና ነው።'
                : 'This question appears in a past exam. The answer is from the exam answer key; "model" means a model exam, not the real paper.'),
        ]]);
    }

    /** Past-exam questions that are (nearly) the student's question, best first. */
    private function findMatches(string $question, array $examGrades): array
    {
        $db = $this->openExamDb();
        if (!$db) {
            return [];
        }
        $queryTokens = $this->tokens($question);
        if (count($queryTokens) < 4) {
            return [];
        }

        // Pre-filter with the longest words (rare words), then score the few candidates in PHP.
        $probe = $queryTokens;
        usort($probe, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $probe = array_slice($probe, 0, 6);
        $like = implode(' OR ', array_fill(0, count($probe), 'q.question_text LIKE ?'));
        $params = array_map(fn ($t) => '%' . str_replace(['%', '_'], ['', ''], $t) . '%', $probe);

        $sql = "SELECT q.question_number, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, q.explanation,
                       e.grade, e.year_ec, e.subject, e.exam_type, e.region, e.title, e.has_answers
                FROM exam_questions q JOIN exams e ON e.id = q.exam_id WHERE ($like)";
        if ($examGrades) {
            $sql .= ' AND e.grade IN (' . implode(',', array_map('intval', $examGrades)) . ')';
        }
        $sql .= ' LIMIT 600';

        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            Log::warning('ExamTracks match: ' . $e->getMessage());

            return [];
        }

        $scored = [];
        foreach ($rows as $row) {
            $candidate = $this->tokens($row['question_text'] . ' ' . $row['option_a'] . ' ' . $row['option_b'] . ' ' . $row['option_c'] . ' ' . $row['option_d']);
            if (!$candidate) {
                continue;
            }
            $common = count(array_intersect($queryTokens, $candidate));
            // Dice similarity: a long reading passage or a long photo does not match a short question by accident.
            $dice = 2 * $common / (count($queryTokens) + count($candidate));
            if ($common >= 4 && $dice >= 0.45) {
                $scored[] = [$dice, $row];
            }
        }
        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        $out = [];
        $seen = [];
        foreach ($scored as [$dice, $row]) {
            // The same question repeated in several papers is one answer; keep the first (best) of each text.
            $key = md5($row['question_text'] . $row['option_a']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $letter = strtoupper(trim((string) $row['correct_answer']));
            $options = ['A' => $row['option_a'], 'B' => $row['option_b'], 'C' => $row['option_c'], 'D' => $row['option_d']];
            $hasAnswer = (int) $row['has_answers'] === 1 && isset($options[$letter]);
            $out[] = [
                'similarity'      => (int) round($dice * 100),
                'grade'           => (int) $row['grade'],
                'year_ec'         => (int) $row['year_ec'],
                'subject'         => $row['subject'],
                'exam_type'       => $row['exam_type'],        // real | model
                'region'          => $row['region'],
                'title'           => $row['title'],
                'question_number' => (int) $row['question_number'],
                'question_text'   => $row['question_text'],
                'options'         => $options,
                'answer'          => $hasAnswer ? ['letter' => $letter, 'text' => $options[$letter]] : null,
                'explanation'     => $hasAnswer ? $row['explanation'] : null,
            ];
            if (count($out) === 3) break;
        }

        return $out;
    }

    /** Lowercase words of 3+ letters (2+ for Ethiopic), without very common words. */
    private function tokens(string $text): array
    {
        $stop = ['the', 'and', 'which', 'what', 'following', 'that', 'this', 'with', 'from', 'are', 'for', 'not', 'all', 'none', 'above', 'answer', 'question', 'choose', 'correct', 'best', 'was', 'were', 'has', 'have', 'his', 'her', 'they', 'their', 'one', 'two'];
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $m);
        $out = [];
        foreach ($m[0] as $w) {
            $ethiopic = (bool) preg_match('/[\x{1200}-\x{137F}]/u', $w);
            if (mb_strlen($w) >= ($ethiopic ? 2 : 3) && !in_array($w, $stop, true)) {
                $out[$w] = true;
            }
        }

        return array_keys($out);
    }

    private function openExamDb(): ?\PDO
    {
        if (!is_file($this->examDbPath)) {
            return null;
        }
        try {
            return new \PDO('sqlite:' . $this->examDbPath, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\Throwable $e) {
            Log::error('ExamTracks: exams.db open failed: ' . $e->getMessage());

            return null;
        }
    }
}
