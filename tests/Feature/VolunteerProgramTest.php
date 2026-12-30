<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ScoreApplication;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\Semester;
use App\Models\User;
use App\Models\VolunteerProgram;
use App\Services\ScoreService;
use App\Support\SemesterStore;
use App\Support\VolunteerRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VolunteerProgramTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private ScoreCategory $volunteer;

    private Semester $semester;

    private VolunteerProgram $defaultProgram;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'username' => 'admin-vp',
            'name' => '志愿服务管理员',
            'password' => 'secret123',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->student = User::create([
            'username' => '4101',
            'name' => '志愿服务学生',
            'password' => 'secret123',
            'role' => 'student',
            'student_id' => '4101',
            'is_active' => true,
        ]);

        $this->volunteer = ScoreCategory::where('code', 'volunteer')->firstOrFail();

        $this->semester = Semester::create([
            'academic_year' => '2026-2027',
            'term' => 1,
            'name' => '2026-2027学年第一学期',
            'is_current' => true,
        ]);

        app(SemesterStore::class)->forget();

        $this->defaultProgram = VolunteerProgram::where('name', '志愿服务')->firstOrFail();
    }

    public function test_migration_creates_default_program_with_legacy_rule(): void
    {
        $this->assertSame(4, $this->defaultProgram->required_count);
        $this->assertSame(6.0, $this->defaultProgram->bonus_score);
        $this->assertTrue($this->defaultProgram->is_active);
    }

    public function test_admin_can_create_update_and_delete_volunteer_program(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/categories/volunteer-programs', [
                'name' => '社区支教',
                'required_count' => 3,
                'bonus_score' => 4.5,
                'sort_order' => 5,
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $program = VolunteerProgram::where('name', '社区支教')->firstOrFail();
        $this->assertSame(3, $program->required_count);
        $this->assertSame(4.5, $program->bonus_score);
        $this->assertTrue($program->is_active);
        $this->assertTrue(AuditLog::where('action', 'create_volunteer_program')->exists());

        $this->actingAs($this->admin)
            ->put("/admin/categories/volunteer-programs/{$program->id}", [
                'name' => '社区支教（升级）',
                'required_count' => 2,
                'bonus_score' => 5,
                'sort_order' => 6,
                'is_active' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame('社区支教（升级）', $program->name);
        $this->assertSame(2, $program->required_count);
        $this->assertSame(5.0, $program->bonus_score);
        $this->assertFalse($program->is_active);
        $this->assertTrue(AuditLog::where('action', 'update_volunteer_program')->exists());

        $this->actingAs($this->admin)
            ->delete("/admin/categories/volunteer-programs/{$program->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('volunteer_programs', ['id' => $program->id]);
        $this->assertTrue(AuditLog::where('action', 'delete_volunteer_program')->exists());
    }

    public function test_volunteer_program_validation_and_admin_only_access(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/categories/volunteer-programs', [
                'name' => '志愿服务',
                'required_count' => 0,
                'bonus_score' => 0,
            ])
            ->assertSessionHasErrors(['name', 'required_count', 'bonus_score']);

        $counselor = User::create([
            'username' => 'counselor-vp',
            'name' => '辅导员',
            'password' => 'secret123',
            'role' => 'class_admin',
            'is_active' => true,
        ]);

        $this->actingAs($counselor)
            ->post('/admin/categories/volunteer-programs', [
                'name' => '辅导员不能添加',
                'required_count' => 1,
                'bonus_score' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($counselor)
            ->put("/admin/categories/volunteer-programs/{$this->defaultProgram->id}", [
                'name' => '改名',
                'required_count' => 1,
                'bonus_score' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($counselor)
            ->delete("/admin/categories/volunteer-programs/{$this->defaultProgram->id}")
            ->assertForbidden();
    }

    public function test_categories_page_exposes_volunteer_programs(): void
    {
        VolunteerProgram::create([
            'name' => '校园文明引导',
            'required_count' => 2,
            'bonus_score' => 3,
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->get('/admin/categories')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Categories/Index')
                ->where('volunteerPrograms.0.name', '志愿服务')
                ->where('volunteerPrograms.1.name', '校园文明引导')
                ->where('volunteerPrograms.1.required_count', 2)
                ->where('volunteerPrograms.1.bonus_score', 3));
    }

    public function test_student_must_select_an_active_program_when_applying_volunteer(): void
    {
        Storage::fake('local');

        $inactive = VolunteerProgram::create([
            'name' => '停用项目',
            'required_count' => 1,
            'bonus_score' => 1,
            'sort_order' => 20,
            'is_active' => false,
        ]);

        $payload = fn (mixed $programId = null) => array_filter([
            'category_id' => $this->volunteer->id,
            'volunteer_program_id' => $programId,
            'activity_name' => '迎新志愿服务',
            'applied_on' => '2026-10-20',
            'description' => '参加迎新志愿服务',
            'evidence' => [UploadedFile::fake()->image('proof.jpg')],
        ], fn ($value) => $value !== null);

        // 未选项目
        $this->actingAs($this->student)
            ->post('/applications', $payload())
            ->assertSessionHasErrors('volunteer_program_id');

        // 不存在的项目
        $this->actingAs($this->student)
            ->post('/applications', $payload(99999))
            ->assertSessionHasErrors('volunteer_program_id');

        // 停用项目
        $this->actingAs($this->student)
            ->post('/applications', $payload($inactive->id))
            ->assertSessionHasErrors('volunteer_program_id');

        $this->assertDatabaseCount('score_applications', 0);

        // 启用项目正常提交
        $this->actingAs($this->student)
            ->post('/applications', $payload($this->defaultProgram->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('score_applications', [
            'user_id' => $this->student->id,
            'category_id' => $this->volunteer->id,
            'volunteer_program_id' => $this->defaultProgram->id,
            'score' => 0,
            'status' => 'pending',
        ]);
    }

    public function test_each_program_counts_and_awards_bonus_independently(): void
    {
        Storage::fake('local');

        $programA = $this->makeProgram('校园文明引导', 2, 3.0, 10);
        $programB = $this->makeProgram('社区支教', 1, 1.5, 20);
        $service = app(ScoreService::class);

        $first = $this->makeApplication($programA, '文明引导 1');
        $service->approveApplication($first, $this->admin, 99);
        $this->assertSame(0.0, $service->studentSummary($this->student)['add_score']);
        $this->assertSame(0, ScoreRecord::where('source_type', 'volunteer_bonus')->count());

        $second = $this->makeApplication($programA, '文明引导 2');
        $service->approveApplication($second, $this->admin, 99);
        $this->assertSame(3.0, $service->studentSummary($this->student)['add_score']);

        $bonusA = ScoreRecord::where('source_type', 'volunteer_bonus')
            ->where('volunteer_program_id', $programA->id)
            ->firstOrFail();
        $this->assertSame(3.0, $bonusA->score);
        $this->assertStringContainsString('校园文明引导', $bonusA->description);

        // 项目 A 已达上限：不能再提交、不能继续通过待审申请
        $this->actingAs($this->student)
            ->post('/applications', [
                'category_id' => $this->volunteer->id,
                'volunteer_program_id' => $programA->id,
                'activity_name' => '文明引导 3',
                'applied_on' => '2026-10-20',
                'description' => '超出项目上限',
                'evidence' => [UploadedFile::fake()->image('proof.jpg')],
            ])
            ->assertSessionHasErrors('volunteer_program_id');

        $third = $this->makeApplication($programA, '文明引导 3');

        try {
            $service->approveApplication($third, $this->admin, 0);
            $this->fail('项目达到次数上限后不应再通过。');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame('pending', $third->fresh()->status);

        // 项目 B 独立计次并独立加分
        $appB = $this->makeApplication($programB, '社区支教 1');
        $service->approveApplication($appB, $this->admin, 0);

        $this->assertSame(4.5, $service->studentSummary($this->student)['add_score']);
        $this->assertSame(1, ScoreRecord::where('source_type', 'volunteer_bonus')
            ->where('volunteer_program_id', $programB->id)
            ->whereNull('revoked_at')
            ->count());

        // 默认项目不受自定义项目影响
        $this->assertFalse(VolunteerRule::bonusAwarded($this->student->id, $this->semester->id, $this->defaultProgram));
    }

    public function test_cancelling_one_program_approval_only_revokes_that_program_bonus(): void
    {
        $programA = $this->makeProgram('校园文明引导', 2, 3.0, 10);
        $programB = $this->makeProgram('社区支教', 1, 1.5, 20);
        $service = app(ScoreService::class);

        $a1 = $this->makeApplication($programA, 'A1');
        $a2 = $this->makeApplication($programA, 'A2');
        $b1 = $this->makeApplication($programB, 'B1');

        $service->approveApplication($a1, $this->admin, 0);
        $service->approveApplication($a2, $this->admin, 0);
        $service->approveApplication($b1, $this->admin, 0);

        $this->assertSame(4.5, $service->studentSummary($this->student)['add_score']);

        $this->actingAs($this->admin)
            ->put("/admin/applications/{$a1->id}/cancel")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 只撤销 A 项目的奖励，B 项目奖励保留
        $this->assertSame(1.5, $service->studentSummary($this->student)['add_score']);
        $this->assertSame(0, ScoreRecord::where('source_type', 'volunteer_bonus')
            ->where('volunteer_program_id', $programA->id)
            ->whereNull('revoked_at')
            ->count());
        $this->assertSame(1, ScoreRecord::where('source_type', 'volunteer_bonus')
            ->where('volunteer_program_id', $programB->id)
            ->whereNull('revoked_at')
            ->count());

        // 重新通过后 A 项目奖励恢复
        $service->approveApplication($a1->fresh(), $this->admin, 0);
        $this->assertSame(4.5, $service->studentSummary($this->student)['add_score']);
    }

    public function test_program_with_history_cannot_be_deleted_but_unused_program_can(): void
    {
        $used = $this->makeProgram('校园文明引导', 1, 2.0, 10);
        $service = app(ScoreService::class);
        $service->approveApplication($this->makeApplication($used, '文明引导'), $this->admin, 0);

        $this->actingAs($this->admin)
            ->delete("/admin/categories/volunteer-programs/{$used->id}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('volunteer_programs', ['id' => $used->id]);

        // 有申请但尚无奖励记录的项目同样不能删除
        $pendingOnly = $this->makeProgram('待审项目', 1, 2.0, 20);
        $this->makeApplication($pendingOnly, '待审申请');

        $this->actingAs($this->admin)
            ->delete("/admin/categories/volunteer-programs/{$pendingOnly->id}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('volunteer_programs', ['id' => $pendingOnly->id]);

        $unused = $this->makeProgram('未使用项目', 1, 2.0, 30);

        $this->actingAs($this->admin)
            ->delete("/admin/categories/volunteer-programs/{$unused->id}")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('volunteer_programs', ['id' => $unused->id]);
    }

    public function test_review_can_move_application_to_volunteer_with_program_and_then_lock_it(): void
    {
        $addCategory = ScoreCategory::create([
            'name' => '校级活动',
            'type' => 'add',
            'default_score' => 5,
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $programA = $this->makeProgram('校园文明引导', 2, 3.0, 10);
        $programB = $this->makeProgram('社区支教', 1, 1.5, 20);

        $application = ScoreApplication::create([
            'user_id' => $this->student->id,
            'category_id' => $addCategory->id,
            'semester_id' => $this->semester->id,
            'activity_name' => '校级活动',
            'applied_on' => '2026-10-20',
            'description' => '参加校级活动',
            'score' => 5,
            'status' => 'pending',
        ]);

        // 改为志愿服务但不选项目：拦截
        $this->actingAs($this->admin)
            ->put("/admin/applications/{$application->id}/approve", [
                'category_id' => $this->volunteer->id,
                'final_score' => 0,
            ])
            ->assertSessionHasErrors('volunteer_program_id');

        $this->assertSame('pending', $application->fresh()->status);

        // 选择项目后通过：计入该项目并计 0 分
        $this->actingAs($this->admin)
            ->put("/admin/applications/{$application->id}/approve", [
                'category_id' => $this->volunteer->id,
                'volunteer_program_id' => $programA->id,
                'final_score' => 0,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame('approved', $application->status);
        $this->assertSame(0.0, $application->final_score);
        $this->assertSame($programA->id, (int) $application->volunteer_program_id);

        // 已通过的志愿服务申请不能改为其他类别
        $this->actingAs($this->admin)
            ->put("/admin/applications/{$application->id}/update", [
                'category_id' => $addCategory->id,
                'final_score' => 5,
            ])
            ->assertSessionHasErrors('category_id');

        // 已通过的志愿服务申请不能更换项目
        $this->actingAs($this->admin)
            ->put("/admin/applications/{$application->id}/update", [
                'category_id' => $this->volunteer->id,
                'volunteer_program_id' => $programB->id,
                'final_score' => 0,
            ])
            ->assertSessionHasErrors('volunteer_program_id');

        $this->assertSame($programA->id, (int) $application->fresh()->volunteer_program_id);

        // 非志愿申请不可通过“修改已通过申请”直接改成志愿服务
        $approvedAdd = ScoreApplication::create([
            'user_id' => $this->student->id,
            'category_id' => $addCategory->id,
            'semester_id' => $this->semester->id,
            'activity_name' => '已通过的校级活动',
            'applied_on' => '2026-10-20',
            'description' => '已通过',
            'score' => 5,
            'final_score' => 5,
            'status' => 'approved',
        ]);

        $this->actingAs($this->admin)
            ->put("/admin/applications/{$approvedAdd->id}/update", [
                'category_id' => $this->volunteer->id,
                'volunteer_program_id' => $programA->id,
                'final_score' => 0,
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertSame($addCategory->id, (int) $approvedAdd->fresh()->category_id);
    }

    private function makeProgram(string $name, int $requiredCount, float $bonusScore, int $sortOrder = 0): VolunteerProgram
    {
        return VolunteerProgram::create([
            'name' => $name,
            'required_count' => $requiredCount,
            'bonus_score' => $bonusScore,
            'sort_order' => $sortOrder,
            'is_active' => true,
        ]);
    }

    private function makeApplication(VolunteerProgram $program, string $name): ScoreApplication
    {
        return ScoreApplication::create([
            'user_id' => $this->student->id,
            'category_id' => $this->volunteer->id,
            'volunteer_program_id' => $program->id,
            'semester_id' => $this->semester->id,
            'activity_name' => $name,
            'applied_on' => '2026-10-20',
            'description' => $name,
            'score' => 0,
            'status' => 'pending',
        ]);
    }
}
