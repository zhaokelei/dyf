<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\SchoolClass;
use App\Models\ScoreApplication;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\Semester;
use App\Services\ScoreService;
use App\Support\AccessScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ActivityController extends Controller
{
    public function __construct(
        private readonly ScoreService $scores,
        private readonly AccessScope $access
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以发布活动。');

        $semester = Semester::current();
        $classIds = $this->access->classIds($user) ?? [];

        return Inertia::render('Activities/Index', [
            'activities' => Activity::query()
                ->where('teacher_id', $user->id)
                ->with(['category:id,name,type', 'semester:id,name'])
                ->withCount('applications')
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString(),
            'categories' => ScoreCategory::query()
                ->where('is_active', true)
                ->where('type', 'add')
                ->where(fn ($query) => $query->whereNull('code')->orWhere('code', '!=', 'volunteer'))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'default_score', 'max_score']),
            'semester' => $semester?->only(['id', 'name']),
            'classNames' => $classIds === []
                ? []
                : SchoolClass::whereIn('id', $classIds)->orderBy('name')->pluck('name')->all(),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以发布活动。');

        $semester = Semester::current();

        if (! $semester) {
            return back()->with('error', '系统尚未设置当前学期，暂时无法发布活动。');
        }

        if (($this->access->classIds($user) ?? []) === []) {
            return back()->with('error', '你的账号尚未分配管辖班级，无法发布活动。');
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'category_id' => ['required', 'integer'],
            'score' => ['required', 'numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'applied_on' => ['required', 'date', 'before_or_equal:today'],
            'deadline' => ['nullable', 'date', 'after_or_equal:applied_on'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [], [
            'title' => '活动名称',
            'category_id' => '活动类别',
            'score' => '活动分值',
            'applied_on' => '活动日期',
            'deadline' => '申请截止日期',
            'description' => '活动说明',
        ]);

        $category = ScoreCategory::query()
            ->whereKey($data['category_id'])
            ->where('is_active', true)
            ->where('type', 'add')
            ->where(fn ($query) => $query->whereNull('code')->orWhere('code', '!=', 'volunteer'))
            ->first();

        if (! $category) {
            throw ValidationException::withMessages([
                'category_id' => '请选择有效的活动类别。',
            ]);
        }

        if ($category->max_score && (float) $data['score'] > $category->max_score) {
            throw ValidationException::withMessages([
                'score' => "该类别单次分值不能超过 {$category->max_score} 分。",
            ]);
        }

        $activity = Activity::create([
            'teacher_id' => $user->id,
            'category_id' => $category->id,
            'semester_id' => $semester->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'score' => abs((float) $data['score']),
            'applied_on' => $data['applied_on'],
            'deadline' => $data['deadline'] ?? null,
            'status' => 'open',
        ]);

        $this->scores->audit($user, 'create_activity', $activity, [
            'title' => $activity->title,
            'score' => $activity->score,
        ]);

        return back()->with('success', '活动已发布，管辖班级的学生现在可以申请。');
    }

    public function toggle(Request $request, Activity $activity): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以管理活动。');
        abort_unless((int) $activity->teacher_id === (int) $user->id, 403, '只能管理自己发布的活动。');

        $activity->update([
            'status' => $activity->status === 'open' ? 'closed' : 'open',
        ]);

        $this->scores->audit($user, 'toggle_activity', $activity, [
            'status' => $activity->status,
        ]);

        return back()->with(
            'success',
            $activity->status === 'open' ? '活动已重新开放申请。' : '活动已停止申请，已提交的申请仍可审核。'
        );
    }

    public function show(Request $request, Activity $activity): Response
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以管理活动。');
        abort_unless((int) $activity->teacher_id === (int) $user->id, 403, '只能查看自己发布的活动。');

        $activity->load(['category:id,name,type', 'semester:id,name']);

        $statusCounts = ScoreApplication::query()
            ->where('activity_id', $activity->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $applications = $activity->applications()
            ->with([
                'user:id,name,student_id,class_id,class_name,college,grade,role',
                'category:id,name,type',
                'reviewer:id,name',
            ])
            ->orderByRaw('COALESCE(applied_on, DATE(created_at)) desc')
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'applications_page')
            ->withQueryString();

        return Inertia::render('Activities/Show', [
            'activity' => $activity,
            'applications' => $applications,
            'statusCounts' => [
                'total' => (int) $statusCounts->sum(),
                'pending' => (int) ($statusCounts['pending'] ?? 0),
                'approved' => (int) ($statusCounts['approved'] ?? 0),
                'rejected' => (int) ($statusCounts['rejected'] ?? 0),
                'withdrawn' => (int) ($statusCounts['withdrawn'] ?? 0),
            ],
            'today' => now()->toDateString(),
        ]);
    }

    public function update(Request $request, Activity $activity): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以管理活动。');
        abort_unless((int) $activity->teacher_id === (int) $user->id, 403, '只能管理自己发布的活动。');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
        ], [], [
            'title' => '活动名称',
        ]);

        $oldTitle = $activity->title;
        $newTitle = trim($data['title']);

        if ($oldTitle === $newTitle) {
            return back()->with('success', '活动名称未变化。');
        }

        DB::transaction(function () use ($activity, $newTitle, $oldTitle) {
            $activity->update(['title' => $newTitle]);

            $applicationIds = $activity->applications()->pluck('id');

            if ($applicationIds->isNotEmpty()) {
                ScoreApplication::query()
                    ->whereIn('id', $applicationIds)
                    ->update(['activity_name' => $newTitle]);

                ScoreRecord::query()
                    ->where('source_type', 'personal')
                    ->whereIn('source_id', $applicationIds)
                    ->update(['description' => $newTitle]);
            }
        });

        $this->scores->audit($user, 'rename_activity', $activity, [
            'old_title' => $oldTitle,
            'new_title' => $newTitle,
        ]);

        return back()->with('success', '活动名称已更新，相关申请与成绩记录已同步。');
    }

    public function destroy(Request $request, Activity $activity): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isClassAdmin(), 403, '只有辅导员可以管理活动。');
        abort_unless((int) $activity->teacher_id === (int) $user->id, 403, '只能管理自己发布的活动。');

        $title = $activity->title;
        $applications = $activity->applications()->count();

        DB::transaction(function () use ($activity) {
            // activity_id 由外键 nullOnDelete 置空，已提交的申请与成绩记录保留
            $activity->delete();
        });

        $this->scores->audit($user, 'delete_activity', $activity, [
            'title' => $title,
            'applications' => $applications,
        ]);

        return redirect()
            ->route('activities.index')
            ->with('success', $applications > 0
                ? "活动已删除，{$applications} 条申请已保留为普通自主申请。"
                : '活动已删除。');
    }
}
