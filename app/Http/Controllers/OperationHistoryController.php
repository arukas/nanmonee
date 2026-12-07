<?php

namespace App\Http\Controllers;

use App\Http\Requests\OperationHistoryRequest;
use App\Services\OperationHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class OperationHistoryController extends Controller
{
    public function index(OperationHistoryRequest $request, OperationHistory $history): View
    {
        return view('operations.index', $history->browse($request->validated(), false));
    }

    public function failures(OperationHistoryRequest $request, OperationHistory $history): View
    {
        return view('operations.index', $history->browse($request->validated(), true));
    }

    public function subscriptions(Request $request, OperationHistory $history): Response
    {
        abort_unless($request->isSecure(), 400);
        $filters = $request->validate(['member' => ['nullable', 'integer', 'min:1']]);
        return response()->view('operations.subscriptions', $history->subscriptionRequests($filters))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
