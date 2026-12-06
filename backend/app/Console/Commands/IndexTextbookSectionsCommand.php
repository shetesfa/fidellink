<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class IndexTextbookSectionsCommand extends Command
{
    protected $signature = 'textbook:index {--fresh : Clear existing sections before indexing}';
    protected $description = 'Index all textbook pages in textbooks.db by Unit, Topic, Exercise, and Example in page order';

    public function handle(): int
    {
        $dbPath = base_path('../textbook_ai/data/textbooks.db');
        if (!file_exists($dbPath)) {
            $this->error("Database not found at: {$dbPath}");
            return 1;
        }

        $db = new \PDO('sqlite:' . $dbPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        $db->exec("
            CREATE TABLE IF NOT EXISTS textbook_sections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                grade INTEGER NOT NULL,
                subject TEXT NOT NULL,
                page_number INTEGER NOT NULL,
                end_page_number INTEGER NOT NULL,
                item_type TEXT NOT NULL,
                item_number TEXT,
                title TEXT,
                snippet TEXT,
                image_path TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_ts_grade_sub ON textbook_sections(grade, subject);
            CREATE INDEX IF NOT EXISTS idx_ts_type_num ON textbook_sections(item_type, item_number);
            CREATE INDEX IF NOT EXISTS idx_ts_page ON textbook_sections(grade, subject, page_number);
        ");

        if ($this->option('fresh')) {
            $db->exec("DELETE FROM textbook_sections");
        } else {
            $db->exec("DELETE FROM textbook_sections");
        }

        $this->info("Reading textbook_pages in order...");
        $rows = $db->query("
            SELECT id, grade, subject, page_number, chapter, content, image_path
            FROM textbook_pages
            ORDER BY grade ASC, subject ASC, page_number ASC
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $totalPages = count($rows);
        $this->info("Found {$totalPages} pages. Indexing units, exercises, and examples...");

        $db->beginTransaction();
        $insert = $db->prepare("
            INSERT INTO textbook_sections
                (grade, subject, page_number, end_page_number, item_type, item_number, title, snippet, image_path)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $counts = ['unit' => 0, 'exercise' => 0, 'example' => 0];

        for ($i = 0; $i < $totalPages; $i++) {
            $row = $rows[$i];
            $nextRow = ($i + 1 < $totalPages) ? $rows[$i + 1] : null;
            $hasNextSameBook = $nextRow
                && (int)$nextRow['grade'] === (int)$row['grade']
                && $nextRow['subject'] === $row['subject']
                && (int)$nextRow['page_number'] === ((int)$row['page_number'] + 1);

            $content = (string)$row['content'];
            $pageNum = (int)$row['page_number'];
            $endPage = $hasNextSameBook ? ($pageNum + 1) : $pageNum;

            // 1. Detect Units / Chapters
            if (preg_match_all('/\b(?:Unit|Chapter)\s+(\d+)\b[^\n]{0,80}/i', $content, $uMatches, PREG_OFFSET_CAPTURE)) {
                $seenUnits = [];
                foreach ($uMatches[0] as $idx => $match) {
                    $num = $uMatches[1][$idx][0];
                    if (isset($seenUnits[$num])) continue;
                    $seenUnits[$num] = true;

                    $title = trim(preg_replace('/\s+/', ' ', $match[0]));
                    $offset = $match[1];
                    $snippet = trim(preg_replace('/\s+/', ' ', mb_substr($content, $offset, 350)));

                    $insert->execute([
                        $row['grade'],
                        $row['subject'],
                        $pageNum,
                        $endPage,
                        'unit',
                        $num,
                        $title,
                        $snippet,
                        $row['image_path'],
                    ]);
                    $counts['unit']++;
                }
            }

            // 2. Detect Exercises (Exercise 1.2, Activity 2.1, Review Exercise)
            if (preg_match_all('/\b(?:Review\s+)?Exercise\s+(\d+(?:\.\d+)?)\b[^\n]{0,80}/i', $content, $eMatches, PREG_OFFSET_CAPTURE)) {
                $seenEx = [];
                foreach ($eMatches[0] as $idx => $match) {
                    $num = $eMatches[1][$idx][0];
                    if (isset($seenEx[$num])) continue;
                    $seenEx[$num] = true;

                    $title = trim(preg_replace('/\s+/', ' ', $match[0]));
                    $offset = $match[1];
                    $snippet = trim(preg_replace('/\s+/', ' ', mb_substr($content, $offset, 450)));

                    // Check if next page continues this exercise (doesn't immediately start another unit)
                    $exEndPage = $hasNextSameBook ? ($pageNum + 1) : $pageNum;

                    $insert->execute([
                        $row['grade'],
                        $row['subject'],
                        $pageNum,
                        $exEndPage,
                        'exercise',
                        $num,
                        $title,
                        $snippet,
                        $row['image_path'],
                    ]);
                    $counts['exercise']++;
                }
            }

            // 3. Detect Examples (Example 1, Example 2.3, Worked Example 1)
            if (preg_match_all('/\b(?:Worked\s+)?Example\s+(\d+(?:\.\d+)?)\b[^\n]{0,100}/i', $content, $exMatches, PREG_OFFSET_CAPTURE)) {
                $seenExm = [];
                foreach ($exMatches[0] as $idx => $match) {
                    $num = $exMatches[1][$idx][0];
                    if (isset($seenExm[$num])) continue;
                    $seenExm[$num] = true;

                    $title = trim(preg_replace('/\s+/', ' ', $match[0]));
                    $offset = $match[1];
                    $snippet = trim(preg_replace('/\s+/', ' ', mb_substr($content, $offset, 450)));

                    $insert->execute([
                        $row['grade'],
                        $row['subject'],
                        $pageNum,
                        $endPage,
                        'example',
                        $num,
                        $title,
                        $snippet,
                        $row['image_path'],
                    ]);
                    $counts['example']++;
                }
            }
        }

        $db->commit();

        $this->info("Indexing complete!");
        $this->line("  Units indexed    : {$counts['unit']}");
        $this->line("  Exercises indexed: {$counts['exercise']}");
        $this->line("  Examples indexed : {$counts['example']}");

        return 0;
    }
}
