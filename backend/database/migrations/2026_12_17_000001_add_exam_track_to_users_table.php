<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'exam_track')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('exam_track', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'exam_track')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('exam_track');
            });
        }
    }
};
