<?php

namespace App\Services;

use App\Enums\ProbeType;
use App\Models\Node;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection as ResultGroups;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProbeTargets
{
    public function targets(): Builder
    {
        return ProbeTarget::query()->orderBy('sort_order')->orderBy('id');
    }

    public function nodes(): Builder
    {
        return Node::query()->with('vps')->where('is_active', true)->orderBy('id');
    }

    public function samples(Collection $targets, Collection $nodes): ResultGroups
    {
        return ProbeResult::query()
            ->whereIn('probe_target_id', $targets->modelKeys())
            ->whereIn('node_id', $nodes->modelKeys())
            ->get()
            ->groupBy('probe_target_id');
    }

    public function save(ProbeTarget $target, array $input): ProbeTarget
    {
        $data = $this->validated($input, $target->exists ? $target : null);
        try {
            DB::transaction(fn () => $target->fill($data)->save(), 5);
        } catch (UniqueConstraintViolationException) {
            abort(422, '同样的目标与协议已存在。');
        }

        return $target;
    }

    public function remove(ProbeTarget $target): void
    {
        DB::transaction(fn () => $target->delete(), 5);
    }

    private function validated(array $input, ?ProbeTarget $target): array
    {
        $input = [
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0,
            ...$input,
            'is_active' => filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        $data = Validator::validate($input, [
            'name' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::enum(ProbeType::class)],
            'target' => ['required', 'string', 'max:255'],
            'interval_seconds' => ['required', 'integer', 'between:10,3600'],
            'timeout_ms' => ['required', 'integer', 'between:500,10000'],
            'sort_order' => ['required', 'integer', 'between:0,65535'],
            'is_active' => ['required', 'boolean'],
        ]);

        $type = ProbeType::from($data['type']);
        $value = trim($data['target']);

        // ICMP takes a bare host. Everything else may carry an explicit port,
        // otherwise the type's default port applies at probe time.
        if ($type === ProbeType::Icmp) {
            abort_if(str_contains($value, ':'), 422, 'ICMP 目标只填主机或地址，不带端口。');
            abort_unless(preg_match(ProbeTarget::HOST_PATTERN, $value) === 1 || filter_var($value, FILTER_VALIDATE_IP) !== false, 422, '目标地址格式不正确。');
        } else {
            $parts = explode(':', $value, 2);
            abort_unless(preg_match(ProbeTarget::HOST_PATTERN, $parts[0]) === 1 || filter_var($parts[0], FILTER_VALIDATE_IP) !== false, 422, '目标主机格式不正确。');
            if (isset($parts[1])) {
                abort_unless(preg_match('/\A(?:[1-9][0-9]{0,4})\z/', $parts[1]) === 1 && (int) $parts[1] <= 65535, 422, '端口必须介于 1 和 65535。');
            }
        }

        $value = strtolower($value);

        // The unique index covers (type, target); surface it as a validation
        // error instead of a database exception.
        $duplicate = ProbeTarget::query()
            ->where('type', $type)->where('target', $value)
            ->when($target !== null, fn ($query) => $query->whereKeyNot($target->id))
            ->exists();
        abort_if($duplicate, 422, '同样的目标与协议已存在。');

        return [
            'name' => $data['name'],
            'type' => $type,
            'target' => $value,
            'interval_seconds' => (int) $data['interval_seconds'],
            'timeout_ms' => (int) $data['timeout_ms'],
            'sort_order' => (int) $data['sort_order'],
            'is_active' => $data['is_active'],
        ];
    }
}
