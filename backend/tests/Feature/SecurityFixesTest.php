<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StudyRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            Role::GUEST => 'guest',
            Role::STUDENT => 'student',
            Role::TEACHER => 'teacher',
            Role::SCHOOL_ADMIN => 'school_admin',
            Role::SUPER_ADMIN => 'super_admin',
        ] as $id => $name) {
            Role::firstOrCreate(['id' => $id], ['name' => $name]);
        }
    }

    public function test_update_role_is_restricted_to_onboarding_only(): void
    {
        $student = User::factory()->create([
            'role_id' => Role::STUDENT,
            'role_selected_at' => null,
            'is_active' => true,
        ]);

        // First onboarding selection succeeds
        $this->actingAs($student)
            ->postJson('/api/auth/update-role', ['role' => 'teacher'])
            ->assertOk();

        $student->refresh();
        $this->assertEquals(Role::TEACHER, $student->role_id);
        $this->assertNotNull($student->role_selected_at);

        // Subsequent self-role change is blocked
        $this->actingAs($student)
            ->postJson('/api/auth/update-role', ['role' => 'student'])
            ->assertStatus(403);
    }

    public function test_grade_pack_mutations_require_super_admin(): void
    {
        $this->postJson('/api/grade-packs/import')->assertStatus(401);
        $this->deleteJson('/api/grade-packs/g9_pack_123')->assertStatus(401);

        $student = User::factory()->create(['role_id' => Role::STUDENT, 'is_active' => true]);
        $this->actingAs($student)->postJson('/api/grade-packs/import')->assertStatus(403);
        $this->actingAs($student)->deleteJson('/api/grade-packs/g9_pack_123')->assertStatus(403);
    }

    public function test_admin_stats_returns_expected_keys(): void
    {
        $admin = User::factory()->create(['role_id' => Role::SUPER_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)
            ->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => [
                    'total_users',
                    'active_users',
                    'total_classes',
                    'total_lessons',
                    'total_assignments',
                    'total_quizzes',
                ],
            ]);
    }

    public function test_banned_student_cannot_view_or_leave_class(): void
    {
        $school = School::create(['name' => 'Test School', 'slug' => 'test-school']);
        $teacher = User::factory()->create(['role_id' => Role::TEACHER, 'school_id' => $school->id, 'is_active' => true]);
        $student = User::factory()->create(['role_id' => Role::STUDENT, 'school_id' => $school->id, 'is_active' => true]);

        $class = SchoolClass::create([
            'school_id' => $school->id,
            'teacher_id' => $teacher->id,
            'name' => 'Math 9',
            'join_code' => 'MATH9X',
            'is_active' => true,
        ]);

        Enrollment::create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'is_banned' => true,
        ]);

        $this->actingAs($student)->getJson("/api/classes/{$class->id}")->assertStatus(403);
        $this->actingAs($student)->postJson("/api/classes/{$class->id}/leave")->assertStatus(403);
    }

    public function test_can_resend_otp_cooldown_works_with_carbon_3(): void
    {
        $user = User::factory()->create(['role_id' => Role::STUDENT, 'is_active' => true]);
        $this->assertTrue($user->canResendOtp(60));

        $user->generateOtp();
        $this->assertFalse($user->canResendOtp(60));

        $user->otp_last_sent_at = now()->subSeconds(65);
        $user->save();
        $this->assertTrue($user->canResendOtp(60));
    }

    public function test_google_oauth_one_time_code_exchange(): void
    {
        $code = 'test-one-time-code-123';
        Cache::put("google_oauth_code:{$code}", [
            'token' => 'sanctum-token-abc',
            'user' => ['id' => 1, 'email' => 'a@b.com'],
        ], now()->addMinutes(2));

        $this->postJson('/api/auth/google/exchange', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('data.token', 'sanctum-token-abc');

        // Reusing same code fails
        $this->postJson('/api/auth/google/exchange', ['code' => $code])
            ->assertStatus(401);
    }

    public function test_analytics_and_study_room_enforce_membership(): void
    {
        $teacher = User::factory()->create(['role_id' => Role::TEACHER, 'is_active' => true]);
        $outsider = User::factory()->create(['role_id' => Role::STUDENT, 'is_active' => true]);
        $class = SchoolClass::create([
            'teacher_id' => $teacher->id,
            'name' => 'Bio 10',
            'join_code' => 'BIO10X',
            'is_active' => true,
        ]);

        $this->actingAs($outsider)->getJson("/api/analytics/class/{$class->id}")->assertStatus(403);

        $room = StudyRoom::create([
            'creator_id' => $teacher->id,
            'name' => 'Private Study',
            'is_public' => false,
            'is_active' => true,
            'join_code' => 'PRIV99',
        ]);

        $this->actingAs($outsider)->getJson("/api/study-rooms/{$room->id}")->assertStatus(403);
        $this->actingAs($outsider)->getJson("/api/study-rooms/{$room->id}/messages")->assertStatus(403);
    }
}
