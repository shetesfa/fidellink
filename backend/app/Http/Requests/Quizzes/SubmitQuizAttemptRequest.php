<?php

namespace App\Http\Requests\Quizzes;

use Illuminate\Foundation\Http\FormRequest;

class SubmitQuizAttemptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'answers' => ['required', 'array', 'max:500'], // { question_id: "answer" }
            // Text, number or true/false only. A list or object here used to crash the grader (HTTP 500).
            'answers.*' => ['nullable', function ($attribute, $value, $fail) {
                if (!is_scalar($value) || mb_strlen((string) $value) > 5000) {
                    $fail('Each answer must be plain text of at most 5000 characters.');
                }
            }],
            'time_taken_seconds' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
