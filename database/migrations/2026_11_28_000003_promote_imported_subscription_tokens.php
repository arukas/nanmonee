<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            // Both token columns use the same encryption key. Copy the ciphertext and let the primary constraints reject incomplete or duplicate credentials.
            DB::table('member_credentials')
                ->whereNotNull('legacy_subscription_token')
                ->orWhereNotNull('legacy_subscription_token_hash')
                ->update([
                    'subscription_token' => DB::raw('legacy_subscription_token'),
                    'subscription_token_hash' => DB::raw('legacy_subscription_token_hash'),
                    'subscription_version' => DB::raw('subscription_version + 1'),
                    'subscription_rotated_at' => $now,
                    'updated_at' => $now,
                ]);

            Schema::table('member_credentials', function (Blueprint $table): void {
                $table->dropUnique(['legacy_subscription_token_hash']);
                $table->dropColumn(['legacy_subscription_token', 'legacy_subscription_token_hash']);
            });
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the pre-migration credentials from a backup to recover the replaced tokens.');
    }
};
