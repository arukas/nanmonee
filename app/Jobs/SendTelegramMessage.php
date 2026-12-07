<?php

namespace App\Jobs;

use App\Models\TelegramDelivery;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SendTelegramMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 6;

    public int $timeout = 30;

    public function __construct(public readonly int $deliveryId)
    {
    }

    public function handle(TelegramDeliveryService $deliveries): void
    {
        $result = $deliveries->send($this->deliveryId);

        if ($result['outcome'] === 'retry') {
            $this->release($result['delay']);
        }
    }

    public function backoff(): array
    {
        return [5, 15, 60, 120, 300];
    }

    public function failed(?Throwable $exception): void
    {
        TelegramDelivery::query()
            ->whereKey($this->deliveryId)
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update([
                'status' => TelegramDelivery::STATUS_FAILED,
                'error_code' => 'retries_exhausted',
                'updated_at' => now(),
            ]);
    }
}
