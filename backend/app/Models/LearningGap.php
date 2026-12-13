<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One idea a student has not understood yet, and where the textbook teaches it. */
class LearningGap extends Model
{
    public const MASTERED = 3;

    protected $fillable = ['user_id', 'subject', 'grade', 'topic', 'page_number', 'stage', 'due_at'];

    protected $casts = [
        'grade' => 'integer',
        'page_number' => 'integer',
        'stage' => 'integer',
        'due_at' => 'datetime',
    ];

    /** A right answer moves one step: review in 3 days, then 7 days, then mastered. */
    public function recordAnswer(bool $correct): void
    {
        if (!$correct) {
            $this->stage = 0;
            $this->due_at = null;
        } else {
            $this->stage = min($this->stage + 1, self::MASTERED);
            $this->due_at = match ($this->stage) {
                1 => now()->addDays(3),
                2 => now()->addDays(7),
                default => null,
            };
        }
        $this->save();
    }

    public function status(): string
    {
        if ($this->stage === 0) return 'open';
        if ($this->stage >= self::MASTERED) return 'mastered';

        return $this->due_at && $this->due_at->isFuture() ? 'waiting' : 'due';
    }
}
