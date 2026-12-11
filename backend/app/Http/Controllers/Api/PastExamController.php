<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PastExamController extends Controller
{
    private string $dbPath;

    public function __construct()
    {
        $this->dbPath = base_path('../exam/data/exams.db');
    }

    private function openDb(): ?\PDO
    {
        if (!file_exists($this->dbPath)) {
            return null;
        }
        return new \PDO('sqlite:' . $this->dbPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /**
     * GET /api/exams?grade=12&year=2015&subject=Biology&type=real
     */
    public function index(Request $request): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) {
            return response()->json(['success' => false, 'message' => 'Exam database not ready.'], 503);
        }

        $sql = "SELECT id, grade, year_ec, subject, exam_type, region, title, time_limit_minutes, total_questions, has_answers
                FROM exams WHERE 1=1";
        $params = [];

        if ($request->filled('grade')) {
            $sql .= " AND grade = ?";
            $params[] = (int) $request->input('grade');
        }
        if ($request->filled('year')) {
            $sql .= " AND year_ec = ?";
            $params[] = (int) $request->input('year');
        }
        if ($request->filled('subject') && strtolower((string) $request->input('subject')) !== 'all') {
            $sql .= " AND subject LIKE ?";
            $params[] = '%' . trim((string) $request->input('subject')) . '%';
        }
        if ($request->filled('type') && strtolower((string) $request->input('type')) !== 'all') {
            $sql .= " AND exam_type = ?";
            $params[] = strtolower((string) $request->input('type'));
        }

        $sql .= " ORDER BY grade DESC, year_ec DESC, subject ASC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $exams = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return response()->json(['success' => true, 'exams' => $exams]);
    }

    /**
     * GET /api/exams/{id}/take
     * Returns questions WITHOUT correct_answer / explanation.
     */
    public function take(int $id): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) {
            return response()->json(['success' => false, 'message' => 'Exam database not ready.'], 503);
        }

        $examStmt = $db->prepare("SELECT * FROM exams WHERE id = ?");
        $examStmt->execute([$id]);
        $exam = $examStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$exam) {
            return response()->json(['success' => false, 'message' => 'Exam not found.'], 404);
        }

        $qStmt = $db->prepare(
            "SELECT id, question_number, question_text, option_a, option_b, option_c, option_d
             FROM exam_questions WHERE exam_id = ? ORDER BY question_number ASC"
        );
        $qStmt->execute([$id]);
        $questions = $qStmt->fetchAll(\PDO::FETCH_ASSOC);

        return response()->json([
            'success' => true,
            'exam' => $exam,
            'questions' => $questions,
        ]);
    }

    /**
     * GET /api/exams/{id}/download
     * Returns full exam + answers/explanations for offline practice.
     */
    public function download(int $id): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) {
            return response()->json(['success' => false, 'message' => 'Exam database not ready.'], 503);
        }

        $examStmt = $db->prepare("SELECT * FROM exams WHERE id = ?");
        $examStmt->execute([$id]);
        $exam = $examStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$exam) {
            return response()->json(['success' => false, 'message' => 'Exam not found.'], 404);
        }

        $qStmt = $db->prepare(
            "SELECT id, question_number, question_text, option_a, option_b, option_c, option_d, correct_answer, explanation
             FROM exam_questions WHERE exam_id = ? ORDER BY question_number ASC"
        );
        $qStmt->execute([$id]);
        $questions = $qStmt->fetchAll(\PDO::FETCH_ASSOC);

        return response()->json([
            'success' => true,
            'exam' => $exam,
            'questions' => $questions,
        ]);
    }

    /**
     * POST /api/exams/{id}/submit
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        $db = $this->openDb();
        if (!$db) {
            return response()->json(['success' => false, 'message' => 'Exam database not ready.'], 503);
        }

        $answers = $request->input('answers', []);
        if (!is_array($answers)) {
            $answers = [];
        }

        $qStmt = $db->prepare(
            "SELECT id, question_number, correct_answer, explanation
             FROM exam_questions WHERE exam_id = ? ORDER BY question_number ASC"
        );
        $qStmt->execute([$id]);
        $questions = $qStmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($questions)) {
            return response()->json(['success' => false, 'message' => 'Exam not found.'], 404);
        }

        $score = 0;
        $gradable = 0;
        $results = [];

        foreach ($questions as $q) {
            $qid = (string) $q['id'];
            $qnum = (string) $q['question_number'];
            $selected = $answers[$qid] ?? $answers[$qnum] ?? null;
            $correct = $q['correct_answer'];

            $isCorrect = false;
            if ($correct !== null && $correct !== '') {
                $gradable++;
                $isCorrect = strtoupper((string) $selected) === strtoupper((string) $correct);
                if ($isCorrect) {
                    $score++;
                }
            }

            $results[] = [
                'question_id' => (int) $q['id'],
                'question_number' => (int) $q['question_number'],
                'selected' => $selected,
                'correct_answer' => $correct,
                'is_correct' => $isCorrect,
                'explanation' => $q['explanation'],
            ];
        }

        $percentage = $gradable > 0 ? round(($score / $gradable) * 100, 1) : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'score' => $score,
                'total_gradable' => $gradable,
                'total_questions' => count($questions),
                'percentage' => $percentage,
                'results' => $results,
            ],
        ]);
    }
}
