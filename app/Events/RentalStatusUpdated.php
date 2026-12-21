<?php

namespace App\Events;

use App\Models\Rental;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Une réservation change de statut : l'app du client et celle du chauffeur rechargent la réservation. */
class RentalStatusUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public array $channels;

    public array $payload;

    public function __construct(Rental $rental)
    {
        $this->channels = ["customers.{$rental->customer_id}", "drivers.{$rental->driver_id}"];
        $this->payload = ['rental_id' => $rental->id, 'reference' => $rental->reference, 'status' => $rental->status];
    }

    public function broadcastOn(): array
    {
        return array_map(fn (string $channel) => new PrivateChannel($channel), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'rental.status.updated';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
