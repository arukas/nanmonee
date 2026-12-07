<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveAccessGroupRequest;
use App\Http\Requests\UpdateAccessGroupStatusRequest;
use App\Models\AccessGroup;
use App\Models\AccessGroupOperation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AccessGroupController extends Controller
{
    public function index(): View
    {
        $accessGroups = AccessGroup::query()->latest('id')->paginate(15);

        return view('access-groups.index', compact('accessGroups'));
    }

    public function create(): View
    {
        return view('access-groups.form', ['accessGroup' => new AccessGroup()]);
    }

    public function store(SaveAccessGroupRequest $request): RedirectResponse
    {
        $accessGroup = DB::transaction(
            function () use ($request): AccessGroup {
                $accessGroup = AccessGroup::create(['name' => $request->validated('name'), 'is_active' => true]);
                $this->recordOperation($request->user(), $accessGroup, 'created');

                return $accessGroup;
            },
            5
        );

        return redirect()->route('access-groups.edit', $accessGroup)->with('status', '访问组已创建。');
    }

    public function edit(AccessGroup $accessGroup): View
    {
        return view('access-groups.form', compact('accessGroup'));
    }

    public function update(SaveAccessGroupRequest $request, AccessGroup $accessGroup): RedirectResponse
    {
        DB::transaction(
            function () use ($request, $accessGroup): void {
                DB::table('access_groups')->where('id', $accessGroup->id)->update(['id' => DB::raw('id')]);
                $accessGroup->refresh();
                $before = $accessGroup->only(['name', 'is_active']);
                $accessGroup->name = $request->validated('name');

                if ($accessGroup->isDirty()) {
                    $accessGroup->save();
                    $this->recordOperation($request->user(), $accessGroup, 'updated', $before);
                }
            },
            5
        );

        return redirect()
            ->route('access-groups.edit', $accessGroup)
            ->with('status', '访问组已保存。');
    }

    public function updateStatus(UpdateAccessGroupStatusRequest $request, AccessGroup $accessGroup): RedirectResponse
    {
        DB::transaction(
            function () use ($request, $accessGroup): void {
                DB::table('access_groups')->where('id', $accessGroup->id)->update(['id' => DB::raw('id')]);
                $accessGroup->refresh();
                $before = $accessGroup->only(['name', 'is_active']);
                $accessGroup->is_active = $request->boolean('is_active');

                if ($accessGroup->isDirty()) {
                    $accessGroup->save();
                    $this->recordOperation(
                        $request->user(),
                        $accessGroup,
                        $accessGroup->is_active ? 'enabled' : 'disabled',
                        $before
                    );
                }
            },
            5
        );

        return redirect()
            ->route('access-groups.edit', $accessGroup)
            ->with('status', $accessGroup->is_active ? '访问组已启用。' : '访问组已停用。');
    }

    private function recordOperation(User $actor, AccessGroup $accessGroup, string $action, ?array $before = null): void
    {
        AccessGroupOperation::create([
            'access_group_id' => $accessGroup->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $accessGroup->only(['name', 'is_active']),
        ]);
    }
}
