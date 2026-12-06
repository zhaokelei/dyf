<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\College;
use App\Models\Major;
use App\Models\SchoolClass;
use App\Models\ScoreApplication;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ActivityBatchDeductionAndSortTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private User $otherTeacher;

    private College $college;

    private Major $major;

    private SchoolClass $classA;

    private SchoolClass $classB;

    private User $student1;

    private User $student2;

    private User $outsider;

    private ScoreCategory $schoolCategory;

    private ScoreCategory $collegeCategory;

    private ScoreCategory $deductCategory;

    private ScoreCategory $volunteerCategory;

    private Semester $semester;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin-act', '系统管理员', 'admin');
        $this->college = College::create(['name' => '信息工程学院', 'is_active' => true]);
        $this->major = Major::create([
            'college_id' => $this->college->id,
            'name' => '计算机科学与技术',
            'is_active' => true,
        ]);
        $this->classA = $this->makeClass('计算机2601班', '2026级');
        $this->classB = $this->makeClass('计算机2602班', '2026级');

        $this->teacher = $this->makeUser('T2601', '辅导员甲', 'class_admin');
        $this->otherTeacher = $this->makeUser('T2602', '辅导员乙', 'class_admin');
        DB::table('class_admin_user')->insert([
            ['user_id' => $this->teacher->id, 'class_id' => $this->classA->id],
            ['user_id' => $this->otherTeacher->id, 'class_id' => $this->classB->id],
        ]);

        $this->student1 = $this->makeStudent('2601001', '学生甲', $this->classA);
        $this->student2 = $this->makeStudent('2601002', '学生乙', $this->classA);
        $this->outsider = $this->makeStudent('2602001', '外班学生', $this->classB);

        $this->schoolCategory = ScoreCategory::create(['name' => '校级活动', 'type' => 'add', 'code' => null]);
        $this->collegeCategory = ScoreCategory::create(['name' => '学院级活动', 'type' => 'add', 'code' => null]);
        $this->deductCategory = ScoreCategory::create(['name' => '违纪扣分', 'type' => 'deduct', 'code' => null]);
        $this->volunteerCategory = ScoreCategory::query()->where('code', 'volunteer')->firstOrFail();

        $this->semester = Semester::create([
            'academic_year' => '2026-2027',
            'term' => 1,
            'name' => '2026-2027学年第一学期',
            'is_current' => true,
        ]);
    }

    public function test_class_admin_can_publish_activity_and_category_list_includes_null_code_categories(): void
    {
        $this->actingAs($this->teacher)
            ->get('/admin/activities')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Activities/Index')
                ->has('categories', 2)
                ->where('categories.0.name', '校级活动')
                ->where('categories.1.name', '学院级活动'));

        $this->actingAs($this->teacher)
            ->post('/admin/activities', [
                'title' => '校园志愿日',
                'category_id' => $this->schoolCategory->id,
                'score' => 3,
                'applied_on' => now()->toDateString(),
                'description' => '统一组织',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('activities', [
            'teacher_id' => $this->teacher->id,
            'category_id' => $this->schoolCategory->id,
            'title' => '校园志愿日',
            'score' => 3,
            'status' => 'open',
        ]);
    }

    public function test_activity_cannot_use_volunteer_or_deduct_category(): void
    {
        foreach ([$this->volunteerCategory, $this->deductCategory] as $category) {
            $this->actingAs($this->teacher)
                ->post('/admin/activities', [
                    'title' => '非法活动',
                    'category_id' => $category->id,
                    'score' => 2,
                    'applied_on' => now()->toDateString(),
                ])
                ->assertSessionHasErrors('category_id');
        }

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_student_sees_managed_activity_and_server_locks_submitted_fields(): void
    {
        Storage::fake('local');

        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '辅导员发布活动', 3);

        $this->actingAs($this->student1)
            ->get('/applications/create')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Applications/Create')
                ->has('activities', 1)
                ->where('activities.0.id', $activity->id));

        $this->actingAs($this->outsider)
            ->get('/applications/create')
            ->assertInertia(fn (Assert $page) => $page->has('activities', 0));

        $this->actingAs($this->student1)
            ->post('/applications', [
                'activity_id' => $activity->id,
                'category_id' => $this->collegeCategory->id,
                'activity_name' => '篡改名称',
                'score' => 99,
                'applied_on' => '2020-01-01',
                'description' => '参与活动',
                'evidence' => [UploadedFile::fake()->image('proof.jpg')],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $application = ScoreApplication::query()->latest('id')->first();

        $this->assertSame($activity->id, $application->activity_id);
        $this->assertSame($activity->category_id, $application->category_id);
        $this->assertSame('辅导员发布活动', $application->activity_name);
        $this->assertSame(3.0, $application->score);
        $this->assertSame($activity->applied_on->toDateString(), $application->applied_on->toDateString());
    }

    public function test_activity_application_review_matrix(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '辅导员发布活动', 3);

        $officerA = $this->makeStudent('2601009', '班干部甲', $this->classA);
        DB::table('class_officer_user')->insert([
            'user_id' => $officerA->id, 'class_id' => $this->classA->id, 'title' => '班长', 'granted_by' => $this->teacher->id,
        ]);
        $officerB = $this->makeStudent('2602009', '班干部乙', $this->classB);
        DB::table('class_officer_user')->insert([
            'user_id' => $officerB->id, 'class_id' => $this->classB->id, 'title' => '班长', 'granted_by' => $this->otherTeacher->id,
        ]);
        $collegeAdmin = $this->makeUser('CA2601', '学院管理员', 'college_admin', ['college_id' => $this->college->id]);
        DB::table('college_admin_user')->insert([
            'user_id' => $collegeAdmin->id,
            'college_id' => $this->college->id,
        ]);

        $make = fn (User $student) => $this->makeApplication($student, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => $activity->title,
            'score' => 3,
        ]);

        // 其他辅导员（同班也无效，活动申请只认发布辅导员）→ 403
        $app1 = $make($this->student1);
        $this->actingAs($this->otherTeacher)
            ->put("/admin/applications/{$app1->id}/approve", ['final_score' => 3])
            ->assertForbidden();

        // 其他班班干部 → 403
        $this->actingAs($officerB)
            ->put("/officer/applications/{$app1->id}/approve", ['final_score' => 3])
            ->assertForbidden();

        // 学院管理员可审核
        $this->actingAs($collegeAdmin)
            ->put("/admin/applications/{$app1->id}/approve", ['final_score' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $app1->fresh()->status);

        // 系统管理员可审核
        $app2 = $make($this->student2);
        $this->actingAs($this->admin)
            ->put("/admin/applications/{$app2->id}/approve", ['final_score' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $app2->fresh()->status);

        // 本班班干部可审核
        $student3 = $this->makeStudent('2601003', '学生丙', $this->classA);
        $app3 = $make($student3);
        $this->actingAs($officerA)
            ->put("/officer/applications/{$app3->id}/approve", ['final_score' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $app3->fresh()->status);

        // 发布辅导员可审核
        $student4 = $this->makeStudent('2601004', '学生丁', $this->classA);
        $app4 = $make($student4);
        $this->actingAs($this->teacher)
            ->put("/admin/applications/{$app4->id}/approve", ['final_score' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $app4->fresh()->status);
    }

    public function test_officer_review_page_shows_classmates_activity_applications(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '辅导员发布活动', 3);
        $officerA = $this->makeStudent('2601009', '班干部甲', $this->classA);
        DB::table('class_officer_user')->insert([
            'user_id' => $officerA->id, 'class_id' => $this->classA->id, 'title' => '班长', 'granted_by' => $this->teacher->id,
        ]);
        $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => $activity->title,
            'score' => 3,
        ]);

        $this->actingAs($officerA)
            ->get('/officer/review?status=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('personal.data.0.activity_id', $activity->id)
                ->where('personal.data.0.can_review', true));
    }

    public function test_officer_needs_permission_to_review_ordinary_applications(): void
    {
        $officerA = $this->makeStudent('2601009', '班干部甲', $this->classA);
        DB::table('class_officer_user')->insert([
            'user_id' => $officerA->id, 'class_id' => $this->classA->id, 'title' => '班长',
            'granted_by' => $this->teacher->id, 'can_review_personal' => false,
        ]);
        $app = $this->makeApplication($this->student1, $this->schoolCategory, ['score' => 4]);

        // 默认看不到普通申请，直接审核返回 403
        $this->actingAs($officerA)->get('/officer/review?status=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('personal.total', 0));
        $this->actingAs($officerA)
            ->put("/officer/applications/{$app->id}/approve", ['final_score' => 4])
            ->assertForbidden();

        // 辅导员开启普通申请审核权限
        $this->actingAs($this->teacher)
            ->patch("/admin/organization/class-officers/{$officerA->id}/{$this->classA->id}/review-permission", ['enabled' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('class_officer_user', [
            'user_id' => $officerA->id, 'class_id' => $this->classA->id, 'can_review_personal' => true,
        ]);

        // 开启后可见并可审核
        $this->actingAs($officerA)->get('/officer/review?status=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('personal.data.0.can_review', true));
        $this->actingAs($officerA)
            ->put("/officer/applications/{$app->id}/approve", ['final_score' => 4])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $app->fresh()->status);

        // 关闭后新的普通申请不可审核
        $app2 = $this->makeApplication($this->student2, $this->schoolCategory, ['score' => 4]);
        $this->actingAs($this->teacher)
            ->patch("/admin/organization/class-officers/{$officerA->id}/{$this->classA->id}/review-permission", ['enabled' => false])
            ->assertRedirect();
        $this->actingAs($officerA)
            ->put("/officer/applications/{$app2->id}/approve", ['final_score' => 4])
            ->assertForbidden();
    }

    public function test_officer_can_review_activity_application_without_personal_permission(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '辅导员发布活动', 3);
        $officerA = $this->makeStudent('2601009', '班干部甲', $this->classA);
        DB::table('class_officer_user')->insert([
            'user_id' => $officerA->id, 'class_id' => $this->classA->id, 'title' => '班长',
            'granted_by' => $this->teacher->id, 'can_review_personal' => false,
        ]);

        $activityApp = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => $activity->title,
            'score' => 3,
        ]);
        // 同时存在一条普通申请，应被过滤掉
        $this->makeApplication($this->student2, $this->schoolCategory, ['score' => 4]);

        $this->actingAs($officerA)->get('/officer/review?status=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('personal.total', 1)
                ->where('personal.data.0.activity_id', $activity->id)
                ->where('personal.data.0.can_review', true));

        $this->actingAs($officerA)
            ->put("/officer/applications/{$activityApp->id}/approve", ['final_score' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $activityApp->fresh()->status);
    }

    public function test_class_admin_can_assign_and_revoke_class_officer_in_own_class(): void
    {
        $this->actingAs($this->teacher)
            ->post('/admin/organization/class-officers', [
                'user_id' => $this->student1->id,
                'class_id' => $this->classA->id,
                'title' => '班长',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('class_officer_user', [
            'user_id' => $this->student1->id,
            'class_id' => $this->classA->id,
        ]);

        // 不能为该辅导员管辖外的班级任命
        $this->actingAs($this->teacher)
            ->post('/admin/organization/class-officers', [
                'user_id' => $this->outsider->id,
                'class_id' => $this->classB->id,
                'title' => '班长',
            ])
            ->assertForbidden();

        // 撤销
        $this->actingAs($this->teacher)
            ->delete("/admin/organization/class-officers/{$this->student1->id}/{$this->classA->id}")
            ->assertRedirect();
        $this->assertDatabaseMissing('class_officer_user', [
            'user_id' => $this->student1->id,
            'class_id' => $this->classA->id,
        ]);
    }

    public function test_review_can_change_category_and_name_and_syncs_score_record(): void
    {
        $application = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_name' => '校级征文比赛',
            'score' => 4,
        ]);

        $this->actingAs($this->teacher)
            ->put("/admin/applications/{$application->id}/approve", [
                'final_score' => 5,
                'category_id' => $this->collegeCategory->id,
                'activity_name' => '院级征文比赛',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame($this->collegeCategory->id, $application->category_id);
        $this->assertSame('院级征文比赛', $application->activity_name);
        $this->assertSame(5.0, $application->final_score);

        $this->assertDatabaseHas('score_records', [
            'user_id' => $this->student1->id,
            'category_id' => $this->collegeCategory->id,
            'description' => '院级征文比赛',
            'score' => 5,
        ]);

        $audit = AuditLog::query()->where('action', 'approve_application')->latest('id')->first();
        $this->assertSame($this->schoolCategory->id, $audit->meta['old_category_id']);
        $this->assertSame($this->collegeCategory->id, $audit->meta['new_category_id']);
        $this->assertSame('校级征文比赛', $audit->meta['old_activity_name']);
        $this->assertSame('院级征文比赛', $audit->meta['new_activity_name']);
    }

    public function test_batch_deduction_creates_records_for_multiple_students(): void
    {
        $this->actingAs($this->teacher)
            ->post('/admin/deductions', [
                'student_ids' => [$this->student1->id, $this->student2->id],
                'category_id' => $this->deductCategory->id,
                'score' => 1.5,
                'applied_on' => now()->toDateString(),
                'description' => '迟到',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ScoreRecord::query()->count());
        $this->assertDatabaseHas('score_records', ['user_id' => $this->student1->id, 'score' => -1.5]);
        $this->assertDatabaseHas('score_records', ['user_id' => $this->student2->id, 'score' => -1.5]);
        $this->assertSame(2, AuditLog::query()->where('action', 'create_deduction')->count());
    }

    public function test_batch_deduction_rejects_out_of_scope_student(): void
    {
        $this->actingAs($this->teacher)
            ->post('/admin/deductions', [
                'student_ids' => [$this->student1->id, $this->outsider->id],
                'category_id' => $this->deductCategory->id,
                'score' => 1,
                'applied_on' => now()->toDateString(),
                'description' => '迟到',
            ])
            ->assertSessionHasErrors('student_ids');

        $this->assertSame(0, ScoreRecord::query()->count());
    }

    public function test_officer_batch_deduction_cannot_deduct_self(): void
    {
        DB::table('class_officer_user')->insert([
            'user_id' => $this->student1->id,
            'class_id' => $this->classA->id,
            'title' => '班长',
        ]);

        $this->actingAs($this->student1)
            ->post('/officer/deductions', [
                'student_ids' => [$this->student1->id, $this->student2->id],
                'category_id' => $this->deductCategory->id,
                'score' => 1,
                'applied_on' => now()->toDateString(),
                'description' => '迟到',
            ])
            ->assertSessionHasErrors('student_ids');

        $this->assertSame(0, ScoreRecord::query()->count());

        $this->actingAs($this->student1)
            ->post('/officer/deductions', [
                'student_ids' => [$this->student2->id],
                'category_id' => $this->deductCategory->id,
                'score' => 1,
                'applied_on' => now()->toDateString(),
                'description' => '迟到',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('score_records', ['user_id' => $this->student2->id, 'score' => -1]);
    }

    public function test_review_personal_list_sorts_by_activity_date(): void
    {
        $this->makeApplication($this->student1, $this->schoolCategory, ['applied_on' => '2026-10-01']);
        $this->makeApplication($this->student1, $this->schoolCategory, ['applied_on' => '2026-11-01']);
        $this->makeApplication($this->student2, $this->schoolCategory, ['applied_on' => '2026-10-15']);

        $dates = fn ($rows) => collect($rows)
            ->pluck('applied_on')
            ->map(fn ($value) => \Illuminate\Support\Carbon::parse($value)
                ->timezone(config('app.timezone'))
                ->toDateString())
            ->values()
            ->all();

        $this->actingAs($this->admin)
            ->get('/admin/review?tab=personal&status=all&sort=asc')
            ->assertInertia(fn (Assert $page) => $page
                ->has('personal.data', 3)
                ->where('personal.data', fn ($rows) => $dates($rows) === ['2026-10-01', '2026-10-15', '2026-11-01']));

        $this->actingAs($this->admin)
            ->get('/admin/review?tab=personal&status=all&sort=desc')
            ->assertInertia(fn (Assert $page) => $page
                ->has('personal.data', 3)
                ->where('personal.data', fn ($rows) => $dates($rows) === ['2026-11-01', '2026-10-15', '2026-10-01']));
    }

    public function test_class_admin_can_rename_activity_and_syncs_applications_and_records(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '旧活动名称', 3);
        $application = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => '旧活动名称',
            'score' => 3,
            'status' => 'approved',
        ]);
        ScoreRecord::create([
            'user_id' => $this->student1->id,
            'category_id' => $this->schoolCategory->id,
            'semester_id' => $this->semester->id,
            'score' => 3,
            'applied_on' => now()->toDateString(),
            'source_type' => 'personal',
            'source_id' => $application->id,
            'description' => '旧活动名称',
            'created_by' => $this->teacher->id,
        ]);

        // 其他辅导员不能改名
        $this->actingAs($this->otherTeacher)
            ->put("/admin/activities/{$activity->id}", ['title' => '被篡改'])
            ->assertForbidden();

        $this->actingAs($this->teacher)
            ->put("/admin/activities/{$activity->id}", ['title' => '新活动名称'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('新活动名称', $activity->fresh()->title);
        $this->assertSame('新活动名称', $application->fresh()->activity_name);
        $this->assertDatabaseHas('score_records', [
            'source_type' => 'personal',
            'source_id' => $application->id,
            'description' => '新活动名称',
        ]);
    }

    public function test_class_admin_can_delete_activity_and_applications_are_kept(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '待删除活动', 3);
        $application = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => '待删除活动',
            'score' => 3,
        ]);

        $this->actingAs($this->otherTeacher)
            ->delete("/admin/activities/{$activity->id}")
            ->assertForbidden();

        $this->actingAs($this->teacher)
            ->delete("/admin/activities/{$activity->id}")
            ->assertRedirect(route('activities.index'));

        $this->assertDatabaseMissing('activities', ['id' => $activity->id]);
        $application->refresh();
        $this->assertNull($application->activity_id);
        $this->assertSame('待删除活动', $application->activity_name);
    }

    public function test_activity_detail_page_lists_applicants(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '详情活动', 3);
        $application = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => '详情活动',
            'score' => 3,
        ]);

        $this->actingAs($this->teacher)
            ->get("/admin/activities/{$activity->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Activities/Show')
                ->where('activity.id', $activity->id)
                ->where('statusCounts.total', 1)
                ->where('applications.data.0.id', $application->id)
                ->where('applications.data.0.user_id', $this->student1->id));

        $this->actingAs($this->otherTeacher)
            ->get("/admin/activities/{$activity->id}")
            ->assertForbidden();
    }

    public function test_review_list_can_filter_by_activity_and_ignores_out_of_scope_activity(): void
    {
        $activity = $this->makeActivity($this->teacher, $this->schoolCategory, '筛选活动', 3);
        $matched = $this->makeApplication($this->student1, $this->schoolCategory, [
            'activity_id' => $activity->id,
            'activity_name' => '筛选活动',
            'score' => 3,
        ]);
        $this->makeApplication($this->student2, $this->schoolCategory, ['score' => 4]);

        $this->actingAs($this->teacher)
            ->get("/admin/review?status=all&activity_id={$activity->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.activity_id', $activity->id)
                ->where('personal.total', 1)
                ->where('personal.data.0.id', $matched->id));

        // 其他辅导员：该活动不在其可筛选范围，参数被忽略
        $this->actingAs($this->otherTeacher)
            ->get("/admin/review?status=all&activity_id={$activity->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.activity_id', null));
    }

    private function makeActivity(User $teacher, ScoreCategory $category, string $title, float $score): Activity
    {
        return Activity::create([
            'teacher_id' => $teacher->id,
            'category_id' => $category->id,
            'semester_id' => $this->semester->id,
            'title' => $title,
            'score' => $score,
            'applied_on' => now()->toDateString(),
            'status' => 'open',
        ]);
    }

    private function makeApplication(User $student, ScoreCategory $category, array $attributes = []): ScoreApplication
    {
        return ScoreApplication::create(array_merge([
            'user_id' => $student->id,
            'category_id' => $category->id,
            'semester_id' => $this->semester->id,
            'activity_name' => '测试活动',
            'applied_on' => now()->toDateString(),
            'description' => '测试申请',
            'score' => 4,
            'status' => 'pending',
        ], $attributes));
    }

    private function makeClass(string $name, string $grade): SchoolClass
    {
        return SchoolClass::create([
            'college_id' => $this->college->id,
            'major_id' => $this->major->id,
            'name' => $name,
            'grade' => $grade,
            'is_active' => true,
        ]);
    }

    private function makeUser(string $username, string $name, string $role, array $attributes = []): User
    {
        return User::create(array_merge([
            'username' => $username,
            'name' => $name,
            'password' => 'secret123',
            'role' => $role,
            'is_active' => true,
        ], $attributes));
    }

    private function makeStudent(string $studentId, string $name, SchoolClass $class): User
    {
        return $this->makeUser($studentId, $name, 'student', [
            'student_id' => $studentId,
            'college_id' => $this->college->id,
            'college' => $this->college->name,
            'major_id' => $this->major->id,
            'class_id' => $class->id,
            'class_name' => $class->name,
            'grade' => $class->grade,
        ]);
    }
}
