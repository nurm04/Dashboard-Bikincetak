<?php

namespace App\Http\Controllers\Web\LiveChat;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PengaturanWeb;
use App\Models\PesanChat;
use App\Models\RoomChat;
use App\Models\Staf;
use App\Models\Voucher;
use App\Services\LiveChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class RoomChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $staf = $user->staf;

        $query = RoomChat::with([
            'customer.user',
            'staf.user',
            'pesanTerakhir' => fn ($q) => $q->withTrashed(),
        ])->orderByDesc('waktu_pesan_terakhir');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('id_room', 'like', '%' . $search . '%')
                    ->orWhereHas('customer.user', function ($uq) use ($search) {
                        $uq->where('name', 'like', '%' . $search . '%')
                            ->orWhere('no_hp', 'like', '%' . $search . '%');
                    });
            });
        }

        if ($request->filled('status_penanganan')) {
            $query->where('status_penanganan', $request->status_penanganan);
        }

        if ($request->boolean('milik_saya') && $staf) {
            $query->where('id_staf', $staf->id_staf);
        }

        $rooms = $query->paginate(25)->withQueryString();

        return Inertia::render('LiveChat/Index', [
            'rooms' => $rooms,
            'activeRoom' => null,
            'messages' => [],
            'stafList' => Staf::with('user')->get(),
            'filters' => $request->only(['search', 'status_penanganan', 'milik_saya']),
        ]);
    }

    public function show(Request $request, string $id_room)
    {
        $user = $request->user();
        $staf = $user->staf;

        $room = RoomChat::with([
            'customer.user',
            'customer.alamat',
            'customer.roleCustomer',
            'staf.user',
            'riwayatAktif.staf.user',
            'riwayatPenanganan' => fn ($q) => $q->with(['staf.user', 'dilakukanOleh'])->limit(30),
        ])->findOrFail($id_room);

        $messages = PesanChat::withTrashed()
            ->with([
                'pengirim',
                'lampiran',
                'balasKe' => fn ($q) => $q->withTrashed()->with('lampiran'),
                'rekomendasi.items.finishing',
                'bintang' => fn ($q) => $q->where('user_id', $user->id),
            ])
            ->where('id_room', $room->id_room)
            ->orderBy('created_at')
            ->orderBy('id_pesan_chat')
            ->limit(100)
            ->get();

        $rooms = RoomChat::with([
            'customer.user',
            'staf.user',
            'pesanTerakhir' => fn ($q) => $q->withTrashed(),
        ])
            ->orderByDesc('waktu_pesan_terakhir')
            ->limit(50)
            ->get();

        $vouchers = Voucher::where('is_active', true)
            ->where('berlaku_dari', '<=', now())
            ->where('berlaku_sampai', '>=', now())
            ->where(function ($query) {
                $query->whereNull('kuota_penggunaan')
                    ->orWhere('kuota_penggunaan', '>', 0);
            })
            ->get();

        $decodePengaturan = static function ($nilai): array {
            if (is_array($nilai)) {
                return $nilai;
            }
            if (is_string($nilai) && $nilai !== '') {
                $decoded = json_decode($nilai, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
            return [];
        };

        $kurirRajaOngkir = PengaturanWeb::where('grup', 'kurir_rajaongkir')
            ->get()
            ->mapWithKeys(fn ($item) => [$item->kunci => $decodePengaturan($item->nilai)]);

        $kurirLainnya = PengaturanWeb::where('grup', 'kurir_lainnya')
            ->get()
            ->mapWithKeys(fn ($item) => [$item->kunci => $decodePengaturan($item->nilai)]);

        $isAdmin = $this->isAdmin($user);
        $hasEligibleOrder = $this->liveChatService->customerPunyaOrderSiapLepas($room->id_customer);

        return Inertia::render('LiveChat/Index', [
            'rooms' => $rooms,
            'activeRoom' => $room,
            'messages' => $messages,
            'isAdmin' => $isAdmin,
            'bisaDilepas' => $isAdmin || $hasEligibleOrder,
            'isStafAssigned' => $staf && $room->id_staf === $staf->id_staf,
            'stafList' => Staf::with('user')->get(),
            'vouchers' => $vouchers,
            'kurirRajaOngkir' => $kurirRajaOngkir,
            'kurirLainnya' => $kurirLainnya,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'id_customer' => 'required|string|exists:customer,id_customer',
        ]);

        try {
            $customer = Customer::findOrFail($request->id_customer);
            $room = $this->liveChatService->getOrCreateRoom($customer);

            return redirect()->route('livechat.rooms.show', $room->id_room)
                ->with('success', 'Room chat siap digunakan.');
        } catch (\Throwable $e) {
            Log::error('Gagal membuka room chat: ' . $e->getMessage());
            return back()->with('error', 'Gagal membuka room chat: ' . $e->getMessage());
        }
    }

    public function ambil(Request $request, string $id_room)
    {
        $user = $request->user();
        $staf = $user->staf;

        if (!$staf) {
            return back()->with('error', 'Akun Anda tidak terhubung dengan data staf.');
        }

        $room = RoomChat::findOrFail($id_room);

        try {
            $this->liveChatService->ambilRoom(
                room: $room,
                staf: $staf,
                actor: $user,
                alasan: $request->input('alasan')
            );

            return back()->with('success', 'Room chat berhasil diambil.');
        } catch (\Throwable $e) {
            Log::error('Gagal ambil room chat: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    public function lepas(Request $request, string $id_room)
    {
        $request->validate([
            'alasan' => 'nullable|string|max:255',
        ]);

        $room = RoomChat::findOrFail($id_room);

        try {
            $this->liveChatService->lepasAtauAlihRoom(
                room: $room,
                actor: $request->user(),
                stafTujuan: null,
                alasan: $request->input('alasan')
            );

            return back()->with('success', 'Penanganan room chat berhasil dilepas.');
        } catch (\Throwable $e) {
            Log::error('Gagal lepas room chat: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    public function alihkan(Request $request, string $id_room)
    {
        $request->validate([
            'id_staf_tujuan' => 'required|string|exists:staf,id_staf',
            'alasan' => 'nullable|string|max:255',
        ]);

        $room = RoomChat::findOrFail($id_room);
        $stafTujuan = Staf::findOrFail($request->id_staf_tujuan);

        try {
            $this->liveChatService->lepasAtauAlihRoom(
                room: $room,
                actor: $request->user(),
                stafTujuan: $stafTujuan,
                alasan: $request->input('alasan') ?? 'Dialihkan oleh admin'
            );

            return back()->with('success', 'Room chat berhasil dialihkan.');
        } catch (\Throwable $e) {
            Log::error('Gagal alihkan room chat: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    public function updateStatus(Request $request, string $id_room)
    {
        $request->validate([
            'status' => 'required|in:open,pending,closed',
        ]);

        try {
            $room = RoomChat::findOrFail($id_room);
            $room->update(['status' => $request->status]);

            return back()->with('success', 'Status room chat diperbarui.');
        } catch (\Throwable $e) {
            Log::error('Gagal update status room chat: ' . $e->getMessage());
            return back()->with('error', 'Gagal memperbarui status room chat.');
        }
    }

    public function riwayat(string $id_room)
    {
        $room = RoomChat::with([
            'customer.user',
            'riwayatPenanganan.staf.user',
            'riwayatPenanganan.dilakukanOleh',
        ])->findOrFail($id_room);

        return Inertia::render('LiveChat/RiwayatPenanganan', [
            'room' => $room,
            'riwayat' => $room->riwayatPenanganan,
        ]);
    }

    private function isAdmin($user): bool
    {
        return ($user->role ?? null) === 'admin'
            || optional($user->staf?->roleStaf)->role === 'Admin';
    }
}
