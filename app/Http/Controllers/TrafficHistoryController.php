<?php

namespace App\Http\Controllers;

use App\Http\Requests\TrafficHistoryRequest;
use App\Models\Node;
use App\Models\User;
use App\Services\TrafficHistory;
use Illuminate\View\View;

class TrafficHistoryController extends Controller
{
    public function index(TrafficHistoryRequest $request, TrafficHistory $history): View
    {
        $report = $history->report($request->user(), $request->validated());

        return view('traffic.history', [
            ...$report,
            'members' => $report['isAdmin'] ? User::where('is_admin', false)->orderBy('id')->get(['id', 'name', 'username']) : collect(),
            'nodes' => $report['isAdmin'] ? Node::orderBy('id')->get(['id', 'name']) : collect(),
        ]);
    }
}
