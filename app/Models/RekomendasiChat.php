<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RekomendasiChat extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'rekomendasi_chat';
    protected $primaryKey = 'id_rekomendasi';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_rekomendasi',
        'id_pesan_chat',
        'id_room',
        'id_staf',
        'status_respon',
        'id_penawaran_terkait',
        'id_pesan_terkait',
        'kode_voucher',
        'diskon_voucher_nominal',
        'ekspedisi_nama',
        'ekspedisi_layanan',
        'harga_ongkir',
        'catatan_rekomendasi',
    ];

    protected $casts = [
        'diskon_voucher_nominal' => 'float',
        'harga_ongkir' => 'integer',
    ];

    public function pesan(): BelongsTo
    {
        return $this->belongsTo(PesanChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(RoomChat::class, 'id_room', 'id_room');
    }

    public function staf(): BelongsTo
    {
        return $this->belongsTo(Staf::class, 'id_staf', 'id_staf');
    }

    public function penawaranTerkait(): BelongsTo
    {
        return $this->belongsTo(Penawaran::class, 'id_penawaran_terkait', 'id_penawaran');
    }

    public function pesanTerkait(): BelongsTo
    {
        return $this->belongsTo(Pesan::class, 'id_pesan_terkait', 'id_pesan');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RekomendasiChatItem::class, 'id_rekomendasi', 'id_rekomendasi');
    }
}
