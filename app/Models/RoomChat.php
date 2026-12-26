<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RoomChat extends Model
{
    use HasFactory;

    protected $table = 'room_chat';
    protected $primaryKey = 'id_room';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_room',
        'id_customer',
        'id_staf',
        'status_penanganan',
        'diambil_pada',
        'id_riwayat_aktif',
        'status',
        'id_pesan_chat_terakhir',
        'ringkasan_pesan_terakhir',
        'waktu_pesan_terakhir',
        'belum_dibaca_customer',
        'belum_dibaca_staf',
    ];

    protected $casts = [
        'diambil_pada' => 'datetime',
        'waktu_pesan_terakhir' => 'datetime',
        'belum_dibaca_customer' => 'integer',
        'belum_dibaca_staf' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'id_customer', 'id_customer');
    }

    public function staf(): BelongsTo
    {
        return $this->belongsTo(Staf::class, 'id_staf', 'id_staf');
    }

    public function riwayatAktif(): BelongsTo
    {
        return $this->belongsTo(RiwayatPenangananRoomChat::class, 'id_riwayat_aktif', 'id_riwayat');
    }

    public function riwayatPenanganan(): HasMany
    {
        return $this->hasMany(RiwayatPenangananRoomChat::class, 'id_room', 'id_room')
            ->latest('created_at');
    }

    public function pesan(): HasMany
    {
        return $this->hasMany(PesanChat::class, 'id_room', 'id_room');
    }

    public function pesanTerakhir(): BelongsTo
    {
        return $this->belongsTo(PesanChat::class, 'id_pesan_chat_terakhir', 'id_pesan_chat');
    }

    public function rekomendasi(): HasMany
    {
        return $this->hasMany(RekomendasiChat::class, 'id_room', 'id_room');
    }

    public function rekomendasiTerakhir(): HasOne
    {
        return $this->hasOne(RekomendasiChat::class, 'id_room', 'id_room')->latestOfMany();
    }
}
