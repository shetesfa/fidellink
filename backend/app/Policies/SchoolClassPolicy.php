<?php

namespace App\Policies;

use App\Models\User;
use App\Models\SchoolClass;

class SchoolClassPolicy
{
    public function manage(User $user, SchoolClass $class): bool
    {
        if ($user->role->name === 'super_admin') {
            return true;
        }

        if ($user->role->name === 'school_admin') {
            return $user->school_id !== null && $user->school_id === $class->school_id;
        }

        return $user->id === $class->teacher_id;
    }

    public function view(User $user, SchoolClass $class): bool
    {
        if ($this->manage($user, $class)) {
            return true;
        }

        return $class->enrollments()
            ->where('student_id', $user->id)
            ->where('is_banned', false)
            ->exists();
    }
}
