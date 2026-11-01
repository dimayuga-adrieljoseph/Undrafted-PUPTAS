<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ApplicantQueueUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  string  $stage           The applicant stage (max 100 chars)
     * @param  string  $pipeline_status The current pipeline status
     * @param  int     $application_id  The application ID (positive integer)
     */
    public function __construct(
        public readonly string $stage,
        public readonly string $pipeline_status,
        public readonly int $application_id,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("applicant-queue.{$this->stage}"),
        ];
    }

    /**
     * Get the data to broadcast.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'stage'           => $this->stage,
            'pipeline_status' => $this->pipeline_status,
            'application_id'  => $this->application_id,
        ];
    }
}
