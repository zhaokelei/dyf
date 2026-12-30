<?php

namespace App\Http\Controllers;

use App\Models\Semester;
use App\Models\Activity;
use App\Models\Appeal;
use App\Models\GroupApplication;
use App\Models\SchoolClass;
use App\Models\ScoreApplication;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\User;
use App\Models\VolunteerProgram;
use App\Services\ExportService;
use App\Services\LeaderboardExportService;
use App\Services\ScoreService;
use App\Support\AccessScope;
use App\Support\PageSize;
use App\Support\SemesterStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReviewController extends Controller
{
    public function __construct(
        private readonly ScoreService $scores,
        private readonly ExportService $exports,
        private readonly LeaderboardExportService $exportData,
        private readonly AccessScope $access
    ) {
    }

    public function index(Request $request): Response
    {
        $status = $request->input('status', 'pending');
        $semesterId = app(SemesterStore::class)->resolveFilter($request);
        $categoryId = $request->input('category_id');
        $search = $request->input('search');
        $sort = $request->input('sort') === 'asc' ? 'asc' : 'desc';
        $page = PageSize::resolve($request, 10);

        $user = $request->user();
        $officerMode = $this->isOfficerMode($request);
        if ($officerMode) {
            abort_unless($this->access->isClassOfficer($user), 403, '你尚未被任命为班干部。');
        }

        $classOptions = $this->filterClassOptions($user, $officerMode);
        $classId = $request->integer('class_id') ?: null;

        if ($classId !== null && ! $classOptions->contains('id', $classId)) {
            $classId = null;
        }

        $activityOptions = $officerMode ? collect() : $this->filterActivityOptions($user);
        $activityId = $request->integer('activity_id') ?: null;

        if ($activityId !== null && ! $activityOptions->contains('id', $activityId)) {
            $activityId = null;
        }

        $personalQuery = ScoreApplication::query();
        $this->scopeReviewableApplications($personalQuery, $user, $officerMode);

        $personal = $personalQuery
            ->with(['user:id,name,student_id,class_id,class_name,college,grade,role', 'category:id,name,code,type', 'volunteerProgram:id,name,required_count,bonus_score', 'activity:id,teacher_id,title', 'semester:id,name', 'reviewer:id,name', 'evidences:id,score_application_id,name,sort_order'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($activityId, fn ($q) => $q->where('activity_id', $activityId))
            ->when($classId, fn ($q) => $q->whereHas('user', fn ($sub) => $sub->where('class_id', $classId)))
            ->when($search, function ($q, $value) {
                $q->whereHas('user', function ($sub) use ($value) {
                    $sub->where('name', 'like', "%{$value}%")
                        ->orWhere('student_id', 'like', "%{$value}%");
                });
            })
            ->orderByRaw("COALESCE(applied_on, DATE(created_at)) {$sort}")
            ->orderBy('id', $sort)
            ->paginate($page['limit'], ['*'], 'personal_page')
            ->withQueryString();

        $personal->getCollection()->transform(function (ScoreApplication $item) use ($user, $officerMode) {
            $item->setAttribute('can_review', $this->canReviewApplicationFor($user, $item, $officerMode));

            return $item;
        });

        $groupQuery = GroupApplication::query();
        $officerMode
            ? $this->access->scopeOfficerGroups($groupQuery, $user)
            : $this->access->scopeGroupApplications($groupQuery, $user);

        $groups = $groupQuery
            ->with([
                'teacher:id,name,employee_id',
                'initiator:id,name,student_id,class_name',
                'category:id,name,type',
                'semester:id,name',
                'reviewer:id,name',
            ])
            ->withCount('members')
            ->withMin('members as score_min', DB::raw('coalesce(final_score, score)'))
            ->withMax('members as score_max', DB::raw('coalesce(final_score, score)'))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($classId, fn ($q) => $q->whereHas('members.student', fn ($sub) => $sub->where('class_id', $classId)))
            ->when($search, function ($q, $value) {
                $q->where(function ($sub) use ($value) {
                    $sub->where('title', 'like', "%{$value}%")
                        ->orWhereHas('teacher', fn ($t) => $t->where('name', 'like', "%{$value}%"))
                        ->orWhereHas('initiator', fn ($t) => $t->where('name', 'like', "%{$value}%"));
                });
            })
            ->orderByRaw("COALESCE(applied_on, DATE(created_at)) {$sort}")
            ->orderBy('id', $sort)
            ->paginate($page['limit'], ['*'], 'group_page')
            ->withQueryString();

        $manualStatus = (string) $request->input('manual_status', 'all');
        $manualStatus = in_array($manualStatus, ['all', 'active', 'revoked'], true) ? $manualStatus : 'all';

        $manualQuery = ScoreRecord::query()->where('source_type', 'manual');
        $officerMode
            ? $this->access->scopeOfficerScoreRecords($manualQuery, $user)
            : $this->access->scopeScoreRecords($manualQuery, $user);

        $manual = $manualQuery
            ->with([
                'user:id,name,student_id,class_name,college,grade',
                'category:id,name,type',
                'semester:id,name',
                'creator:id,name',
                'revoker:id,name',
            ])
            ->when($manualStatus === 'active', fn ($q) => $q->whereNull('revoked_at'))
            ->when($manualStatus === 'revoked', fn ($q) => $q->whereNotNull('revoked_at'))
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($classId, fn ($q) => $q->whereHas('user', fn ($sub) => $sub->where('class_id', $classId)))
            ->when($search, function ($q, $value) {
                $q->whereHas('user', function ($sub) use ($value) {
                    $sub->where('name', 'like', "%{$value}%")
                        ->orWhere('student_id', 'like', "%{$value}%");
                });
            })
            ->orderBy('applied_on', $sort)
            ->orderBy('id', $sort)
            ->paginate($page['limit'], ['*'], 'manual_page')
            ->withQueryString();

        return Inertia::render('Review/Index', [
            'officerMode' => $officerMode,
            'officerClasses' => $officerMode ? $this->officerClassNames($user) : [],
            'personal' => $personal,
            'groups' => $groups,
            'manual' => $manual,
            'perPage' => $page['per_page'],
            'semesters' => Semester::orderByDesc('academic_year')->orderBy('term')->get(['id', 'name', 'is_current']),
            'categories' => ScoreCategory::orderBy('sort_order')->get(['id', 'name', 'code', 'type']),
            'volunteerPrograms' => VolunteerProgram::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'required_count', 'bonus_score']),
            'classes' => $classOptions,
            'activities' => $activityOptions,
            'counts' => [
                ...$this->counts($user, $officerMode, $semesterId),
                'manual_total' => $manual->total(),
            ],
            'leaderboard' => $this->reviewerLeaderboard($request, $user, $officerMode),
            'deduction' => $this->deductionOptions($user, $officerMode),
            'canModifyApproved' => $officerMode
                ? $this->access->isClassOfficer($user)
                : $user->isManager(),
            'canDeletePersonal' => $officerMode
                ? $this->access->isClassOfficer($user)
                : $user->isManager(),
            'canDeleteGroups' => ! $officerMode && $user->isManager(),
            'canManageManual' => $user->isAdmin(),
            'filters' => [
                'status' => $status,
                'semester_id' => $semesterId ?? 'all',
                'category_id' => $categoryId,
                'activity_id' => $activityId,
                'class_id' => $classId,
                'search' => $search,
                'sort' => $sort,
                'manual_status' => $manualStatus,
                'board_class_id' => $request->integer('board_class_id') ?: null,
            ],
        ]);
    }

    public function studentRecords(Request $request, User $student): JsonResponse
    {
        abort_unless($student->role === 'student', 404);

        $user = $request->user();

        if ($this->isOfficerMode($request)) {
            $allowed = (int) $student->id === (int) $user->id
                || in_array((int) $student->id, $this->access->officerStudentIds($user), true);
            abort_unless($allowed, 403);
        } else {
            abort_unless($this->access->canAccessStudent($user, $student), 403);
        }

        return response()->json([
            'student' => $student->only(['id', 'name', 'student_id', 'class_name', 'college', 'grade']),
            'summary' => $this->scores->studentSummary($student),
        ]);
    }

    private function isOfficerMode(Request $request): bool
    {
        return $request->routeIs('officer.*');
    }

    private function filterClassOptions(User $user, bool $officerMode): \Illuminate\Support\Collection
    {
        $query = SchoolClass::query()->orderBy('grade')->orderBy('name');

        if ($officerMode) {
            $query->whereIn('id', $this->access->officerClassIds($user));
        } elseif (! $user->isAdmin()) {
            $query->whereIn('id', $this->access->classIds($user) ?? []);
        }

        return $query->get(['id', 'name', 'grade']);
    }

    private function filterActivityOptions(User $user): \Illuminate\Support\Collection
    {
        $query = Activity::query()->orderByDesc('id')->limit(300);

        if ($user->isAdmin()) {
            return $query->get(['id', 'title']);
        }

        if ($user->isCollegeAdmin()) {
            $collegeIds = $this->access->collegeIds($user) ?? [];

            return $query
                ->whereHas('teacher', fn ($q) => $q->whereIn('college_id', $collegeIds))
                ->get(['id', 'title']);
        }

        if ($user->isClassAdmin()) {
            return $query->where('teacher_id', $user->id)->get(['id', 'title']);
        }

        return collect();
    }

    private function officerClassNames($user): array
    {
        $ids = $this->access->officerClassIds($user);

        return $ids === [] ? [] : SchoolClass::whereIn('id', $ids)->orderBy('name')->pluck('name')->all();
    }

    private function reviewerLeaderboard(Request $request, User $user, bool $officerMode): array
    {
        if (! $officerMode && ! $user->isClassAdmin()) {
            return ['available' => false];
        }

        $classIds = $officerMode
            ? $this->access->officerClassIds($user)
            : ($this->access->classIds($user) ?? []);
        $classIds = array_values(array_unique(array_map('intval', $classIds)));

        if ($classIds === []) {
            return ['available' => false];
        }

        $classes = SchoolClass::query()
            ->whereIn('id', $classIds)
            ->orderBy('grade')
            ->orderBy('name')
            ->get(['id', 'name', 'grade']);

        if ($classes->isEmpty()) {
            return ['available' => false];
        }

        $selectedId = (int) $request->integer('board_class_id');

        if (! in_array($selectedId, $classIds, true)) {
            $selectedId = (int) $classes->first()->id;
        }

        $semester = app(SemesterStore::class)->viewing();
        $rows = $this->scores->leaderboard([
            'semester_ids' => $semester ? [$semester->id] : [],
            'rank_period' => 'all',
            'restrict_class_ids' => [$selectedId],
        ], 100000)->items();

        $ranked = [];

        foreach ($rows as $index => $row) {
            $ranked[] = [
                'rank' => $index + 1,
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'student_id' => $row['student_id'],
                'class_name' => $row['class_name'],
                'total_score' => $row['total_score'],
                'add_score' => $row['add_score'],
                'deduct_score' => $row['deduct_score'],
                'is_self' => (int) $row['id'] === (int) $user->id,
            ];
        }

        return [
            'available' => true,
            'classes' => $classes->map(fn (SchoolClass $class) => [
                'id' => $class->id,
                'name' => $class->name,
                'grade' => $class->grade,
            ])->values()->all(),
            'class_id' => $selectedId,
            'semester' => $semester?->name,
            'rows' => $ranked,
            'self_id' => (int) $user->id,
            'export_url' => ($officerMode ? '/officer/review/leaderboard/export' : '/admin/review/leaderboard/export')
                .'?board_class_id='.$selectedId,
        ];
    }

    public function exportReviewerLeaderboard(Request $request): StreamedResponse
    {
        $user = $request->user();
        $officerMode = $this->isOfficerMode($request);

        if ($officerMode) {
            abort_unless($this->access->isClassOfficer($user), 403, '你尚未被任命为班干部。');
        } else {
            abort_unless($user->isClassAdmin(), 403, '只有辅导员可以导出班级排行榜。');
        }

        $classIds = $officerMode
            ? $this->access->officerClassIds($user)
            : ($this->access->classIds($user) ?? []);
        $classIds = array_values(array_unique(array_map('intval', $classIds)));

        abort_if($classIds === [], 403, '没有可导出的班级。');

        $requestedId = $request->integer('board_class_id');

        if ($requestedId && ! in_array($requestedId, $classIds, true)) {
            abort(403, '无权导出该班级的排行榜。');
        }

        $classes = SchoolClass::query()
            ->whereIn('id', $classIds)
            ->orderBy('grade')
            ->orderBy('name')
            ->get(['id', 'name', 'grade']);

        abort_if($classes->isEmpty(), 403, '没有可导出的班级。');

        $selectedId = $requestedId ?: (int) $classes->first()->id;
        $selected = $classes->firstWhere('id', $selectedId);

        $semester = app(SemesterStore::class)->viewing();

        abort_if(! $semester, 404, '系统尚未设置学期，暂时无法导出排行榜。');

        $filters = [
            'semester_ids' => [$semester->id],
            'rank_period' => 'all',
            'restrict_class_ids' => [$selectedId],
        ];

        $rows = $this->scores->leaderboard($filters, 100000)->items();
        $period = [
            'scope' => 'semester',
            'label' => $semester->name,
            'academic_year' => $semester->academic_year,
            'term' => $semester->term,
        ];

        return $this->exports->leaderboard(
            $rows,
            $semester->name,
            '总排行',
            'all',
            ($selected?->name ?? '班级').' 班级榜',
            $this->exportData->details($rows, $filters),
            $this->exportData->summaryClasses($rows),
            $this->exportData->summaryPeriodTitle($period)
        );
    }

    private function deductionOptions(User $user, bool $officerMode): array
    {
        $canDeduct = $officerMode ? $this->access->isClassOfficer($user) : $user->isManager();

        if (! $canDeduct) {
            return ['available' => false];
        }

        $studentsQuery = User::query()
            ->where('role', 'student')
            ->where('is_active', true);

        if ($officerMode) {
            $studentsQuery
                ->whereIn('class_id', $this->access->officerClassIds($user))
                ->whereKeyNot($user->id);
        } else {
            $this->access->scopeStudents($studentsQuery, $user);
        }

        $students = $studentsQuery
            ->orderBy('class_name')
            ->orderBy('student_id')
            ->get(['id', 'name', 'student_id', 'class_name', 'role']);

        $categories = ScoreCategory::query()
            ->where('type', 'deduct')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'description']);

        $semester = Semester::current();

        return [
            'available' => $students->isNotEmpty() && $categories->isNotEmpty() && $semester !== null,
            'students' => $students,
            'categories' => $categories,
            'semester' => $semester?->only(['id', 'name']),
            'today' => now()->toDateString(),
            'store_url' => $officerMode ? '/officer/deductions' : '/admin/deductions',
        ];
    }

    public function showGroup(Request $request, GroupApplication $groupApplication): Response
    {
        $user = $request->user();
        $officerMode = $this->isOfficerMode($request);

        abort_unless(
            $officerMode
                ? $this->access->canViewOfficerGroup($user, $groupApplication)
                : $this->access->canAccessGroup($user, $groupApplication),
            403,
            '无权查看该集体申请。'
        );

        $groupApplication->load([
            'category:id,name,type',
            'semester:id,name',
            'teacher:id,name,employee_id,teacher_college',
            'initiator:id,name,student_id,class_name',
            'reviewer:id,name',
            'evidences:id,group_application_id,name,sort_order',
            'members' => fn ($q) => $q->with('student:id,name,student_id,class_name,college,grade'),
        ]);

        return Inertia::render('Review/GroupShow', [
            'application' => $groupApplication,
            'officerMode' => $officerMode,
            'canDelete' => ! $officerMode && $this->access->canAccessGroup($user, $groupApplication),
            'categories' => ScoreCategory::query()
                ->where('is_active', true)
                ->where('type', '!=', 'volunteer')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'type', 'code']),
        ]);
    }

    public function approvePersonal(Request $request, ScoreApplication $application): RedirectResponse
    {
        abort_unless($this->canReviewPersonal($request, $application), 403, '无权审核该申请。');

        $application->loadMissing('category');
        $category = $this->targetCategory($request, $application);
        $isVolunteer = $category->isVolunteer();

        $data = $request->validate([
            'final_score' => $isVolunteer
                ? ['nullable', 'numeric']
                : ['required', 'numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'review_comment' => ['nullable', 'string', 'max:1000'],
            'category_id' => ['nullable', 'integer'],
            'activity_name' => ['nullable', 'string', 'max:200'],
            'volunteer_program_id' => ['nullable', 'integer'],
        ], [], [
            'final_score' => '核定分值',
            'review_comment' => '审核意见',
            'category_id' => '活动类别',
            'activity_name' => '活动名称',
            'volunteer_program_id' => '志愿服务项目',
        ]);

        $this->scores->approveApplication(
            $application,
            $request->user(),
            $isVolunteer ? 0 : (float) $data['final_score'],
            $data['review_comment'] ?? null,
            $category->id,
            $data['activity_name'] ?? null,
            $isVolunteer ? ($request->integer('volunteer_program_id') ?: null) : null
        );

        return back()->with('success', '审核通过，已生成德育分记录。');
    }

    private function targetCategory(Request $request, ScoreApplication $application): ScoreCategory
    {
        $categoryId = $request->integer('category_id') ?: null;

        if (! $categoryId) {
            $category = $application->category;

            if (! $category) {
                throw ValidationException::withMessages([
                    'category_id' => '申请类别不存在，请重新选择。',
                ]);
            }

            return $category;
        }

        $category = ScoreCategory::query()->where('is_active', true)->find($categoryId);

        if (! $category) {
            throw ValidationException::withMessages([
                'category_id' => '所选类别不可用，请刷新页面后重试。',
            ]);
        }

        return $category;
    }

    public function rejectPersonal(Request $request, ScoreApplication $application): RedirectResponse
    {
        abort_unless($this->canReviewPersonal($request, $application), 403, '无权审核该申请。');

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'review_comment' => '驳回原因',
        ]);

        $this->scores->rejectApplication($application, $request->user(), $data['review_comment'] ?? null);

        return back()->with('success', '申请已驳回。');
    }

    public function approveGroup(Request $request, GroupApplication $groupApplication): RedirectResponse
    {
        abort_unless($this->access->canReviewGroup($request->user(), $groupApplication), 403);

        $data = $request->validate([
            'final_scores' => ['nullable', 'array'],
            'final_scores.*' => ['numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'review_comment' => ['nullable', 'string', 'max:1000'],
            'category_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:200'],
        ], [], [
            'category_id' => '活动类别',
            'title' => '活动名称',
        ]);

        $this->scores->approveGroup(
            $groupApplication,
            $request->user(),
            $data['final_scores'] ?? [],
            $data['review_comment'] ?? null,
            $request->integer('category_id') ?: null,
            $data['title'] ?? null
        );

        return back()->with('success', '集体申请已通过，成员德育分已生成。');
    }

    public function rejectGroup(Request $request, GroupApplication $groupApplication): RedirectResponse
    {
        abort_unless($this->access->canReviewGroup($request->user(), $groupApplication), 403);

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'review_comment' => '驳回原因',
        ]);

        $this->scores->rejectGroup($groupApplication, $request->user(), $data['review_comment'] ?? null);

        return back()->with('success', '集体申请已驳回。');
    }

    public function cancelPersonalApproval(Request $request, ScoreApplication $application): RedirectResponse
    {
        abort_unless($this->canReviewPersonal($request, $application), 403, '无权取消该申请的通过状态。');

        $data = $request->validate([
            'cancel_reason' => ['nullable', 'string', 'max:400'],
        ], [], [
            'cancel_reason' => '取消原因',
        ]);

        $this->scores->cancelApplicationApproval(
            $application,
            $request->user(),
            $data['cancel_reason'] ?? null
        );

        return back()->with('success', '已取消通过，相关分值已扣回，申请退回待审核。');
    }

    public function updateApprovedPersonal(Request $request, ScoreApplication $application): RedirectResponse
    {
        abort_unless($this->canReviewPersonal($request, $application), 403, '无权修改该申请。');

        $user = $request->user();

        if ($this->isOfficerMode($request)) {
            abort_unless($this->access->isClassOfficer($user), 403, '你尚未被任命为班干部。');
        } else {
            abort_unless($user->isManager(), 403, '只有辅导员或管理员可以修改已通过的申请。');
        }

        abort_unless($application->status === 'approved', 403, '只有已通过的申请可以修改。');

        $application->loadMissing('category');
        $category = $this->targetCategory($request, $application);
        $isVolunteer = $category->isVolunteer();

        $data = $request->validate([
            'final_score' => $isVolunteer
                ? ['nullable', 'numeric']
                : ['required', 'numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'review_comment' => ['nullable', 'string', 'max:1000'],
            'category_id' => ['nullable', 'integer'],
            'activity_name' => ['nullable', 'string', 'max:200'],
            'volunteer_program_id' => ['nullable', 'integer'],
        ], [], [
            'final_score' => '核定分值',
            'review_comment' => '审核意见',
            'category_id' => '活动类别',
            'activity_name' => '活动名称',
            'volunteer_program_id' => '志愿服务项目',
        ]);

        $this->scores->updateApprovedApplication(
            $application,
            $user,
            $isVolunteer ? 0 : (float) $data['final_score'],
            $data['review_comment'] ?? null,
            $category->id,
            $data['activity_name'] ?? null,
            $isVolunteer ? ($request->integer('volunteer_program_id') ?: null) : null
        );

        return back()->with('success', '已保存修改，学生德育分已同步更新。');
    }

    public function cancelGroupApproval(Request $request, GroupApplication $groupApplication): RedirectResponse
    {
        abort_unless($this->access->canReviewGroup($request->user(), $groupApplication), 403);

        $data = $request->validate([
            'cancel_reason' => ['nullable', 'string', 'max:400'],
        ], [], [
            'cancel_reason' => '取消原因',
        ]);

        $this->scores->cancelGroupApproval(
            $groupApplication,
            $request->user(),
            $data['cancel_reason'] ?? null
        );

        return back()->with('success', '已取消集体申请通过，成员分值已扣回，申请退回待审核。');
    }

    public function destroyPersonal(Request $request, ScoreApplication $application): RedirectResponse
    {
        $user = $request->user();

        if ($this->isOfficerMode($request)) {
            abort_if($application->activity_id !== null, 403, '辅导员发布的活动申请由发布辅导员处理。');
            abort_unless(
                $this->access->canOfficerReviewStudent($user, $application->user),
                403,
                '只能删除本班同学的申请。'
            );
        } else {
            abort_unless($user->isManager(), 403, '无权删除该申请。');
            abort_unless(
                $this->access->canAccessStudent($user, $application->user),
                403,
                '无权删除该申请。'
            );

            if ($application->activity_id) {
                $teacherId = $application->activity()->value('teacher_id');
                abort_unless(
                    (int) $teacherId === (int) $user->id || $user->isAdmin(),
                    403,
                    '辅导员发布的活动申请只能由发布辅导员或系统管理员删除。'
                );
            }
        }

        $result = $this->scores->deleteApplication($application, $user);

        return redirect()
            ->route($this->isOfficerMode($request) ? 'officer.review.index' : 'review.index')
            ->with(
                'success',
                $result['revoked_records'] > 0
                    ? '申请记录已删除，相关分值已同步扣回。'
                    : '申请记录已删除。'
            );
    }

    public function destroyGroup(Request $request, GroupApplication $groupApplication): RedirectResponse
    {
        $user = $request->user();

        abort_unless(
            $user->isManager() && $this->access->canAccessGroup($user, $groupApplication),
            403,
            '无权删除该集体申请。'
        );

        $result = $this->scores->deleteGroupApplication($groupApplication, $user);

        return redirect()
            ->route('review.index')
            ->with(
                'success',
                $result['revoked_records'] > 0
                    ? '集体申请记录已删除，成员分值已同步扣回。'
                    : '集体申请记录已删除。'
            );
    }

    private function canReviewPersonal(Request $request, ScoreApplication $application): bool
    {
        return $this->canReviewApplicationFor($request->user(), $application, $this->isOfficerMode($request));
    }

    private function canReviewApplicationFor(User $user, ScoreApplication $application, bool $officerMode): bool
    {
        if ($officerMode) {
            // 班干部：辅导员发布的活动申请默认可审核；普通申请需辅导员开启审核权限
            return $application->activity_id
                ? $this->access->canOfficerReviewStudent($user, $application->user)
                : $this->access->canOfficerReviewPersonal($user, $application->user);
        }

        if ($application->activity_id) {
            // 辅导员发布的活动：发布辅导员、系统管理员、学院管理员、本班班干部可审核
            $teacherId = $application->relationLoaded('activity')
                ? $application->activity?->teacher_id
                : $application->activity()->value('teacher_id');

            if ((int) $teacherId === (int) $user->id) {
                return true;
            }

            if ($this->access->isSuper($user)) {
                return true;
            }

            if ($this->access->isCollegeAdmin($user)) {
                return $this->access->canAccessStudent($user, $application->user);
            }

            // 其他辅导员即使管辖同一学生也不能审核别人发布的活动
            return false;
        }

        // 学生自主申报：系统管理员、学院管理员、对应班级辅导员均可审核
        return $this->access->canAccessStudent($user, $application->user);
    }

    private function scopeReviewableApplications($query, User $user, bool $officerMode): void
    {
        if ($officerMode) {
            // 班干部可见本班学生的申请；无普通申请审核权限时只显示活动申请
            $this->access->scopeOfficerApplications($query, $user);

            if (! $this->access->officerCanReviewPersonal($user)) {
                $query->whereNotNull('activity_id');
            }

            return;
        }

        $this->access->scopePersonalApplications($query, $user);

        if ($user->isClassAdmin()) {
            // 辅导员：可见学生自主申请 + 自己发布的活动申请
            $query->where(function ($sub) use ($user) {
                $sub->whereNull('activity_id')
                    ->orWhereHas('activity', fn ($a) => $a->where('teacher_id', $user->id));
            });
        }
    }

    private function counts($user, bool $officerMode = false, ?int $semesterId = null): array
    {
        $personal = ScoreApplication::query();
        $this->scopeReviewableApplications($personal, $user, $officerMode);

        $groups = GroupApplication::query();
        $officerMode
            ? $this->access->scopeOfficerGroups($groups, $user)
            : $this->access->scopeGroupApplications($groups, $user);

        // 统计卡片与标签计数跟随当前筛选的学期（默认即查看学期；全部学期时不过滤）
        if ($semesterId) {
            $personal->where('semester_id', $semesterId);
            $groups->where('semester_id', $semesterId);
        }

        $appeals = Appeal::query();
        $this->access->scopeAppeals($appeals, $user);

        return [
            'personal_pending' => (clone $personal)->where('status', 'pending')->count(),
            'group_pending' => (clone $groups)->where('status', 'pending')->count(),
            'approved' => (clone $personal)->where('status', 'approved')->count()
                + (clone $groups)->where('status', 'approved')->count(),
            'rejected' => (clone $personal)->where('status', 'rejected')->count()
                + (clone $groups)->where('status', 'rejected')->count(),
            'pending_appeals' => $officerMode ? 0 : (clone $appeals)->where('status', 'pending')->count(),
        ];
    }

    public function bulk(Request $request): RedirectResponse
    {
        $officerMode = $this->isOfficerMode($request);

        if ($officerMode) {
            abort_unless($this->access->isClassOfficer($request->user()), 403, '你尚未被任命为班干部。');
        }

        $data = $request->validate([
            'type' => ['required', Rule::in(['personal', 'group'])],
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'review_comment' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($officerMode && $data['type'] !== 'personal') {
            abort(403);
        }

        if ($data['action'] === 'reject' && empty($data['review_comment'])) {
            $data['review_comment'] = null;
        }

        if ($data['type'] === 'group' && ! $request->user()->isManager()) {
            abort(403);
        }

        $success = 0;
        $failed = 0;
        $reviewer = $request->user();

        foreach ($data['ids'] as $id) {
            try {
                if ($data['type'] === 'personal') {
                    $application = ScoreApplication::find($id);

                    $allowed = $application
                        && $this->canReviewApplicationFor($reviewer, $application, $officerMode);

                    if (! $application || $application->status !== 'pending' || ! $allowed) {
                        $failed++;
                        continue;
                    }

                    if ($data['action'] === 'approve') {
                        $this->scores->approveApplication(
                            $application,
                            $reviewer,
                            (float) $application->score,
                            $data['review_comment'] ?? null
                        );
                    } else {
                        $this->scores->rejectApplication($application, $reviewer, $data['review_comment']);
                    }
                } else {
                    $application = GroupApplication::find($id);

                    if (! $application || $application->status !== 'pending' || ! $this->access->canReviewGroup($reviewer, $application)) {
                        $failed++;
                        continue;
                    }

                    if ($data['action'] === 'approve') {
                        $this->scores->approveGroup(
                            $application,
                            $reviewer,
                            [],
                            $data['review_comment'] ?? null
                        );
                    } else {
                        $this->scores->rejectGroup($application, $reviewer, $data['review_comment']);
                    }
                }

                $success++;
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        $message = "批量处理完成：成功 {$success} 条";
        if ($failed > 0) {
            $message .= "，失败 {$failed} 条";
        }

        return back()->with($failed > 0 ? 'error' : 'success', $message);
    }
}
