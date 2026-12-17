<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TextbookAiController;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Exam tracks: Ministry 5-6, Ministry 7-8, Matric 9-12; past-exam matching; pages from every grade of a track. */
class ExamTrackTest extends TestCase
{
    use RefreshDatabase;

    private string $bookDb = '';

    protected function setUp(): void
    {
        parent::setUp();
        Role::insert([['id' => 1, 'name' => 'guest'], ['id' => 2, 'name' => 'student'], ['id' => 3, 'name' => 'teacher'], ['id' => 4, 'name' => 'school_admin'], ['id' => 5, 'name' => 'super_admin']]);
    }

    protected function tearDown(): void
    {
        if ($this->bookDb !== '') @unlink($this->bookDb);
        parent::tearDown();
    }

    private function student(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['role_id' => 2, 'email_verified_at' => now()]);
    }

    public function test_the_three_tracks_are_listed_with_their_exam_material(): void
    {
        $r = $this->getJson('/api/exam-tracks')->assertOk();
        $tracks = collect($r->json('data.tracks'))->keyBy('key');

        $this->assertSame([5, 6], $tracks['ministry_6']['grades']);
        $this->assertSame([7, 8], $tracks['ministry_8']['grades']);
        $this->assertSame([9, 10, 11, 12], $tracks['matric']['grades']);
        // Real data in the repository: grades 6 and 8 have model exams, grade 12 has real ones.
        $this->assertGreaterThan(0, $tracks['ministry_6']['exam_material']['model']);
        $this->assertSame(0, $tracks['ministry_6']['exam_material']['real']);
        $this->assertGreaterThan(0, $tracks['matric']['exam_material']['real']);
        $this->assertGreaterThan(1000, $tracks['matric']['exam_material']['questions']);
    }

    public function test_a_student_joins_and_changes_a_track(): void
    {
        $u = $this->student();
        $this->actingAs($u, 'sanctum')->getJson('/api/exam-tracks/me')->assertOk()->assertJsonPath('data.track', null);
        $this->actingAs($u, 'sanctum')->postJson('/api/exam-tracks/join', ['track' => 'matric'])->assertOk()->assertJsonPath('data.track.key', 'matric');
        $this->actingAs($u, 'sanctum')->getJson('/api/exam-tracks/me')->assertJsonPath('data.track.exam_grade', 12);
        $this->actingAs($u, 'sanctum')->postJson('/api/exam-tracks/join', ['track' => 'ministry_8'])->assertOk();
        $this->assertSame('ministry_8', $u->fresh()->exam_track);

        $this->actingAs($u, 'sanctum')->postJson('/api/exam-tracks/join', ['track' => 'grade_99'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/exam-tracks/join', ['track' => 'matric'])->assertStatus(401);
    }

    public function test_a_question_from_a_real_matric_paper_is_matched_with_the_official_answer(): void
    {
        $pdo = new \PDO('sqlite:' . base_path('../exam/data/exams.db'));
        $row = $pdo->query("SELECT q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, e.year_ec
            FROM exam_questions q JOIN exams e ON e.id = q.exam_id
            WHERE e.grade = 12 AND e.has_answers = 1 AND e.subject = 'Biology' AND LENGTH(q.question_text) BETWEEN 80 AND 400
              AND q.correct_answer IN ('A','B','C','D') AND q.option_a IS NOT NULL AND LENGTH(q.option_a) > 3 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'the repository exam data should have a usable grade 12 Biology question');

        // The student photographs it: the text may come with the choices.
        $photoText = $row['question_text'] . "\nA. {$row['option_a']}\nB. {$row['option_b']}\nC. {$row['option_c']}\nD. {$row['option_d']}";
        $r = $this->actingAs($this->student(['exam_track' => 'matric']), 'sanctum')
            ->postJson('/api/ai/textbook/exam-match', ['question' => $photoText, 'language' => 'en'])->assertOk();

        $this->assertTrue($r->json('data.found'));
        $best = $r->json('data.matches.0');
        $this->assertSame(12, $best['grade']);
        $this->assertSame('real', $best['exam_type']);
        $this->assertGreaterThanOrEqual(80, $best['similarity']);
        $this->assertSame($row['correct_answer'], $best['answer']['letter']);
        $this->assertSame($row['option_' . strtolower($row['correct_answer'])], $best['answer']['text']);
        $this->assertLessThanOrEqual(3, count($r->json('data.matches')));
    }

    public function test_an_unrelated_or_too_short_question_matches_nothing(): void
    {
        $u = $this->student();
        $r = $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/exam-match', ['question' => 'Explain how the quantum zebra recipe tastes on Mars during winter'])->assertOk();
        $this->assertFalse($r->json('data.found'));
        $this->assertSame([], $r->json('data.matches'));

        $this->actingAs($u, 'sanctum')->postJson('/api/ai/textbook/exam-match', ['question' => 'hi'])->assertStatus(422);
        $this->app['auth']->forgetGuards(); // the test client keeps the last signed-in user otherwise
        $this->postJson('/api/ai/textbook/exam-match', ['question' => 'Explain something long enough here'])->assertStatus(401);
    }

    public function test_a_model_exam_is_labelled_model_and_stays_inside_the_track(): void
    {
        $pdo = new \PDO('sqlite:' . base_path('../exam/data/exams.db'));
        $row = $pdo->query("SELECT q.question_text, q.option_a, q.option_b FROM exam_questions q JOIN exams e ON e.id = q.exam_id
            WHERE e.grade = 8 AND e.exam_type = 'model' AND e.subject = 'Mathematics' AND LENGTH(q.question_text) BETWEEN 60 AND 300 AND LENGTH(q.option_a) > 2 LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $text = $row['question_text'] . ' ' . $row['option_a'] . ' ' . $row['option_b'];

        $inTrack = $this->actingAs($this->student(), 'sanctum')->postJson('/api/ai/textbook/exam-match', ['question' => $text, 'track' => 'ministry_8'])->json('data');
        $this->assertTrue($inTrack['found']);
        $this->assertSame('model', $inTrack['matches'][0]['exam_type']);

        // The same text asked inside the Matric track must not return a grade 8 paper.
        $other = $this->actingAs($this->student(), 'sanctum')->postJson('/api/ai/textbook/exam-match', ['question' => $text, 'track' => 'matric'])->json('data');
        foreach ($other['matches'] as $m) {
            $this->assertSame(12, $m['grade']);
        }
    }

    private function buildBooks(): void
    {
        $this->bookDb = tempnam(sys_get_temp_dir(), 'book');
        $pdo = new \PDO('sqlite:' . $this->bookDb);
        $pdo->exec("CREATE TABLE textbook_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, grade INTEGER, subject TEXT, page_number INTEGER, chapter TEXT, content TEXT, image_path TEXT, keywords TEXT);
            CREATE VIRTUAL TABLE textbook_fts USING fts5(content, keywords, grade UNINDEXED, subject UNINDEXED, page_number UNINDEXED, content='textbook_pages', content_rowid='id');
            CREATE TRIGGER textbook_pages_ai AFTER INSERT ON textbook_pages BEGIN
              INSERT INTO textbook_fts(rowid, content, keywords, grade, subject, page_number) VALUES (new.id, new.content, new.keywords, new.grade, new.subject, new.page_number);
            END;");
        $ins = $pdo->prepare('INSERT INTO textbook_pages (grade, subject, page_number, content) VALUES (?, ?, ?, ?)');
        foreach ([9, 10, 11, 12, 7] as $grade) {
            for ($p = 9; $p < 14; $p++) {
                $ins->execute([$grade, 'Biology', $p, "Grade {$grade} osmosis moves water through a membrane page {$p}. Osmosis and diffusion."]);
            }
        }
        unset($pdo);
        $controller = app(TextbookAiController::class);
        (new \ReflectionProperty($controller, 'dbPath'))->setValue($controller, $this->bookDb);
        $this->app->instance(TextbookAiController::class, $controller);
    }

    public function test_pages_come_from_every_grade_of_the_track_grouped_by_grade(): void
    {
        $this->buildBooks();
        $r = $this->actingAs($this->student(['exam_track' => 'matric']), 'sanctum')
            ->postJson('/api/ai/textbook/track-pages', ['question' => 'What is osmosis?', 'limit' => 20])->assertOk();

        $groups = collect($r->json('data.by_grade'));
        $this->assertSame([9, 10, 11, 12], $groups->pluck('grade')->all());      // every Matric grade, no grade 7
        foreach ($groups as $g) {
            $this->assertCount(5, $g['pages']);
            foreach ($g['pages'] as $page) {
                $this->assertSame($g['grade'], $page['grade']);
                $this->assertStringContainsString('/page-image/' . $g['grade'] . '/Biology/', $page['image_url']);
            }
        }
        $this->assertSame(20, $r->json('data.total'));

        // A small limit still shows every grade (turns between grades), not only grade 9.
        $small = $this->actingAs($this->student(['exam_track' => 'matric']), 'sanctum')
            ->postJson('/api/ai/textbook/track-pages', ['question' => 'What is osmosis?', 'limit' => 5])->json('data');
        $this->assertSame(5, $small['total']);
        $this->assertGreaterThanOrEqual(4, collect($small['by_grade'])->filter(fn ($g) => count($g['pages']) > 0)->count());
    }

    public function test_pages_need_a_track_and_a_signed_in_student(): void
    {
        $this->buildBooks();
        $this->actingAs($this->student(), 'sanctum')->postJson('/api/ai/textbook/track-pages', ['question' => 'What is osmosis?'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/ai/textbook/track-pages', ['question' => 'What is osmosis?', 'track' => 'matric'])->assertStatus(401);
    }
}
