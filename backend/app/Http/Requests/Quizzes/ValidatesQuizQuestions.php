<?php

namespace App\Http\Requests\Quizzes;

use Illuminate\Validation\Validator;

/**
 * A question the grader can never mark correctly (no correct answer, or a correct answer that is not one of the
 * choices) silently gives every student 0. Reject it when the teacher saves it.
 */
trait ValidatesQuizQuestions
{
    protected function checkQuestion(Validator $validator, array $q, string $field): void
    {
        $type = $q['question_type'] ?? null;
        $correct = isset($q['correct_answer']) ? trim((string) $q['correct_answer']) : '';
        $options = array_values(array_filter(
            array_map(fn ($o) => is_scalar($o) ? trim((string) $o) : '', (array) ($q['options'] ?? [])),
            fn ($o) => $o !== ''
        ));

        if ($type === 'multiple_choice') {
            if (count(array_unique($options)) < 2) {
                $validator->errors()->add("$field.options", 'A multiple-choice question needs at least 2 different choices.');
            }
            if ($correct === '' || !in_array($correct, $options, true)) {
                $validator->errors()->add("$field.correct_answer", 'The correct answer must be one of the choices.');
            }
        } elseif ($type === 'true_false') {
            $allowed = $options ?: ['True', 'False'];
            if ($correct === '' || !in_array($correct, $allowed, true)) {
                $validator->errors()->add("$field.correct_answer", 'The correct answer must be one of: ' . implode(', ', $allowed) . '.');
            }
        } elseif (in_array($type, ['fill_blank', 'short_answer'], true)) {
            if ($correct === '') {
                $validator->errors()->add("$field.correct_answer", 'This question type needs a correct answer.');
            }
        }
    }
}
