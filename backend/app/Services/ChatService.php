<?php

namespace App\Services;

use App\Models\Message;
use App\Events\MessageSent;
use Illuminate\Http\Request;

class ChatService
{
    public function __construct(private FileUploadService $fileUploadService) {}

    /**
     * Create a message, but if a message with this client_message_id already
     * exists (e.g. the Flutter app retried sending after regaining internet),
     * return the ORIGINAL instead of creating a duplicate. This makes sending
     * safe to retry blindly, which is exactly what an offline-first client needs.
     */
    public function send(Request $request, int $senderId, ?int $receiverId, ?int $groupId): Message
    {
        // Retry protection: the same client id returns the same message, but only inside the same conversation.
        // (Reusing an id for a different recipient used to return the old message and send nothing.)
        $existing = Message::where('sender_id', $senderId)
            ->where('client_message_id', $request->client_message_id)
            ->where('receiver_id', $receiverId)
            ->where('group_id', $groupId)
            ->first();
        if ($existing) {
            return $existing;
        }
        // client_message_id is unique in the whole table: a clash with another conversation is a client bug, not a 500.
        abort_if(Message::where('client_message_id', $request->client_message_id)->exists(), 422, 'This client_message_id was already used.');

        $message = Message::create([
            'sender_id' => $senderId,
            'receiver_id' => $receiverId,
            'group_id' => $groupId,
            'reply_to_id' => $request->reply_to_id,
            'message_type' => $request->message_type ?? 'text',
            'body' => $request->body,
            'client_message_id' => $request->client_message_id,
        ]);

        if ($request->hasFile('attachments')) {
            $files = is_array($request->file('attachments')) ? $request->file('attachments') : [$request->file('attachments')];
            foreach ($files as $file) {
                if ($file) {
                    try {
                        $this->fileUploadService->store($file, $senderId, 'message', $message->id, false);
                    } catch (\Throwable $e) {
                        \Log::warning("Chat attachment upload failed: " . $e->getMessage());
                    }
                }
            }
        }

        \App\Support\SafeBroadcast::send(new MessageSent($message));

        return $message->fresh(['sender', 'replyTo', 'files']);
    }
}
