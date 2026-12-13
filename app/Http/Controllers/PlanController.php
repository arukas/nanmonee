<?php

namespace App\Http\Controllers;

use App\Enums\ResetMode;
use App\Http\Requests\SavePlanRequest;
use App\Http\Requests\UpdatePlanStatusRequest;
use App\Models\Plan;
use App\Services\PlanManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PlanController extends Controller
{
    public function index(): View
    {
        $plans = Plan::with('accessGroups')->latest('id')->paginate(15);

        return view('plans.index', compact('plans'));
    }

    public function create(): View
    {
        return $this->form(new Plan());
    }

    public function store(SavePlanRequest $request): RedirectResponse
    {
        $plan = app(PlanManagement::class)->create($request->user(), $request->validated());

        return redirect()->route('plans.edit', $plan)->with('status', '套餐模板已创建。');
    }

    public function edit(Plan $plan): View
    {
        return $this->form($plan);
    }

    private function form(Plan $plan): View
    {
        $accessGroups = app(PlanManagement::class)->accessGroups($plan->exists ? $plan : null)->get();
        $modeGroups = [
            '传统套餐' => array_filter(ResetMode::cases(), fn (ResetMode $mode) => $mode !== ResetMode::WeeklyMonday),
            '周期限额' => [ResetMode::WeeklyMonday],
        ];

        return view('plans.form', compact('plan', 'accessGroups', 'modeGroups'));
    }

    public function update(SavePlanRequest $request, Plan $plan): RedirectResponse
    {
        app(PlanManagement::class)->update($request->user(), $plan, $request->validated());

        return redirect()->route('plans.edit', $plan)->with('status', '套餐模板已保存。');
    }

    public function updateStatus(UpdatePlanStatusRequest $request, Plan $plan): RedirectResponse
    {
        app(PlanManagement::class)->setActive($request->user(), $plan, $request->boolean('is_active'));

        return redirect()->route('plans.edit', $plan)->with('status', $plan->is_active ? '套餐模板已启用。' : '套餐模板已停用。');
    }
}
