<?php

namespace App\Services;

use App\Models\MemberCredential;
use App\Models\MemberCredentialOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberCredentialService
{
    public function forTokenExport(User $member): MemberCredential
    {
        return $member->credential()->firstOrFail();
    }

    public function create(User $actor, User $member): void
    {
        DB::transaction(function () use ($actor, $member): void {
            $this->lockMember($member);
            if (MemberCredential::where('user_id', $member->id)->exists()) {
                return;
            }

            $token = bin2hex(random_bytes(32));
            $credential = new MemberCredential();
            $credential->forceFill([
                'user_id' => $member->id,
                'connection_uuid' => (string) Str::uuid(),
                'subscription_token' => $token,
                'subscription_token_hash' => hash('sha256', $token),
                'connection_version' => 1,
                'subscription_version' => 1,
                'connection_rotated_at' => now(),
                'subscription_rotated_at' => now(),
            ])->save();
            $this->record($actor, $credential, 'created', null);
        }, 5);
    }

    public function rotate(User $actor, User $member, int $subscriptionVersion, int $connectionVersion): void
    {
        DB::transaction(function () use ($actor, $member, $subscriptionVersion, $connectionVersion): void {
            $this->lockMember($member);
            $credential = MemberCredential::where('user_id', $member->id)->first();
            if (! $credential || $credential->subscription_version !== $subscriptionVersion || $credential->connection_version !== $connectionVersion) {
                throw ValidationException::withMessages(['version' => '凭证尚未生成或已被更新，请刷新页面后重新确认。']);
            }

            $before = $this->snapshot($credential);
            $token = bin2hex(random_bytes(32));
            $rotatedAt = now();
            $credential->forceFill([
                'connection_uuid' => (string) Str::uuid(),
                'subscription_token' => $token,
                'subscription_token_hash' => hash('sha256', $token),
                'connection_version' => $connectionVersion + 1,
                'subscription_version' => $subscriptionVersion + 1,
                'connection_rotated_at' => $rotatedAt,
                'subscription_rotated_at' => $rotatedAt,
            ])->save();
            $this->record($actor, $credential, 'credentials_reset', $before);
        }, 5);
    }

    private function lockMember(User $member): void
    {
        // SQLite ignores FOR UPDATE; serialize credential and member changes before reading.
        DB::table('users')->where('id', $member->id)->update(['id' => DB::raw('id')]);
        abort_if($member->fresh()?->is_admin ?? true, 403);
    }

    private function snapshot(MemberCredential $credential): array
    {
        return $credential->only(['user_id', 'connection_version', 'subscription_version', 'connection_rotated_at', 'subscription_rotated_at']);
    }

    private function record(User $actor, MemberCredential $credential, string $action, ?array $before): void
    {
        MemberCredentialOperation::create([
            'credential_id' => $credential->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($credential),
        ]);
    }
}
