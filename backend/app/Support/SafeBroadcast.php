<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Real-time broadcasting is a bonus: a chat message, a notification or an edit is already saved
 * when we broadcast it. If the socket server is missing or down, the request must still succeed.
 */
class SafeBroadcast
{
    public static function send(object $event, bool $toOthers = true): void
    {
        try {
            $pending = broadcast($event);
            if ($toOthers) {
                $pending->toOthers();
            }
            // The real send happens when the pending broadcast is destroyed; do it here so errors are caught here.
            unset($pending);
        } catch (\Throwable $e) {
            Log::warning('Broadcast failed (request continues): ' . class_basename($event) . ' - ' . $e->getMessage());
        }
    }
}
