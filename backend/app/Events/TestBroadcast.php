<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TestBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $message
    ) {}

    public function broadcastOn(): array
    {
        return [
            new Channel('tradeflow-test'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'tradeflow.test';
    }

    public function broadcastWith(): array
    {
        return [
            'message' => $this->message,
        ];
    }
}