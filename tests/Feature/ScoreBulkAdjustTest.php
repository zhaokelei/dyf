<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\College;
use App\Models\Major;
use App\Models\SchoolClass;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScoreBulkAdjustTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $counselor;

    private ScoreCategory $addCategory;

    private ScoreCategory $deductCategory;

    private Semester $semester;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin-bulk', '系统管理员', 'admin');

        $college = College::create(['name' => '信息工程学院', 'is_active' => true]);
        $major = Major::create(['college_id' => $college->id, 'name' => '计算机科学与技术', 'is_active' => true]);
        $class = SchoolClass::create([
            'college_id' => $college->id,
            'major_id' => $major->id,
            'name' => '计算机2601班',
            'grade' => '2026级',
            'is_active' => true,
        ]);

        $this->counselor = $this->makeUser('T-bulk', '辅导员', 'class_admin');

        $this->makeStudent('2601001', '学生甲', $class);
        $this->makeStudent('2601002', '学生乙', $class);
        $this->makeStudent('2601003', '停用学生', $class, false);

        $this->addCategory = ScoreCategory::create(['name' => '校级活动', 'type' => 'add', 'code' => null]);
        $this->deductCategory = ScoreCategory::create(['name' => '违纪扣分', 'type' => 'deduct', 'code' => null]);

        $this->semester = Semester::create([
            'academic_year' => '2026-2027',
            'term' => 1,
            'name' => '2026-2027学年第一学期',
            'is_current' => true,
        ]);
    }

    public function test_admin_can_bulk_add_scores_to_all_active_students(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'add',
                'category_id' => $this->addCategory->id,
                'score' => 1.5,
                'confirmation' => '我同意给所有人加分',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ScoreRecord::query()->where('source_type', 'manual')->count());
        $this->assertSame(2, ScoreRecord::query()->where('score', 1.5)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'bulk_adjust_scores']);
    }

    public function test_admin_can_bulk_deduct_scores_with_negative_records(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'deduct',
                'category_id' => $this->deductCategory->id,
                'score' => 0.5,
                'confirmation' => '我同意给所有人扣分',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ScoreRecord::query()->where('score', -0.5)->count());
    }

    public function test_bulk_adjust_requires_exact_confirmation_text(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'add',
                'category_id' => $this->addCategory->id,
                'score' => 1,
                'confirmation' => '我同意',
            ])
            ->assertSessionHasErrors('confirmation');

        $this->assertSame(0, ScoreRecord::query()->count());
    }

    public function test_bulk_adjust_rejects_mismatched_category_and_volunteer_category(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'add',
                'category_id' => $this->deductCategory->id,
                'score' => 1,
                'confirmation' => '我同意给所有人加分',
            ])
            ->assertSessionHasErrors('category_id');

        $volunteer = ScoreCategory::query()->where('code', 'volunteer')->firstOrFail();

        $this->actingAs($this->admin)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'add',
                'category_id' => $volunteer->id,
                'score' => 1,
                'confirmation' => '我同意给所有人加分',
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertSame(0, ScoreRecord::query()->count());
    }

    public function test_only_super_admin_can_bulk_adjust(): void
    {
        $this->actingAs($this->counselor)
            ->post('/admin/records/bulk-adjust', [
                'direction' => 'add',
                'category_id' => $this->addCategory->id,
                'score' => 1,
                'confirmation' => '我同意给所有人加分',
            ])
            ->assertForbidden();

        $this->assertSame(0, ScoreRecord::query()->count());
    }

    private function makeUser(string $username, string $name, string $role, bool $active = true): User
    {
        return User::create([
            'username' => $username,
            'name' => $name,
            'password' => 'test-secret',
            'role' => $role,
            'is_active' => $active,
        ]);
    }

    private function makeStudent(string $studentId, string $name, SchoolClass $class, bool $active = true): User
    {
        return User::create([
            'username' => $studentId,
            'name' => $name,
            'password' => 'test-secret',
            'role' => 'student',
            'is_active' => $active,
            'student_id' => $studentId,
            'college_id' => $class->college_id,
            'major_id' => $class->major_id,
            'class_id' => $class->id,
            'class_name' => $class->name,
            'grade' => $class->grade,
        ]);
    }
}
