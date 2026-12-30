<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VolunteerProgram extends Model
{
    protected $fillable = [
        'name',
        'required_count',
        'bonus_score',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'required_count' => 'integer',
            'bonus_score' => 'float',
            'sort_order' => 'integer',
        ];
    }

    public function applications()
    {
        return $this->hasMany(ScoreApplication::class, 'volunteer_program_id');
    }

    public function bonusRecords()
    {
        return $this->hasMany(ScoreRecord::class, 'volunteer_program_id')
            ->where('source_type', 'volunteer_bonus');
    }
}
