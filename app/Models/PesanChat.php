<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PesanChat extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'pesan_chat';
    protected $primaryKey = 'id_pesan_chat';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_pesan_chat',
        'id_room',
        'id_pengirim_user',
        'tipe_pengirim',
        'jenis_pesan',
        'isi_pesan',
        'balas_ke_id_pesan_chat',
        'latitude',
        'longitude',
        'nama_lokasi',
        'alamat_lokasi',
        'waktu_terkirim',
        'waktu_dibaca',
        'waktu_diedit',
    ];

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'waktu_terkirim' => 'datetime',
        'waktu_dibaca' => 'datetime',
        'waktu_diedit' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(RoomChat::class, 'id_room', 'id_room');
    }

    public function pengirim(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_pengirim_user', 'id');
    }

    public function balasKe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'balas_ke_id_pesan_chat', 'id_pesan_chat')
            ->withTrashed();
    }

    public function balasan(): HasMany
    {
        return $this->hasMany(self::class, 'balas_ke_id_pesan_chat', 'id_pesan_chat');
    }

    public function lampiran(): HasMany
    {
        return $this->hasMany(LampiranChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }

    public function bintang(): HasMany
    {
        return $this->hasMany(PesanBintangChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }

    public function dibacaOleh(): HasMany
    {
        return $this->hasMany(BacaPesanChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }

    public function rekomendasi(): HasOne
    {
        return $this->hasOne(RekomendasiChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }
}
