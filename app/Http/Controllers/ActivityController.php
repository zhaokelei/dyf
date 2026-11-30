<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\SchoolClass;
use App\Models\ScoreCategory;
use App\Models\Semester;
use App\Services\ScoreService;
use App\Support\AccessScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
}
