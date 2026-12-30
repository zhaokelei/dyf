<?php

namespace App\Models;

use App\Support\SemesterStore;
use Illuminate\Database\Eloquent\Model;

class Semester extends Model
{
    protected $fillable = [
        'academic_year',
        'term',
        'name',
        'start_date',
        'end_date',
        'is_current',
    ];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public static function current(): ?self
    {
        return app(SemesterStore::class)->current();
    }

    public static function forAcademicYear(string $academicYear)
    {
        return static::where('academic_year', $academicYear)->orderBy('term');
    }

    public static function academicYears(): array
    {
        return static::query()
            ->select('academic_year')
            ->distinct()
            ->orderByDesc('academic_year')
            ->pluck('academic_year')
            ->all();
    }

    public function termLabel(): string
    {
        return $this->term === 1 ? '第一学期' : '第二学期';
    }

    public function shortLabel(): string
    {
        return "{$this->academic_year} 学年{$this->termLabel()}";
    }

    /**
     * 学期状态：current 当前学期；in_progress 进行中；upcoming 未开始；ended 已结束；unscheduled 未设置起止日期。
     */
    public function status(): string
    {
        if ($this->is_current) {
            return 'current';
        }

        if (! $this->start_date || ! $this->end_date) {
            return 'unscheduled';
        }

        $today = now()->startOfDay();

        if ($today->lt($this->start_date)) {
            return 'upcoming';
        }

        if ($today->gt($this->end_date)) {
            return 'ended';
        }

        return 'in_progress';
    }

    public function statusLabel(): string
    {
        return match ($this->status()) {
            'current' => '当前学期',
            'in_progress' => '进行中',
            'upcoming' => '未开始',
            'ended' => '已结束',
            default => '未设置日期',
        };
    }
}
