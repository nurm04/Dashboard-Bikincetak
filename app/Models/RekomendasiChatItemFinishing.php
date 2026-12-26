<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RekomendasiChatItemFinishing extends Model
{
    use HasFactory;

    protected $table = 'rekomendasi_chat_item_finishing';
    protected $primaryKey = 'id';
    public $incrementing = true;

    protected $fillable = [
        'id_rekomendasi_chat_item',
        'id_sku_finishing',
        'nama_finishing_snapshot',
        'harga_finishing_snapshot',
        'hpp_finishing_snapshot',
    ];

    protected $casts = [
        'harga_finishing_snapshot' => 'float',
        'hpp_finishing_snapshot' => 'float',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(RekomendasiChatItem::class, 'id_rekomendasi_chat_item', 'id');
    }

    public function skuFinishing(): BelongsTo
    {
        return $this->belongsTo(SkuFinishing::class, 'id_sku_finishing', 'id');
    }
}
