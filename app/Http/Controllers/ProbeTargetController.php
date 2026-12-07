<?php

namespace App\Http\Controllers;

use App\Models\ProbeTarget;
use App\Services\ProbeTargets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Probe target管理: the addresses every active node measures latency against.
 *
 * One page, inline create and edit: the list is short by design, so a separate
 * form page would be more navigation than content.
 */
class ProbeTargetController extends Controller
{
    public function index(ProbeTargets $probes): View
    {
        $targets = $probes->targets()->get();
        $nodes = $probes->nodes()->get();
        $results = $probes->samples($targets, $nodes);

        return view('probes.index', compact('targets', 'nodes', 'results'));
    }

    public function store(Request $request, ProbeTargets $probes): RedirectResponse
    {
        $target = $probes->save(new ProbeTarget(), $request->all());

        return redirect()->route('probes.index')->with('status', '探针地址已添加：'.$target->name.'。');
    }

    public function update(Request $request, ProbeTarget $probeTarget, ProbeTargets $probes): RedirectResponse
    {
        $probes->save($probeTarget, $request->all());

        return redirect()->route('probes.index')->with('status', '探针地址已更新。');
    }

    public function destroy(ProbeTarget $probeTarget, ProbeTargets $probes): RedirectResponse
    {
        $name = $probeTarget->name;
        // Results cascade with the target, so the matrix cannot keep stale cells.
        $probes->remove($probeTarget);

        return redirect()->route('probes.index')->with('status', '已移除探针地址：'.$name.'。');
    }
}
