<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_gaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject', 100);
            $table->unsignedTinyInteger('grade');
            $table->string('topic', 190);
            $table->unsignedInteger('page_number')->nullable();
            // 0 = open, 1 and 2 = waiting for a review, 3 = mastered
            $table->unsignedTinyInteger('stage')->default(0);
            $table->timestamp('due_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'subject', 'grade', 'topic']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_gaps');
    }
};
