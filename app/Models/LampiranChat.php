<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LampiranChat extends Model
{
    use HasFactory;

    protected $table = 'lampiran_chat';
    protected $primaryKey = 'id_lampiran';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_lampiran',
        'id_pesan_chat',
        'disk',
        'path_file',
        'path_thumbnail',
        'nama_file',
        'mime_type',
        'ukuran_byte',
        'lebar_px',
        'tinggi_px',
        'durasi_detik',
        'sumber_ambil',
    ];

    protected $casts = [
        'ukuran_byte' => 'integer',
        'lebar_px' => 'integer',
        'tinggi_px' => 'integer',
        'durasi_detik' => 'integer',
    ];

    public function pesan(): BelongsTo
    {
        return $this->belongsTo(PesanChat::class, 'id_pesan_chat', 'id_pesan_chat');
    }
}
