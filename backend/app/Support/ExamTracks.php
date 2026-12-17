<?php

namespace App\Support;

/**
 * Exam tracks: a student prepares for the Ministry exam (grade 6 or 8) or the Matric (grade 12).
 * A track covers the book grades that lead to its exam, so help for one question can come from every grade of the track.
 *   ministry_6  grades 5-6    exam: grade 6 ministry
 *   ministry_8  grades 7-8    exam: grade 8 ministry
 *   matric      grades 9-12   exam: grade 12 national exam (matric)
 */
final class ExamTracks
{
    public static function all(): array
    {
        return [
            'ministry_6' => ['key' => 'ministry_6', 'label_am' => 'ሚኒስትሪ 5–6ኛ ክፍል', 'label_en' => 'Ministry exam, grades 5–6', 'grades' => [5, 6], 'exam_grade' => 6],
            'ministry_8' => ['key' => 'ministry_8', 'label_am' => 'ሚኒስትሪ 7–8ኛ ክፍል', 'label_en' => 'Ministry exam, grades 7–8', 'grades' => [7, 8], 'exam_grade' => 8],
            'matric'     => ['key' => 'matric', 'label_am' => 'ማትሪክ 9–12ኛ ክፍል', 'label_en' => 'Matric, grades 9–12', 'grades' => [9, 10, 11, 12], 'exam_grade' => 12],
        ];
    }

    public static function find(?string $key): ?array
    {
        return $key !== null ? (self::all()[$key] ?? null) : null;
    }
}
