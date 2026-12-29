<?php

namespace App\Http\Controllers\Web\LiveChat;

use App\Events\PesanChatBaruEvent;
use App\Http\Controllers\Controller;
use App\Models\PesanBintangChat;
use App\Models\PesanChat;
use App\Models\RoomChat;
use App\Services\LiveChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class PesanChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

    private const BATAS_MENIT_EDIT_HAPUS = 10;

    public function store(Request $request, string $id_room)
    {
        $request->validate([
            'jenis_pesan' => 'required|in:text,gambar,video,dokumen,lokasi,sistem',
            'isi_pesan' => 'nullable|string',
            'balas_ke_id_pesan_chat' => 'nullable|string|exists:pesan_chat,id_pesan_chat',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'nama_lokasi' => 'nullable|string|max:150',
            'alamat_lokasi' => 'nullable|string|max:255',
            'sumber_ambil' => 'nullable|in:upload,kamera',
            'files' => 'nullable|array|max:10',
            'files.*' => 'file|max:51200',
        ]);

        $room = RoomChat::findOrFail($id_room);
        $user = $request->user();

        try {
            DB::beginTransaction();

            $pesan = $this->liveChatService->buatPesan($room, $user, [
                'tipe_pengirim' => 'staf',
                'jenis_pesan' => $request->jenis_pesan,
                'isi_pesan' => $request->isi_pesan,
                'balas_ke_id_pesan_chat' => $request->balas_ke_id_pesan_chat,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'nama_lokasi' => $request->nama_lokasi,
                'alamat_lokasi' => $request->alamat_lokasi,
            ]);

            if ($request->hasFile('files')) {
                $disk = 'public';
                $sumberAmbil = $request->input('sumber_ambil', 'upload');

                foreach ($request->file('files') as $file) {
                    $path = $file->store("livechat/{$room->id_room}", $disk);

                    $this->liveChatService->tambahLampiran($pesan, [
                        'disk' => $disk,
                        'path_file' => $path,
                        'nama_file' => $file->getClientOriginalName(),
                        'mime_type' => $file->getClientMimeType() ?? 'application/octet-stream',
                        'ukuran_byte' => $file->getSize() ?? 0,
                        'sumber_ambil' => $sumberAmbil,
                    ]);
                }
            }

            DB::commit();

            $pesan->load([
                'pengirim:id,name,role',
                'lampiran',
                'balasKe' => fn ($q) => $q->withTrashed()->with('lampiran'),
                'rekomendasi.items.finishing',
            ]);

            broadcast(new PesanChatBaruEvent($pesan));

            return back()->with('success', 'Pesan terkirim.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Gagal mengirim pesan chat: ' . $e->getMessage());
            return back()->with('error', 'Gagal mengirim pesan: ' . $e->getMessage());
        }
    }

    public function update(Request $request, string $id_pesan_chat)
    {
        $request->validate([
            'isi_pesan' => 'required|string',
        ]);

        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);

        if ($this->isPesanTerhapus($pesan)) {
            return back()->with('error', 'Pesan yang sudah dihapus tidak dapat diubah.');
        }

        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return back()->with('error', 'Hanya pengirim yang dapat mengedit pesan.');
        }

        if ($pesan->created_at && $pesan->created_at->diffInMinutes(now()) > self::BATAS_MENIT_EDIT_HAPUS) {
            return back()->with('error', 'Pesan yang sudah dikirim lebih dari 10 menit tidak dapat diubah.');
        }

        $pesan->update([
            'isi_pesan' => $request->isi_pesan,
            'waktu_diedit' => now(),
        ]);

        return back()->with('success', 'Pesan diperbarui.');
    }

    public function destroy(Request $request, string $id_pesan_chat)
    {
        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);

        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return back()->with('error', 'Hanya pengirim yang dapat menghapus pesan.');
        }

        if ($pesan->created_at && $pesan->created_at->diffInMinutes(now()) > self::BATAS_MENIT_EDIT_HAPUS) {
            return back()->with('error', 'Pesan yang sudah dikirim lebih dari 10 menit tidak dapat dihapus.');
        }

        DB::transaction(function () use ($pesan) {
            $now = now();
            $table = $pesan->getTable();

            if (Schema::hasColumn($table, 'dihapus_pada')) {
                $pesan->forceFill(['dihapus_pada' => $now])->save();
            }

            if (method_exists($pesan, 'lampiran')) {
                foreach ($pesan->lampiran as $lamp) {
                    if ($lamp->path_file) {
                        Storage::disk($lamp->disk ?: 'public')->delete($lamp->path_file);
                    }
                }
                $pesan->lampiran()->delete();
            }

            if (! $pesan->trashed()) {
                $pesan->delete();
            }
        });

        return back()->with('success', 'Pesan dihapus.');
    }

    private function isPesanTerhapus(PesanChat $pesan): bool
    {
        return ! empty($pesan->dihapus_pada)
            || ! empty($pesan->deleted_at)
            || (bool) ($pesan->is_deleted ?? false);
    }

    public function toggleBintang(Request $request, string $id_pesan_chat)
    {
        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);
        $starred = $this->liveChatService->toggleBintangPesan($pesan, $request->user());

        return back()->with('success', $starred ? 'Pesan ditandai bintang.' : 'Bintang pesan dihapus.');
    }

    public function daftarBintang(Request $request)
    {
        $items = PesanBintangChat::with([
            'pesan' => fn ($q) => $q->withTrashed(),
            'pesan.room.customer.user',
            'pesan.lampiran',
            'pesan.rekomendasi.items',
        ])
            ->where('user_id', $request->user()->id)
            ->orderByDesc('dibintangi_pada')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('LiveChat/PesanBintang', [
            'items' => $items,
        ]);
    }

    public function tandaiDibaca(Request $request, string $id_room, string $id_pesan_chat)
    {
        $room = RoomChat::findOrFail($id_room);
        $pesan = PesanChat::withTrashed()
            ->where('id_room', $room->id_room)
            ->where('id_pesan_chat', $id_pesan_chat)
            ->firstOrFail();

        DB::transaction(function () use ($room, $pesan, $request) {
            $now = now();

            PesanChat::withTrashed()
                ->where('id_room', $room->id_room)
                ->where('tipe_pengirim', 'customer')
                ->whereNull('waktu_dibaca')
                ->where('created_at', '<=', $pesan->created_at ?? $now)
                ->update(['waktu_dibaca' => $now]);

            if (is_null($pesan->waktu_dibaca)) {
                $pesan->update(['waktu_dibaca' => $now]);
            }

            $this->liveChatService->tandaiDibaca($room, $pesan, $request->user(), 'staf');
        });

        return back();
    }

    public function downloadLampiran(string $id_lampiran)
    {
        $pesan = PesanChat::withTrashed()
            ->whereHas('lampiran', fn ($q) => $q->where('id_lampiran', $id_lampiran))
            ->with(['lampiran' => fn ($q) => $q->where('id_lampiran', $id_lampiran)])
            ->firstOrFail();

        $lampiran = $pesan->lampiran->firstOrFail();

        return Storage::disk($lampiran->disk)->download($lampiran->path_file, $lampiran->nama_file);
    }
}
