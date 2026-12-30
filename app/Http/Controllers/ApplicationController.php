<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\GroupApplicationMember;
use App\Models\ScoreApplication;
use App\Models\ScoreApplicationEvidence;
use App\Models\ScoreCategory;
use App\Models\Semester;
use App\Models\User;
use App\Models\VolunteerProgram;
use App\Services\ExportService;
use App\Services\ScoreService;
use App\Support\AccessScope;
use App\Support\PageSize;
use App\Support\PeriodResolver;
use App\Support\SemesterStore;
use App\Support\VolunteerRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplicationController extends Controller
{
    public function __construct(
        private readonly ScoreService $scores,
        private readonly ExportService $exports,
        private readonly AccessScope $access
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $page = PageSize::resolve($request, 10);
        $semesterId = app(SemesterStore::class)->resolveFilter($request);

        $applications = $user->applications()
            ->with(['category:id,name,type', 'semester:id,name', 'reviewer:id,name', 'evidences:id,score_application_id,name,sort_order'])
            ->when($request->input('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($semesterId, fn ($q, $semester) => $q->where('semester_id', $semester))
            ->latest()
            ->paginate($page['limit'])
            ->withQueryString();

        $groupRecords = GroupApplicationMember::query()
            ->where('student_id', $user->id)
            ->with([
                'groupApplication:id,teacher_id,origin,initiator_id,category_id,title,description,status,semester_id,review_comment,reviewed_at,applied_on,created_at',
                'groupApplication.category:id,name,type',
                'groupApplication.teacher:id,name',
                'groupApplication.initiator:id,name,student_id',
                'groupApplication.semester:id,name',
            ])
            ->latest()
            ->paginate($page['limit'], ['*'], 'group_page')
            ->withQueryString();

        $manualRecords = $user->scoreRecords()
            ->where('source_type', 'manual')
            ->with(['category:id,name,type', 'semester:id,name', 'creator:id,name', 'revoker:id,name'])
            ->when($semesterId, fn ($q, $semester) => $q->where('semester_id', $semester))
            ->orderByDesc('applied_on')
            ->orderByDesc('id')
            ->paginate($page['limit'], ['*'], 'manual_page')
            ->withQueryString();

        return Inertia::render('Applications/Index', [
            'applications' => $applications,
            'groupRecords' => $groupRecords,
            'manualRecords' => $manualRecords,
            'perPage' => $page['per_page'],
            'semesters' => Semester::orderByDesc('academic_year')->orderBy('term')->get(['id', 'name', 'is_current']),
            'filters' => [
                'status' => $request->input('status'),
                'semester_id' => $semesterId ?? 'all',
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $semester = Semester::current();
        $user = $request->user();

        return Inertia::render('Applications/Create', [
            'categories' => ScoreCategory::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'code', 'type', 'description', 'default_score', 'max_score']),
            'activities' => $semester ? $this->studentActivities($user, $semester) : [],
            'currentSemester' => $semester?->only(['id', 'name', 'academic_year', 'term']),
            'selectedActivity' => $request->integer('activity') ?: null,
            'selectedCategory' => $request->integer('category') ?: null,
            'volunteer' => VolunteerRule::overview($user->id, $semester?->id ?? 0),
        ]);
    }

    private function studentActivities(User $user, Semester $semester): array
    {
        if (! $user->isStudent() || ! $user->class_id) {
            return [];
        }

        return Activity::query()
            ->where('semester_id', $semester->id)
            ->accepting()
            ->with(['category:id,name,type', 'teacher:id,name,role'])
            ->whereDoesntHave('applications', fn ($query) => $query->where('user_id', $user->id))
            ->orderByDesc('applied_on')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Activity $activity) => $this->canStudentApplyActivity($user, $activity))
            ->map(fn (Activity $activity) => [
                'id' => $activity->id,
                'title' => $activity->title,
                'description' => $activity->description,
                'score' => $activity->score,
                'applied_on' => $activity->applied_on?->toDateString(),
                'deadline' => $activity->deadline?->toDateString(),
                'category_id' => $activity->category_id,
                'category_name' => $activity->category?->name,
                'teacher_name' => $activity->teacher?->name,
            ])
            ->values()
            ->all();
    }

    private function canStudentApplyActivity(User $user, Activity $activity): bool
    {
        $classIds = $this->access->classIds($activity->teacher);

        return $classIds !== null
            && in_array((int) $user->class_id, array_map('intval', $classIds), true);
    }

    public function store(Request $request): RedirectResponse
    {
        $semester = Semester::current();

        if (! $semester) {
            throw ValidationException::withMessages([
                'category_id' => '系统尚未设置当前学期，请联系管理员。',
            ]);
        }

        $activityId = $request->integer('activity_id') ?: null;
        $activity = null;

        if ($activityId) {
            $activity = Activity::query()->with('category')->find($activityId);

            if (! $activity) {
                throw ValidationException::withMessages([
                    'activity_id' => '所选活动不存在，请刷新页面后重试。',
                ]);
            }

            if (! $activity->isOpen()) {
                throw ValidationException::withMessages([
                    'activity_id' => '该活动已停止申请或已过截止日期。',
                ]);
            }

            if ((int) $activity->semester_id !== (int) $semester->id) {
                throw ValidationException::withMessages([
                    'activity_id' => '该活动不属于当前学期，无法申请。',
                ]);
            }

            if (! $this->canStudentApplyActivity($request->user(), $activity)) {
                throw ValidationException::withMessages([
                    'activity_id' => '该活动不在你的班级范围内，无法申请。',
                ]);
            }

            if ($activity->applications()->where('user_id', $request->user()->id)->exists()) {
                throw ValidationException::withMessages([
                    'activity_id' => '你已申请过该活动，不能重复申请。',
                ]);
            }

            $category = $activity->category;

            if (! $category || ! $category->is_active || $category->isVolunteer() || $category->isDeduct()) {
                throw ValidationException::withMessages([
                    'activity_id' => '该活动的类别当前不可用，请联系发布活动的辅导员。',
                ]);
            }

            // 活动名称、分值、类别与日期均由辅导员发布时确定，忽略客户端提交值。
            $request->merge([
                'category_id' => $activity->category_id,
                'activity_name' => $activity->title,
                'score' => $activity->score,
                'applied_on' => $activity->applied_on?->toDateString(),
            ]);
        } else {
            $request->validate([
                'category_id' => ['required', 'integer'],
            ], [], [
                'category_id' => '类别',
            ]);

            $category = ScoreCategory::query()
                ->whereKey($request->integer('category_id'))
                ->where('is_active', true)
                ->first();

            if (! $category) {
                throw ValidationException::withMessages([
                    'category_id' => '所选类别不可用，请刷新页面后重试。',
                ]);
            }
        }

        $isVolunteer = $category->isVolunteer();
        $volunteerProgram = null;

        if ($isVolunteer) {
            $programId = $request->integer('volunteer_program_id') ?: null;
            $volunteerProgram = $programId
                ? VolunteerProgram::query()->whereKey($programId)->where('is_active', true)->first()
                : null;

            if (! $volunteerProgram) {
                throw ValidationException::withMessages([
                    'volunteer_program_id' => $programId
                        ? '所选志愿服务项目不可用，请刷新页面后重试。'
                        : '请选择志愿服务项目。',
                ]);
            }

            if (VolunteerRule::limitReached($request->user()->id, $semester->id, $volunteerProgram)) {
                throw ValidationException::withMessages([
                    'volunteer_program_id' => "本学期「{$volunteerProgram->name}」已通过 {$volunteerProgram->required_count} 次，已达上限，无法继续申请。",
                ]);
            }

            $request->merge(['score' => 0]);
        }

        $data = $request->validate([
            'activity_name' => ['required', 'string', 'max:200'],
            'applied_on' => ['required', 'date', 'before_or_equal:today'],
            'score' => $isVolunteer
                ? ['numeric']
                : ['required', 'numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'description' => ['required', 'string', 'max:500'],
            'evidence' => ['required', 'array', 'min:1', 'max:3'],
            'evidence.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [], [
            'activity_name' => '活动名称',
            'applied_on' => '申请日期',
            'score' => '分值',
            'description' => '申请说明',
            'evidence' => '证明材料',
            'evidence.*' => '证明材料',
        ]);

        if ($isVolunteer) {
            $data['score'] = 0;
            $data['volunteer_program_id'] = $volunteerProgram->id;
        }

        if (! $activity && $category->max_score && $data['score'] > $category->max_score) {
            throw ValidationException::withMessages([
                'score' => "该类别单次分值不能超过 {$category->max_score} 分。",
            ]);
        }

        $stored = [];

        foreach ($request->file('evidence') as $index => $file) {
            $stored[] = [
                'path' => $file->store('evidence', 'local'),
                'name' => $file->getClientOriginalName(),
                'sort_order' => $index,
            ];
        }

        $first = $stored[0];

        try {
            $application = DB::transaction(function () use ($request, $activity, $category, $isVolunteer, $semester, $data, $stored, $first, $volunteerProgram) {
                if ($isVolunteer) {
                    User::query()->whereKey($request->user()->id)->lockForUpdate()->first();

                    if (VolunteerRule::limitReached($request->user()->id, $semester->id, $volunteerProgram)) {
                        throw ValidationException::withMessages([
                            'volunteer_program_id' => "本学期「{$volunteerProgram->name}」已通过 {$volunteerProgram->required_count} 次，已达上限，无法继续申请。",
                        ]);
                    }
                }

                $application = ScoreApplication::create([
                    'user_id' => $request->user()->id,
                    'category_id' => $category->id,
                    'volunteer_program_id' => $data['volunteer_program_id'] ?? null,
                    'activity_id' => $activity?->id,
                    'semester_id' => $semester->id,
                    'activity_name' => $data['activity_name'],
                    'applied_on' => $data['applied_on'],
                    'description' => $data['description'],
                    'score' => $data['score'],
                    'status' => 'pending',
                    'evidence_path' => $first['path'],
                    'evidence_name' => $first['name'],
                ]);

                $application->evidences()->createMany($stored);

                return $application;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $file) {
                Storage::disk('local')->delete($file['path']);
            }

            throw $e;
        }

        $this->scores->audit($request->user(), 'submit_application', $application, [
            'score' => $data['score'],
            'activity_id' => $activity?->id,
        ]);

        return redirect()
            ->route('applications.index')
            ->with('success', '申请已提交，等待管理员审核。');
    }

    public function edit(Request $request, ScoreApplication $application): Response
    {
        $this->ensureStudentCanEdit($request, $application);

        $application->load([
            'category:id,name,type,code',
            'activity:id,title,score,applied_on',
            'semester:id,name',
            'evidences:id,score_application_id,name,sort_order',
        ]);

        return Inertia::render('Applications/Edit', [
            'application' => $application,
            'today' => now()->toDateString(),
        ]);
    }

    public function update(Request $request, ScoreApplication $application): RedirectResponse
    {
        $this->ensureStudentCanEdit($request, $application);

        $data = $request->validate([
            'activity_name' => ['required', 'string', 'max:200'],
            'applied_on' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:500'],
            'keep_evidence' => ['nullable', 'array', 'max:3'],
            'keep_evidence.*' => ['integer', 'distinct'],
            'evidence' => ['nullable', 'array', 'max:3'],
            'evidence.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [], [
            'activity_name' => '活动名称',
            'applied_on' => '申请日期',
            'description' => '申请说明',
            'keep_evidence' => '已有证明材料',
            'evidence' => '证明材料',
            'evidence.*' => '证明材料',
        ]);

        if ($application->activity_id) {
            $activity = Activity::find($application->activity_id);

            if (! $activity) {
                throw ValidationException::withMessages([
                    'activity_id' => '活动信息已失效，请联系发布活动的辅导员。',
                ]);
            }

            $data['activity_name'] = $activity->title;
            $data['applied_on'] = $activity->applied_on?->toDateString();
        }

        $existing = $application->evidences()->get();
        $keepIds = collect($data['keep_evidence'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $kept = $existing->whereIn('id', $keepIds->all())->values();

        if ($kept->count() !== $keepIds->count()) {
            throw ValidationException::withMessages([
                'keep_evidence' => '证明材料信息已失效，请刷新页面后重试。',
            ]);
        }

        $newFiles = $request->file('evidence', []);
        $totalEvidence = $kept->count() + count($newFiles);

        if ($totalEvidence < 1 || $totalEvidence > 3) {
            throw ValidationException::withMessages([
                'evidence' => '修改后需保留 1–3 张证明材料。',
            ]);
        }

        $stored = [];

        foreach ($newFiles as $index => $file) {
            $stored[] = [
                'path' => $file->store('evidence', 'local'),
                'name' => $file->getClientOriginalName(),
                'sort_order' => $index,
            ];
        }

        try {
            $removedPaths = DB::transaction(function () use ($application, $request, $data, $kept, $existing, $stored) {
                $fresh = ScoreApplication::query()->lockForUpdate()->find($application->id);

                if (! $fresh || $fresh->status === 'approved') {
                    throw ValidationException::withMessages([
                        'status' => '已通过的申请不可修改。',
                    ]);
                }

                $resetStatus = in_array($fresh->status, ['rejected', 'withdrawn'], true);

                $fresh->update([
                    'activity_name' => $data['activity_name'],
                    'applied_on' => $data['applied_on'],
                    'description' => $data['description'],
                    'status' => $resetStatus ? 'pending' : $fresh->status,
                    'reviewer_id' => $resetStatus ? null : $fresh->reviewer_id,
                    'review_comment' => $resetStatus ? null : $fresh->review_comment,
                    'reviewed_at' => $resetStatus ? null : $fresh->reviewed_at,
                    'final_score' => $resetStatus ? null : $fresh->final_score,
                ]);

                $removeIds = $existing->pluck('id')->diff($kept->pluck('id'))->values()->all();
                $paths = [];

                foreach ($existing->whereIn('id', $removeIds) as $evidence) {
                    $paths[] = $evidence->path;
                    $evidence->delete();
                }

                $order = 0;

                foreach ($kept as $evidence) {
                    $evidence->update(['sort_order' => $order++]);
                }

                foreach ($stored as $file) {
                    $fresh->evidences()->create([
                        'path' => $file['path'],
                        'name' => $file['name'],
                        'sort_order' => $order++,
                    ]);
                }

                $first = $kept->first();

                $fresh->update([
                    'evidence_path' => $first?->path ?? $stored[0]['path'],
                    'evidence_name' => $first?->name ?? $stored[0]['name'],
                ]);

                $this->scores->audit($request->user(), 'update_application', $fresh, [
                    'status' => $fresh->status,
                    'evidence_count' => $order,
                ]);

                return $paths;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $file) {
                Storage::disk('local')->delete($file['path']);
            }

            throw $e;
        }

        foreach (array_unique(array_filter($removedPaths)) as $path) {
            Storage::disk('local')->delete($path);
        }

        return redirect()
            ->route('applications.index')
            ->with('success', '申请已修改，等待管理员重新审核。');
    }

    private function ensureStudentCanEdit(Request $request, ScoreApplication $application): void
    {
        abort_unless((int) $application->user_id === (int) $request->user()->id, 403, '无权修改该申请。');
        abort_if($application->status === 'approved', 403, '已通过的申请不可修改。');
    }

    public function withdraw(Request $request, ScoreApplication $application): RedirectResponse
    {
        abort_unless($application->user_id === $request->user()->id, 403, '无权操作该申请。');

        if (! $application->canWithdraw()) {
            return back()->with('error', '已通过的申请不能撤回。');
        }

        $application->update(['status' => 'withdrawn']);

        $this->scores->audit($request->user(), 'withdraw_application', $application);

        return back()->with('success', '申请已撤回。');
    }

    public function downloadEvidence(Request $request, ScoreApplication $application): StreamedResponse
    {
        $this->ensureEvidenceAccess($request, $application);
        abort_unless($application->evidence_path && Storage::disk('local')->exists($application->evidence_path), 404);

        return Storage::disk('local')->download(
            $application->evidence_path,
            $application->evidence_name ?: '证明材料'
        );
    }

    public function previewEvidence(Request $request, ScoreApplication $application): BinaryFileResponse
    {
        $this->ensureEvidenceAccess($request, $application);
        abort_unless($application->evidence_path && Storage::disk('local')->exists($application->evidence_path), 404);

        $disk = Storage::disk('local');

        return response()->file(
            $disk->path($application->evidence_path),
            [
                'Content-Type' => $disk->mimeType($application->evidence_path) ?: 'application/octet-stream',
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, max-age=300',
            ]
        );
    }

    public function downloadEvidenceFile(
        Request $request,
        ScoreApplication $application,
        ScoreApplicationEvidence $evidence
    ): StreamedResponse {
        $this->ensureEvidenceAccess($request, $application);
        $this->ensureEvidenceBelongs($application, $evidence);
        abort_unless(Storage::disk('local')->exists($evidence->path), 404);

        return Storage::disk('local')->download($evidence->path, $evidence->name ?: '证明材料');
    }

    public function previewEvidenceFile(
        Request $request,
        ScoreApplication $application,
        ScoreApplicationEvidence $evidence
    ): BinaryFileResponse {
        $this->ensureEvidenceAccess($request, $application);
        $this->ensureEvidenceBelongs($application, $evidence);
        abort_unless(Storage::disk('local')->exists($evidence->path), 404);

        $disk = Storage::disk('local');

        return response()->file(
            $disk->path($evidence->path),
            [
                'Content-Type' => $disk->mimeType($evidence->path) ?: 'application/octet-stream',
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, max-age=300',
            ]
        );
    }

    private function ensureEvidenceAccess(Request $request, ScoreApplication $application): void
    {
        $user = $request->user();
        abort_unless(
            $application->user_id === $user->id
                || $this->access->canAccessStudent($user, $application->user)
                || $this->access->canOfficerReviewStudent($user, $application->user),
            403,
            '无权查看该证明材料。'
        );
    }

    private function ensureEvidenceBelongs(ScoreApplication $application, ScoreApplicationEvidence $evidence): void
    {
        abort_unless($evidence->score_application_id === $application->id, 404);
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $period = PeriodResolver::resolve($request);

        $records = $user->scoreRecords()
            ->with(['category:id,name,type', 'semester:id,name'])
            ->when($period['semester_ids'], fn ($q, $ids) => $q->whereIn('semester_id', $ids))
            ->orderByRaw('COALESCE(applied_on, DATE(created_at)) DESC')
            ->orderByDesc('id')
            ->get();

        return $this->exports->personalRecords($user, $records, $period['label']);
    }
}
