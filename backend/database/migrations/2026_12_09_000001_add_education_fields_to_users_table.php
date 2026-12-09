<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'education_level')) {
                $table->string('education_level', 30)->nullable()->after('grade'); // primary | high_school | college
            }
            if (!Schema::hasColumn('users', 'department')) {
                $table->string('department', 80)->nullable()->after('education_level'); // e.g. ICT, Automotive_Technology
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['education_level', 'department']);
        });
    }
};
