<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TextbookAiController;
use App\Models\AiProvider;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\AmharicClean;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Regression tests for the failures found in the live test of 2026-12-17. */
class LiveTestFixesTest extends TestCase
{
    use RefreshDatabase;

    private string $bookFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Role::insert([
            ['id' => 1, 'name' => 'guest'], ['id' => 2, 'name' => 'student'], ['id' => 3, 'name' => 'teacher'],
            ['id' => 4, 'name' => 'school_admin'], ['id' => 5, 'name' => 'super_admin'],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->bookFile) {
            @unlink($this->bookFile);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(int $role, array $extra = []): User
    {
        return User::factory()->create(['role_id' => $role, 'email_verified_at' => now()] + $extra);
    }

    // ------------------------------------------------------------ 1. quiz time limit

    public function test_a_2_minute_quiz_submitted_after_185_seconds_is_refused(): void
    {
        $teacher = $this->user(3);
        $student = $this->user(2);
        $class = SchoolClass::create(['teacher_id' => $teacher->id, 'name' => 'C', 'join_code' => 'TIME01']);
        $class->students()->attach($student->id, ['joined_at' => now()]);
        $quiz = Quiz::create(['class_id' => $class->id, 'teacher_id' => $teacher->id, 'title' => 'Q', 'is_published' => true,
            'pass_score' => 50, 'show_answers_after' => true, 'time_limit_minutes' => 2]);
        $q = QuizQuestion::create(['quiz_id' => $quiz->id, 'question_type' => 'multiple_choice', 'question_text' => 'Capital?',
            'options' => ['Paris', 'Rome'], 'correct_answer' => 'Paris', 'points' => 1]);

        $this->actingAs($student, 'sanctum')->getJson("/api/quizzes/{$quiz->id}/take")->assertOk();
        Carbon::setTestNow(now()->addSeconds(185));
        $this->actingAs($student, 'sanctum')->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$q->id => 'Paris']])
            ->assertStatus(422)->assertJsonPath('message', 'Time is over for this quiz.');
        $this->assertSame(0, $quiz->attempts()->count());

