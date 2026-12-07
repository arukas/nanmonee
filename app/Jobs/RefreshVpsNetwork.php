<?php

namespace App\Jobs;

use App\Models\Vps;
use App\Services\VpsNetworkLookup;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshVpsNetwork implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $vpsId, public readonly string $address)
    {
    }

    public function uniqueId(): string
    {
        return $this->vpsId.':'.$this->address;
    }

    public function handle(VpsNetworkLookup $lookup): void
    {
        $query = Vps::query()->whereKey($this->vpsId)->where('public_address', $this->address);
        $vps = (clone $query)->first(['network_snapshot']);
        if ($vps === null) {
            return;
        }

        $snapshot = $lookup->check($this->address, $vps->network_snapshot);
        $query->toBase()->update(['network_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
    }
}
