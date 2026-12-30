<?php

namespace App\Http\Controllers;

use App\Models\GroupApplication;
use App\Models\ScoreApplication;
use App\Models\ScoreRecord;
use App\Models\Semester;
use App\Services\ScoreService;
use App\Support\SemesterStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SemesterController extends Controller
{
    public function __construct(private readonly ScoreService $scores)
    {
    }

    public function index(): Response
    {
        $semesters = Semester::query()
            ->orderByDesc('academic_year')
            ->orderBy('term')
            ->get()
            ->map(fn (Semester $semester) => [
                'id' => $semester->id,
                'academic_year' => $semester->academic_year,
                'term' => $semester->term,
                'name' => $semester->name,
                'start_date' => $semester->start_date?->format('Y-m-d'),
                'end_date' => $semester->end_date?->format('Y-m-d'),
                'is_current' => $semester->is_current,
                'status' => $semester->status(),
                'status_label' => $semester->statusLabel(),
                'applications' => ScoreApplication::where('semester_id', $semester->id)->count(),
                'groups' => GroupApplication::where('semester_id', $semester->id)->count(),
                'records' => ScoreRecord::where('semester_id', $semester->id)->count(),
            ]);

        return Inertia::render('Semesters/Index', [
            'semesters' => $semesters,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'academic_year' => ['required', 'string', 'regex:/^\d{4}(-\d{4})?$/'],
            'term' => ['required', 'integer', 'in:1,2'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'second_start_date' => ['nullable', 'date'],
            'second_end_date' => ['nullable', 'date'],
            'create_both' => ['boolean'],
        ], [], [
            'academic_year' => '学年',
            'term' => '学期',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
            'second_start_date' => '第二学期开始日期',
            'second_end_date' => '第二学期结束日期',
        ]);

        $this->assertDateRange($data['start_date'] ?? null, $data['end_date'] ?? null, 'end_date');
        $this->assertDateRange($data['second_start_date'] ?? null, $data['second_end_date'] ?? null, 'second_end_date');

        $createBoth = ! empty($data['create_both']);
        $term = (int) $data['term'];
        $terms = $createBoth ? [1, 2] : [$term];
        $dates = $createBoth
            ? [
                1 => [$data['start_date'] ?? null, $data['end_date'] ?? null],
                2 => [$data['second_start_date'] ?? null, $data['second_end_date'] ?? null],
            ]
            : [$term => [$data['start_date'] ?? null, $data['end_date'] ?? null]];
        $created = 0;

        DB::transaction(function () use ($data, $terms, $dates, &$created) {
            $hasCurrent = Semester::where('is_current', true)->exists();

            foreach ($terms as $term) {
                if (Semester::where('academic_year', $data['academic_year'])->where('term', $term)->exists()) {
                    continue;
                }

                Semester::create([
                    'academic_year' => $data['academic_year'],
                    'term' => $term,
                    'name' => $data['academic_year'].'学年'.($term === 1 ? '第一学期' : '第二学期'),
                    'start_date' => $dates[$term][0] ?? null,
                    'end_date' => $dates[$term][1] ?? null,
                    'is_current' => ! $hasCurrent && $term === 1,
                ]);

                $created++;
            }
        });

        app(SemesterStore::class)->forget();

        $this->scores->audit($request->user(), 'create_semester', null, [
            'academic_year' => $data['academic_year'],
            'terms' => $terms,
        ]);

        return back()->with(
            $created > 0 ? 'success' : 'error',
            $created > 0 ? "已创建 {$created} 个学期。" : '所选学期的记录已存在。'
        );
    }

    public function update(Request $request, Semester $semester): RedirectResponse
    {
        $data = $request->validate([
            'academic_year' => ['required', 'string', 'regex:/^\d{4}(-\d{4})?$/'],
            'term' => ['required', 'integer', 'in:1,2'],
            'name' => ['nullable', 'string', 'max:60'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
        ], [], [
            'academic_year' => '学年',
            'term' => '学期',
            'name' => '学期名称',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ]);

        $this->assertDateRange($data['start_date'] ?? null, $data['end_date'] ?? null, 'end_date');

        $term = (int) $data['term'];
        $duplicate = Semester::query()
            ->where('academic_year', $data['academic_year'])
            ->where('term', $term)
            ->whereKeyNot($semester->id)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'term' => '该学年下的这个学期已存在，请直接编辑对应学期。',
            ]);
        }

        $name = trim((string) ($data['name'] ?? ''));
        $name = $name !== '' ? $name : $data['academic_year'].'学年'.($term === 1 ? '第一学期' : '第二学期');

        if (Semester::query()->where('name', $name)->whereKeyNot($semester->id)->exists()) {
            throw ValidationException::withMessages([
                'name' => '已存在同名的学期，请修改学期名称。',
            ]);
        }

        $old = [
            'academic_year' => $semester->academic_year,
            'term' => $semester->term,
            'name' => $semester->name,
            'start_date' => $semester->start_date?->format('Y-m-d'),
            'end_date' => $semester->end_date?->format('Y-m-d'),
        ];

        $semester->update([
            'academic_year' => $data['academic_year'],
            'term' => $term,
            'name' => $name,
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
        ]);

        app(SemesterStore::class)->forget();

        $this->scores->audit($request->user(), 'update_semester', $semester, [
            'old' => $old,
            'new' => [
                'academic_year' => $semester->academic_year,
                'term' => $semester->term,
                'name' => $semester->name,
                'start_date' => $semester->start_date?->format('Y-m-d'),
                'end_date' => $semester->end_date?->format('Y-m-d'),
            ],
        ]);

        return back()->with('success', '学期信息已更新。');
    }

    public function setCurrent(Request $request, Semester $semester): RedirectResponse
    {
        DB::transaction(function () use ($semester) {
            Semester::query()->update(['is_current' => false]);
            $semester->update(['is_current' => true]);
        });

        app(SemesterStore::class)->forget();

        $this->scores->audit($request->user(), 'set_current_semester', $semester);

        return back()->with('success', "已将 {$semester->name} 设为当前学期。");
    }

    public function setViewing(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'semester_id' => ['nullable', 'integer'],
        ], [], [
            'semester_id' => '学期',
        ]);

        $semester = null;

        if (! empty($data['semester_id'])) {
            $semester = Semester::query()->find((int) $data['semester_id']);

            if (! $semester) {
                return back()->with('error', '所选学期不存在。');
            }
        }

        app(SemesterStore::class)->setViewing($semester?->id);

        return back()->with('success', $semester
            ? ($semester->is_current ? '已切换回当前学期。' : "正在查看 {$semester->name} 的数据。")
            : '已恢复查看当前学期。');
    }

    public function destroy(Request $request, Semester $semester): RedirectResponse
    {
        if ($semester->is_current) {
            return back()->with('error', '不能删除当前学期。');
        }

        $used = ScoreApplication::where('semester_id', $semester->id)->exists()
            || GroupApplication::where('semester_id', $semester->id)->exists()
            || ScoreRecord::where('semester_id', $semester->id)->exists();

        if ($used) {
            return back()->with('error', '该学期已有申请或成绩记录，不能删除。');
        }

        $semester->delete();
        app(SemesterStore::class)->forget();
        $this->scores->audit($request->user(), 'delete_semester', null, [
            'name' => $semester->name,
        ]);

        return back()->with('success', '学期已删除。');
    }

    private function assertDateRange(?string $startDate, ?string $endDate, string $field): void
    {
        if ($startDate && $endDate && $endDate < $startDate) {
            throw ValidationException::withMessages([
                $field => '结束日期不能早于开始日期。',
            ]);
        }
    }
}
