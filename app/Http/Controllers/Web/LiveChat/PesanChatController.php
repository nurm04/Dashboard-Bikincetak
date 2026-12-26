<?php

namespace App\Http\Controllers\Web\LiveChat;

use App\Http\Controllers\Controller;
use App\Models\PesanBintangChat;
use App\Models\PesanChat;
use App\Models\RoomChat;
use App\Services\LiveChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PesanChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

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

        $pesan = PesanChat::findOrFail($id_pesan_chat);

        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return back()->with('error', 'Hanya pengirim yang dapat mengedit pesan.');
        }

        $pesan->update([
            'isi_pesan' => $request->isi_pesan,
            'waktu_diedit' => now(),
        ]);

        return back()->with('success', 'Pesan diperbarui.');
    }

    public function destroy(Request $request, string $id_pesan_chat)
    {
        $pesan = PesanChat::findOrFail($id_pesan_chat);

        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return back()->with('error', 'Hanya pengirim yang dapat menghapus pesan.');
        }

        $pesan->delete();

        return back()->with('success', 'Pesan dihapus.');
    }

    public function toggleBintang(Request $request, string $id_pesan_chat)
    {
        $pesan = PesanChat::findOrFail($id_pesan_chat);
        $starred = $this->liveChatService->toggleBintangPesan($pesan, $request->user());

        return back()->with('success', $starred ? 'Pesan ditandai bintang.' : 'Bintang pesan dihapus.');
    }

    public function daftarBintang(Request $request)
    {
        $items = PesanBintangChat::with([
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
        $pesan = PesanChat::where('id_room', $room->id_room)
            ->where('id_pesan_chat', $id_pesan_chat)
            ->firstOrFail();

        $this->liveChatService->tandaiDibaca($room, $pesan, $request->user(), 'staf');

        return back();
    }

    public function downloadLampiran(string $id_lampiran)
    {
        $pesan = PesanChat::whereHas('lampiran', fn ($q) => $q->where('id_lampiran', $id_lampiran))
            ->with(['lampiran' => fn ($q) => $q->where('id_lampiran', $id_lampiran)])
            ->firstOrFail();

        $lampiran = $pesan->lampiran->firstOrFail();

        return Storage::disk($lampiran->disk)->download($lampiran->path_file, $lampiran->nama_file);
    }
}