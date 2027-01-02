<?php

namespace App\Jobs;

use App\Services\CentrifugoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class PublishCentrifugoEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [2, 5, 15];

    public function __construct(
        public string $channel,
        public string $name,
        public array $data,
    ) {
        // Use the default queue so existing workers process realtime publishes.
    }

    public function handle(CentrifugoService $centrifugo): void
    {
        if (! $centrifugo->publishRaw($this->channel, $this->name, $this->data)) {
            throw new \RuntimeException('Centrifugo publish failed for ' . $this->name);
        }
    }
}
