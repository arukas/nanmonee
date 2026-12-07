<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavePlanRequest;
use App\Http\Requests\UpdatePlanStatusRequest;
use App\Models\Plan;
use App\Models\PlanOperation;
use App\Models\AccessGroup;
use App\Models\User;
use App\Services\AccessGroupSelection;
use App\Services\MemberAssignmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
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
        return view('plans.form', ['plan' => new Plan(), 'accessGroups' => AccessGroup::where('is_active', true)->orderBy('name')->orderBy('id')->get()]);
    }

    public function store(SavePlanRequest $request): RedirectResponse
    {
        $plan = DB::transaction(function () use ($request): Plan {
            $plan = Plan::create([...$this->planData($request), 'is_active' => true]);
            $ids = app(AccessGroupSelection::class)->validate($request->validated('access_group_ids') ?? [], []);
            $plan->accessGroups()->sync($ids);
            $this->recordOperation($request->user(), $plan, 'created');

            return $plan;
        }, 5);

        return redirect()->route('plans.edit', $plan)->with('status', '套餐模板已创建。');
    }

    public function edit(Plan $plan): View
    {
        $ids = $plan->accessGroups()->pluck('access_groups.id')->all();
        $accessGroups = AccessGroup::where('is_active', true)->orWhereIn('id', $ids)->orderBy('name')->orderBy('id')->get();

        return view('plans.form', compact('plan', 'accessGroups'));
    }

    public function update(SavePlanRequest $request, Plan $plan): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan): void {
            // Acquire SQLite's writer lock before reading bindings and group status.
            DB::table('plans')->where('id', $plan->id)->update(['id' => DB::raw('id')]);
            $plan->refresh();
            $before = $this->snapshot($plan);
            $ids = array_key_exists('access_group_ids', $request->validated())
                ? app(AccessGroupSelection::class)->validate($request->validated('access_group_ids') ?? [], $before['access_group_ids'])
                : $before['access_group_ids'];
            $plan->fill($this->planData($request));
            $resetModeChanged = $plan->isDirty('reset_mode');

            if ($plan->isDirty() || $ids !== $before['access_group_ids']) {
                $plan->save();
                $plan->accessGroups()->sync($ids);
                if ($resetModeChanged) {
                    app(MemberAssignmentService::class)->rescheduleForPlan($plan);
                }
                $this->recordOperation($request->user(), $plan, 'updated', $before);
            }
        }, 5);

        return redirect()->route('plans.edit', $plan)->with('status', '套餐模板已保存。');
    }

    public function updateStatus(UpdatePlanStatusRequest $request, Plan $plan): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan): void {
            DB::table('plans')->where('id', $plan->id)->update(['id' => DB::raw('id')]);
            $plan->refresh();
            $before = $this->snapshot($plan);
            $plan->is_active = $request->boolean('is_active');

            if ($plan->isDirty()) {
                $plan->save();
                $this->recordOperation($request->user(), $plan, $plan->is_active ? 'enabled' : 'disabled', $before);
            }
        }, 5);

        return redirect()->route('plans.edit', $plan)->with('status', $plan->is_active ? '套餐模板已启用。' : '套餐模板已停用。');
    }

    private function planData(SavePlanRequest $request): array
    {
        return [
            'name' => $request->validated('name'),
            'quota_gib' => $request->boolean('quota_unlimited') ? null : (int) $request->validated('quota_gib'),
            'reset_mode' => $request->validated('reset_mode'),
        ];
    }

    private function recordOperation(User $actor, Plan $plan, string $action, ?array $before = null): void
    {
        PlanOperation::create([
            'plan_id' => $plan->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($plan),
        ]);
    }

    private function snapshot(Plan $plan): array
    {
        return [...$plan->only(['name', 'quota_gib', 'reset_mode', 'is_active']),
            'access_group_ids' => $plan->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all()];
    }
}
