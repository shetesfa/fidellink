<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TextbookAiController;
use App\Support\MathText;
use Tests\TestCase;

/** Short, readable answers: one named item gets a short worked answer, and math is shown in plain symbols. */
class ReadableAnswersTest extends TestCase
{
    public function test_latex_and_carets_become_readable_symbols(): void
    {
        $this->assertSame('x² + ½ and (3)/(5) × 4 ≤ 10', MathText::clean('$x^2 + \frac{1}{2}$ and \frac{3}{5} \times 4 \le 10'));
        $this->assertSame('10³, 2⁻¹, √9, H₂O', MathText::clean('10^{3}, 2^{-1}, \sqrt{9}, H_2O'));
        $this->assertSame('x ∈ A, y ∉ B, π ≈ 3.14', MathText::clean('x \in A, y \notin B, \pi \approx 3.14'));
    }

    public function test_prices_code_json_and_plain_text_are_left_alone(): void
    {
        foreach (['It costs $5 and $10.', "```\nx^2 = a_b\n```", '{"a":"\\\\frac{1}{2}"}', 'Plain Amharic ሂሳብ text'] as $text) {
            $this->assertSame($text, MathText::clean($text));
        }
        $this->assertSame('use `x^2` here and x²', MathText::clean('use `x^2` here and x^2'));
    }

    public function test_a_named_example_gets_the_short_format_and_a_page_gets_the_key_points_format(): void
    {
        $controller = app(TextbookAiController::class);
        $build = fn (string $focus) => (new \ReflectionMethod($controller, 'buildTeachingPrompt'))->invoke(
            $controller,
            'I did not understand page 37 Example 1',
            [['grade' => 6, 'subject' => 'Mathematics', 'page_number' => 44, 'chapter' => 'Unit 2', 'content_preview' => 'Example 1 Add 1/2 and 1/4']],
            [6], 'am', 'page_explain', 'page 37 of Mathematics', false, '', $focus
        );

        $item = $build('Example 1');
        $this->assertStringContainsString('Answer ONLY about that item', $item);
        $this->assertStringContainsString('Now you try', $item);
        $this->assertStringContainsString('150-250 words', $item);
        $this->assertStringContainsString('WRITING MATH', $item);

        $page = $build('');
        $this->assertStringNotContainsString('every heading, paragraph', $page);
        $this->assertStringContainsString('The big idea', $page);
        $this->assertStringContainsString('3-5', $page);
    }
}
