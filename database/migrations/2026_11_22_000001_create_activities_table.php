<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('score_categories')->restrictOnDelete();
            $table->foreignId('semester_id')->constrained('semesters')->restrictOnDelete();
            $table->string('title', 200);
            $table->string('description', 500)->nullable();
            $table->decimal('score', 8, 1);
            $table->date('applied_on');
            $table->date('deadline')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->index(['teacher_id', 'semester_id']);
            $table->index(['status', 'deadline']);
        });

        Schema::table('score_applications', function (Blueprint $table) {
            $table->foreignId('activity_id')->nullable()->after('category_id')
                ->constrained('activities')->nullOnDelete();
            $table->unique(['activity_id', 'user_id'], 'uniq_activity_student');
        });
    }

    public function down(): void
    {
        Schema::table('score_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('activity_id');
        });

        Schema::dropIfExists('activities');
    }
};
