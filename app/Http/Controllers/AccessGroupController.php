<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveAccessGroupRequest;
use App\Http\Requests\UpdateAccessGroupStatusRequest;
use App\Models\AccessGroup;
use App\Services\AccessGroupManagement;
use Illuminate\Http\RedirectResponse;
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
        $accessGroup = app(AccessGroupManagement::class)->create($request->user(), $request->validated('name'));

        return redirect()->route('access-groups.edit', $accessGroup)->with('status', '访问组已创建。');
    }

    public function edit(AccessGroup $accessGroup): View
    {
        return view('access-groups.form', compact('accessGroup'));
    }

    public function update(SaveAccessGroupRequest $request, AccessGroup $accessGroup): RedirectResponse
    {
        app(AccessGroupManagement::class)->rename($request->user(), $accessGroup, $request->validated('name'));

        return redirect()->route('access-groups.edit', $accessGroup)->with('status', '访问组已保存。');
    }

    public function updateStatus(UpdateAccessGroupStatusRequest $request, AccessGroup $accessGroup): RedirectResponse
    {
        app(AccessGroupManagement::class)->setActive($request->user(), $accessGroup, $request->boolean('is_active'));

        return redirect()->route('access-groups.edit', $accessGroup)->with('status', $accessGroup->is_active ? '访问组已启用。' : '访问组已停用。');
    }
}
