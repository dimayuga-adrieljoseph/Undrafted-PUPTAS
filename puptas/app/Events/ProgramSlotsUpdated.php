<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ProgramSlotsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  int  $program_id  Positive integer identifying the program
     * @param  int  $slots       Current available slots (>= 0)
     */
    public function __construct(
        public readonly int $program_id,
        public readonly int $slots,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('program-slots'),
        ];
    }

    /**
     * Get the data to broadcast with the event.
     *
     * @return array<string, int>
     */
    public function broadcastWith(): array
    {
        return [
            'program_id' => $this->program_id,
            'slots'      => $this->slots,
        ];
    }
}
