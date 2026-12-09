<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\SchoolClass;
use App\Models\Lesson;
use App\Models\Assignment;
use App\Models\Quiz;
use App\Models\Role;
use App\Models\AuditLog;
use App\Services\AuditLogService;
use App\Services\NotificationDispatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function __construct(
        private AuditLogService $auditLog,
        private NotificationDispatchService $notifier,
    ) {}

    /**
     * GET /api/admin/stats
     */
    public function stats(Request $request)
    {
        $actor = $request->user();
        $isSchoolAdmin = $actor->hasRole('school_admin');

        if ($isSchoolAdmin && $actor->school_id === null) {
            return response()->json([
                'success' => true,
                'data' => [
                    'total_users' => 0,
                    'active_users' => 0,
                    'total_classes' => 0,
                    'total_lessons' => 0,
                    'total_assignments' => 0,
                    'total_quizzes' => 0,
                ],
            ]);
        }

        $userQuery = User::when($isSchoolAdmin, fn ($q) => $q->where('school_id', $actor->school_id));
        $classQuery = SchoolClass::when($isSchoolAdmin, fn ($q) => $q->where('school_id', $actor->school_id));
        $classIds = $isSchoolAdmin ? (clone $classQuery)->pluck('id') : null;

        return response()->json([
            'success' => true,
            'data' => [
                'total_users' => (clone $userQuery)->count(),
                'active_users' => (clone $userQuery)->where('is_active', true)->count(),
                'total_classes' => (clone $classQuery)->count(),
                'total_lessons' => Lesson::when($isSchoolAdmin, fn ($q) => $q->whereIn('class_id', $classIds))->count(),
                'total_assignments' => Assignment::when($isSchoolAdmin, fn ($q) => $q->whereIn('class_id', $classIds))->count(),
                'total_quizzes' => Quiz::when($isSchoolAdmin, fn ($q) => $q->whereIn('class_id', $classIds))->count(),
            ],
        ]);
    }

    /**
     * GET /api/admin/users?search=&role=&status=
     * School admins only ever see their own school's users.
     */
    public function users(Request $request)
    {
        $actor = $request->user();

        $query = User::with('role', 'school')
            ->when($actor->hasRole('school_admin'), function ($q) use ($actor) {
                if ($actor->school_id === null) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->where('school_id', $actor->school_id);
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->search;
                $q->where(fn ($sub) => $sub->where('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%"));
            })
            ->when($request->filled('role'), fn ($q) => $q->whereHas('role', fn ($r) => $r->where('name', $request->role)))
            ->when($request->filled('status'), fn ($q) => $q->where('is_active', $request->status === 'active'));

        return response()->json(['success' => true, 'data' => ['users' => $query->latest()->paginate(25)]]);
    }

    /**
     * POST /api/admin/users/{user}/toggle-active
     */
    public function toggleActive(Request $request, User $user)
    {
        $this->assertSameSchoolOrSuperAdmin($request, $user);

        if ($user->id === $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'You cannot deactivate your own account.'], 422);
        }

        $user->update(['is_active' => !$user->is_active]);

        // Deactivated accounts lose access immediately, not just at next login
        if (!$user->is_active) {
            $user->tokens()->delete();
        }

        $this->auditLog->log(
            $request->user(),
            $user->is_active ? 'user.activated' : 'user.deactivated',
            'user',
            $user->id,
            [],
            $request
        );

        return response()->json([
            'success' => true,
            'message' => $user->is_active ? 'Account activated.' : 'Account deactivated.',
            'data' => ['user' => $user->fresh()],
        ]);
    }

    /**
     * PUT /api/admin/users/{user}/role  (super_admin only)
     */
    public function changeRole(Request $request, User $user)
    {
        if (!$request->user()->hasRole('super_admin')) {
            return response()->json(['success' => false, 'message' => 'Only a super admin can change roles.'], 403);
        }

        $request->validate(['role' => ['required', 'in:student,teacher,school_admin,super_admin']]);

        $role = Role::where('name', $request->role)->firstOrFail();
        $oldRole = $user->role->name;
        $user->update(['role_id' => $role->id]);

        $this->auditLog->log(
            $request->user(),
            'user.role_changed',
            'user',
            $user->id,
            ['from' => $oldRole, 'to' => $request->role],
            $request
        );

        return response()->json(['success' => true, 'message' => 'Role updated.', 'data' => ['user' => $user->fresh('role')]]);
    }

    /**
     * DELETE /api/admin/users/{user}
     */
    public function deleteUser(Request $request, User $user)
    {
        $this->assertSameSchoolOrSuperAdmin($request, $user);

        if ($user->id === $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'You cannot delete your own account.'], 422);
        }

        $this->auditLog->log($request->user(), 'user.deleted', 'user', $user->id, [
            'email' => $user->email,
            'name' => $user->fullName(),
        ], $request);

        $user->delete();

        return response()->json(['success' => true, 'message' => 'User deleted.']);
    }

    /**
     * GET /api/admin/classes
     */
    public function classes(Request $request)
    {
        $actor = $request->user();

        $classes = SchoolClass::with('teacher', 'school')
            ->withCount('students')
            ->when($actor->hasRole('school_admin'), function ($q) use ($actor) {
                if ($actor->school_id === null) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->where('school_id', $actor->school_id);
                }
            })
            ->latest()
            ->paginate(25);

        return response()->json(['success' => true, 'data' => ['classes' => $classes]]);
    }

    /**
     * POST /api/admin/classes/{class}/toggle-active  (moderation)
     */
    public function toggleClassActive(Request $request, SchoolClass $class)
    {
        $actor = $request->user();
        if ($actor->hasRole('school_admin')) {
            abort_if($actor->school_id === null || $class->school_id !== $actor->school_id, 403, 'This class belongs to a different school.');
        }

        $class->update(['is_active' => !$class->is_active]);

        $this->auditLog->log(
            $request->user(),
            $class->is_active ? 'class.activated' : 'class.deactivated',
            'class',
            $class->id,
            ['name' => $class->name],
            $request
        );

        return response()->json([
            'success' => true,
            'message' => $class->is_active ? 'Class re-activated.' : 'Class deactivated.',
            'data' => ['class' => $class->fresh()],
        ]);
    }

    /**
     * GET /api/admin/audit-logs
     */
    public function auditLogs(Request $request)
    {
        $actor = $request->user();
        $logs = AuditLog::with('user')
            ->when($actor->hasRole('school_admin'), function ($q) use ($actor) {
                if ($actor->school_id === null) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereHas('user', fn ($u) => $u->where('school_id', $actor->school_id));
                }
            })
            ->latest()
            ->paginate(50);

        return response()->json(['success' => true, 'data' => ['logs' => $logs]]);
    }

    /**
     * A school_admin may only act on users within their own school,
     * and may never modify super_admin or peer school_admin accounts.
     * A super_admin may act on anyone.
     */
    private function assertSameSchoolOrSuperAdmin(Request $request, User $target): void
    {
        $actor = $request->user();

        if ($actor->hasRole('super_admin')) {
            return;
        }

        abort_if(
            $actor->school_id === null || $target->school_id !== $actor->school_id,
            403,
            'This user belongs to a different school.'
        );

        abort_if(
            $target->hasRole('super_admin') || $target->hasRole('school_admin'),
            403,
            'You cannot modify this administrator account.'
        );
    }
}
