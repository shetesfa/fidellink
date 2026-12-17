<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Message;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\StudyRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Regression tests for the full-platform audit (privacy, permissions, quizzes, chat). */
class PlatformAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $student;
    private User $outsider;
    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();
        Role::insert([
            ['id' => 1, 'name' => 'guest'], ['id' => 2, 'name' => 'student'], ['id' => 3, 'name' => 'teacher'],
            ['id' => 4, 'name' => 'school_admin'], ['id' => 5, 'name' => 'super_admin'],
        ]);
        $this->teacher = User::factory()->create(['role_id' => 3, 'email_verified_at' => now(), 'phone' => '0911000001']);
        $this->student = User::factory()->create(['role_id' => 2, 'email_verified_at' => now(), 'phone' => '0911000002']);
        $this->outsider = User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
        $this->class = SchoolClass::create(['teacher_id' => $this->teacher->id, 'name' => 'Math 9', 'join_code' => 'MATH90']);
        $this->class->students()->attach($this->student->id, ['joined_at' => now()]);
    }

    private function as(User $u)
    {
        return $this->actingAs($u, 'sanctum');
    }

    private function quiz(array $attrs = [], array $questions = null): Quiz
    {
        $quiz = Quiz::create($attrs + [
            'class_id' => $this->class->id, 'teacher_id' => $this->teacher->id,
            'title' => 'Q', 'is_published' => true, 'pass_score' => 50, 'show_answers_after' => true,
        ]);
        foreach ($questions ?? [[
            'question_type' => 'multiple_choice', 'question_text' => 'Capital?', 'options' => ['Paris', 'Rome'],
            'correct_answer' => 'Paris', 'points' => 1, 'explanation' => 'Paris is the capital',
        ]] as $q) {
            QuizQuestion::create($q + ['quiz_id' => $quiz->id]);
        }

        return $quiz;
    }

    // ---------------- chat ----------------

    public function test_chat_search_works_and_only_finds_my_own_conversations(): void
    {
        Message::create(['sender_id' => $this->teacher->id, 'receiver_id' => $this->student->id, 'body' => 'homework tomorrow', 'client_message_id' => 'a1']);
        Message::create(['sender_id' => $this->teacher->id, 'receiver_id' => $this->outsider->id, 'body' => 'homework secret', 'client_message_id' => 'a2']);

        $r = $this->as($this->student)->getJson('/api/chat/search?query=homework');

        $r->assertOk();
        $this->assertCount(1, $r->json('data.messages'));
        $this->assertSame('homework tomorrow', $r->json('data.messages.0.body'));
    }

    public function test_private_message_rules_and_no_private_user_fields_in_payloads(): void
    {
        $this->as($this->student)->postJson("/api/chat/private/{$this->student->id}", ['client_message_id' => 'c1', 'body' => 'me'])->assertStatus(422);
        $this->as($this->student)->postJson('/api/chat/private/99999', ['client_message_id' => 'c2', 'body' => 'x'])->assertStatus(404);
        $inactive = User::factory()->create(['role_id' => 2, 'is_active' => false]);
        $this->as($this->student)->postJson("/api/chat/private/{$inactive->id}", ['client_message_id' => 'c3', 'body' => 'x'])->assertStatus(404);

        $this->as($this->student)->postJson("/api/chat/private/{$this->teacher->id}", ['client_message_id' => 'c4', 'body' => 'hello'])->assertStatus(201);
        $history = $this->as($this->teacher)->getJson("/api/chat/private/{$this->student->id}");
        $sender = $history->json('data.messages.data.0.sender');
        $this->assertSame($this->student->id, $sender['id']);
        foreach (['email', 'phone', 'date_of_birth', 'google_id'] as $private) {
            $this->assertArrayNotHasKey($private, $sender, "$private must not be sent to the other person");
        }
        $conv = $this->as($this->teacher)->getJson('/api/chat/conversations')->json('data.conversations.0.user');
        $this->assertArrayNotHasKey('email', $conv);
    }

    public function test_reusing_a_client_message_id_for_another_conversation_is_a_clear_error(): void
    {
        $this->as($this->student)->postJson("/api/chat/private/{$this->teacher->id}", ['client_message_id' => 'same', 'body' => 'one'])->assertStatus(201);
        // Same id, same conversation: a retry, returns the same message.
        $this->as($this->student)->postJson("/api/chat/private/{$this->teacher->id}", ['client_message_id' => 'same', 'body' => 'one'])->assertStatus(201);
        $this->assertSame(1, Message::count());
        // Same id, other person: used to answer with the old message and send nothing.
        $this->as($this->student)->postJson("/api/chat/private/{$this->outsider->id}", ['client_message_id' => 'same', 'body' => 'two'])->assertStatus(422);
    }

    public function test_a_stranger_cannot_read_a_private_conversation(): void
    {
        Message::create(['sender_id' => $this->teacher->id, 'receiver_id' => $this->student->id, 'body' => 'private', 'client_message_id' => 'p1']);
        $r = $this->as($this->outsider)->getJson("/api/chat/private/{$this->student->id}");
        $this->assertCount(0, $r->json('data.messages.data'));
    }

    // ---------------- classes ----------------

    public function test_classmates_see_names_only_and_the_join_code_is_private(): void
    {
        $other = User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
        $this->class->students()->attach($other->id, ['joined_at' => now()]);

        $asStudent = $this->as($this->student)->getJson("/api/classes/{$this->class->id}/students")->assertOk();
        $row = $asStudent->json('data.students.0');
        $this->assertArrayHasKey('first_name', $row);
        $this->assertArrayNotHasKey('email', $row);
        $this->assertArrayNotHasKey('phone', $row);

        $asTeacher = $this->as($this->teacher)->getJson("/api/classes/{$this->class->id}/students")->assertOk();
        $this->assertArrayHasKey('email', $asTeacher->json('data.students.0'));

        $show = $this->as($this->student)->getJson("/api/classes/{$this->class->id}")->assertOk();
        $this->assertArrayNotHasKey('join_code', $show->json('data.class'));
        $this->assertArrayNotHasKey('email', $show->json('data.class.teacher'));
        $this->assertSame('MATH90', $this->as($this->teacher)->getJson("/api/classes/{$this->class->id}")->json('data.class.join_code'));
    }

    public function test_a_teacher_cannot_join_their_own_class_as_a_student(): void
    {
        $this->as($this->teacher)->postJson('/api/classes/join', ['join_code' => 'MATH90'])->assertStatus(422);
        $this->assertSame(0, $this->class->enrollments()->where('student_id', $this->teacher->id)->count());
    }

    // ---------------- group assignments ----------------

    private function groupAssignment(bool $published = true): Assignment
    {
        return Assignment::create([
            'class_id' => $this->class->id, 'teacher_id' => $this->teacher->id, 'title' => 'Project',
            'description' => 'x', 'due_date' => now()->addDays(3), 'is_published' => $published,
        ]);
    }

    public function test_assignment_group_endpoints_enforce_class_membership(): void
    {
        $a = $this->groupAssignment();

        // A student of ANOTHER class (or nobody's class) used to read, create and join groups of any class.
        $this->as($this->outsider)->getJson("/api/assignments/{$a->id}/groups")->assertStatus(403);
        $this->as($this->outsider)->postJson("/api/assignments/{$a->id}/groups", ['name' => 'Spies'])->assertStatus(403);

        $created = $this->as($this->student)->postJson("/api/assignments/{$a->id}/groups", ['name' => 'Team A'])->assertOk();
        $groupId = $created->json('data.id');
        $this->as($this->outsider)->postJson("/api/assignments/{$a->id}/groups/{$groupId}/join")->assertStatus(403);

        $list = $this->as($this->student)->getJson("/api/assignments/{$a->id}/groups")->assertOk();
        $member = $list->json('data.0.members.0.user');
        $this->assertArrayNotHasKey('email', $member);

        $this->as($this->teacher)->postJson("/api/assignments/{$a->id}/groups/{$groupId}/join")->assertStatus(403);
    }

    public function test_a_student_is_in_one_group_per_assignment_and_drafts_are_hidden(): void
    {
        $a = $this->groupAssignment();
        $g1 = $this->as($this->student)->postJson("/api/assignments/{$a->id}/groups", ['name' => 'One'])->json('data.id');
        $this->as($this->student)->postJson("/api/assignments/{$a->id}/groups", ['name' => 'Two'])->assertStatus(422);

        $second = User::factory()->create(['role_id' => 2, 'email_verified_at' => now()]);
        $this->class->students()->attach($second->id, ['joined_at' => now()]);
        $g2 = $this->as($second)->postJson("/api/assignments/{$a->id}/groups", ['name' => 'Three'])->json('data.id');
        $this->as($second)->postJson("/api/assignments/{$a->id}/groups/{$g1}/join")->assertStatus(422);
        $this->assertNotNull($g2);

        $draft = $this->groupAssignment(false);
        $this->as($this->student)->getJson("/api/assignments/{$draft->id}/groups")->assertStatus(404);
        $this->as($this->student)->postJson("/api/assignments/{$draft->id}/submit", ['text_answer' => 'x'])->assertStatus(404);
    }

    // ---------------- portfolio ----------------

    public function test_a_students_scores_are_private(): void
    {
        $this->as($this->outsider)->getJson("/api/portfolio/{$this->student->id}/public")->assertStatus(404);
        $this->as($this->student)->getJson("/api/portfolio/{$this->student->id}/public")->assertOk();
        $this->as($this->teacher)->getJson("/api/portfolio/{$this->student->id}/public")->assertOk();
        $otherTeacher = User::factory()->create(['role_id' => 3, 'email_verified_at' => now()]);
        $this->as($otherTeacher)->getJson("/api/portfolio/{$this->student->id}/public")->assertStatus(404);
    }

    // ---------------- search ----------------

    public function test_people_search_hides_emails_and_inactive_users(): void
    {
        User::factory()->create(['role_id' => 2, 'first_name' => 'Zelalem', 'last_name' => 'Active']);
        User::factory()->create(['role_id' => 2, 'first_name' => 'Zelalem', 'last_name' => 'Gone', 'is_active' => false]);

        $people = $this->as($this->student)->getJson('/api/search?query=Zelalem')->assertOk()->json('data.people');

        $this->assertCount(1, $people);
        $this->assertArrayNotHasKey('email', $people[0]);
    }

    // ---------------- study rooms ----------------

    public function test_study_room_limits_and_privacy(): void
    {
        $room = StudyRoom::create(['creator_id' => $this->student->id, 'name' => 'R', 'is_public' => true, 'is_active' => true, 'join_code' => 'ROOM01']);
        \App\Models\StudyRoomMember::create(['study_room_id' => $room->id, 'user_id' => $this->student->id, 'role' => 'moderator']);

        $this->as($this->student)->postJson("/api/study-rooms/{$room->id}/messages", ['body' => str_repeat('a', 5001)])->assertStatus(422);
        $this->as($this->student)->postJson("/api/study-rooms/{$room->id}/messages", ['body' => 'hi'])->assertOk();

        $show = $this->as($this->student)->getJson("/api/study-rooms/{$room->id}")->assertOk();
        $this->assertArrayNotHasKey('email', $show->json('data.members.0.user'));
        $msgs = $this->as($this->student)->getJson("/api/study-rooms/{$room->id}/messages")->json('data.data.0.user');
        $this->assertArrayNotHasKey('email', $msgs);

        $room->update(['is_active' => false]);
        $this->as($this->outsider)->postJson('/api/study-rooms/join', ['join_code' => 'ROOM01'])->assertStatus(422);
    }

    // ---------------- quizzes ----------------

    public function test_students_do_not_see_explanations_or_questions_of_a_quiz_that_is_not_open(): void
    {
        $open = $this->quiz();
        $q = $this->as($this->student)->getJson("/api/quizzes/{$open->id}")->assertOk()->json('data.quiz.questions.0');
        $this->assertArrayNotHasKey('correct_answer', $q);
        $this->assertArrayNotHasKey('explanation', $q);

        $future = $this->quiz(['title' => 'Later', 'opens_at' => now()->addDay()]);
        $r = $this->as($this->student)->getJson("/api/quizzes/{$future->id}")->assertOk();
        $this->assertCount(0, $r->json('data.quiz.questions'));
        $this->assertFalse($r->json('data.is_open'));

        // The teacher still sees everything.
        $t = $this->as($this->teacher)->getJson("/api/quizzes/{$open->id}")->json('data.quiz.questions.0');
        $this->assertSame('Paris', $t['correct_answer']);
    }

    public function test_a_list_as_an_answer_is_rejected_instead_of_crashing(): void
    {
        $quiz = $this->quiz();
        $qid = $quiz->questions()->first()->id;
        $this->as($this->student)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$qid => ['Paris']]])->assertStatus(422);
        $this->assertSame(0, $quiz->attempts()->count());
    }

    public function test_true_false_boolean_answers_and_foreign_question_ids_are_handled(): void
    {
        $quiz = $this->quiz([], [['question_type' => 'true_false', 'question_text' => 'Flat?', 'options' => ['True', 'False'], 'correct_answer' => 'False', 'points' => 1]]);
        $qid = $quiz->questions()->first()->id;

        $this->as($this->student)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$qid => false, '99999' => 'junk']])->assertOk();

        $attempt = $quiz->attempts()->first();
        $this->assertEquals(100, $attempt->percentage);
        $this->assertSame([$qid => 'False'], $attempt->answers);
    }

    public function test_teachers_cannot_submit_their_own_quiz(): void
    {
        $quiz = $this->quiz();
        $this->as($this->teacher)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => ['1' => 'Paris']])->assertStatus(403);
    }

    public function test_timed_quiz_must_be_started_and_finished_in_time(): void
    {
        $quiz = $this->quiz(['time_limit_minutes' => 10]);
        $qid = $quiz->questions()->first()->id;

        // Not started with /take: refused.
        $this->as($this->student)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$qid => 'Paris']])->assertStatus(422);

        // Started, but submitted 12 minutes later: time is over.
        $this->as($this->student)->getJson("/api/quizzes/{$quiz->id}/take")->assertOk();
        Carbon::setTestNow(now()->addMinutes(12));
        $this->as($this->student)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$qid => 'Paris']])->assertStatus(422);
        Carbon::setTestNow();
        $this->assertSame(0, $quiz->attempts()->count());

        // Started and submitted in time: accepted, and the time taken comes from the server.
        $this->as($this->student)->getJson("/api/quizzes/{$quiz->id}/take")->assertOk();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->as($this->student)->postJson("/api/quizzes/{$quiz->id}/submit", ['answers' => [$qid => 'Paris'], 'time_taken_seconds' => 1])->assertOk();
        Carbon::setTestNow();
        $this->assertGreaterThanOrEqual(170, (int) $quiz->attempts()->first()->time_taken_seconds);
    }

    public function test_scores_stay_hidden_in_the_attempt_list_until_results_are_allowed(): void
    {
        $hidden = $this->quiz(['show_answers_after' => false]);
        $qid = $hidden->questions()->first()->id;
        $this->as($this->student)->postJson("/api/quizzes/{$hidden->id}/submit", ['answers' => [$qid => 'Paris']])->assertOk();

        $a = $this->as($this->student)->getJson("/api/quizzes/{$hidden->id}/attempts")->json('data.attempts.0');
        foreach (['score', 'percentage', 'passed', 'answers'] as $k) {
            $this->assertArrayNotHasKey($k, $a);
        }

        $shown = $this->quiz(['show_answers_after' => true, 'title' => 'Shown']);
        $qid2 = $shown->questions()->first()->id;
        $this->as($this->student)->postJson("/api/quizzes/{$shown->id}/submit", ['answers' => [$qid2 => 'Paris']])->assertOk();
        $b = $this->as($this->student)->getJson("/api/quizzes/{$shown->id}/attempts")->json('data.attempts.0');
        $this->assertEquals(100, $b['percentage']);
    }

    public function test_a_question_that_can_never_be_graded_is_rejected_when_saved(): void
    {
        $quiz = $this->quiz();
        $bad = [
            ['question_type' => 'multiple_choice', 'question_text' => 'x', 'options' => ['A', 'B'], 'correct_answer' => 'C'],
            ['question_type' => 'multiple_choice', 'question_text' => 'x', 'options' => ['A'], 'correct_answer' => 'A'],
            ['question_type' => 'multiple_choice', 'question_text' => 'x', 'options' => ['A', 'B']],
            ['question_type' => 'true_false', 'question_text' => 'x', 'correct_answer' => 'Maybe'],
            ['question_type' => 'fill_blank', 'question_text' => 'x'],
            ['question_type' => 'multiple_choice', 'question_text' => 'x', 'options' => ['A', 'B'], 'correct_answer' => 'A', 'points' => -1],
        ];
        foreach ($bad as $q) {
            $this->as($this->teacher)->postJson("/api/quizzes/{$quiz->id}/questions", $q)->assertStatus(422);
        }
        $ok = ['question_type' => 'multiple_choice', 'question_text' => 'x', 'options' => ['A', 'B'], 'correct_answer' => 'A', 'points' => 1];
        $this->as($this->teacher)->postJson("/api/quizzes/{$quiz->id}/questions", $ok)->assertStatus(201);
        $this->as($this->teacher)->postJson("/api/quizzes/{$quiz->id}/questions", ['question_type' => 'short_answer', 'question_text' => 'x', 'correct_answer' => 'abc'])->assertStatus(201);
        $this->as($this->teacher)->postJson("/api/quizzes/{$quiz->id}/questions", ['question_type' => 'essay', 'question_text' => 'x'])->assertStatus(201);
    }

    public function test_creating_a_quiz_with_one_bad_question_saves_nothing(): void
    {
        $before = Quiz::count();
        $this->as($this->teacher)->postJson("/api/classes/{$this->class->id}/quizzes", [
            'title' => 'Mixed',
            'questions' => [
                ['question_type' => 'multiple_choice', 'question_text' => 'ok', 'options' => ['A', 'B'], 'correct_answer' => 'A'],
                ['question_type' => 'multiple_choice', 'question_text' => 'bad', 'options' => ['A', 'B'], 'correct_answer' => 'Z'],
            ],
        ])->assertStatus(422);
        $this->assertSame($before, Quiz::count());
    }

    public function test_quiz_permissions_students_cannot_edit_and_outsiders_cannot_read(): void
    {
        $quiz = $this->quiz();
        $this->as($this->student)->putJson("/api/quizzes/{$quiz->id}", ['title' => 'Hacked'])->assertStatus(403);
        $this->as($this->student)->deleteJson("/api/quizzes/{$quiz->id}")->assertStatus(403);
        $this->as($this->student)->getJson("/api/quizzes/{$quiz->id}/analytics")->assertStatus(403);
        $this->as($this->outsider)->getJson("/api/quizzes/{$quiz->id}")->assertStatus(403);
        $this->as($this->outsider)->getJson("/api/quizzes/{$quiz->id}/take")->assertStatus(403);
    }
}
