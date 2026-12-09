<?php

namespace App\Http\Requests\Chat;

use App\Models\Message;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_message_id' => ['required', 'string', 'max:64'],
            'body' => ['required_without:attachments', 'nullable', 'string', 'max:5000'],
            'message_type' => ['nullable', 'in:text,image,video,audio,file,voice'],
            'reply_to_id' => ['nullable', 'exists:messages,id'],
            'attachments' => ['nullable'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (!$this->filled('reply_to_id')) {
                return;
            }

            $reply = Message::find($this->input('reply_to_id'));
            if (!$reply) {
                return;
            }

            $userId = $this->user()?->id;
            $group = $this->route('group');
            $peerId = $this->route('userId');

            if ($group !== null) {
                $groupId = is_object($group) ? $group->id : (int) $group;
                if ((int) $reply->group_id !== (int) $groupId) {
                    $validator->errors()->add('reply_to_id', 'Reply target does not belong to this group conversation.');
                }
                return;
            }

            if ($peerId !== null) {
                $peerId = (int) $peerId;
                $matchesPrivate = ($reply->sender_id === $userId && $reply->receiver_id === $peerId)
                    || ($reply->sender_id === $peerId && $reply->receiver_id === $userId);
                if (!$matchesPrivate) {
                    $validator->errors()->add('reply_to_id', 'Reply target does not belong to this conversation.');
                }
            }
        });
    }
}
