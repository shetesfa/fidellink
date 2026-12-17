<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Support\ExamTracks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/ai/textbook/track-pages
 * Up to 20 book pages about the student's question from EVERY grade of the exam track, grouped by grade.
 * Finding pages costs no AI tokens, so the student sees the whole picture (grade 5, 6, 7, 8 ...) and the AI is
 * still given only the best few. Needs openDb() and sanitizeFtsQuery() from TextbookAiController.
 */
trait TrackPages
{
    public function trackPages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question' => 'required|string|min:3|max:1500',
            'track'    => 'nullable|string|in:' . implode(',', array_keys(ExamTracks::all())),
            'subject'  => 'nullable|string|max:100',
            'limit'    => 'nullable|integer|between:5,30',
        ]);
        $track = ExamTracks::find($data['track'] ?? $request->user()->exam_track);
        if ($track === null) {
            return response()->json(['success' => false, 'message' => 'Choose an exam track first.'], 422);
        }
        $limit = (int) ($data['limit'] ?? 20);

        $db = $this->openDb();
        if (!$db) {
            return response()->json(['success' => false, 'message' => 'The textbook database is not ready.'], 503);
        }

        $fts = $this->sanitizeFtsQuery($data['question'], 'or');
        if (trim($fts) === '') {
            return response()->json(['success' => true, 'data' => ['track' => $track, 'total' => 0, 'by_grade' => []]]);
        }

        $perGrade = [];
        try {
            foreach ($track['grades'] as $grade) {
                $sql = 'SELECT tp.grade, tp.subject, tp.page_number, SUBSTR(tp.content, 1, 240) AS snippet
                        FROM textbook_fts f JOIN textbook_pages tp ON tp.id = f.rowid
                        WHERE textbook_fts MATCH ' . $db->quote($fts) . ' AND tp.grade = ? AND tp.page_number > 8';
                $params = [(int) $grade];
                if (!empty($data['subject'])) {
                    $sql .= ' AND tp.subject LIKE ?';
                    $params[] = '%' . $data['subject'] . '%';
                }
                $sql .= ' ORDER BY rank LIMIT ' . $limit;
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $perGrade[$grade] = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            }
        } catch (\Throwable $e) {
            Log::warning('TrackPages search: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Search failed. Try other words.'], 500);
        }

        // Take turns between the grades so every grade of the track is represented, best page of each first.
        $picked = [];
        $count = 0;
        for ($i = 0; $count < $limit; $i++) {
            $added = false;
            foreach ($perGrade as $grade => $rows) {
                if (isset($rows[$i]) && $count < $limit) {
                    $picked[$grade][] = $rows[$i];
                    $count++;
                    $added = true;
                }
            }
            if (!$added) break;
        }

        $byGrade = [];
        $total = 0;
        foreach ($track['grades'] as $grade) {
            $pages = [];
            foreach ($picked[$grade] ?? [] as $row) {
                $printed = $this->printedPageFor($row, (string) $row['snippet']);
                $pages[] = [
                    'grade'               => (int) $row['grade'],
                    'subject'             => $row['subject'],
                    'page_number'         => (int) $row['page_number'],
                    'printed_page_number' => $printed,
                    'snippet'             => trim(preg_replace('/\s+/u', ' ', (string) $row['snippet'])),
                    'image_url'           => url('/api/ai/textbook/page-image/' . $row['grade'] . '/' . rawurlencode((string) $row['subject']) . '/' . $row['page_number']),
                ];
                $total++;
            }
            $byGrade[] = ['grade' => $grade, 'pages' => $pages];
        }

        return response()->json(['success' => true, 'data' => ['track' => $track, 'total' => $total, 'by_grade' => $byGrade]]);
    }
}
