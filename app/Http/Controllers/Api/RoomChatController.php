<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RoomChat;
use App\Services\LiveChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $customer = $user->customer;

        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Akun belum terhubung dengan profil customer.',
            ], 403);
        }

        $room = $this->liveChatService->getOrCreateRoom($customer);
        $room->load([
            'staf.user:id,name',
            'pesanTerakhir' => fn ($q) => $q->withTrashed()->with('lampiran'),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id_room' => $room->id_room,
                'status' => $room->status,
                'status_penanganan' => $room->status_penanganan,
                'staf_penangan' => $room->staf ? [
                    'id_staf' => $room->staf->id_staf,
                    'nama' => $room->staf->user->name ?? 'Staf',
                ] : null,
                'belum_dibaca_customer' => $room->belum_dibaca_customer,
                'waktu_pesan_terakhir' => $room->waktu_pesan_terakhir,
                'pesan_terakhir' => $room->pesanTerakhir,
            ],
        ]);
    }

    public function bacaSemua(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;
        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Profil customer tidak ditemukan.',
            ], 403);
        }

        $room = RoomChat::with([
            'pesanTerakhir' => fn ($q) => $q->withTrashed(),
        ])
            ->where('id_customer', $customer->id_customer)
            ->first();

        if (!$room) {
            return response()->json([
                'success' => true,
                'message' => 'Room belum ada.',
            ]);
        }

        $lastMsg = $room->pesanTerakhir;
        if ($lastMsg) {
            $this->liveChatService->tandaiDibaca($room, $lastMsg, $request->user(), 'customer');
        } else {
            $room->update(['belum_dibaca_customer' => 0]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Semua pesan ditandai sudah dibaca.',
        ]);
    }
}
