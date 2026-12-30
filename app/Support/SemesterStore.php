<?php

namespace App\Support;

use App\Models\Semester;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class SemesterStore
{
    private const CACHE_KEY = 'semesters.all';

    private const VIEWING_SESSION_KEY = 'viewing_semester_id';

    private ?Collection $semesters = null;

    public function all(): Collection
    {
        if ($this->semesters === null) {
            $rows = Cache::rememberForever(
                self::CACHE_KEY,
                fn () => Semester::query()
                    ->orderByDesc('academic_year')
                    ->orderBy('term')
                    ->get()
                    ->toArray()
            );

            $this->semesters = Semester::hydrate($rows);
        }

        return $this->semesters;
    }

    public function current(): ?Semester
    {
        return $this->all()->firstWhere('is_current', true);
    }

    /**
     * 当前会话正在查看的学期：默认等于当前学期；切换查看历史学期后为所选学期。
     * 仅影响数据查看页面的默认学期，不影响申请/审核写入的当前学期。
     */
    public function viewing(): ?Semester
    {
        $current = $this->current();

        if (! app()->bound('request')) {
            return $current;
        }

        $request = app('request');

        if (! $request->hasSession()) {
            return $current;
        }

        $id = $request->session()->get(self::VIEWING_SESSION_KEY);

        if (! $id) {
            return $current;
        }

        return $this->all()->firstWhere('id', (int) $id) ?? $current;
    }

    public function viewingId(): ?int
    {
        return $this->viewing()?->id;
    }

    /**
     * 解析列表页的 semester_id 筛选参数：
     * 未传参数时默认当前查看学期；传 all / 空值表示全部学期（返回 null）；传具体 ID 按该学期过滤。
     */
    public function resolveFilter($request): ?int
    {
        if (! $request->exists('semester_id')) {
            return $this->viewingId();
        }

        $value = $request->input('semester_id');

        if ($value === null || $value === '' || $value === 'all') {
            return null;
        }

        return (int) $value;
    }

    public function setViewing(?int $semesterId): void
    {
        if (! app()->bound('request')) {
            return;
        }

        $request = app('request');

        if (! $request->hasSession()) {
            return;
        }

        if ($semesterId) {
            $request->session()->put(self::VIEWING_SESSION_KEY, $semesterId);
        } else {
            $request->session()->forget(self::VIEWING_SESSION_KEY);
        }
    }

    public function forget(): void
    {
        $this->semesters = null;
        Cache::forget(self::CACHE_KEY);
    }
}
