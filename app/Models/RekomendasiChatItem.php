<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RekomendasiChatItem extends Model
{
    use HasFactory;

    protected $table = 'rekomendasi_chat_item';
    protected $primaryKey = 'id';
    public $incrementing = true;

    protected $fillable = [
        'id_rekomendasi',
        'id_sku',
        'nama_produk_snapshot',
        'jumlah',
        'atribut_custom_snapshot',
        'harga_dasar_awal_snapshot',
        'total_diskon_snapshot',
        'rincian_diskon_snapshot',
        'harga_satuan_snapshot',
        'hpp_satuan_snapshot',
        'estimasi_pengerjaan_snapshot',
        'harga_pengerjaan_snapshot',
        'total_berat_snapshot',
        'file_desain',
        'catatan',
    ];

    protected $casts = [
        'jumlah' => 'integer',
        'atribut_custom_snapshot' => 'array',
        'rincian_diskon_snapshot' => 'array',
        'harga_dasar_awal_snapshot' => 'float',
        'total_diskon_snapshot' => 'float',
        'harga_satuan_snapshot' => 'float',
        'hpp_satuan_snapshot' => 'float',
        'harga_pengerjaan_snapshot' => 'float',
        'total_berat_snapshot' => 'float',
    ];

    public function rekomendasi(): BelongsTo
    {
        return $this->belongsTo(RekomendasiChat::class, 'id_rekomendasi', 'id_rekomendasi');
    }

    public function produkSku(): BelongsTo
    {
        return $this->belongsTo(ProdukSku::class, 'id_sku', 'id_sku');
    }

    public function finishing(): HasMany
    {
        return $this->hasMany(RekomendasiChatItemFinishing::class, 'id_rekomendasi_chat_item', 'id');
    }
}
