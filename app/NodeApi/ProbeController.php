<?php

namespace App\NodeApi;

use App\Models\Node;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Serves the probe target list and accepts the latency a node measured.
 *
 * Targets are global rather than per node, so `index` takes no node filter and
 * the node simply measures what it is given.
 */
class ProbeController
{
    public function index(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('authenticated_node');

        $targets = ProbeTarget::query()->active()
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'type', 'target', 'interval_seconds', 'timeout_ms']);

        $response = response()->json([
            'targets' => $targets->map(function (ProbeTarget $target): array {
                $endpoint = $target->endpoint();

                return [
                    'id' => $target->id,
                    'name' => $target->name,
                    'type' => $target->type->value,
                    'host' => $endpoint['host'],
                    'port' => $endpoint['port'],
                    'interval_seconds' => $target->interval_seconds,
                    'timeout_ms' => $target->timeout_ms,
                ];
            })->all(),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');

        // Keep the node's liveness authoritative for this pull too.
        Node::query()->whereKey($node->id)->toBase()->update(['last_seen_at' => now()]);

        return $response;
    }

    public function report(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('authenticated_node');

        $data = $request->validate([
            'results' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'results.*' => ['required', 'array:target_id,latency_ms,error,sampled_at'],
            'results.*.target_id' => ['required', 'integer:strict', 'min:1'],
            'results.*.latency_ms' => ['present', 'nullable', 'integer:strict', 'between:0,60000'],
            'results.*.error' => ['present', 'nullable', 'string', 'max:120'],
            'results.*.sampled_at' => ['required', 'integer:strict', 'min:'.now()->subMinutes(30)->timestamp, 'max:'.now()->addMinute()->timestamp],
        ]);

        // Only targets that are still active may be written, so a target removed
        // mid-flight cannot resurrect a row.
        $known = ProbeTarget::query()->active()->pluck('id')->all();
        $rows = [];
        $now = now();
        foreach ($data['results'] as $result) {
            if (! in_array($result['target_id'], $known, true)) {
                continue;
            }
            // A latency without an error is a success; an error without latency is
            // a failure. Both present is contradictory, so drop the sample.
            if ($result['latency_ms'] !== null && $result['error'] !== null) {
                continue;
            }
            $rows[] = [
                'probe_target_id' => $result['target_id'],
                'node_id' => $node->id,
                'latency_ms' => $result['latency_ms'],
                'error' => $result['error'],
                'sampled_at' => gmdate('Y-m-d H:i:s', $result['sampled_at']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::transaction(function () use ($rows): void {
                // Keep the newest sample per pair: a delayed report must never
                // overwrite a fresher measurement, so the update is conditional on
                // the incoming timestamp being newer than the stored one.
                foreach ($rows as $row) {
                    $updated = ProbeResult::query()
                        ->where('probe_target_id', $row['probe_target_id'])
                        ->where('node_id', $row['node_id'])
                        ->where('sampled_at', '<', $row['sampled_at'])
                        ->toBase()
                        ->update([
                            'latency_ms' => $row['latency_ms'],
                            'error' => $row['error'],
                            'sampled_at' => $row['sampled_at'],
                            'updated_at' => $row['updated_at'],
                        ]);

                    if ($updated === 0) {
                        ProbeResult::query()->insertOrIgnore([$row]);
                    }
                }
            }, 5);
        }

        Node::query()->whereKey($node->id)->toBase()->update(['last_seen_at' => now()]);

        return response()->json(['accepted' => count($rows)])
            ->header('Cache-Control', 'no-store, private');
    }
}
