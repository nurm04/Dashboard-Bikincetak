<?php

namespace App\Http\Controllers\Web\LiveChat;

use App\Http\Controllers\Controller;
use App\Models\Komposisi;
use App\Models\Penawaran;
use App\Models\PenawaranItem;
use App\Models\PenawaranItemFinishing;
use App\Models\Pesan;
use App\Models\PesananItem;
use App\Models\PesananItemFinishing;
use App\Models\RekomendasiChat;
use App\Models\RoomChat;
use App\Services\LiveChatService;
use App\Services\PesanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class RekomendasiChatController extends Controller
{
    public function __construct(
        private readonly LiveChatService $liveChatService
    ) {}

    private function resolveIdAlamatCustomer(string $idCustomer, ?string $preferred = null): ?string
    {
        if ($preferred) {
            return $preferred;
        }

        if (!Schema::hasTable('alamat')) {
            return null;
        }

        $query = DB::table('alamat')->where('id_customer', $idCustomer);

        if (Schema::hasColumn('alamat', 'is_utama')) {
            $query->orderByDesc('is_utama');
        } elseif (Schema::hasColumn('alamat', 'utama')) {
            $query->orderByDesc('utama');
        }

        if (Schema::hasColumn('alamat', 'created_at')) {
            $query->orderByDesc('created_at');
        }

        $pk = Schema::hasColumn('alamat', 'id_alamat') ? 'id_alamat' : 'id';

        return $query->value($pk);
    }

    public function store(Request $request, string $id_room)
    {
        $request->validate([
            'balas_ke_id_pesan_chat' => 'nullable|string|exists:pesan_chat,id_pesan_chat',
            'id_alamat' => 'nullable|string|exists:alamat,id_alamat',
            'catatan_rekomendasi' => 'nullable|string',
            'kode_voucher' => 'nullable|string|max:100',
            'diskon_voucher_nominal' => 'nullable|numeric|min:0',
            'ekspedisi_nama' => 'nullable|string|max:100',
            'ekspedisi_layanan' => 'nullable|string|max:100',
            'harga_ongkir' => 'nullable|integer|min:0',

            'items' => 'required|array|min:1',
            'items.*.id_sku' => 'required|string|exists:produk_sku,id_sku',
            'items.*.nama_produk_snapshot' => 'required|string|max:255',
            'items.*.jumlah' => 'required|numeric|min:1',
            'items.*.harga_satuan_snapshot' => 'required|numeric|min:0',
            'items.*.atribut_custom_snapshot' => 'nullable',
            'items.*.rincian_diskon_snapshot' => 'nullable',
            'items.*.finishing' => 'nullable',
            'items.*.file_desain' => 'nullable',
        ]);

        $room = RoomChat::findOrFail($id_room);
        $user = $request->user();

        $decodeToArray = static function ($value): array {
            if (is_array($value)) {
                return $value;
            }
            if (is_string($value) && $value !== '') {
                $decoded = json_decode($value, true);
                return is_array($decoded) ? $decoded : [];
            }
            return [];
        };

        $encodeIfNotEmpty = static function ($value): ?string {
            if (is_null($value) || $value === '') {
                return null;
            }
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return empty($decoded) ? null : json_encode($decoded);
                }
                return $value;
            }
            if (is_array($value)) {
                return empty($value) ? null : json_encode($value);
            }
            return json_encode($value);
        };

        try {
            DB::beginTransaction();

            $items = [];
            foreach ($request->items as $item) {
                $isCustom = $item['id_sku'] === 'PRD-0001-SKU-001';
                $finishing = $decodeToArray($item['finishing'] ?? []);
                $atributCustomArray = $decodeToArray($item['atribut_custom_snapshot'] ?? []);

                $hppSatuan = $item['hpp_satuan_snapshot'] ?? null;
                if ($hppSatuan === null && !$isCustom) {
                    $multiplierBahanUtama = 1;
                    if (isset($atributCustomArray['Jumlah Halaman'])) {
                        $multiplierBahanUtama = max(1, (int) $atributCustomArray['Jumlah Halaman']);
                    } elseif (isset($atributCustomArray['Panjang']) && isset($atributCustomArray['Lebar'])) {
                        $panjang = (float) str_replace(',', '.', (string) $atributCustomArray['Panjang']);
                        $lebar = (float) str_replace(',', '.', (string) $atributCustomArray['Lebar']);
                        $multiplierBahanUtama = max(0, $panjang * $lebar);
                    }

                    $hppSatuan = Komposisi::where('id_sku', $item['id_sku'])
                        ->whereNull('id_pilihan_finishing')
                        ->get()
                        ->sum(fn ($kd) => $kd->hpp * $multiplierBahanUtama);
                }

                $fileDesain = $item['file_desain'] ?? null;

                $items[] = [
                    'id_sku' => $item['id_sku'],
                    'nama_produk_snapshot' => $item['nama_produk_snapshot'],
                    'jumlah' => (int) $item['jumlah'],
                    'atribut_custom_snapshot' => $encodeIfNotEmpty($item['atribut_custom_snapshot'] ?? null),
                    'harga_dasar_awal_snapshot' => $item['harga_dasar_awal_snapshot'] ?? $item['harga_satuan_snapshot'],
                    'total_diskon_snapshot' => $item['total_diskon_snapshot'] ?? 0,
                    'rincian_diskon_snapshot' => $encodeIfNotEmpty($item['rincian_diskon_snapshot'] ?? null),
                    'harga_satuan_snapshot' => $item['harga_satuan_snapshot'],
                    'hpp_satuan_snapshot' => $hppSatuan ?? 0,
                    'estimasi_pengerjaan_snapshot' => $item['estimasi_pengerjaan_snapshot'] ?? 'Reguler',
                    'harga_pengerjaan_snapshot' => $item['harga_pengerjaan_snapshot'] ?? 0,
                    'total_berat_snapshot' => $item['total_berat_snapshot'] ?? 0,
                    'file_desain' => $encodeIfNotEmpty($fileDesain),
                    'catatan' => $item['catatan'] ?? null,
                    'finishing' => $finishing,
                ];
            }

            $idAlamat = $this->resolveIdAlamatCustomer(
                (string) $room->id_customer,
                $request->input('id_alamat')
            );

            $header = [
                ...$request->only([
                    'balas_ke_id_pesan_chat',
                    'catatan_rekomendasi',
                    'kode_voucher',
                    'diskon_voucher_nominal',
                    'ekspedisi_nama',
                    'ekspedisi_layanan',
                    'harga_ongkir',
                ]),
                'id_alamat' => $idAlamat,
            ];

            $this->liveChatService->buatRekomendasiChat(
                room: $room,
                pengirim: $user,
                staf: $user->staf,
                header: $header,
                items: $items
            );

            DB::commit();
            return back()->with('success', 'Rekomendasi produk berhasil dikirim ke room chat.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Gagal mengirim rekomendasi chat: ' . $e->getMessage(), [
                'id_room' => $id_room,
                'trace' => $e->getTraceAsString(),
            ]);
            return back()->withErrors(['rekomendasi' => 'Gagal mengirim rekomendasi: ' . $e->getMessage()]);
        }
    }

    public function updateRespon(Request $request, string $id_rekomendasi)
    {
        $request->validate([
            'status_respon' => 'required|in:menunggu,disetujui,ditolak',
        ]);

        $rekomendasi = RekomendasiChat::findOrFail($id_rekomendasi);
        $rekomendasi->update(['status_respon' => $request->status_respon]);

        return back()->with('success', 'Status rekomendasi diperbarui.');
    }

    public function convertToPenawaran(Request $request, string $id_rekomendasi)
    {
        $rekomendasi = RekomendasiChat::with(['room', 'items.finishing'])->findOrFail($id_rekomendasi);

        if ($rekomendasi->id_penawaran_terkait) {
            return redirect()->route('penawaran.detail', $rekomendasi->id_penawaran_terkait)
                ->with('error', 'Rekomendasi ini sudah dikonversi menjadi penawaran.');
        }

        $idAlamat = $this->resolveIdAlamatCustomer(
            (string) $rekomendasi->room->id_customer,
            $request->input('id_alamat') ?: $rekomendasi->id_alamat
        );

        try {
            DB::beginTransaction();

            $prefix = 'PP-' . date('Ym') . '-';
            $latest = Penawaran::where('id_penawaran', 'like', $prefix . '%')
                ->orderBy('id_penawaran', 'desc')
                ->first();
            $number = $latest ? (int) substr($latest->id_penawaran, -4) + 1 : 1;
            $idPenawaran = $prefix . str_pad($number, 4, '0', STR_PAD_LEFT);

            $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            do {
                $kodePenawaran = '';
                for ($i = 0; $i < 8; $i++) {
                    $kodePenawaran .= $characters[random_int(0, strlen($characters) - 1)];
                }
            } while (Penawaran::where('kode_penawaran', $kodePenawaran)->exists());

            $penawaran = Penawaran::create([
                'id_penawaran' => $idPenawaran,
                'kode_penawaran' => $kodePenawaran,
                'id_customer' => $rekomendasi->room->id_customer,
                'id_alamat' => $idAlamat,
                'status_penawaran' => 'draft',
                'sumber_penawaran' => 'live_chat',
                'berlaku_sampai' => $request->input('berlaku_sampai'),
                'catatan_penawaran' => $rekomendasi->catatan_rekomendasi,
                'ekspedisi_nama' => $rekomendasi->ekspedisi_nama,
                'ekspedisi_layanan' => $rekomendasi->ekspedisi_layanan,
                'harga_ongkir' => $rekomendasi->harga_ongkir ?? 0,
                'kode_voucher' => $rekomendasi->kode_voucher,
                'diskon_voucher_nominal' => $rekomendasi->diskon_voucher_nominal ?? 0,
            ]);

            foreach ($rekomendasi->items as $item) {
                $penawaranItem = PenawaranItem::create([
                    'id_penawaran' => $idPenawaran,
                    'id_sku' => $item->id_sku,
                    'nama_produk_snapshot' => $item->nama_produk_snapshot,
                    'jumlah' => $item->jumlah,
                    'atribut_custom_snapshot' => $item->atribut_custom_snapshot,
                    'harga_dasar_awal_snapshot' => $item->harga_dasar_awal_snapshot,
                    'total_diskon_snapshot' => $item->total_diskon_snapshot,
                    'rincian_diskon_snapshot' => $item->rincian_diskon_snapshot,
                    'harga_satuan_snapshot' => $item->harga_satuan_snapshot,
                    'hpp_satuan_snapshot' => $item->hpp_satuan_snapshot,
                    'estimasi_pengerjaan_snapshot' => $item->estimasi_pengerjaan_snapshot,
                    'harga_pengerjaan_snapshot' => $item->harga_pengerjaan_snapshot,
                    'total_berat_snapshot' => $item->total_berat_snapshot,
                    'file_desain' => $item->file_desain,
                    'catatan' => $item->catatan,
                ]);

                foreach ($item->finishing as $fin) {
                    PenawaranItemFinishing::create([
                        'id_penawaran_item' => $penawaranItem->id,
                        'id_sku_finishing' => $fin->id_sku_finishing,
                        'nama_finishing_snapshot' => $fin->nama_finishing_snapshot,
                        'harga_finishing_snapshot' => $fin->harga_finishing_snapshot,
                        'hpp_finishing_snapshot' => $fin->hpp_finishing_snapshot,
                    ]);
                }
            }

            $rekomendasi->update([
                'status_respon' => 'disetujui',
                'id_penawaran_terkait' => $idPenawaran,
            ]);

            DB::commit();

            return redirect()->route('penawaran.detail', $idPenawaran)
                ->with('success', 'Surat Penawaran berhasil dibuat dari rekomendasi chat!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Gagal convert Rekomendasi ke Penawaran: ' . $e->getMessage());
            return back()->with('error', 'Gagal membuat penawaran: ' . $e->getMessage());
        }
    }

    public function convertToSO(Request $request, string $id_rekomendasi)
    {
        $rekomendasi = RekomendasiChat::with(['room', 'items.finishing'])->findOrFail($id_rekomendasi);

        if ($rekomendasi->id_pesan_terkait) {
            return redirect()->route('pesan.detail', $rekomendasi->id_pesan_terkait)
                ->with('error', 'Rekomendasi ini sudah dikonversi menjadi pesanan.');
        }

        $idAlamat = $request->input('id_alamat')
            ?: $rekomendasi->id_alamat
            ?: DB::table('alamat')
                ->where('id_customer', $rekomendasi->room->id_customer)
                ->value('id_alamat');

        if (!$idAlamat) {
            return back()->with('error', 'Customer belum memiliki alamat pengiriman tersimpan.');
        }

        try {
            DB::beginTransaction();
            $id_pesan = PesanService::generateId();
            $kode_transaksi = PesanService::generateKodeTransaksi();

            // Bikin Record Pesanan Utama (Dilengkapi Fallback 0/Null biar MySQL gak crash)
            $pesan = Pesan::create([
                'id_pesan' => $id_pesan,
                'kode_transaksi' => $kode_transaksi,
                'id_customer' => $rekomendasi->room->id_customer,
                'id_alamat' => $idAlamat,

                'tanggal_pesan' => now(),
                'status_pesanan' => 'menunggu_pembayaran',
                'status_pembayaran' => 'belum_lunas',

                'ekspedisi_nama' => $rekomendasi->ekspedisi_nama,
                'ekspedisi_layanan' => $rekomendasi->ekspedisi_layanan,
                'harga_ongkir' => $rekomendasi->harga_ongkir ?? 0,

                'kode_voucher' => $rekomendasi->kode_voucher ?? null,
                'diskon_voucher_nominal' => $rekomendasi->diskon_voucher_nominal ?? 0,

                'catatan' => 'Hasil Konversi dari Rekomendasi Chat: ' . $rekomendasi->id_rekomendasi . "\n\n" . $rekomendasi->catatan_rekomendasi,
            ]);

            $totalProduk = 0;

            // Bikin Record Item
            foreach ($rekomendasi->items as $item) {
                $tipeKalkulasi = DB::table('produk_sku')->where('id_sku', $item->id_sku)->value('tipe_kalkulasi') ?? 'standard';

                $pesananItem = PesananItem::create([
                    'id_pesan' => $id_pesan,
                    'id_sku' => $item->id_sku,
                    'nama_produk_snapshot' => $item->nama_produk_snapshot,
                    'jumlah' => $item->jumlah,
                    'tipe_kalkulasi' => $tipeKalkulasi,

                    'atribut_custom_snapshot' => $item->atribut_custom_snapshot,

                    'harga_dasar_awal_snapshot' => $item->harga_dasar_awal_snapshot,
                    'total_diskon_snapshot' => $item->total_diskon_snapshot ?? 0,
                    'rincian_diskon_snapshot' => $item->rincian_diskon_snapshot,
                    'harga_satuan_snapshot' => $item->harga_satuan_snapshot,
                    'hpp_satuan_snapshot' => $item->hpp_satuan_snapshot ?? 0,

                    'estimasi_pengerjaan_snapshot' => $item->estimasi_pengerjaan_snapshot,
                    'harga_pengerjaan_snapshot' => $item->harga_pengerjaan_snapshot ?? 0,
                    'total_berat_snapshot' => $item->total_berat_snapshot ?? 0,

                    'file_desain' => $item->file_desain ?? null,
                    'catatan' => $item->catatan,
                ]);

                $totalFinishing = 0;

                foreach ($item->finishing as $fin) {
                    PesananItemFinishing::create([
                        'id_pesanan_item' => $pesananItem->id,
                        'id_sku_finishing' => $fin->id_sku_finishing,
                        'nama_finishing_snapshot' => $fin->nama_finishing_snapshot,
                        'harga_finishing_snapshot' => $fin->harga_finishing_snapshot,
                        'hpp_finishing_snapshot' => $fin->hpp_finishing_snapshot ?? 0,
                    ]);

                    $totalFinishing += ($fin->harga_finishing_snapshot * $item->jumlah);
                }

                $subtotalItem = ($item->harga_satuan_snapshot * $item->jumlah) + $totalFinishing + ($item->harga_pengerjaan_snapshot ?? 0);
                $totalProduk += $subtotalItem;
            }

            // Update Total Harga SO (sesuaikan dengan kolom yang ada di tabel `pesan`)
            $grandTotal = $totalProduk + ($rekomendasi->harga_ongkir ?? 0) - ($rekomendasi->diskon_voucher_nominal ?? 0);

            $payloadTotal = [];
            foreach (['total_tagihan', 'total_bayar', 'grand_total'] as $kolomTotal) {
                if (Schema::hasColumn('pesan', $kolomTotal)) {
                    $payloadTotal[$kolomTotal] = $grandTotal;
                    break;
                }
            }
            if (Schema::hasColumn('pesan', 'sisa_tagihan')) {
                $payloadTotal['sisa_tagihan'] = $grandTotal;
            }
            if ($payloadTotal !== []) {
                $pesan->update($payloadTotal);
            }

            // Tandai Rekomendasi Udah Punya Link ke SO
            $rekomendasi->update([
                'status_respon' => 'disetujui',
                'id_pesan_terkait' => $id_pesan,
            ]);

            DB::commit();

            return redirect()->route('pesan.detail', $id_pesan)
                ->with('success', 'Sales Order Resmi berhasil dibuat dari rekomendasi chat!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal convert Rekomendasi ke SO: ' . $e->getMessage());
            return back()->with('error', 'Gagal membuat SO: ' . $e->getMessage());
        }
    }
}
