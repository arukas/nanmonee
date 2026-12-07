<?php

namespace App\Console\Commands;

use App\Jobs\RefreshVpsNetwork;
use App\Models\Vps;
use Illuminate\Console\Command;

class RefreshVpsNetworks extends Command
{
    protected $signature = 'vps:refresh-network {vps? : Check this VPS even if it has no snapshot}';

    protected $description = 'Queue public network checks for previously checked VPS records';

    public function handle(): int
    {
        $id = $this->argument('vps');
        if ($id !== null) {
            $vps = ctype_digit($id) && strlen($id) <= 18 ? Vps::find((int) $id) : null;
            if ($vps === null) {
                $this->error('VPS not found.');

                return self::FAILURE;
            }

            RefreshVpsNetwork::dispatch($vps->id, $vps->public_address);
        } else {
            Vps::query()->where('is_active', true)->whereNotNull('network_snapshot')->select('id', 'public_address')
                ->eachById(fn (Vps $vps) => RefreshVpsNetwork::dispatch($vps->id, $vps->public_address));
        }

        return self::SUCCESS;
    }
}
