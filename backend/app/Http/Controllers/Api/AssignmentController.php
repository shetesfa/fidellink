<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assignments\CreateAssignmentRequest;
use App\Http\Requests\Assignments\SubmitAssignmentRequest;
use App\Http\Requests\Assignments\GradeSubmissionRequest;
use App\Models\SchoolClass;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Services\FileUploadService;
use App\Services\NotificationDispatchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AssignmentController extends Controller
{
    public function __construct(
        private FileUploadService $fileUploadService,
        private NotificationDispatchService $notifier,
    ) {}

    /**
     * GET /api/classes/{class}/assignments
     */
    public function index(Request $request, SchoolClass $class)
    {
        Gate::forUser($request->user())->authorize('view', $class);

        $query = $class->assignments()->with('files')->latest();

        if (!Gate::forUser($request->user())->allows('manage', $class)) {
            $query->where('is_published', true);
        }

        $assignments = $query->get();

        // For students, attach their own submission status inline for convenience
        if (!Gate::forUser($request->user())->allows('manage', $class)) {
            $studentId = $request->user()->id;
            $assignments->each(function ($a) use ($studentId) {
                $a->my_submission = $a->submissions()->where('student_id', $studentId)->first();
            });
        }

        return response()->json(['success' => true, 'data' => ['assignments' => $assignments]]);
    }

    /**
     * POST /api/classes/{class}/assignments  (Teacher only)
     */
    public function store(CreateAssignmentRequest $request, SchoolClass $class)
    {
        Gate::forUser($request->user())->authorize('manage', $class);

        $data = $request->safe()->except('attachments');
        $data['class_id'] = $class->id;
        $data['teacher_id'] = $request->user()->id;

        $assignment = Assignment::create($data);

        $this->notifyNewAssignment($assignment);

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                try {
                    $this->fileUploadService->store($file, $request->user()->id, 'assignment', $assignment->id, false);
                } catch (\InvalidArgumentException $e) {
                    continue;
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment created.',
            'data' => ['assignment' => $assignment->fresh('files')],
        ], 201);
    }

    private function notifyNewAssignment(Assignment $assignment): void
    {
        if (!$assignment->is_published) {
            return;
        }

        $this->notifier->notifyMany($assignment->schoolClass->students, [
            'type' => 'new_assignment',
            'title' => "New assignment: {$assignment->title}",
            'body' => $assignment->schoolClass->name,
            'icon' => 'clipboard',
            'related_type' => 'assignment',
            'related_id' => $assignment->id,
            'action_url' => "/assignments/{$assignment->id}",
            'email_body' => "A new assignment \"{$assignment->title}\" was posted in {$assignment->schoolClass->name}."
                . ($assignment->due_date ? " Due: {$assignment->due_date->format('M j, Y g:i A')}." : ''),
        ]);
    }

    /**
     * GET /api/assignments/{assignment}
     */
    public function show(Request $request, Assignment $assignment)
    {
        Gate::forUser($request->user())->authorize('view', $assignment->schoolClass);

        $canManage = Gate::forUser($request->user())->allows('manage', $assignment->schoolClass);
        if (!$canManage && !$assignment->is_published) {
            return response()->json(['success' => false, 'message' => 'Assignment not found.'], 404);
        }

        $data = ['assignment' => $assignment->load('files', 'teacher')];

        if (!$canManage) {
            $data['my_submission'] = $assignment->submissions()
                ->where('student_id', $request->user()->id)->with('files')->first();
        } else {
            $data['submissions'] = $assignment->submissions()->with('student', 'files')->get();
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * PUT /api/assignments/{assignment}  (Teacher only)
     */
    public function update(CreateAssignmentRequest $request, Assignment $assignment)
    {
        Gate::forUser($request->user())->authorize('manage', $assignment->schoolClass);

        $assignment->update($request->safe()->except('attachments'));

        return response()->json([
            'success' => true,
            'message' => 'Assignment updated.',
            'data' => ['assignment' => $assignment->fresh('files')],
        ]);
    }

    /**
     * DELETE /api/assignments/{assignment}  (Teacher only)
     */
    public function destroy(Request $request, Assignment $assignment)
    {
        Gate::forUser($request->user())->authorize('manage', $assignment->schoolClass);
        $assignment->delete();

        return response()->json(['success' => true, 'message' => 'Assignment deleted.']);
    }

    /**
     * POST /api/assignments/{assignment}/submit  (Student only)
     */
    public function submit(SubmitAssignmentRequest $request, Assignment $assignment)
    {
        Gate::forUser($request->user())->authorize('view', $assignment->schoolClass);

        if (Gate::forUser($request->user())->allows('manage', $assignment->schoolClass)) {
            return response()->json(['success' => false, 'message' => 'Teachers cannot submit assignments.'], 403);
        }

        if (!$assignment->is_published) {
            return response()->json(['success' => false, 'message' => 'Assignment not found.'], 404);
        }

        $isLate = $assignment->isPastDue();

        if ($isLate && !$assignment->allow_late) {
            return response()->json(['success' => false, 'message' => 'The due date has passed and late submissions are not allowed.'], 422);
        }

        $submission = AssignmentSubmission::updateOrCreate(
            ['assignment_id' => $assignment->id, 'student_id' => $request->user()->id],
            [
                'text_answer' => $request->text_answer,
                'status' => $isLate ? 'late' : 'submitted',
                'submitted_at' => now(),
                // Resubmitting clears any previous grade - it needs to be re-graded
                'score' => null,
                'feedback' => null,
                'graded_at' => null,
            ]
        );

        if ($request->hasFile('attachments')) {
            $files = is_array($request->file('attachments')) ? $request->file('attachments') : [$request->file('attachments')];
            foreach ($files as $file) {
                if ($file) {
                    try {
                        $this->fileUploadService->store($file, $request->user()->id, 'submission', $submission->id, false);
                    } catch (\Throwable $e) {
                        \Log::warning("Submission attachment upload failed: " . $e->getMessage());
                    }
                }
            }
        }

        app(\App\Services\ProgressService::class)->recalculate($request->user(), $assignment->schoolClass);

        return response()->json([
            'success' => true,
            'message' => $isLate ? 'Submitted late.' : 'Submitted successfully.',
            'data' => ['submission' => $submission->fresh('files')],
        ]);
    }

    /**
     * POST /api/submissions/{submission}/grade  (Teacher only)
     */
    public function grade(GradeSubmissionRequest $request, AssignmentSubmission $submission)
    {
        Gate::forUser($request->user())->authorize('manage', $submission->assignment->schoolClass);

        if ($request->score > $submission->assignment->max_score) {
            return response()->json([
                'success' => false,
                'message' => "Score cannot exceed the max score of {$submission->assignment->max_score}.",
            ], 422);
        }

        $submission->update([
            'score' => $request->score,
            'feedback' => $request->feedback,
            'status' => 'graded',
            'graded_at' => now(),
        ]);

        $this->notifier->notifyUser($submission->student, [
            'type' => 'assignment_graded',
            'title' => "Your assignment was graded: {$submission->assignment->title}",
            'body' => "Score: {$request->score}/{$submission->assignment->max_score}",
            'icon' => 'check-circle',
            'related_type' => 'assignment_submission',
            'related_id' => $submission->id,
            'action_url' => "/assignments/{$submission->assignment_id}",
            'email_body' => "Your submission for \"{$submission->assignment->title}\" was graded: "
                . "{$request->score}/{$submission->assignment->max_score}."
                . ($request->feedback ? " Feedback: {$request->feedback}" : ''),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Submission graded.',
            'data' => ['submission' => $submission->fresh()],
        ]);
    }

    /** Group endpoints used to check nothing: anyone logged in could read, create and join groups of ANY class. */
    private function authorizeGroupAccess(Request $request, Assignment $assignment, bool $studentOnly = false): void
    {
        $gate = Gate::forUser($request->user());
        $gate->authorize('view', $assignment->schoolClass);
        $canManage = $gate->allows('manage', $assignment->schoolClass);
        abort_if(!$canManage && !$assignment->is_published, 404, 'Assignment not found.');
        abort_if($studentOnly && $canManage, 403, 'Teachers cannot join student groups.');
    }

    /** A student belongs to one group per assignment. */
    private function abortIfAlreadyInAGroup(Request $request, Assignment $assignment, ?int $exceptGroupId = null): void
    {
        $query = \App\Models\AssignmentGroupMember::where('user_id', $request->user()->id)
            ->whereIn('assignment_group_id', \App\Models\AssignmentGroup::where('assignment_id', $assignment->id)->pluck('id'));
        if ($exceptGroupId) {
            $query->where('assignment_group_id', '!=', $exceptGroupId);
        }
        abort_if($query->exists(), 422, 'You are already in a group for this assignment.');
    }

    public function groups(Request $request, $id)
    {
        $assignment = Assignment::with('schoolClass')->findOrFail($id);
        $this->authorizeGroupAccess($request, $assignment);
        $groups = \App\Models\AssignmentGroup::where('assignment_id', $id)
            ->with('members.user')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $groups
        ]);
    }

    public function createGroup(Request $request, $id)
    {
        $request->validate(['name' => 'required|string|max:150']);
        $assignment = Assignment::with('schoolClass')->findOrFail($id);
        $this->authorizeGroupAccess($request, $assignment, true);
        $this->abortIfAlreadyInAGroup($request, $assignment);

        $group = \App\Models\AssignmentGroup::create([
            'assignment_id' => $assignment->id,
            'name' => $request->name,
            'created_by' => $request->user()->id,
        ]);

        \App\Models\AssignmentGroupMember::create([
            'assignment_group_id' => $group->id,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => $group->load('members')
        ]);
    }

    public function joinGroup(Request $request, $id, $groupId)
    {
        $assignment = Assignment::with('schoolClass')->findOrFail($id);
        $this->authorizeGroupAccess($request, $assignment, true);
        $group = \App\Models\AssignmentGroup::where('assignment_id', $id)->findOrFail($groupId);
        $this->abortIfAlreadyInAGroup($request, $assignment, $group->id);

        if ($group->is_full) {
            return response()->json(['success' => false, 'message' => 'Group is full'], 400);
        }

        $memberCount = \App\Models\AssignmentGroupMember::where('assignment_group_id', $group->id)->count();
        if ($memberCount >= $assignment->max_group_size) {
            $group->update(['is_full' => true]);
            return response()->json(['success' => false, 'message' => 'Group is full'], 400);
        }

        \App\Models\AssignmentGroupMember::firstOrCreate([
            'assignment_group_id' => $group->id,
            'user_id' => $request->user()->id,
        ]);

        $newCount = $memberCount + 1;
        if ($newCount >= $assignment->max_group_size) {
            $group->update(['is_full' => true]);
        }

        return response()->json([
            'success' => true,
            'data' => $group->load('members')
        ]);
    }

    public function scoreGroup(Request $request, $groupId)
    {
        $group = \App\Models\AssignmentGroup::with('members')->findOrFail($groupId);
        $assignment = Assignment::with('schoolClass')->findOrFail($group->assignment_id);

        Gate::forUser($request->user())->authorize('manage', $assignment->schoolClass);

        $maxScore = $assignment->max_score ?? 100;
        $request->validate([
            'score' => ['required', 'numeric', 'min:0', 'max:' . $maxScore],
            'feedback' => ['nullable', 'string'],
        ]);

        foreach ($group->members as $member) {
            \App\Models\AssignmentSubmission::updateOrCreate(
                [
                    'assignment_id' => $assignment->id,
                    'student_id' => $member->user_id,
                ],
                [
                    'score' => $request->score,
                    'status' => 'graded',
                    'graded_at' => now(),
                    'feedback' => $request->feedback ?? null,
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Group scored successfully'
        ]);
    }
}
