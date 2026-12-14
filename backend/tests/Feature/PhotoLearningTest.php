<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\LearningGap;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhotoLearningTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        Role::insert([
            ['id' => 1, 'name' => 'guest'], ['id' => 2, 'name' => 'student'],
            ['id' => 3, 'name' => 'teacher'], ['id' => 4, 'name' => 'school_admin'],
            ['id' => 5, 'name' => 'super_admin'],
        ]);
        AiProvider::create([
            'name' => 'gemini', 'display_name' => 'Google Gemini', 'model_name' => 'gemini-flash-latest',
            'daily_limit' => 1000, 'priority' => 1, 'is_active' => true,
        ]);
        config(['services.gemini.api_key' => 'test-key']);
        $this->student = User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
    }

    /** Fake Gemini: answers each call with the next text. */
    private function gemini(string ...$texts): void
    {
        $sequence = Http::fakeSequence('generativelanguage.googleapis.com/*');
        foreach ($texts as $text) {
            $sequence->push(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]);
        }
    }

    private function check(int $grade, string $topic): array
    {
        return [
            'grade' => $grade, 'topic' => $topic, 'keywords' => $topic, 'question' => "Q about {$topic}",
            'options' => ['right', 'w1', 'w2', 'w3'], 'answer' => 0, 'explanation' => "Why {$topic}",
        ];
    }

    public function test_photo_endpoints_require_login(): void
    {
        $this->postJson('/api/ai/textbook/photo')->assertStatus(401);
        $this->getJson('/api/ai/textbook/learn/gaps')->assertStatus(401);
    }

    public function test_photo_ladder_then_root_gap_and_review(): void
    {
        $chain = json_encode(['chain' => [$this->check(9, 'factorization'), $this->check(7, 'multiplication')]]);
        $review = json_encode($this->check(9, 'factorization'));
        $this->gemini('{"question":"x^2-5x+6=0","topic":"quadratic equations","keywords":"quadratic"}', 'a hint', $chain, $review);
        $this->actingAs($this->student, 'sanctum');

        $photo = UploadedFile::fake()->createWithContent('q.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        ));
        $session = $this->post('/api/ai/textbook/photo', [
            'photo' => $photo, 'grade' => 10, 'subject' => 'Mathematics',
        ], ['Accept' => 'application/json'])->assertOk()->assertJson(['step' => 1])->json('session_id');

        $first = $this->postJson('/api/ai/textbook/learn/root', ['session_id' => $session])
            ->assertOk()->assertJson(['done' => false, 'grade' => 9])->assertJsonMissingPath('answer');
        $root = $first->json('root_id');

        // Wrong on the grade 9 idea: go one level deeper.
        $second = $this->postJson('/api/ai/textbook/learn/root/answer', [
            'root_id' => $root, 'choice' => (array_search('right', $first->json('options')) + 1) % 4,
        ])->assertOk()->assertJson(['done' => false, 'grade' => 7]);

        // Right on the grade 7 idea: the root is the grade 9 one.
        $done = $this->postJson('/api/ai/textbook/learn/root/answer', [
            'root_id' => $root, 'choice' => array_search('right', $second->json('options')),
        ])->assertOk()->assertJson(['done' => true, 'found_below' => true]);
        $done->assertJsonPath('gap.grade', 9)->assertJsonPath('gap.status', 'open');
        $gap = $done->json('gap.id');

        $question = $this->postJson("/api/ai/textbook/learn/gaps/{$gap}/review")->assertOk();
        $this->postJson("/api/ai/textbook/learn/gaps/{$gap}/answer", [
            'choice' => array_search('right', $question->json('options')),
        ])->assertOk()->assertJson(['correct' => true])->assertJsonPath('gap.status', 'waiting');

        // Not due for 3 days, and another student cannot see or touch it.
        $this->postJson("/api/ai/textbook/learn/gaps/{$gap}/review")->assertStatus(409);
        $other = User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
        $this->actingAs($other, 'sanctum');
        $this->postJson("/api/ai/textbook/learn/gaps/{$gap}/review")->assertStatus(404);
        $this->getJson('/api/ai/textbook/learn/gaps')->assertOk()->assertJson(['gaps' => []]);
    }

    public function test_page_choice_is_checked_against_the_page_text(): void
    {
        $controller = app(\App\Http\Controllers\Api\TextbookAiController::class);
        $call = fn (string $method, ...$args) => (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
        $page = fn (int $grade, int $number, string $text) => [
            'grade' => $grade, 'subject' => 'Chemistry', 'page_number' => $number, 'content_preview' => $text,
        ];
        $session = ['topic' => 'properties of acids and bases', 'keywords' => 'acid base', 'language' => 'am'];

        $bonding = $page(9, 162, 'Chemical bonding and electrons.');
        $exercise = $page(8, 51, 'Exercise 3.6 acid');
        $teaching = $page(10, 130, 'Classification of acids. A binary acid ... an oxy acid ... a base ...');

        $this->assertSame(0, $call('topicHits', $session, $bonding));
        $this->assertSame(130, $call('rankPages', $session, [$exercise, $teaching])[0]['page_number']);

        // "USED: none" does not hide a page that clearly teaches the topic.
        [, $pages] = $call('choosePages', $session + ['pages' => [$teaching]], "not here\nUSED: none");
        $this->assertSame(130, $pages[0]['page_number']);
    }

    public function test_definition_pages_are_found_and_ranked_first(): void
    {
        $controller = app(\App\Http\Controllers\Api\TextbookAiController::class);
        $call = fn (string $method, ...$args) => (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
        $session = ['topic' => 'properties of acids and bases', 'keywords' => 'acid base'];

        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE textbook_pages (grade INTEGER, subject TEXT, page_number INTEGER, chapter TEXT, content TEXT, image_path TEXT)');
        $db->exec("INSERT INTO textbook_pages VALUES
            (10, 'Chemistry', 130, '', 'Classification of Acids. A binary acid contains a base ...', ''),
            (10, 'Chemistry', 168, '', 'This herbicide is an acid. acid acid acid acid base', ''),
            (10, 'Chemistry', 4, '', 'Contents: classification of acids', '')");

        $found = $call('definitionPages', $db, 'acid', 10, 'Chemistry');
        $this->assertSame([130], array_map(fn ($p) => (int) $p['page_number'], $found));

        $mentions = ['page_number' => 168, 'content_preview' => 'herbicide acid acid acid acid acid acid acid acid base'];
        $this->assertSame(130, (int) $call('rankPages', $session, [$mentions, $found[0]])[0]['page_number']);
    }

    public function test_review_schedule_is_three_days_seven_days_then_mastered(): void
    {
        $gap = LearningGap::create([
            'user_id' => $this->student->id, 'subject' => 'Mathematics', 'grade' => 9, 'topic' => 'factorization',
        ])->fresh();

        $gap->recordAnswer(true);
        $this->assertSame('waiting', $gap->status());
        $this->travel(4)->days();
        $this->assertSame('due', $gap->status());
        $gap->recordAnswer(true);
        $this->travel(8)->days();
        $gap->recordAnswer(true);
        $this->assertSame('mastered', $gap->status());
        $gap->recordAnswer(false);
        $this->assertSame('open', $gap->status());
    }
}
