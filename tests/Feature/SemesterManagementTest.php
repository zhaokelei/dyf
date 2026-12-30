<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ScoreCategory;
use App\Models\Semester;
use App\Models\User;
use App\Support\SemesterStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SemesterManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $counselor;

    private User $student;

    private Semester $first;

    private Semester $second;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-30 10:00:00');

        $this->admin = User::create([
            'username' => 'admin-sem',
            'name' => '学期管理员',
            'password' => 'secret123',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->counselor = User::create([
            'username' => 'counselor-sem',
            'name' => '辅导员',
            'password' => 'secret123',
            'role' => 'class_admin',
            'is_active' => true,
        ]);

        $this->student = User::create([
            'username' => '5101',
            'name' => '学期测试学生',
            'password' => 'secret123',
            'role' => 'student',
            'student_id' => '5101',
            'is_active' => true,
        ]);

        $this->first = Semester::create([
            'academic_year' => '2026-2027',
            'term' => 1,
            'name' => '2026-2027学年第一学期',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_current' => false,
        ]);

        $this->second = Semester::create([
            'academic_year' => '2026-2027',
            'term' => 2,
            'name' => '2026-2027学年第二学期',
            'start_date' => '2027-02-20',
            'end_date' => '2027-07-01',
            'is_current' => true,
        ]);

        app(SemesterStore::class)->forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_can_update_semester_info_and_dates(): void
    {
        $this->actingAs($this->admin)
            ->put("/admin/semesters/{$this->first->id}", [
                'academic_year' => '2026-2027',
                'term' => 1,
                'name' => '2026-2027学年第一学期（秋季）',
                'start_date' => '2026-09-07',
                'end_date' => '2027-01-20',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->first->refresh();
        $this->assertSame('2026-2027学年第一学期（秋季）', $this->first->name);
        $this->assertSame('2026-09-07', $this->first->start_date?->format('Y-m-d'));
        $this->assertSame('2027-01-20', $this->first->end_date?->format('Y-m-d'));

        $this->assertTrue(AuditLog::where('action', 'update_semester')->exists());

        $cached = app(SemesterStore::class)->all()->firstWhere('id', $this->first->id);
        $this->assertSame('2026-2027学年第一学期（秋季）', $cached->name);

        // 修改当前学期的日期同样允许，is_current 保持不变
        $this->actingAs($this->admin)
            ->put("/admin/semesters/{$this->second->id}", [
                'academic_year' => '2026-2027',
                'term' => 2,
                'name' => '',
                'start_date' => '2027-02-25',
                'end_date' => '2027-07-05',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->second->refresh();
        $this->assertSame('2026-2027学年第二学期', $this->second->name);
        $this->assertSame('2027-02-25', $this->second->start_date?->format('Y-m-d'));
        $this->assertTrue($this->second->is_current);
    }

    public function test_update_semester_validation_and_permissions(): void
    {
        // 结束日期早于开始日期
        $this->actingAs($this->admin)
            ->put("/admin/semesters/{$this->first->id}", [
                'academic_year' => '2026-2027',
                'term' => 1,
                'name' => '',
                'start_date' => '2026-09-01',
                'end_date' => '2026-08-01',
            ])
            ->assertSessionHasErrors('end_date');

        // 学年 + 学期与其它学期重复
        $this->actingAs($this->admin)
            ->put("/admin/semesters/{$this->first->id}", [
                'academic_year' => '2026-2027',
                'term' => 2,
                'name' => '',
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-15',
            ])
            ->assertSessionHasErrors('term');

        // 学期名称与其它学期重复
        $this->actingAs($this->admin)
            ->put("/admin/semesters/{$this->first->id}", [
                'academic_year' => '2026-2027',
                'term' => 1,
                'name' => '2026-2027学年第二学期',
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-15',
            ])
            ->assertSessionHasErrors('name');

        $this->actingAs($this->counselor)
            ->put("/admin/semesters/{$this->first->id}", [
                'academic_year' => '2026-2027',
                'term' => 1,
                'name' => '越权修改',
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-15',
            ])
            ->assertForbidden();

        $this->assertSame('2026-2027学年第一学期', $this->first->fresh()->name);
    }

    public function test_store_supports_separate_dates_for_both_terms(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/semesters', [
                'academic_year' => '2027-2028',
                'term' => 1,
                'create_both' => true,
                'start_date' => '2027-09-01',
                'end_date' => '2028-01-10',
                'second_start_date' => '2028-02-20',
                'second_end_date' => '2028-07-01',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $term1 = Semester::where('academic_year', '2027-2028')->where('term', 1)->firstOrFail();
        $term2 = Semester::where('academic_year', '2027-2028')->where('term', 2)->firstOrFail();
        $this->assertSame('2027-09-01', $term1->start_date?->format('Y-m-d'));
        $this->assertSame('2028-01-10', $term1->end_date?->format('Y-m-d'));
        $this->assertSame('2028-02-20', $term2->start_date?->format('Y-m-d'));
        $this->assertSame('2028-07-01', $term2->end_date?->format('Y-m-d'));

        // 第二学期日期顺序错误
        $this->actingAs($this->admin)
            ->post('/admin/semesters', [
                'academic_year' => '2028-2029',
                'term' => 1,
                'create_both' => true,
                'start_date' => '2028-09-01',
                'end_date' => '2029-01-10',
                'second_start_date' => '2029-07-01',
                'second_end_date' => '2029-02-20',
            ])
            ->assertSessionHasErrors('second_end_date');

        // 仅创建第二学期并设置日期
        $this->actingAs($this->admin)
            ->post('/admin/semesters', [
                'academic_year' => '2028-2029',
                'term' => 2,
                'create_both' => false,
                'start_date' => '2029-02-20',
                'end_date' => '2029-07-01',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $onlySecond = Semester::where('academic_year', '2028-2029')->where('term', 2)->firstOrFail();
        $this->assertSame('2029-02-20', $onlySecond->start_date?->format('Y-m-d'));
        $this->assertSame('2029-07-01', $onlySecond->end_date?->format('Y-m-d'));
        $this->assertFalse((bool) $onlySecond->is_current);
    }

    public function test_semester_status_is_exposed_on_index(): void
    {
        $ended = Semester::create([
            'academic_year' => '2025-2026',
            'term' => 2,
            'name' => '2025-2026学年第二学期',
            'start_date' => '2026-02-20',
            'end_date' => '2026-07-01',
            'is_current' => false,
        ]);
        $upcoming = Semester::create([
            'academic_year' => '2027-2028',
            'term' => 1,
            'name' => '2027-2028学年第一学期',
            'start_date' => '2027-09-01',
            'end_date' => '2028-01-15',
            'is_current' => false,
        ]);
        $unscheduled = Semester::create([
            'academic_year' => '2028-2029',
            'term' => 1,
            'name' => '2028-2029学年第一学期',
            'start_date' => null,
            'end_date' => null,
            'is_current' => false,
        ]);

        $this->assertSame('current', $this->second->status());
        $this->assertSame('当前学期', $this->second->statusLabel());
        $this->assertSame('in_progress', $this->first->status());
        $this->assertSame('进行中', $this->first->statusLabel());
        $this->assertSame('ended', $ended->status());
        $this->assertSame('已结束', $ended->statusLabel());
        $this->assertSame('upcoming', $upcoming->status());
        $this->assertSame('未开始', $upcoming->statusLabel());
        $this->assertSame('unscheduled', $unscheduled->status());
        $this->assertSame('未设置日期', $unscheduled->statusLabel());

        $this->actingAs($this->admin)
            ->get('/admin/semesters')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Semesters/Index')
                ->has('semesters', 5)
                ->where('semesters.3.status', 'current')
                ->where('semesters.3.status_label', '当前学期')
                ->where('semesters.2.status', 'in_progress')
                ->where('semesters.1.status', 'upcoming')
                ->where('semesters.4.status', 'ended')
                ->where('semesters.0.status', 'unscheduled'));
    }

    public function test_viewing_semester_switch_affects_data_pages_but_not_new_applications(): void
    {
        // 当前学期为第二学期，切换到第一学期查看
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => $this->first->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($this->first->id, app(SemesterStore::class)->viewing()->id);

        // 工作台依赖 MySQL 的 DATE_FORMAT，仅在 MySQL 测试库下验证
        if ($this->usingMysql()) {
            $this->actingAs($this->admin)
                ->get('/dashboard')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('viewingSemester.id', $this->first->id)
                    ->where('viewingSemester.is_current', false)
                    ->where('currentSemester.id', $this->first->id));
        }

        $this->actingAs($this->admin)
            ->get('/admin/review')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', $this->first->id));

        $this->actingAs($this->admin)
            ->get('/admin/review?semester_id=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', 'all'));

        $this->actingAs($this->admin)
            ->get('/admin/records')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', $this->first->id));

        // 学生页面默认跟随查看学期
        $this->actingAs($this->student)
            ->get('/my-scores')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('period.semester_ids', [$this->first->id]));

        // 新提交的申请仍计入当前学期（第二学期）
        Storage::fake('local');
        $category = ScoreCategory::create([
            'name' => '校级活动',
            'type' => 'add',
            'default_score' => 3,
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($this->student)
            ->post('/applications', [
                'category_id' => $category->id,
                'activity_name' => '查看历史学期时提交的申请',
                'applied_on' => '2026-12-20',
                'score' => 3,
                'description' => '应记入当前学期',
                'evidence' => [UploadedFile::fake()->image('proof.jpg')],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('score_applications', [
            'user_id' => $this->student->id,
            'activity_name' => '查看历史学期时提交的申请',
            'semester_id' => $this->second->id,
        ]);

        // 回到当前学期
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => null])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($this->second->id, app(SemesterStore::class)->viewing()->id);

        if ($this->usingMysql()) {
            $this->actingAs($this->admin)
                ->get('/dashboard')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('viewingSemester.id', $this->second->id)
                    ->where('viewingSemester.is_current', true)
                    ->where('currentSemester.id', $this->second->id));
        }

        $this->actingAs($this->admin)
            ->get('/admin/review')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', $this->second->id));
    }

    public function test_viewing_semester_rejects_unknown_semester(): void
    {
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => 99999])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame($this->second->id, app(SemesterStore::class)->viewing()->id);

        $this->actingAs($this->admin)
            ->get('/admin/review')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('viewingSemester.id', $this->second->id)
                ->where('filters.semester_id', $this->second->id));
    }

    public function test_review_counts_follow_viewing_semester(): void
    {
        $category = ScoreCategory::where('code', 'volunteer')->firstOrFail();

        $make = function (Semester $semester, string $status, int $count) use ($category): void {
            for ($i = 0; $i < $count; $i++) {
                \App\Models\ScoreApplication::create([
                    'user_id' => $this->student->id,
                    'category_id' => $category->id,
                    'semester_id' => $semester->id,
                    'activity_name' => "{$semester->term}-{$status}-{$i}",
                    'applied_on' => '2026-10-20',
                    'description' => '计数测试',
                    'score' => 0,
                    'final_score' => $status === 'pending' ? null : 0,
                    'status' => $status,
                ]);
            }
        };

        // 第一学期：待审 2、通过 3、驳回 4
        $make($this->first, 'pending', 2);
        $make($this->first, 'approved', 3);
        $make($this->first, 'rejected', 4);

        // 第二学期：待审 1、通过 1、驳回 1
        $make($this->second, 'pending', 1);
        $make($this->second, 'approved', 1);
        $make($this->second, 'rejected', 1);

        // 查看第二学期：统计卡与标签计数只统计第二学期
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => $this->second->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->get('/admin/review')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', $this->second->id)
                ->where('counts.personal_pending', 1)
                ->where('counts.approved', 1)
                ->where('counts.rejected', 1)
                ->where('personal.total', 1));

        // 查看第一学期
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => $this->first->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->get('/admin/review')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', $this->first->id)
                ->where('counts.personal_pending', 2)
                ->where('counts.approved', 3)
                ->where('counts.rejected', 4)
                ->where('personal.total', 2));

        // 筛选“全部学期”：统计恢复为全学期合计
        $this->actingAs($this->admin)
            ->get('/admin/review?semester_id=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.semester_id', 'all')
                ->where('counts.personal_pending', 3)
                ->where('counts.approved', 4)
                ->where('counts.rejected', 5)
                ->where('personal.total', 3));
    }

    public function test_overview_stats_are_scoped_to_semester(): void
    {
        $category = ScoreCategory::where('code', 'volunteer')->firstOrFail();

        foreach ([[$this->first, 'pending', 2], [$this->second, 'pending', 1], [$this->first, 'approved', 3], [$this->second, 'approved', 1]] as [$semester, $status, $count]) {
            for ($i = 0; $i < $count; $i++) {
                \App\Models\ScoreApplication::create([
                    'user_id' => $this->student->id,
                    'category_id' => $category->id,
                    'semester_id' => $semester->id,
                    'activity_name' => "overview-{$semester->term}-{$status}-{$i}",
                    'applied_on' => '2026-10-20',
                    'description' => '统计测试',
                    'score' => 0,
                    'status' => $status,
                ]);
            }
        }

        foreach ([$this->first, $this->second] as $semester) {
            $record = \App\Models\ScoreRecord::create([
                'user_id' => $this->student->id,
                'category_id' => $category->id,
                'semester_id' => $semester->id,
                'score' => -2,
                'applied_on' => '2026-10-20',
                'source_type' => 'manual',
                'description' => '申诉测试扣分',
                'created_by' => $this->admin->id,
            ]);
            \App\Models\Appeal::create([
                'score_record_id' => $record->id,
                'user_id' => $this->student->id,
                'reason' => '申诉',
                'status' => 'pending',
            ]);
        }

        $service = app(\App\Services\ScoreService::class);

        $first = $service->overview([$this->first->id]);
        $this->assertSame(2, $first['pending_applications']);
        $this->assertSame(3, $first['approved_applications']);
        $this->assertSame(1, $first['pending_appeals']);

        $second = $service->overview([$this->second->id]);
        $this->assertSame(1, $second['pending_applications']);
        $this->assertSame(1, $second['approved_applications']);
        $this->assertSame(1, $second['pending_appeals']);
    }

    public function test_dashboard_and_statistics_follow_viewing_semester(): void
    {
        if (! $this->usingMysql()) {
            $this->markTestSkipped('工作台与数据统计使用 MySQL 的 DATE_FORMAT 查询，仅在 MySQL 测试库验证。');
        }

        $category = ScoreCategory::where('code', 'volunteer')->firstOrFail();

        foreach ([[$this->first, 'pending', 2], [$this->second, 'pending', 1]] as [$semester, $status, $count]) {
            for ($i = 0; $i < $count; $i++) {
                \App\Models\ScoreApplication::create([
                    'user_id' => $this->student->id,
                    'category_id' => $category->id,
                    'semester_id' => $semester->id,
                    'activity_name' => "dash-{$semester->term}-{$i}",
                    'applied_on' => '2026-10-20',
                    'description' => '工作台测试',
                    'score' => 0,
                    'status' => $status,
                ]);
            }
        }

        foreach ([[$this->first, 5], [$this->second, 3]] as [$semester, $score]) {
            $record = \App\Models\ScoreRecord::create([
                'user_id' => $this->student->id,
                'category_id' => $category->id,
                'semester_id' => $semester->id,
                'score' => $score,
                'applied_on' => '2026-10-20',
                'source_type' => 'manual',
                'description' => '加分',
                'created_by' => $this->admin->id,
            ]);
            $deduct = \App\Models\ScoreRecord::create([
                'user_id' => $this->student->id,
                'category_id' => $category->id,
                'semester_id' => $semester->id,
                'score' => -1,
                'applied_on' => '2026-10-20',
                'source_type' => 'manual',
                'description' => '扣分',
                'created_by' => $this->admin->id,
            ]);
            \App\Models\Appeal::create([
                'score_record_id' => $deduct->id,
                'user_id' => $this->student->id,
                'reason' => '申诉',
                'status' => 'pending',
            ]);
        }

        // 查看第二学期
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => $this->second->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentSemester.id', $this->second->id)
                ->where('overview.pending_applications', 1)
                ->where('overview.pending_appeals', 1)
                ->where('overview.approved_applications', 0)
                ->has('pendingApplications', 1)
                ->has('pendingGroups', 0)
                ->has('pendingAppeals', 1));

        $this->actingAs($this->admin)
            ->get('/admin/statistics')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('period.semester_ids', [$this->second->id])
                ->where('overview.pending_applications', 1)
                ->where('overview.pending_appeals', 1)
                ->where('overview.approved_applications', 0));

        // 查看第一学期
        $this->actingAs($this->admin)
            ->post('/semester-viewing', ['semester_id' => $this->first->id])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentSemester.id', $this->first->id)
                ->where('overview.pending_applications', 2)
                ->where('overview.pending_appeals', 1)
                ->has('pendingApplications', 2)
                ->has('pendingAppeals', 1));
    }

    private function usingMysql(): bool
    {
        return \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'mysql';
    }
}
