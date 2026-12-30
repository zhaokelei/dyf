<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('volunteer_programs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->unsignedInteger('required_count')->default(4);
            $table->decimal('bonus_score', 6, 1)->default(6);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('score_applications', function (Blueprint $table) {
            $table->unsignedBigInteger('volunteer_program_id')->nullable()->after('category_id');
            $table->index('volunteer_program_id');
        });

        Schema::table('score_records', function (Blueprint $table) {
            $table->unsignedBigInteger('volunteer_program_id')->nullable()->after('category_id');
            $table->index('volunteer_program_id');
        });

        // 原有“志愿服务每学期 4 次自动 +6 分”规则迁移为默认项目，历史数据归入该项目。
        $now = now();
        $defaultProgramId = DB::table('volunteer_programs')->insertGetId([
            'name' => '志愿服务',
            'required_count' => 4,
            'bonus_score' => 6,
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $volunteerCategoryId = DB::table('score_categories')->where('code', 'volunteer')->value('id');

        if ($volunteerCategoryId) {
            DB::table('score_applications')
                ->where('category_id', $volunteerCategoryId)
                ->whereNull('volunteer_program_id')
                ->update(['volunteer_program_id' => $defaultProgramId]);
        }

        DB::table('score_records')
            ->where('source_type', 'volunteer_bonus')
            ->whereNull('volunteer_program_id')
            ->update(['volunteer_program_id' => $defaultProgramId]);
    }

    public function down(): void
    {
        Schema::table('score_records', function (Blueprint $table) {
            $table->dropIndex(['volunteer_program_id']);
            $table->dropColumn('volunteer_program_id');
        });

        Schema::table('score_applications', function (Blueprint $table) {
            $table->dropIndex(['volunteer_program_id']);
            $table->dropColumn('volunteer_program_id');
        });

        Schema::dropIfExists('volunteer_programs');
    }
};
