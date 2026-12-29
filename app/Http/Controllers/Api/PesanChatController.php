<?php

namespace App\Http\Controllers\Api;

use App\Events\PesanChatBaruEvent;
use App\Http\Controllers\Controller;
use App\Models\PesanBintangChat;
use App\Models\PesanChat;
use App\Models\RoomChat;
use App\Services\LiveChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PesanChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;
        if (!$customer) {
            return response()->json(['success' => false, 'message' => 'Profil customer tidak ditemukan.'], 403);
        }

        $room = $this->liveChatService->getOrCreateRoom($customer);
        $userId = $request->user()->id;

        $messages = PesanChat::withTrashed()
            ->with([
                'pengirim:id,name,role',
                'lampiran',
                'balasKe' => fn ($q) => $q->withTrashed()->with('lampiran'),
                'rekomendasi.items.finishing',
                'bintang' => fn ($q) => $q->where('user_id', $userId),
            ])
            ->where('id_room', $room->id_room)
            ->orderByDesc('created_at')
            ->orderByDesc('id_pesan_chat')
            ->paginate((int) $request->input('per_page', 30));

        $messages->getCollection()->transform(function (PesanChat $msg) {
            if ($msg->rekomendasi) {
                $msg->rekomendasi->items->each(function ($item) {
                    $item->makeHidden(['hpp_satuan_snapshot']);
                    $item->finishing->each->makeHidden(['hpp_finishing_snapshot']);
                });
            }
            $msg->setAttribute('is_starred', $msg->bintang->isNotEmpty());
            $msg->setAttribute('is_deleted', $this->isPesanTerhapus($msg));
            return $msg;
        });

        return response()->json([
            'success' => true,
            'data' => $messages,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jenis_pesan' => 'required|in:text,gambar,video,dokumen,lokasi',
            'isi_pesan' => 'nullable|string|max:5000',
            'balas_ke_id_pesan_chat' => 'nullable|string|exists:pesan_chat,id_pesan_chat',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'nama_lokasi' => 'nullable|string|max:150',
            'alamat_lokasi' => 'nullable|string|max:255',
            'sumber_ambil' => 'nullable|in:upload,kamera',
            'files' => 'nullable|array|max:10',
            'files.*' => 'file|max:51200',
        ]);

        $user = $request->user();
        $customer = $user->customer;
        if (!$customer) {
            return response()->json(['success' => false, 'message' => 'Profil customer tidak ditemukan.'], 403);
        }

        $room = $this->liveChatService->getOrCreateRoom($customer);

        if (!empty($validated['balas_ke_id_pesan_chat'])) {
            $validReply = PesanChat::withTrashed()
                ->where('id_pesan_chat', $validated['balas_ke_id_pesan_chat'])
                ->where('id_room', $room->id_room)
                ->exists();

            if (!$validReply) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pesan yang dibalas tidak berada di room ini.',
                ], 422);
            }
        }

        try {
            DB::beginTransaction();

            $pesan = $this->liveChatService->buatPesan($room, $user, [
                'tipe_pengirim' => 'customer',
                'jenis_pesan' => $validated['jenis_pesan'],
                'isi_pesan' => $validated['isi_pesan'] ?? null,
                'balas_ke_id_pesan_chat' => $validated['balas_ke_id_pesan_chat'] ?? null,
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'nama_lokasi' => $validated['nama_lokasi'] ?? null,
                'alamat_lokasi' => $validated['alamat_lokasi'] ?? null,
            ]);

            if ($request->hasFile('files')) {
                $disk = 'public';
                $sumberAmbil = $validated['sumber_ambil'] ?? 'upload';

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

            broadcast(new PesanChatBaruEvent($pesan))->toOthers();

            return response()->json([
                'success' => true,
                'message' => 'Pesan berhasil dikirim.',
                'data' => $pesan,
            ], 201);


        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('API LiveChat store pesan gagal: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengirim pesan.',
            ], 500);
        }
    }

    public function update(Request $request, string $id_pesan_chat): JsonResponse
    {
        $request->validate([
            'isi_pesan' => 'required|string|max:5000',
        ]);

        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);

        if ($this->isPesanTerhapus($pesan)) {
            return response()->json(['success' => false, 'message' => 'Pesan yang sudah dihapus tidak dapat diubah.'], 422);
        }

        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan mengedit pesan ini.'], 403);
        }

        $pesan->update([
            'isi_pesan' => $request->isi_pesan,
            'waktu_diedit' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $pesan,
        ]);
    }

    public function destroy(Request $request, string $id_pesan_chat): JsonResponse
    {
        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);
        if ($pesan->id_pengirim_user !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan menghapus pesan ini.'], 403);
        }

        DB::transaction(function () use ($pesan) {
            if (method_exists($pesan, 'lampiran')) {
                foreach ($pesan->lampiran as $lamp) {
                    if ($lamp->path_file) {
                        Storage::disk($lamp->disk ?: 'public')->delete($lamp->path_file);
                    }
                }
                $pesan->lampiran()->delete();
            }

            if (method_exists($this->liveChatService, 'tandaiPesanDihapus')) {
                $this->liveChatService->tandaiPesanDihapus($pesan);
            } else {
                $table = $pesan->getTable();
                $update = ['isi_pesan' => null, 'waktu_diedit' => null];
                if (Schema::hasColumn($table, 'dihapus_pada')) {
                    $update['dihapus_pada'] = now();
                }
                $pesan->forceFill($update)->save();
                if (!$pesan->trashed()) {
                    $pesan->delete();
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Pesan dihapus.',
        ]);
    }

    public function toggleBintang(Request $request, string $id_pesan_chat): JsonResponse
    {
        $customer = $request->user()->customer;
        $pesan = PesanChat::withTrashed()->findOrFail($id_pesan_chat);

        $room = RoomChat::where('id_room', $pesan->id_room)->first();
        if (!$customer || !$room || $room->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $isStarred = $this->liveChatService->toggleBintangPesan($pesan, $request->user());

        return response()->json([
            'success' => true,
            'data' => ['is_starred' => $isStarred],
        ]);
    }

    public function daftarBintang(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;
        if (!$customer) {
            return response()->json(['success' => false, 'message' => 'Profil customer tidak ditemukan.'], 403);
        }

        $items = PesanBintangChat::with([
            'pesan' => fn ($q) => $q->withTrashed(),
            'pesan.lampiran',
            'pesan.rekomendasi.items',
        ])
            ->where('user_id', $request->user()->id)
            ->whereHas('pesan', fn ($q) => $q->withTrashed()->whereHas('room', fn ($rq) => $rq->where('id_customer', $customer->id_customer)))
            ->orderByDesc('dibintangi_pada')
            ->paginate(30);

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    public function tandaiDibaca(Request $request, string $id_pesan_chat): JsonResponse
    {
        $customer = $request->user()->customer;
        $pesan = PesanChat::withTrashed()->with('room')->findOrFail($id_pesan_chat);

        if (!$customer || !$pesan->room || $pesan->room->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $this->liveChatService->tandaiDibaca($pesan->room, $pesan, $request->user(), 'customer');

        return response()->json(['success' => true]);
    }

    public function downloadLampiran(Request $request, string $id_lampiran)
    {
        $customer = $request->user()->customer;
        $pesan = PesanChat::withTrashed()
            ->with(['room', 'lampiran' => fn ($q) => $q->where('id_lampiran', $id_lampiran)])
            ->whereHas('lampiran', fn ($q) => $q->where('id_lampiran', $id_lampiran))
            ->firstOrFail();

        if (!$customer || !$pesan->room || $pesan->room->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $lampiran = $pesan->lampiran->firstOrFail();
        return Storage::disk($lampiran->disk)->download($lampiran->path_file, $lampiran->nama_file);
    }

    private function isPesanTerhapus(PesanChat $pesan): bool
    {
        return !empty($pesan->deleted_at)
            || !empty($pesan->dihapus_pada)
            || (bool) ($pesan->is_deleted ?? false);
    }
}
