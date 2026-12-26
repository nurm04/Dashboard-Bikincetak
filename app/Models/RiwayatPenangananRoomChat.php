<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiwayatPenangananRoomChat extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'riwayat_penanganan_room_chat';
    protected $primaryKey = 'id_riwayat';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_riwayat',
        'id_room',
        'id_staf',
        'aksi',
        'status_sebelumnya',
        'status_sesudahnya',
        'dilakukan_oleh_user_id',
        'alasan',
        'mulai_ditangani_pada',
        'selesai_ditangani_pada',
    ];

    protected $casts = [
        'mulai_ditangani_pada' => 'datetime',
        'selesai_ditangani_pada' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(RoomChat::class, 'id_room', 'id_room');
    }

    public function staf(): BelongsTo
    {
        return $this->belongsTo(Staf::class, 'id_staf', 'id_staf');
    }

    public function dilakukanOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dilakukan_oleh_user_id', 'id');
    }
}
