<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            foreach (['telecom_route', 'unicom_route', 'mobile_route'] as $field) {
                $table->string($field, 16)->nullable();
            }
            $table->unsignedInteger('ingress_mbps')->nullable();
            $table->unsignedInteger('egress_mbps')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vps', fn (Blueprint $table) => $table->dropColumn([
            'telecom_route', 'unicom_route', 'mobile_route', 'ingress_mbps', 'egress_mbps',
        ]));
    }
};
