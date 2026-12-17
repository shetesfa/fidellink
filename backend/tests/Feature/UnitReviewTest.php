<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TextbookAiController;
use App\Models\AiProvider;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Full-unit review: finds the whole unit, explains every page, never answers from "about 2 pages". */
class UnitReviewTest extends TestCase
{
    use RefreshDatabase;

    private string $dbFile;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Role::insert([
            ['id' => 1, 'name' => 'guest'], ['id' => 2, 'name' => 'student'], ['id' => 3, 'name' => 'teacher'],
            ['id' => 4, 'name' => 'school_admin'], ['id' => 5, 'name' => 'super_admin'],
        ]);
        $this->buildBook();
        config(['services.gemini.api_key' => 'gemini-test']);
        AiProvider::create(['name' => 'gemini', 'display_name' => 'Gemini', 'model_name' => null, 'daily_limit' => 1000, 'priority' => 1, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        @unlink($this->dbFile);
        parent::tearDown();
    }

    /** Grade 9 Mathematics: pages 1-8 front matter, Unit 1 = pages 9-22, Unit 2 = pages 23-30. */
    private function buildBook(): void
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'book');
        $pdo = new \PDO('sqlite:' . $this->dbFile);
        $pdo->exec('CREATE TABLE textbook_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, grade INTEGER, subject TEXT, page_number INTEGER, chapter TEXT, content TEXT, image_path TEXT, keywords TEXT)');
        $ins = $pdo->prepare('INSERT INTO textbook_pages (grade, subject, page_number, content) VALUES (9, ?, ?, ?)');
        for ($p = 1; $p <= 30; $p++) {
            if ($p <= 8) {
                $body = "Contents\nUnit 1 Numbers .... 1\nUnit 2 Algebra .... 15\nFRONT{$p}";
            } elseif ($p === 9) {
                $body = "UNIT 1\nSets and Numbers\nIntroduction text PAGE{$p}";
            } elseif ($p === 23) {
                $body = "UNIT 2\nAlgebra\nIntroduction text PAGE{$p}";
            } else {
                $body = "Some teaching text PAGE{$p}. For more, see Unit 2 later in this book.";
            }
            if ($p === 11) $body .= "\nExample 1.1 Add 2 and 3.";
            if ($p === 13) $body .= "\nExample 1.2 Multiply.";
            if ($p === 14) $body .= "\nExercise 1.1 Solve these.";
            if ($p === 20) $body .= "\nExercise 1.2 More practice.";
            $ins->execute(['Mathematics', $p, $body]);
        }
        unset($pdo);

