<?php

namespace App\Http\Middleware;

use App\Models\HakAkses;
use App\Models\PesanChat;
use App\Models\RoomChat;
use App\Models\Staf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $staf = null;
        $permissions = [];

        if ($user) {
            $staf = Staf::where('user_id', $user->id)->first();

            if ($staf) {
                $permissions = HakAkses::with('modul')
                    ->where('id_role_staf', $staf->id_role_staf)
                    ->get()
                    ->mapWithKeys(function ($item) {
                        if (!$item->modul) return [];
                        return [
                            $item->modul->slug => [
                                'buka'   => (bool) $item->bisa_buka,
                                'tambah' => (bool) $item->bisa_tambah,
                                'ubah'   => (bool) $item->bisa_ubah,
                                'hapus'  => (bool) $item->bisa_hapus,
                            ],
                        ];
                    })->all();
            }
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? $user->load('staf', 'vendor', 'customer') : null,
                'can'  => $permissions,
            ],
            'liveChatUnreadCount' => function () use ($user, $staf, $permissions) {
                if (!$user || $user->role === 'vendor') {
                    return 0;
                }

                $canLiveChat = ($permissions['live-chat']['buka'] ?? false)
                    || $user->role === 'admin'
                    || optional($staf?->roleStaf)->role === 'Admin';

                if (!$canLiveChat) {
                    return 0;
                }

                try {
                    $query = PesanChat::query()->where('tipe_pengirim', 'customer');

                    if (Schema::hasColumn('pesan_chat', 'deleted_at')) {
                        $query->whereNull('deleted_at');
                    }

                    if (Schema::hasColumn('pesan_chat', 'waktu_dibaca')) {
                        $query->whereNull('waktu_dibaca');
                    } elseif (Schema::hasColumn('pesan_chat', 'dibaca_pada')) {
                        $query->whereNull('dibaca_pada');
                    } elseif (Schema::hasColumn('pesan_chat', 'is_read')) {
                        $query->where('is_read', false);
                    } elseif (Schema::hasColumn('pesan_chat', 'status_baca')) {
                        $query->where('status_baca', '!=', 'dibaca');
                    }

                    return (int) $query->count();
                } catch (\Throwable) {
                    return 0;
                }
            },
            'liveChatRooms' => function () use ($user, $staf, $permissions) {
                if (!$user || $user->role === 'vendor') {
                    return [];
                }

                $canLiveChat = ($permissions['live-chat']['buka'] ?? false)
                    || $user->role === 'admin'
                    || optional($staf?->roleStaf)->role === 'Admin';

                if (!$canLiveChat) {
                    return [];
                }

                try {
                    return RoomChat::with(['customer.user', 'pesanTerakhir'])
                        ->orderByDesc('waktu_pesan_terakhir')
                        ->limit(15)
                        ->get();
                } catch (\Throwable) {
                    return [];
                }
            },
            'flash' => [
                'success' => $request->session()->get('success'),
                'error'   => $request->session()->get('error'),
            ],
        ];
    }
}
