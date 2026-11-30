<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    protected $fillable = [
        'teacher_id',
        'category_id',
        'semester_id',
        'title',
        'description',
        'score',
        'applied_on',
        'deadline',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'applied_on' => 'date',
            'deadline' => 'date',
            'score' => 'float',
        ];
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function category()
    {
        return $this->belongsTo(ScoreCategory::class, 'category_id');
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    public function applications()
    {
        return $this->hasMany(ScoreApplication::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open'
            && ($this->deadline === null || $this->deadline->toDateString() >= now()->toDateString());
    }

    public function scopeAccepting(Builder $query): Builder
    {
        return $query
            ->where('status', 'open')
            ->where(function (Builder $sub) {
                $sub->whereNull('deadline')->orWhereDate('deadline', '>=', now()->toDateString());
            });
    }
}
