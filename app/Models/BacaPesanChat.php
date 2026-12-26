<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BacaPesanChat extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'baca_pesan_chat';
    protected $primaryKey = 'id';
    public $incrementing = true;

    protected $fillable = [
        'id_pesan_chat',
        'user_id',
        'dibaca_pada',
    ];

    protected $casts = [
        'dibaca_pada' => 'datetime',
    ];

    public function pesan(): BelongsTo
    {
        return $this->belongsTo(PesanChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
