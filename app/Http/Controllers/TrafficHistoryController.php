<?php

namespace App\Http\Controllers;

use App\Http\Requests\TrafficHistoryRequest;
use App\Models\Node;
use App\Models\SiteResetSetting;
use App\Models\User;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TrafficHistoryController extends Controller
{
    public function index(TrafficHistoryRequest $request): View
    {
        $filters = $request->validated();
        $isAdmin = $request->user()->is_admin;
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;
        $today = CarbonImmutable::today($timezone);
        $range = $filters['range'] ?? 'recent7';
        [$start, $end] = match ($range) {
            'recent7' => [$today->subDays(6)->toDateString(), $today->toDateString()],
            'recent30' => [$today->subDays(29)->toDateString(), $today->toDateString()],
            'month' => [$filters['month'].'-01', CarbonImmutable::createFromFormat('!Y-m', $filters['month'], $timezone)->endOfMonth()->toDateString()],
            'custom' => [$filters['start'], $filters['end']],
        };
        $memberId = $isAdmin ? ($filters['user_id'] ?? null) : $request->user()->id;
        $nodeId = $isAdmin ? ($filters['node_id'] ?? null) : null;
        $query = DB::table('traffic_daily_usages as traffic')
            ->select('traffic.usage_date', 'traffic.user_id', 'traffic.node_id', 'traffic.upload_bytes', 'traffic.download_bytes')
            ->whereBetween('traffic.usage_date', [$start, $end])
            ->when($memberId !== null, fn ($query) => $query->where('traffic.user_id', $memberId))
            ->when($nodeId !== null, fn ($query) => $query->where('traffic.node_id', $nodeId))
            ->orderByDesc('traffic.usage_date')->orderBy('traffic.id');
        if ($isAdmin) {
            $query->join('users', 'users.id', '=', 'traffic.user_id')->join('nodes', 'nodes.id', '=', 'traffic.node_id')
                ->addSelect('users.name as member_name', 'users.username', 'nodes.name as node_name');
        }

        $zero = ['upload_bytes' => '0', 'download_bytes' => '0', 'total_bytes' => '0'];
        $totals = $zero;
        $groups = ['daily' => [], 'members' => [], 'nodes' => []];
        // One SELECT keeps every breakdown on the same snapshot; SQL SUM can overflow 64-bit counters.
        // shortcut: Group in memory for this small site; use stored aggregates if request times grow.
        foreach ($query->cursor() as $row) {
            $totals = $this->add($totals, $row);
            $groups['daily'][$row->usage_date] = $this->add($groups['daily'][$row->usage_date] ?? ['label' => $row->usage_date, ...$zero], $row);
            if ($isAdmin) {
                $groups['members'][$row->user_id] = $this->add($groups['members'][$row->user_id] ?? ['label' => $row->member_name, 'username' => $row->username, 'id' => $row->user_id, ...$zero], $row);
                $groups['nodes'][$row->node_id] = $this->add($groups['nodes'][$row->node_id] ?? ['label' => $row->node_name, 'id' => $row->node_id, ...$zero], $row);
            }
        }
        ksort($groups['members']);
        ksort($groups['nodes']);
        $tables = [];
        foreach ($groups as $name => $rows) {
            $page = (int) ($filters[$name.'_page'] ?? 1);
            $tables[$name] = (new LengthAwarePaginator(array_slice(array_values($rows), ($page - 1) * 15, 15), count($rows), 15, $page, [
                'path' => route('traffic.history'), 'pageName' => $name.'_page',
            ]))->appends($filters);
        }

        return view('traffic.history', [
            'isAdmin' => $isAdmin, 'range' => $range, 'start' => $start, 'end' => $end, 'timezone' => $timezone,
            'month' => $filters['month'] ?? $today->format('Y-m'), 'memberId' => $memberId, 'nodeId' => $nodeId,
            'totals' => $totals, 'tables' => $tables,
            'members' => $isAdmin ? User::where('is_admin', false)->orderBy('id')->get(['id', 'name', 'username']) : collect(),
            'nodes' => $isAdmin ? Node::orderBy('id')->get(['id', 'name']) : collect(),
        ]);
    }

    private function add(array $totals, object $row): array
    {
        $upload = BigInteger::of($totals['upload_bytes'])->plus($row->upload_bytes);
        $download = BigInteger::of($totals['download_bytes'])->plus($row->download_bytes);

        return [...$totals, 'upload_bytes' => (string) $upload, 'download_bytes' => (string) $download, 'total_bytes' => (string) $upload->plus($download)];
    }
}
