<?php

namespace App\Http\Controllers;

use App\Models\VolunteerProgram;
use App\Services\ScoreService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VolunteerProgramController extends Controller
{
    public function __construct(private readonly ScoreService $scores)
    {
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);

        $program = VolunteerProgram::create($data);
        $this->scores->audit($request->user(), 'create_volunteer_program', $program, [
            'name' => $program->name,
            'required_count' => $program->required_count,
            'bonus_score' => $program->bonus_score,
        ]);

        return back()->with('success', '志愿服务项目已添加。');
    }

    public function update(Request $request, VolunteerProgram $volunteerProgram): RedirectResponse
    {
        $data = $this->validated($request, $volunteerProgram->id);
        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = (int) ($data['sort_order'] ?? $volunteerProgram->sort_order);

        $old = $volunteerProgram->only(['name', 'required_count', 'bonus_score', 'sort_order', 'is_active']);
        $volunteerProgram->update($data);

        $this->scores->audit($request->user(), 'update_volunteer_program', $volunteerProgram, [
            'old' => $old,
            'new' => $volunteerProgram->only(['name', 'required_count', 'bonus_score', 'sort_order', 'is_active']),
        ]);

        return back()->with('success', '志愿服务项目已更新。');
    }

    public function destroy(Request $request, VolunteerProgram $volunteerProgram): RedirectResponse
    {
        if ($volunteerProgram->applications()->exists() || $volunteerProgram->bonusRecords()->exists()) {
            return back()->with('error', '该项目已有申请或奖励记录，不能删除，可以改为停用。');
        }

        $name = $volunteerProgram->name;
        $volunteerProgram->delete();
        $this->scores->audit($request->user(), 'delete_volunteer_program', null, ['name' => $name]);

        return back()->with('success', '志愿服务项目已删除。');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('volunteer_programs', 'name')->ignore($ignoreId),
            ],
            'required_count' => ['required', 'integer', 'min:1', 'max:50'],
            'bonus_score' => ['required', 'numeric', 'min:0.5', 'max:1000', 'multiple_of:0.5'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => '已存在同名的志愿服务项目。',
        ], [
            'name' => '项目名称',
            'required_count' => '需完成次数',
            'bonus_score' => '加分分值',
            'sort_order' => '排序',
            'is_active' => '启用状态',
        ]);
    }
}
