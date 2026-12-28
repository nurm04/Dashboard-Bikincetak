<?php

namespace App\Services;

use App\Models\Staf;
use App\Models\User;
use App\Models\Pesan;
use App\Models\Customer;
use App\Models\RoomChat;
use App\Models\PesanChat;
use App\Models\LampiranChat;
use App\Models\BacaPesanChat;
use App\Models\RekomendasiChat;
use App\Models\PesanBintangChat;
use App\Models\RekomendasiChatItem;
use App\Models\RiwayatPenangananRoomChat;
use App\Models\RekomendasiChatItemFinishing;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LiveChatService
{
    public const PREFIX_ROOM = 'RC';
    public const PREFIX_RIWAYAT = 'RW';
    public const PREFIX_PESAN = 'PC';
    public const PREFIX_LAMPIRAN = 'LC';
    public const PREFIX_REKOMENDASI = 'RK';

    private const STATUS_ORDER_BOLEH_LEPAS = [
        'proses_pengantaran',
        'selesai',
    ];

    /**
     * Generate ID berformat PREFIX-yymm001 (contoh: RC-2612001).
     */
    public function generateId(string $prefix, string $table, string $column): string
    {
        $prefix = strtoupper(trim($prefix));
        $periode = now()->format('ym'); // contoh: 2612
        $pattern = "{$prefix}-{$periode}%";

        $lastId = DB::table($table)
            ->where($column, 'like', $pattern)
            ->whereRaw("{$column} REGEXP ?", ["^{$prefix}-{$periode}[0-9]{1,6}$"])
            ->orderByDesc($column)
            ->lockForUpdate()
            ->value($column);

        $nextNumber = 1;
        if (is_string($lastId) && preg_match('/^' . preg_quote($prefix, '/') . '-' . $periode . '(\d+)$/', $lastId, $matches)) {
            $nextNumber = ((int) $matches[1]) + 1;
        }

        do {
            $candidate = sprintf('%s-%s%03d', $prefix, $periode, $nextNumber);
            $exists = DB::table($table)->where($column, $candidate)->exists();
            if (!$exists) {
                return $candidate;
            }
            $nextNumber++;
        } while (true);
    }

    // =========================================================================
    // 1. ROOM CHAT & RIWAYAT PENANGANAN STAF
    // =========================================================================

    /**
     * 1 customer = 1 room_chat permanen.
     */
    public function getOrCreateRoom(Customer $customer): RoomChat
    {
        return DB::transaction(function () use ($customer) {
            $existing = RoomChat::where('id_customer', $customer->id_customer)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            $idRoom = $this->generateId(self::PREFIX_ROOM, 'room_chat', 'id_room');

            return RoomChat::create([
                'id_room' => $idRoom,
                'id_customer' => $customer->id_customer,
                'id_staf' => null,
                'status_penanganan' => 'menunggu',
                'diambil_pada' => null,
                'id_riwayat_aktif' => null,
                'status' => 'open',
                'id_pesan_chat_terakhir' => null,
                'ringkasan_pesan_terakhir' => null,
                'waktu_pesan_terakhir' => null,
                'belum_dibaca_customer' => 0,
                'belum_dibaca_staf' => 0,
            ]);
        });
    }

    /**
     * Staf memilih "ya" untuk menangani room chat (eksklusif).
     */
    public function ambilRoom(RoomChat $room, Staf $staf, User $actor, ?string $alasan = null): RoomChat
    {
        return DB::transaction(function () use ($room, $staf, $actor, $alasan) {
            $locked = RoomChat::where('id_room', $room->id_room)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->id_staf !== null && $locked->id_staf !== $staf->id_staf) {
                throw new RuntimeException('Room chat sudah ditangani staf lain.');
            }

            $statusSebelumnya = $locked->status_penanganan;
            $now = now();

            $riwayat = $this->catatRiwayatPenanganan(
                room: $locked,
                staf: $staf,
                aksi: 'ambil',
                statusSebelumnya: $statusSebelumnya,
                statusSesudahnya: 'ditangani',
                actor: $actor,
                alasan: $alasan ?? 'Diambil oleh staf',
                mulaiDitanganiPada: $now,
                selesaiDitanganiPada: null
            );

            $locked->update([
                'id_staf' => $staf->id_staf,
                'status_penanganan' => 'ditangani',
                'diambil_pada' => $locked->diambil_pada ?? $now,
                'id_riwayat_aktif' => $riwayat->id_riwayat,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Lepas/alihkan room chat:
     * - Admin bebas melepas / mengalihkan.
     * - Staf biasa hanya boleh jika customer punya pesanan proses_pengantaran / selesai.
     */
    public function lepasAtauAlihRoom(
        RoomChat $room,
        User $actor,
        ?Staf $stafTujuan = null,
        ?string $alasan = null
    ): RoomChat {
        return DB::transaction(function () use ($room, $actor, $stafTujuan, $alasan) {
            $locked = RoomChat::where('id_room', $room->id_room)
                ->lockForUpdate()
                ->firstOrFail();

            $isAdmin = $this->isAdmin($actor);
            $orderEligible = $this->customerPunyaOrderSiapLepas($locked->id_customer);

            if (!$isAdmin && !$orderEligible) {
                throw new RuntimeException(
                    'Room chat tidak bisa dilepas kecuali oleh admin atau pesanan customer berstatus proses_pengantaran / selesai.'
                );
            }

            $now = now();
            $statusSebelumnya = $locked->status_penanganan;
            $stafLamaId = $locked->id_staf;

            if ($locked->id_riwayat_aktif) {
                RiwayatPenangananRoomChat::where('id_riwayat', $locked->id_riwayat_aktif)
                    ->whereNull('selesai_ditangani_pada')
                    ->update(['selesai_ditangani_pada' => $now]);
            }

            if ($stafTujuan !== null) {
                $aksi = 'alih_admin';
                $statusSesudahnya = 'ditangani';
                $idStafBaru = $stafTujuan->id_staf;
                $diambilPadaBaru = $now;
                $catatan = $alasan ?? "Dialihkan dari staf {$stafLamaId} ke {$stafTujuan->id_staf}";
            } else {
                $aksi = $isAdmin ? 'lepas_admin' : 'lepas_order';
                $statusSesudahnya = 'menunggu';
                $idStafBaru = null;
                $diambilPadaBaru = null;
                $catatan = $alasan ?? ($isAdmin ? 'Dilepas oleh admin' : 'Pesanan proses_pengantaran/selesai');
            }

            $riwayat = $this->catatRiwayatPenanganan(
                room: $locked,
                staf: $stafTujuan ?? ($stafLamaId ? Staf::find($stafLamaId) : null),
                aksi: $aksi,
                statusSebelumnya: $statusSebelumnya,
                statusSesudahnya: $statusSesudahnya,
                actor: $actor,
                alasan: $catatan,
                mulaiDitanganiPada: $stafTujuan ? $now : null,
                selesaiDitanganiPada: $stafTujuan ? null : $now
            );

            $locked->update([
                'id_staf' => $idStafBaru,
                'status_penanganan' => $statusSesudahnya,
                'diambil_pada' => $diambilPadaBaru,
                'id_riwayat_aktif' => $stafTujuan ? $riwayat->id_riwayat : null,
            ]);

            return $locked->fresh();
        });
    }

    public function catatRiwayatPenanganan(
        RoomChat $room,
        ?Staf $staf,
        string $aksi,
        ?string $statusSebelumnya,
        string $statusSesudahnya,
        User $actor,
        ?string $alasan = null,
        mixed $mulaiDitanganiPada = null,
        mixed $selesaiDitanganiPada = null
    ): RiwayatPenangananRoomChat {
        $idRiwayat = $this->generateId(
            self::PREFIX_RIWAYAT,
            'riwayat_penanganan_room_chat',
            'id_riwayat'
        );

        return RiwayatPenangananRoomChat::create([
            'id_riwayat' => $idRiwayat,
            'id_room' => $room->id_room,
            'id_staf' => $staf?->id_staf,
            'aksi' => $aksi,
            'status_sebelumnya' => $statusSebelumnya,
            'status_sesudahnya' => $statusSesudahnya,
            'dilakukan_oleh_user_id' => $actor->id,
            'alasan' => $alasan,
            'mulai_ditangani_pada' => $mulaiDitanganiPada,
            'selesai_ditangani_pada' => $selesaiDitanganiPada,
        ]);
    }

    public function customerPunyaOrderSiapLepas(string $idCustomer): bool
    {
        return Pesan::where('id_customer', $idCustomer)
            ->whereIn('status_operasional', self::STATUS_ORDER_BOLEH_LEPAS)
            ->exists();
    }

    // =========================================================================
    // 2. PESAN CHAT, LAMPIRAN, BINTANG, HAPUS & BACA
    // =========================================================================

    /**
     * Buat pesan_chat (teks, lokasi, reply bubble, atau rekomendasi_produk).
     */
    public function buatPesan(RoomChat $room, User $pengirim, array $data): PesanChat
    {
        return DB::transaction(function () use ($room, $pengirim, $data) {
            $lockedRoom = RoomChat::where('id_room', $room->id_room)
                ->lockForUpdate()
                ->firstOrFail();

            $tipePengirim = $data['tipe_pengirim'] ?? ($pengirim->staf ? 'staf' : 'customer');
            $jenisPesan = $data['jenis_pesan'] ?? 'text';
            $now = now();

            $pesan = PesanChat::create([
                'id_pesan_chat' => $this->generateId(self::PREFIX_PESAN, 'pesan_chat', 'id_pesan_chat'),
                'id_room' => $lockedRoom->id_room,
                'id_pengirim_user' => $pengirim->id,
                'tipe_pengirim' => $tipePengirim,
                'jenis_pesan' => $jenisPesan,
                'isi_pesan' => $data['isi_pesan'] ?? null,
                'balas_ke_id_pesan_chat' => $data['balas_ke_id_pesan_chat'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'nama_lokasi' => $data['nama_lokasi'] ?? null,
                'alamat_lokasi' => $data['alamat_lokasi'] ?? null,
                'waktu_terkirim' => $now,
                'waktu_dibaca' => null,
                'waktu_diedit' => null,
            ]);

            $ringkasan = $data['ringkasan_override'] ?? $this->buildRingkasanPesan($pesan);
            $this->sinkronkanPesanTerakhirRoom($lockedRoom, $pesan, $ringkasan, $tipePengirim);

            return $pesan;
        });
    }

    /**
     * Soft-delete pesan_chat sambil mempertahankan baris (withTrashed) & ringkasan room.
     */
    public function tandaiPesanDihapus(PesanChat $pesan): PesanChat
    {
        return DB::transaction(function () use ($pesan) {
            $lockedPesan = PesanChat::withTrashed()
                ->where('id_pesan_chat', $pesan->id_pesan_chat)
                ->lockForUpdate()
                ->firstOrFail();

            $now = now();

            $lockedPesan->forceFill([
                'isi_pesan' => null,
                'waktu_diedit' => null,
                'latitude' => null,
                'longitude' => null,
                'nama_lokasi' => null,
                'alamat_lokasi' => null,
            ])->save();

            if (!$lockedPesan->trashed()) {
                $lockedPesan->delete();
            }

            $lockedPesan->refresh();

            $room = RoomChat::where('id_room', $lockedPesan->id_room)
                ->lockForUpdate()
                ->first();

            if ($room) {
                $this->sinkronkanUlangPesanTerakhirRoom($room);
            }

            return $lockedPesan;
        });
    }

    /**
     * Sinkronkan ulang ringkasan & id pesan terakhir room berdasarkan pesan terbaru (termasuk yang terhapus).
     */
    public function sinkronkanUlangPesanTerakhirRoom(RoomChat $room): void
    {
        $last = PesanChat::withTrashed()
            ->where('id_room', $room->id_room)
            ->orderByDesc('created_at')
            ->orderByDesc('id_pesan_chat')
            ->first();

        if (!$last) {
            RoomChat::where('id_room', $room->id_room)->update([
                'id_pesan_chat_terakhir' => null,
                'ringkasan_pesan_terakhir' => null,
                'waktu_pesan_terakhir' => null,
            ]);
            return;
        }

        $ringkasan = $last->trashed()
            ? 'pesan dihapus'
            : $this->buildRingkasanPesan($last);

        RoomChat::where('id_room', $room->id_room)->update([
            'id_pesan_chat_terakhir' => $last->id_pesan_chat,
            'ringkasan_pesan_terakhir' => mb_strimwidth($ringkasan, 0, 160, '...'),
            'waktu_pesan_terakhir' => $last->created_at ?? now(),
        ]);
    }

    /**
     * Tambah lampiran ke pesan_chat (gambar, kamera, video, dokumen).
     */
    public function tambahLampiran(PesanChat $pesan, array $lampiranData): LampiranChat
    {
        return LampiranChat::create([
            'id_lampiran' => $this->generateId(self::PREFIX_LAMPIRAN, 'lampiran_chat', 'id_lampiran'),
            'id_pesan_chat' => $pesan->id_pesan_chat,
            'disk' => $lampiranData['disk'] ?? 'public',
            'path_file' => $lampiranData['path_file'],
            'path_thumbnail' => $lampiranData['path_thumbnail'] ?? null,
            'nama_file' => $lampiranData['nama_file'],
            'mime_type' => $lampiranData['mime_type'],
            'ukuran_byte' => $lampiranData['ukuran_byte'] ?? 0,
            'lebar_px' => $lampiranData['lebar_px'] ?? null,
            'tinggi_px' => $lampiranData['tinggi_px'] ?? null,
            'durasi_detik' => $lampiranData['durasi_detik'] ?? null,
            'sumber_ambil' => $lampiranData['sumber_ambil'] ?? 'upload',
        ]);
    }

    /**
     * Toggle pesan berbintang privat per user.
     */
    public function toggleBintangPesan(PesanChat $pesan, User $user): bool
    {
        $existing = PesanBintangChat::where('user_id', $user->id)
            ->where('id_pesan_chat', $pesan->id_pesan_chat)
            ->first();

        if ($existing) {
            $existing->delete();
            return false;
        }

        PesanBintangChat::create([
            'user_id' => $user->id,
            'id_pesan_chat' => $pesan->id_pesan_chat,
            'dibintangi_pada' => now(),
        ]);

        return true;
    }

    /**
     * Catat status baca pesan per user, tandai pesan lawan bicara s.d. waktu pesan ini sebagai terbaca, & reset counter unread room.
     */
    public function tandaiDibaca(RoomChat $room, PesanChat $pesan, User $user, string $pembacaTipe): void
    {
        DB::transaction(function () use ($room, $pesan, $user, $pembacaTipe) {
            $now = now();

            BacaPesanChat::firstOrCreate(
                [
                    'id_pesan_chat' => $pesan->id_pesan_chat,
                    'user_id' => $user->id,
                ],
                [
                    'dibaca_pada' => $now,
                ]
            );

            $lawanTipe = $pembacaTipe === 'staf' ? 'customer' : 'staf';

            PesanChat::withTrashed()
                ->where('id_room', $room->id_room)
                ->where('tipe_pengirim', $lawanTipe)
                ->whereNull('waktu_dibaca')
                ->where('created_at', '<=', $pesan->created_at ?? $now)
                ->update(['waktu_dibaca' => $now]);

            if ($pesan->waktu_dibaca === null) {
                PesanChat::withTrashed()
                    ->where('id_pesan_chat', $pesan->id_pesan_chat)
                    ->update(['waktu_dibaca' => $now]);
            }

            if ($pembacaTipe === 'customer') {
                RoomChat::where('id_room', $room->id_room)->update(['belum_dibaca_customer' => 0]);
            } else {
                RoomChat::where('id_room', $room->id_room)->update(['belum_dibaca_staf' => 0]);
            }
        });
    }

    // =========================================================================
    // 3. REKOMENDASI CHAT (SNAPSHOT MIRIP PENAWARAN / PESANAN)
    // =========================================================================

    /**
     * Buat bubble rekomendasi_produk beserta item & finishing snapshot.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function buatRekomendasiChat(
        RoomChat $room,
        User $pengirim,
        ?Staf $staf,
        array $header,
        array $items
    ): RekomendasiChat {
        return DB::transaction(function () use ($room, $pengirim, $staf, $header, $items) {
            $pesan = $this->buatPesan($room, $pengirim, [
                'tipe_pengirim' => 'staf',
                'jenis_pesan' => 'rekomendasi_produk',
                'isi_pesan' => $header['catatan_rekomendasi'] ?? 'Rekomendasi produk dari staf',
                'balas_ke_id_pesan_chat' => $header['balas_ke_id_pesan_chat'] ?? null,
                'ringkasan_override' => 'Rekomendasi Produk',
            ]);

            $rekomendasi = RekomendasiChat::create([
                'id_rekomendasi' => $this->generateId(
                    self::PREFIX_REKOMENDASI,
                    'rekomendasi_chat',
                    'id_rekomendasi'
                ),
                'id_pesan_chat' => $pesan->id_pesan_chat,
                'id_room' => $room->id_room,
                'id_staf' => $staf?->id_staf,
                'status_respon' => 'menunggu',
                'id_penawaran_terkait' => $header['id_penawaran_terkait'] ?? null,
                'id_pesan_terkait' => $header['id_pesan_terkait'] ?? null,
                'kode_voucher' => $header['kode_voucher'] ?? null,
                'diskon_voucher_nominal' => $header['diskon_voucher_nominal'] ?? 0,
                'ekspedisi_nama' => $header['ekspedisi_nama'] ?? null,
                'ekspedisi_layanan' => $header['ekspedisi_layanan'] ?? null,
                'harga_ongkir' => $header['harga_ongkir'] ?? 0,
                'catatan_rekomendasi' => $header['catatan_rekomendasi'] ?? null,
            ]);

            foreach ($items as $item) {
                $rekItem = RekomendasiChatItem::create([
                    'id_rekomendasi' => $rekomendasi->id_rekomendasi,
                    'id_sku' => $item['id_sku'],
                    'nama_produk_snapshot' => $item['nama_produk_snapshot'],
                    'jumlah' => $item['jumlah'],
                    'atribut_custom_snapshot' => $item['atribut_custom_snapshot'] ?? null,
                    'harga_dasar_awal_snapshot' => $item['harga_dasar_awal_snapshot'] ?? 0,
                    'total_diskon_snapshot' => $item['total_diskon_snapshot'] ?? 0,
                    'rincian_diskon_snapshot' => $item['rincian_diskon_snapshot'] ?? null,
                    'harga_satuan_snapshot' => $item['harga_satuan_snapshot'],
                    'hpp_satuan_snapshot' => $item['hpp_satuan_snapshot'] ?? 0,
                    'estimasi_pengerjaan_snapshot' => $item['estimasi_pengerjaan_snapshot'] ?? null,
                    'harga_pengerjaan_snapshot' => $item['harga_pengerjaan_snapshot'] ?? 0,
                    'total_berat_snapshot' => $item['total_berat_snapshot'] ?? 0,
                    'file_desain' => $item['file_desain'] ?? null,
                    'catatan' => $item['catatan'] ?? null,
                ]);

                foreach ($item['finishing'] ?? [] as $fin) {
                    RekomendasiChatItemFinishing::create([
                        'id_rekomendasi_chat_item' => $rekItem->id,
                        'id_sku_finishing' => $fin['id_sku_finishing'],
                        'nama_finishing_snapshot' => $fin['nama_finishing_snapshot'],
                        'harga_finishing_snapshot' => $fin['harga_finishing_snapshot'],
                        'hpp_finishing_snapshot' => $fin['hpp_finishing_snapshot'] ?? 0,
                    ]);
                }
            }

            return $rekomendasi->load('items.finishing');
        });
    }

    // =========================================================================
    // HELPER INTERNAL
    // =========================================================================

    private function sinkronkanPesanTerakhirRoom(
        RoomChat $room,
        PesanChat $pesan,
        string $ringkasan,
        string $tipePengirim
    ): void {
        $update = [
            'id_pesan_chat_terakhir' => $pesan->id_pesan_chat,
            'ringkasan_pesan_terakhir' => mb_strimwidth($ringkasan, 0, 160, '...'),
            'waktu_pesan_terakhir' => $pesan->created_at ?? now(),
        ];

        RoomChat::where('id_room', $room->id_room)->update($update);

        if ($tipePengirim === 'customer') {
            RoomChat::where('id_room', $room->id_room)->increment('belum_dibaca_staf');
        } elseif ($tipePengirim === 'staf') {
            RoomChat::where('id_room', $room->id_room)->increment('belum_dibaca_customer');
        }

        $room->refresh();
    }

    private function buildRingkasanPesan(PesanChat $pesan): string
    {
        if ($pesan->trashed()) {
            return 'pesan dihapus';
        }

        return match ($pesan->jenis_pesan) {
            'gambar' => $pesan->isi_pesan ?: 'Foto',
            'video' => $pesan->isi_pesan ?: 'Video',
            'dokumen' => $pesan->isi_pesan ?: 'Dokumen',
            'lokasi' => $pesan->nama_lokasi ?: 'Lokasi',
            'rekomendasi_produk' => 'Rekomendasi Produk',
            'sistem' => $pesan->isi_pesan ?: 'Pesan sistem',
            default => $pesan->isi_pesan ?: '',
        };
    }

    private function isAdmin(User $user): bool
    {
        return $user->role === 'admin'
            || optional($user->staf?->roleStaf)->role === 'Admin';
    }
}
