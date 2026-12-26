<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PesanBintangChat extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'pesan_bintang_chat';
    protected $primaryKey = 'id';
    public $incrementing = true;

    protected $fillable = [
        'user_id',
        'id_pesan_chat',
        'dibintangi_pada',
    ];

    protected $casts = [
        'dibintangi_pada' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function pesan(): BelongsTo
    {
        return $this->belongsTo(PesanChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }
}
