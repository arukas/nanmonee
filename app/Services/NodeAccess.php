<?php

namespace App\Services;

use App\Models\MemberAssignment;
use App\Models\MemberCredential;
use App\Models\Node;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class NodeAccess
{
    public function members(Node $node): Collection
    {
        return MemberCredential::query()
            ->select(['member_credentials.user_id', 'member_credentials.connection_uuid'])
            ->whereExists($this->memberships()
                ->whereColumn('member_assignments.user_id', 'member_credentials.user_id')
                ->where('access_group_node.node_id', $node->id))
            ->orderBy('member_credentials.user_id')->get();
    }

    public function nodes(MemberCredential $credential): Collection
    {
        return $this->nodesQuery($credential)->get();
    }

    public function nodesQuery(MemberCredential $credential): \Illuminate\Database\Eloquent\Builder
    {
        return Node::query()->with('vps')->where('is_active', true)
            ->whereHas('vps', fn ($query) => $query->where('is_active', true))
            ->whereExists($this->memberships()
                ->where('member_assignments.user_id', $credential->user_id)
                ->whereColumn('access_group_node.node_id', 'nodes.id'))
            ->orderBy('sort_order')->orderBy('id');
    }

    private function memberships(): Builder
    {
        return DB::table('users')->selectRaw('1')
            ->join('member_assignments', 'member_assignments.user_id', '=', 'users.id')
            ->join('plans', 'plans.id', '=', 'member_assignments.plan_id')
            ->join('access_group_plan', 'access_group_plan.plan_id', '=', 'plans.id')
            ->join('access_groups', 'access_groups.id', '=', 'access_group_plan.access_group_id')
            ->join('access_group_node', 'access_group_node.access_group_id', '=', 'access_groups.id')
            ->where('access_groups.is_active', true)
            ->where('users.is_admin', false)
            ->where('users.is_active', true)
            ->whereNull('member_assignments.revoked_at')
            ->where(fn ($query) => $query->whereNull('member_assignments.expires_at')->orWhere('member_assignments.expires_at', '>', now()))
            ->where(fn ($query) => $query->whereNull('plans.quota_gib')
                // Cast to 64-bit integer so PostgreSQL INT4 * BYTES_PER_GIB does not overflow,
                // and subtract before comparing so two large byte counters cannot overflow their sum.
                ->orWhereRaw('member_assignments.upload_bytes < (CAST(plans.quota_gib AS BIGINT) * '.MemberAssignment::BYTES_PER_GIB.') - member_assignments.download_bytes'));
    }
}
