<?php

namespace App\Http\Controllers;

use App\Http\Requests\OperationHistoryRequest;
use App\Models\SiteResetSetting;
use App\Services\OperationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OperationHistoryController extends Controller
{
    public function index(OperationHistoryRequest $request, OperationHistory $history): View
    {
        return $this->show($request, $history, false);
    }

    public function failures(OperationHistoryRequest $request, OperationHistory $history): View
    {
        return $this->show($request, $history, true);
    }

    public function subscriptions(Request $request): Response
    {
        abort_unless($request->isSecure(), 400);
        $filters = $request->validate(['member' => ['nullable', 'integer', 'min:1']]);
        $member = $filters['member'] ?? null;
        $records = DB::table('subscription_request_logs as logs')->leftJoin('users', 'users.id', '=', 'logs.user_id')
            ->when($member !== null, fn ($query) => $query->where('logs.user_id', $member))
            ->select('logs.*', 'users.username')->orderByDesc('logs.id')->paginate(25)->appends($filters);
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;

        return response()->view('operations.subscriptions', compact('records', 'member', 'timezone'))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    private function show(OperationHistoryRequest $request, OperationHistory $history, bool $failures): View
    {
        $filters = $request->validated();
        if (! $failures && ! empty($filters['object_id']) && empty($filters['type'])) {
            throw ValidationException::withMessages(['type' => '按对象编号查询时，请同时选择对象类型。'])->redirectTo(route('operations.index'));
        }
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;
        $query = $failures ? $history->failures() : $history->operations();
        $query->when($filters['type'] ?? null, fn ($query, $type) => $query->where('records.type', $type));
        if (! $failures) {
            $query->when($filters['object_id'] ?? null, fn ($query, $id) => $query->where('records.object_id', $id))
                ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('records.action', $action));
        }
        if (! empty($filters['start'])) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['start'], $timezone)->utc();
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['end'], $timezone)->addDay()->utc();
            $query->where('records.created_at', '>=', $start)->where('records.created_at', '<', $end);
        }
        $records = $query->orderByDesc('records.created_at')->orderBy('records.type')->orderByDesc('records.id')
            ->paginate(15)->appends($filters);
        if (! $failures) {
            $records->through(function ($record) use ($history) {
                $record->changes = $history->changes($record);
                unset($record->values_before, $record->values_after);

                return $record;
            });
        }

        return view('operations.index', compact('records', 'filters', 'failures', 'timezone'));
    }
}
