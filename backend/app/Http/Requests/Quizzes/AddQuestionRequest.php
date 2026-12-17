<?php

namespace App\Http\Requests\Quizzes;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AddQuestionRequest extends FormRequest
{
    use ValidatesQuizQuestions;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'question_type' => ['required', 'in:multiple_choice,true_false,fill_blank,short_answer,essay'],
            'question_text' => ['required', 'string'],
            'options' => ['nullable', 'array', 'max:20'],
            'options.*' => ['nullable', 'string', 'max:500'],
            'correct_answer' => ['nullable', 'string'],
            'points' => ['nullable', 'numeric', 'min:0.5'],
            'order_index' => ['nullable', 'integer'],
            'explanation' => ['nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (!$validator->errors()->any()) {
                $this->checkQuestion($validator, $this->all(), 'question');
            }
        });
    }
}
