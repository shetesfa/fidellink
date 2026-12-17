<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudyRoom;
use App\Models\StudyRoomMember;
use App\Models\StudyRoomMessage;
use App\Services\AiRouterService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StudyRoomController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $publicRooms = StudyRoom::where('is_public', true)
            ->where('is_active', true)
            ->withCount('members')
            ->get();

        $joinedRooms = StudyRoom::whereHas('members', function ($q) use ($userId) {
            $q->where('user_id', $userId);
        })
        ->withCount('members')
        ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'public_rooms' => $publicRooms,
                'joined_rooms' => $joinedRooms
            ]
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:200',
            'subject' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:2000',
            'is_public' => 'boolean',
        ]);

        $room = StudyRoom::create([
            'creator_id' => $request->user()->id,
            'name' => $request->name,
            'subject' => $request->subject,
            'description' => $request->description,
            'is_public' => $request->is_public ?? true,
            'join_code' => $this->uniqueJoinCode(),
        ]);

        StudyRoomMember::create([
            'study_room_id' => $room->id,
            'user_id' => $request->user()->id,
            'role' => 'moderator',
        ]);

        return response()->json([
            'success' => true,
            'data' => $room
        ]);
    }

    public function show(Request $request, $id)
    {
        $room = StudyRoom::with(['members.user'])->findOrFail($id);
        $this->ensureRoomMember($request, $room);

        return response()->json([
            'success' => true,
            'data' => $room
        ]);
    }

    public function join(Request $request)
    {
        $request->validate([
            'join_code' => 'required|string',
        ]);

        $room = StudyRoom::where('join_code', strtoupper(trim($request->join_code)))->firstOrFail();

        if (!$room->is_active) {
            return response()->json(['success' => false, 'message' => 'This study room is closed.'], 422);
        }

        $existing = StudyRoomMember::where('study_room_id', $room->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$existing) {
            StudyRoomMember::create([
                'study_room_id' => $room->id,
                'user_id' => $request->user()->id,
                'role' => 'member',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $room
        ]);
    }

    public function leave(Request $request, $id)
    {
        $room = StudyRoom::findOrFail($id);

        StudyRoomMember::where('study_room_id', $room->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json([
            'success' => true,
            'data' => null
        ]);
    }

    public function messages(Request $request, $id)
    {
        $room = StudyRoom::findOrFail($id);
        $this->ensureRoomMember($request, $room);

        $messages = StudyRoomMessage::where('study_room_id', $room->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json([
            'success' => true,
            'data' => $messages
        ]);
    }

    public function sendMessage(Request $request, $id)
    {
        $request->validate([
            'body' => 'required|string|max:5000',
        ]);

        $room = StudyRoom::findOrFail($id);
        $this->ensureRoomMember($request, $room);

        $message = StudyRoomMessage::create([
            'study_room_id' => $room->id,
            'user_id' => $request->user()->id,
            'body' => $request->body,
        ]);

        $aiResponse = null;
        // @fidel calls the AI (costs quota): at most 10 per minute per user.
        $aiKey = 'room-ai:' . $request->user()->id;
        if (preg_match('/@(fidel|edulink)\b/i', $request->body)
            && !\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($aiKey, 10)) {
            \Illuminate\Support\Facades\RateLimiter::hit($aiKey, 60);
            $question = trim(preg_replace('/@(fidel|edulink)\b/i', '', $request->body));
            if ($question) {
                $aiRouter = new AiRouterService();
                $response = $aiRouter->ask($question, ['user_id' => $request->user()->id]);

                $aiResponse = StudyRoomMessage::create([
                    'study_room_id' => $room->id,
                    'user_id' => $request->user()->id,
                    'body' => (!empty($response['success']) && !empty($response['response'])) ? $response['response'] : 'ይቅርታ፣ AI አሁን መልስ መስጠት አልቻለም። እባክህ እንደገና ሞክር።',
                    'is_ai_response' => true,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'message' => $message,
                'ai_response' => $aiResponse
            ]
        ]);
    }

    private function uniqueJoinCode(): string
    {
        do {
            $code = Str::upper(Str::random(6));
        } while (StudyRoom::where('join_code', $code)->exists());

        return $code;
    }

    private function ensureRoomMember(Request $request, StudyRoom $room): void
    {
        $isMember = StudyRoomMember::where('study_room_id', $room->id)
            ->where('user_id', $request->user()->id)
            ->exists();

        abort_unless($isMember, 403, 'You are not a member of this study room.');
    }
}
