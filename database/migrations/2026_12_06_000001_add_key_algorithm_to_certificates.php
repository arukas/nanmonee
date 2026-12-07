<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table): void {
            $table->string('key_algorithm', 20)->nullable()->after('source');
        });

        DB::table('certificates')
            ->whereIn('source', ['self_signed', 'dns_01'])
            ->whereNull('key_algorithm')
            ->update(['key_algorithm' => 'ecdsa_p384']);
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table): void {
            $table->dropColumn('key_algorithm');
        });
    }
};
