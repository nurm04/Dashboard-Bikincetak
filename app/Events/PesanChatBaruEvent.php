<?php

namespace App\Events;

use App\Models\PesanChat;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PesanChatBaruEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public PesanChat $pesan)
    {
        $this->pesan->loadMissing(['pengirim', 'lampiran', 'balasKe', 'rekomendasi.items.finishing']);
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('live-chat-channel'),
            // Opsional kalau mau isolasi per room:
            // new Channel('live-chat.room.' . $this->pesan->id_room),
        ];
    }

    public function broadcastAs(): string
    {
        return 'pesan.baru';
    }

    public function broadcastWith(): array
    {
        return [
            'id_room' => $this->pesan->id_room,
            'pesan' => $this->pesan->toArray(),
        ];
    }
}
