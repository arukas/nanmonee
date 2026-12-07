<?php

namespace App\NodeApi;

use App\Services\TrafficAccounting;
use Illuminate\Http\JsonResponse;

class TrafficReportController
{
    public function __invoke(TrafficReportRequest $request, TrafficAccounting $accounting): JsonResponse
    {
        $batch = $accounting->receive($request->attributes->get('authenticated_node'), $request->report());

        return response()->json(['protocol' => 'nanmonee-traffic-v1', 'batch_id' => $batch->batch_id])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