        // Inside the 30 second grace (2:20) it is still accepted.
        Carbon::setTestNow();
        Cache::flush();
        $this->actingAs($student, 'sanctum')->getJson("/api/quizzes/{$quiz->id}/take")->assertOk();
        Carbon::setTestNow(now()->addSeconds(140));
        $this->actingAs($student, 'sanctum')->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$q->id => 'Paris']])->assertOk();
    }

    // ------------------------------------------------------------ 2. chat send with no socket server

    public function test_private_chat_send_succeeds_when_the_socket_server_is_unreachable(): void
    {
        $a = $this->user(2, ['phone' => '0911000011']);
        $b = $this->user(2);
        // A pusher/reverb style driver that points to nothing: this used to throw BroadcastException -> 500.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => 'i',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false,
            'queue.default' => 'sync',
        ]);

        $r = $this->actingAs($a, 'sanctum')->postJson("/api/chat/private/{$b->id}", ['client_message_id' => 'bc1', 'body' => 'hello']);

        $r->assertStatus(201);
        $this->assertSame('hello', $r->json('data.message.body'));
        $json = json_encode($r->json());
        foreach ([$a->email, '0911000011', 'google_id'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $json);
        }
        $this->assertDatabaseHas('messages', ['client_message_id' => 'bc1']);
    }

    public function test_a_socket_driver_without_keys_falls_back_to_null(): void
    {
        $config = (function () {
            putenv('BROADCAST_CONNECTION=reverb');
            $_ENV['BROADCAST_CONNECTION'] = $_SERVER['BROADCAST_CONNECTION'] = 'reverb';
            unset($_ENV['REVERB_APP_KEY'], $_SERVER['REVERB_APP_KEY']);
            putenv('REVERB_APP_KEY');

            return require base_path('config/broadcasting.php');
        })();
        $this->assertSame('null', $config['default']);
    }

    // ------------------------------------------------------------ 3. unit detection

    /** @param array<int,string> $pages page number => text (every page up to the last one must be given) */
    private function useBook(int $grade, string $subject, array $pages): void
    {
        $this->bookFile = tempnam(sys_get_temp_dir(), 'book');
        $pdo = new \PDO('sqlite:' . $this->bookFile);
        $pdo->exec('CREATE TABLE textbook_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, grade INTEGER, subject TEXT, page_number INTEGER, chapter TEXT, content TEXT, image_path TEXT, keywords TEXT)');
        $ins = $pdo->prepare('INSERT INTO textbook_pages (grade, subject, page_number, content) VALUES (?, ?, ?, ?)');
        foreach ($pages as $n => $text) {
            $ins->execute([$grade, $subject, $n, $text]);
        }
        unset($pdo);
        $controller = app(TextbookAiController::class);
        (new \ReflectionProperty($controller, 'dbPath'))->setValue($controller, $this->bookFile);
        $this->app->instance(TextbookAiController::class, $controller);
    }

    private function outline(int $grade, string $subject, int $unit)
    {
        return $this->actingAs($this->user(2), 'sanctum')->postJson('/api/ai/textbook/unit/outline', ['grade' => $grade, 'subject' => $subject, 'unit' => $unit, 'language' => 'en']);
    }

    public function test_spelled_out_unit_numbers_are_found(): void
    {
        $pages = [];
        for ($p = 1; $p <= 40; $p++) {
            $pages[$p] = "teaching text {$p}";
        }
        $pages[3] = "CONTENTS\nUNIT ONE BASICS OF SCIENTIFIC INVESTIGATION 1\nUNIT TWO COMPOSITION OF MATTER 25";
        $pages[7] = "UNIT ONE BASICS OF SCIENTIFIC INVESTIGATION\nLearning outcomes";
        $pages[31] = "Unit Two Composition of Matter\nLearning outcomes";
        $this->useBook(8, 'General Science', $pages);

        $u1 = $this->outline(8, 'General Science', 1)->assertOk();
        $this->assertSame(7, $u1->json('data.pages.from'));
        $this->assertSame(30, $u1->json('data.pages.to'));
        $u2 = $this->outline(8, 'General Science', 2)->assertOk();
        $this->assertSame(31, $u2->json('data.pages.from'));
    }

    public function test_amharic_unit_found_only_in_the_contents_is_placed_from_its_printed_page(): void
    {
        // Scan page = printed page + 7. Contents on page 4. Unit 2 has a title page (21); unit 1 and 3 do not.
        $pages = [];
        for ($p = 1; $p <= 60; $p++) {
            $pages[$p] = "የመማሪያ ጽሑፍ {$p}";
        }
        $pages[4] = "ማውጫ\nምዕራፍ አንድ ጓደኝነት 1\nምዕራፍ ሁለት ቤተሰብ 14\nምዕራፍ ሦስት ጤና 30";
        $pages[8] = "ከምዕራፉ የሚጠበቅ ውጤት\nጓደኝነት";
        $pages[21] = "ምዕራፍ ሁለት\nቤተሰብ";
        // A wrong late "unit 3" title (page 55) must not stretch unit 2 to the end of the book.
        $pages[55] = "ምዕራፍ ሦስት\nጤና";
        $this->useBook(5, 'Amharic', $pages);

        $u1 = $this->outline(5, 'Amharic', 1)->assertOk();
        $this->assertSame(8, $u1->json('data.pages.from'));
        $this->assertSame(20, $u1->json('data.pages.to'));
        $u2 = $this->outline(5, 'Amharic', 2)->assertOk();
        $this->assertSame([21, 36], [$u2->json('data.pages.from'), $u2->json('data.pages.to')]);
        $u3 = $this->outline(5, 'Amharic', 3)->assertOk();
        $this->assertSame(37, $u3->json('data.pages.from'));
    }

    public function test_flowing_contents_and_opener_pages_place_amharic_units(): void
    {
        // Grade 5 Amharic shape (live failure 2026-12-18): the contents is one flowing line, unit 1 has no
        // "ምዕራፍ አንድ" heading (only the outcomes block), unit 3's heading sits after its outcomes text.
        // Scan page = printed page + 7.
        $pages = [];
        for ($p = 1; $p <= 60; $p++) {
            $pages[$p] = "የመማሪያ ጽሑፍ {$p}";
        }
        $pages[4] = "ማውጫ ገጽ ምዕራፍ አንድ ጓደኝነት 1 ምዕራፍ ሁለት ጽዳትና ንጽህና 14 ምዕራፍ ሶስት ልማድ 30";
        $pages[8] = "አማርኛ ፭ኛ ክፍል 1 ፩ ከምዕራፉ የሚጠበቅ ውጤት፡ ይህንን ምዕራፍ ተምራችሁ ከጨረሳችሁ በኋላ ስለጓደኝነት ታወራላችሁ";
        $pages[21] = "14 ፲፬ ምዕራፍ ሁለት ጽዳትና ንጽሕና ከምዕራፉ የሚጠበቅ ውጤት ይህንን ምዕራፍ ተምራችሁ";
        $pages[37] = "30 ፴ ከምዕራፉ የሚጠበቁ ውጤቶች፡ ከዚህ ምዕራፍ ትምህርት በኋላ ተማሪዎች አንድን ታሪክ ታዳምጣላችሁ ምዕራፍ ሶስት ልማድ";
        $this->useBook(5, 'Amharic', $pages);

        $this->assertSame([8, 20], [$this->outline(5, 'Amharic', 1)->json('data.pages.from'), $this->outline(5, 'Amharic', 1)->json('data.pages.to')]);
        $this->assertSame([21, 36], [$this->outline(5, 'Amharic', 2)->json('data.pages.from'), $this->outline(5, 'Amharic', 2)->json('data.pages.to')]);
        $this->assertSame(37, $this->outline(5, 'Amharic', 3)->json('data.pages.from'));
    }

    public function test_section_number_book_units_come_from_opener_pages(): void
    {
        // Grade 6 Mathematics shape (live failure 2026-12-18): no "ምዕራፍ N" headings in the body, only
        // section numbers and opener outcomes blocks (one OCR'd as የምፅራፉ). Summary pages must not count.
        $pages = [];
        for ($p = 1; $p <= 90; $p++) {
            $pages[$p] = "የሂሳብ ጽሑፍ {$p}";
        }
        $pages[6] = "የምፅራፉ የመማር ውጤቶች፡- ከዚህ ምፅራፍ ትምህርት በኋላ ተማሪዎች የተካፋይነት ደንቦችን ትተገብራላችሁ";
        $pages[9] = "1.2 የተካፋይነት ጽንሰ ሃሳብ የንዑስ ርዕሱ የመማር ብቃት";
        $pages[35] = "የምዕራፍ አንድ ማጠቃለያ ለማንኛውም ሙሉ ቁጥር";
        $pages[39] = "ክፍልፋዮች፣ አስርዮሾች አና መቶኛዎች የምዕራፉ የመማር ውጤቶች ከዚህ ምፅራፍ ትምህርት በኋላ";
        $pages[61] = "የምዕራፍ ሁለት ማጠቃለያ አንድን ክፍልፋይ በዝቅተኛ ሂሳባዊ ቃል ለመግለጽ";
        $pages[64] = "የምፅራፉ የመማር ውጤቶች:- ከዚህ ምፅራፍ ትምህርት በኋላ ተማሪዎች ክፍልፋይ እና አስርዮሽ ቁጥሮችን መደመር";
        $this->useBook(6, 'Mathematics', $pages);

        $this->assertSame([6, 38], [$this->outline(6, 'Mathematics', 1)->json('data.pages.from'), $this->outline(6, 'Mathematics', 1)->json('data.pages.to')]);
        $this->assertSame([39, 63], [$this->outline(6, 'Mathematics', 2)->json('data.pages.from'), $this->outline(6, 'Mathematics', 2)->json('data.pages.to')]);
        $this->assertSame(64, $this->outline(6, 'Mathematics', 3)->json('data.pages.from'));
    }

    public function test_the_earliest_title_page_wins_over_a_later_page_that_mentions_the_chapter(): void
    {
        $pages = [];
        for ($p = 1; $p <= 70; $p++) {
            $pages[$p] = "text {$p}";
        }
        $pages[7] = "Mathematics:Grade7 Chapter1 Unit Basic Concepts of Sets Learning Outcomes";
        $pages[10] = "Exercise 1.1.1\nChapter 1 Unit review of sets";
        $pages[17] = "UNIT 2\nNumbers";
        $this->useBook(7, 'Mathematics', $pages);

        $u1 = $this->outline(7, 'Mathematics', 1)->assertOk();
        $this->assertSame([7, 16], [$u1->json('data.pages.from'), $u1->json('data.pages.to')]);
        $this->assertSame(17, $this->outline(7, 'Mathematics', 2)->json('data.pages.from'));
    }

    public function test_contents_pages_that_list_one_unit_each_do_not_become_the_unit_start(): void
    {
        // Grade 12 Chemistry shape: contents on pages 4-6 (page 5 shows only "UNIT 1", page 6 only "UNIT 2"), real openers on 9 and 64.
        $pages = [];
        for ($p = 1; $p <= 142; $p++) {
            $pages[$p] = "Chemistry teaching text {$p} " . str_repeat('word ', 80);
        }
        $pages[4] = "Table of contents\n1.1 Atoms ........ 9\n1.2 Bonds ........ 20\n1.3 Moles ........ 40\n2.1 Rates ........ 64\n2.2 Energy ........ 90";
        $pages[5] = "UNIT 1\nStructure of the atom\nMain contents";
        $pages[6] = "UNIT 2\nChemical bonding\nMain contents";
        $pages[9] = "UNIT 1\nSTRUCTURE OF THE ATOM\nLearning outcomes\n" . str_repeat('body ', 100);
        $pages[64] = "UNIT 2\nCHEMICAL BONDING\nLearning outcomes\n" . str_repeat('body ', 100);
        $this->useBook(12, 'Chemistry', $pages);

        $this->assertSame([9, 63], [$this->outline(12, 'Chemistry', 1)->json('data.pages.from'), $this->outline(12, 'Chemistry', 1)->json('data.pages.to')]);
        $this->assertSame([64, 142], [$this->outline(12, 'Chemistry', 2)->json('data.pages.from'), $this->outline(12, 'Chemistry', 2)->json('data.pages.to')]);
    }

    public function test_grade_9_maths_keeps_its_known_ranges(): void
    {
        $pages = [];
        for ($p = 1; $p <= 160; $p++) {
            $pages[$p] = "Mathematics teaching text {$p} " . str_repeat('word ', 60);
        }
        $pages[5] = "CONTENTS\nUnit 1 Sets ........ 1\nUnit 2 Numbers ........ 27\nUnit 3 Algebra ........ 105";
        $pages[12] = "UNIT 1\nRELATIONS AND FUNCTIONS\nUnit outcomes";
        $pages[38] = "UNIT 2\nPOLYNOMIAL FUNCTIONS\nUnit outcomes";
        $pages[116] = "UNIT 3\nSOLUTION OF EQUATIONS\nUnit outcomes";
        $this->useBook(9, 'Mathematics', $pages);

        $this->assertSame([12, 37], [$this->outline(9, 'Mathematics', 1)->json('data.pages.from'), $this->outline(9, 'Mathematics', 1)->json('data.pages.to')]);
        $this->assertSame([38, 115], [$this->outline(9, 'Mathematics', 2)->json('data.pages.from'), $this->outline(9, 'Mathematics', 2)->json('data.pages.to')]);
    }

    public function test_amharic_contents_with_the_page_number_on_its_own_line_and_the_other_chapter_spelling(): void
    {
        $pages = [];
        for ($p = 1; $p <= 60; $p++) {
            $pages[$p] = "የመማሪያ ጽሑፍ {$p}";
        }
        $pages[4] = "ማውጫ\nምእራፍ አንድ\nጓደኝነት\n1\nምእራፍ ሁለት\nቤተሰብ\n14\nምእራፍ ሦስት\nጤና\n30";
        $pages[21] = "ምእራፍ ሁለት\nቤተሰብ";
        $this->useBook(5, 'Amharic', $pages);

        $this->assertSame([8, 20], [$this->outline(5, 'Amharic', 1)->json('data.pages.from'), $this->outline(5, 'Amharic', 1)->json('data.pages.to')]);
        $this->assertSame([21, 36], [$this->outline(5, 'Amharic', 2)->json('data.pages.from'), $this->outline(5, 'Amharic', 2)->json('data.pages.to')]);
        $this->assertSame(37, $this->outline(5, 'Amharic', 3)->json('data.pages.from'));
    }

    // ------------------------------------------------------------ marker and HTML clean-up, hidden practice answer

    public function test_source_markers_and_html_never_reach_the_student(): void
    {
        $this->assertSame("Hello\n\n**bold** and *it*\nline", \App\Support\AnswerTidy::tidy("[[SOURCE:1]]\n[[SOURCE:2]]\nHello\n\n<b>bold</b> and <i>it</i><br>line [[SOURCE:3]]"));
        $this->assertSame('use `<b>` tag', \App\Support\AnswerTidy::tidy('use `<b>` tag'));
        $this->assertSame('a < b and 3 > 2', \App\Support\AnswerTidy::tidy('a < b and 3 > 2'));
    }

    public function test_the_practice_answer_is_not_written_and_check_my_answer_is_an_intent(): void
    {
        $controller = app(TextbookAiController::class);
        $prompt = (new \ReflectionMethod($controller, 'buildTeachingPrompt'))->invoke(
            $controller, 'page 37 Example 1', [['grade' => 6, 'subject' => 'Mathematics', 'page_number' => 44, 'chapter' => 'U2', 'content_preview' => 'Example 1']],
            [6], 'am', 'page_explain', 'page 37', false, '', 'Example 1'
        );
        $this->assertStringContainsString('Do NOT write its answer', $prompt);
        $this->assertStringNotContainsString('its answer on the last line', $prompt);
        $this->assertSame('check_answer', (new \ReflectionMethod($controller, 'detectIntent'))->invoke($controller, 'Check my answer'));
    }

    // ------------------------------------------------------------ 4. photo past-exam card

    public function test_photo_response_carries_the_past_exam_match_and_hides_the_answer_until_step_4(): void
    {
        $pdo = new \PDO('sqlite:' . base_path('../exam/data/exams.db'));
        $row = $pdo->query("SELECT q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, e.year_ec
            FROM exam_questions q JOIN exams e ON e.id = q.exam_id
            WHERE e.grade = 12 AND e.has_answers = 1 AND e.subject = 'Biology' AND LENGTH(q.question_text) BETWEEN 80 AND 400
              AND q.correct_answer IN ('A','B','C','D') AND LENGTH(q.option_a) > 3 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $text = $row['question_text'] . " A. {$row['option_a']} B. {$row['option_b']} C. {$row['option_c']} D. {$row['option_d']}";

        AiProvider::create(['name' => 'gemini', 'display_name' => 'Gemini', 'model_name' => null, 'daily_limit' => 1000, 'priority' => 1, 'is_active' => true]);
        config(['services.gemini.api_key' => 'k']);
        $seq = Http::fakeSequence('generativelanguage.googleapis.com/*');
        foreach ([json_encode(['questions' => [['question' => $text, 'topic' => 'biology', 'keywords' => 'biology cell']]]), 'hint one', 'page text two', 'similar example three', 'full solution four'] as $t) {
            $seq->push(['candidates' => [['content' => ['parts' => [['text' => $t]]]]]]);
        }
        $student = $this->user(2, ['exam_track' => 'matric']);
        $this->actingAs($student, 'sanctum');

        $start = $this->post('/api/ai/textbook/photo', [
            'photo' => UploadedFile::fake()->createWithContent('q.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
            'grade' => 12, 'subject' => 'Biology',
        ], ['Accept' => 'application/json'])->assertOk();
        $id = $start->json('session_id');

        $check = function ($r, bool $revealed) use ($row) {
            $this->assertTrue($r->json('exam_match.found'));
            $m = $r->json('exam_match.matches.0');
            foreach (['title', 'year_ec', 'exam_type', 'question_number', 'similarity'] as $key) {
                $this->assertArrayHasKey($key, $m);
            }
            $this->assertSame($revealed, $r->json('exam_match.answer_revealed'));
            if ($revealed) {
                $this->assertSame($row['correct_answer'], $m['answer']['letter']);
            } else {
                $this->assertNull($m['answer']);
                $this->assertNull($m['explanation']);
                $this->assertStringNotContainsString('"letter"', json_encode($r->json('exam_match')));
            }
        };
        $check($start, false);
        $check($this->postJson('/api/ai/textbook/photo/next', ['session_id' => $id])->assertOk(), false);
        $check($this->postJson('/api/ai/textbook/photo/next', ['session_id' => $id])->assertOk(), false);
        $check($this->postJson('/api/ai/textbook/photo/next', ['session_id' => $id, 'attempt' => 'my own attempt'])->assertOk()->assertJson(['done' => true]), true);
    }

    // ------------------------------------------------------------ 5. foreign letters in Amharic

    public function test_stray_foreign_letters_are_removed_from_amharic_but_math_stays(): void
    {
        $this->assertSame('የን ቁጥሮች', AmharicClean::strip('የζን ቁጥሮች'));
        $this->assertSame('ቁጥር ጥሩ', AmharicClean::strip('ቁጥር 好 ጥሩ'));
        $this->assertSame('ቁጥር ጥሩ', AmharicClean::strip('ቁጥር привет ጥሩ'));
        $kept = 'የ x ∈ A እና π ≤ 4 ነው፤ θ = 30°';
        $this->assertSame($kept, AmharicClean::strip($kept));
        // English text is not touched at all.
        $this->assertSame('angle θ and ζ', AmharicClean::strip('angle θ and ζ'));
    }
}
