<?php

namespace App\Support;

use App\Models\ScoreApplication;
use App\Models\ScoreCategory;
use App\Models\ScoreRecord;
use App\Models\VolunteerProgram;
use Illuminate\Support\Collection;

class VolunteerRule
{
    public const REQUIRED_COUNT = 4;

    public const BONUS_SCORE = 6.0;

    public const BONUS_SOURCE = 'volunteer_bonus';

    public static function category(): ?ScoreCategory
    {
        return ScoreCategory::query()->where('code', 'volunteer')->first();
    }

    /**
     * 启用中的志愿服务项目（按排序）。
     *
     * @return Collection<int, VolunteerProgram>
     */
    public static function activePrograms(): Collection
    {
        return VolunteerProgram::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public static function approvedCount(int $userId, int $semesterId, VolunteerProgram $program, ?int $excludeApplicationId = null): int
    {
        return ScoreApplication::query()
            ->where('user_id', $userId)
            ->where('volunteer_program_id', $program->id)
            ->where('semester_id', $semesterId)
            ->where('status', 'approved')
            ->when($excludeApplicationId, fn ($query) => $query->whereKeyNot($excludeApplicationId))
            ->count();
    }

    public static function limitReached(int $userId, int $semesterId, VolunteerProgram $program): bool
    {
        return static::approvedCount($userId, $semesterId, $program) >= $program->required_count;
    }

    public static function bonusAwarded(int $userId, int $semesterId, ?VolunteerProgram $program = null): bool
    {
        $program ??= static::activePrograms()->first();

        if (! $program) {
            return false;
        }

        return ScoreRecord::query()
            ->where('user_id', $userId)
            ->where('semester_id', $semesterId)
            ->where('source_type', self::BONUS_SOURCE)
            ->where('volunteer_program_id', $program->id)
            ->whereNull('revoked_at')
            ->exists();
    }

    /**
     * @return array{id: int, name: string, required_count: int, approved_count: int, bonus_score: float, limit_reached: bool, bonus_awarded: bool}
     */
    public static function progress(int $userId, int $semesterId, VolunteerProgram $program): array
    {
        $approved = static::approvedCount($userId, $semesterId, $program);

        return [
            'id' => $program->id,
            'name' => $program->name,
            'required_count' => $program->required_count,
            'approved_count' => $approved,
            'bonus_score' => $program->bonus_score,
            'limit_reached' => $approved >= $program->required_count,
            'bonus_awarded' => static::bonusAwarded($userId, $semesterId, $program),
        ];
    }

    /**
     * @return array{programs: array<int, array<string, mixed>>}
     */
    public static function overview(int $userId, int $semesterId): array
    {
        return [
            'programs' => static::activePrograms()
                ->map(fn (VolunteerProgram $program) => static::progress($userId, $semesterId, $program))
                ->values()
                ->all(),
        ];
    }
}
