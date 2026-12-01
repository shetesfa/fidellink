<?php

// Test-deploy helper: the committed database ships an unverified teacher
// account (teacher@edulink.com) whose mailbox does not exist, so it can never
// verify by email. Mark it verified on boot so teacher login works on this
// test deployment. Idempotent — does nothing if already verified.
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$updated = App\Models\User::where('email', 'teacher@edulink.com')
    ->whereNull('email_verified_at')
    ->update(['email_verified_at' => now()]);

echo "verify_teacher: updated {$updated} user(s)\n";
