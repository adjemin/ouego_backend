<?php

namespace App\Events;

use App\Models\DriverWithdrawal;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Diffusé sur private-drivers.{id} à chaque changement de statut d'un retrait, pour que l'app se mette à jour. */
class WithdrawalStatusUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public string $channel;

    public array $payload;

    public function __construct(DriverWithdrawal $withdrawal)
    {
        $this->channel = 'drivers.'.$withdrawal->driver_id;
        $this->payload = [
            'withdrawal_id' => $withdrawal->id,
            'reference' => $withdrawal->reference,
            'status' => $withdrawal->status,
            'amount' => $withdrawal->amount,
        ];
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return 'withdrawal.status.updated';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