        $controller = app(TextbookAiController::class);
        (new \ReflectionProperty($controller, 'dbPath'))->setValue($controller, $this->dbFile);
        $this->app->instance(TextbookAiController::class, $controller);
    }

    private function student(): User
    {
        return User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
    }

    private function fakeGemini(string $text): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
        ])]);
    }

    private function goodReview(): string
    {
        return "## 1. Big picture\n" . str_repeat('Numbers are the basic idea of this part. ', 12)
            . "\n## 2. Main ideas\nx\n## 3. The book's examples, step by step\nx\n## 4. Exercises: how to work them\nx\n## 5. Common mistakes\nx\n## 6. Check yourself\nQ1\n**Answers (try first!)** A1";
    }

    public function test_the_outline_covers_the_whole_unit_and_ignores_cross_references(): void
    {
        $r = $this->actingAs($this->student(), 'sanctum')->postJson('/api/ai/textbook/unit/outline', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1])->assertOk();
        $d = $r->json('data');

        // Pages 9-22 = 14 pages. The words "see Unit 2" in the middle of pages 15-22 and the table of contents
        // on pages 1-8 must not start or end the unit.
        $this->assertSame(9, $d['pages']['from']);
        $this->assertSame(22, $d['pages']['to']);
        $this->assertSame(14, $d['page_count']);
        $this->assertSame(3, $d['total_parts']);          // 6 + 6 + 2 pages
        // part 1 = pages 9-14, part 2 = pages 15-20, part 3 = pages 21-22
        $this->assertSame(['1.1', '1.2'], $d['parts'][0]['examples']);
        $this->assertSame(['1.1'], $d['parts'][0]['exercises']);
        $this->assertSame(['1.2'], $d['parts'][1]['exercises']);
        $this->assertSame([], $d['parts'][2]['examples']);
        $this->assertStringContainsString('UNIT 1', $d['title']);
    }

    public function test_the_last_unit_runs_to_the_end_of_the_book_and_a_missing_unit_is_a_clean_404(): void
    {
        $u = $this->student();
        $d = $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/outline', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 2])->json('data');
        $this->assertSame(23, $d['pages']['from']);
        $this->assertSame(30, $d['pages']['to']);

        $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/outline', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 7])->assertStatus(404);
        $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/outline', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 0])->assertStatus(422);
    }

    public function test_the_review_of_a_part_reads_every_page_of_that_part_and_is_cached(): void
    {
        $this->fakeGemini($this->goodReview());
        $u = $this->student();
        $body = ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1, 'part' => 1, 'language' => 'en'];

        $first = $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/part', $body)->assertOk();
        $this->assertStringContainsString('## 6. Check yourself', $first->json('data.review'));
        $this->assertTrue($first->json('data.has_next'));
        $this->assertFalse($first->json('data.cached'));

        // The AI was given the text of ALL six pages of part 1 (pages 9-14), not just two.
        Http::assertSent(function (Request $r) {
            $prompt = json_encode($r->data());
            foreach (range(9, 14) as $p) {
                if (!str_contains($prompt, "PAGE{$p}")) return false;
            }
            return !str_contains($prompt, 'PAGE15') && str_contains($prompt, 'Example 1.1');
        });

        // The same part again comes from the cache: no second AI call.
        $second = $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/part', $body)->assertOk();
        $this->assertTrue($second->json('data.cached'));
        Http::assertSentCount(1);

        // The last part has no next part.
        $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/part', ['part' => 3] + $body)->assertOk()->assertJsonPath('data.has_next', false);
        $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/unit/part', ['part' => 4] + $body)->assertStatus(404);
    }

    public function test_when_the_ai_fails_the_student_gets_an_honest_retry_message_and_nothing_is_cached(): void
    {
        Http::fake(['*' => Http::response(['error' => 'down'], 500)]);
        $body = ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1, 'part' => 1, 'language' => 'en'];

        $this->actingAs($this->student(), 'sanctum')->postJson('/api/ai/textbook/unit/part', $body)->assertStatus(503)->assertJsonPath('success', false);
        $this->assertFalse(Cache::has(sprintf('unitpart:v1:%d:%s:%d:%d:%s', 9, md5('Mathematics'), 1, 1, 'en')));
    }

    public function test_the_unit_endpoints_need_a_signed_in_user(): void
    {
        $this->postJson('/api/ai/textbook/unit/outline', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1])->assertStatus(401);
        $this->postJson('/api/ai/textbook/unit/part', ['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1, 'part' => 1])->assertStatus(401);
    }

    public function test_asking_for_a_whole_unit_in_the_chat_offers_the_full_review_without_calling_the_ai(): void
    {
        Http::fake();
        $r = $this->postJson('/api/ai/textbook/query', [
            'question' => 'I did not understand all of unit 1', 'grades' => [9], 'subjects' => ['Mathematics'], 'language' => 'en',
        ])->assertOk();

        $this->assertSame(['grade' => 9, 'subject' => 'Mathematics', 'unit' => 1, 'total_parts' => 3], $r->json('unit_review'));
        $this->assertStringContainsString('14 pages', $r->json('response'));
        Http::assertNothingSent();
    }

    public function test_which_questions_count_as_a_whole_unit_request(): void
    {
        $c = app(TextbookAiController::class);
        $m = new \ReflectionMethod($c, 'unitRequestedNumber');
        $ask = fn (string $q) => $m->invoke($c, $q);

        $this->assertSame(1, $ask('explain unit 1 maths fully'));
        $this->assertSame(3, $ask('Chapter 3 review please'));
        $this->assertSame(2, $ask('ምዕራፍ ሁለት አልገባኝም'));
        $this->assertSame(4, $ask('ምዕራፍ 4 ማብራሪያ'));
        $this->assertNull($ask('help with unit 1 exercise 1.2'));   // stays a normal exercise question
        $this->assertNull($ask('show example 3 of unit 2'));
        $this->assertNull($ask('what is the SI unit of force'));
        $this->assertNull($ask('explain page 12'));
    }
}
