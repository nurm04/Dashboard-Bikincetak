<?php

namespace App\Http\Controllers\Web;

use App\Events\ProduksiBaruEvent;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Komposisi;
use App\Models\PengaturanWeb;
use App\Models\Pesan;
use App\Models\PesananItem;
use App\Models\PesananItemFinishing;
use App\Models\SkuFinishing;
use App\Models\Voucher;
use App\Services\PembayaranService;
use App\Services\PesanService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

class PesanController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('search');
        $filterPembayaran = $request->query('status_pembayaran');
        $filterOperasional = $request->query('status_operasional');

        $query = Pesan::with([
                'customer.user',
                'pembayaran',
                'pesananItem.pesananItemFinishing',
            ])
            ->whereNotIn('status_operasional', ['keranjang']);

        if (!empty($search)) {
            $query->where(function($q) use ($search) {
                $q->where('id_pesan', 'like', "%{$search}%")
                  ->orWhere('kode_transaksi', 'like', "%{$search}%")
                  ->orWhere('kode_voucher', 'like', "%{$search}%")
                  ->orWhere('ekspedisi_nama', 'like', "%{$search}%")
                  ->orWhere('ekspedisi_layanan', 'like', "%{$search}%")
                  ->orWhere('nomor_resi', 'like', "%{$search}%")

                  ->orWhereHas('customer.user', function($qUser) use ($search) {
                      $qUser->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                  })

                  ->orWhereHas('pesananItem', function($qPesananItem) use ($search) {
                      $qPesananItem->where('id_sku', 'like', "%{$search}%")
                                   ->orWhere('nama_produk_snapshot', 'like', "%{$search}%")
                                   ->orWhere('estimasi_pengerjaan_snapshot', 'like', "%{$search}%");
                  })

                  ->orWhereHas('pembayaran', function($qPembayaran) use ($search) {
                      $qPembayaran->where('metode_pembayaran', 'like', "%{$search}%");
                  })

                  ->orWhereHas('alamat', function($qAlamat) use ($search) {
                      $qAlamat->where('nama_penerima', 'like', "%{$search}%")
                              ->orWhere('no_hp', 'like', "%{$search}%")
                              ->orWhere('alamat_lengkap', 'like', "%{$search}%")
                              ->orWhere('provinsi', 'like', "%{$search}%")
                              ->orWhere('kota', 'like', "%{$search}%")
                              ->orWhere('kecamatan', 'like', "%{$search}%")
                              ->orWhere('kode_pos', 'like', "%{$search}%");
                  });
            });
        }

        if (!empty($filterOperasional) && $filterOperasional !== 'semua') {
            $query->where('status_operasional', $filterOperasional);
        }

        if (!empty($filterPembayaran) && $filterPembayaran !== 'semua') {
            $query->where('status_pembayaran', $filterPembayaran);
        }

        $pesanan = $query->latest()->paginate(20)->withQueryString()
            ->through(function ($pesan) {
                $pesan->total_tagihan = PesanService::hitungTotalPesanan($pesan);
                $pesan->total_dibayar = $pesan->pembayaran
                    ->where('status_pembayaran', 'berhasil')
                    ->sum('nominal_bayar');

                return $pesan;
            });

        $typePembayaran = DB::select("SHOW COLUMNS FROM pesan WHERE Field = 'status_pembayaran'")[0]->Type;
        preg_match('/^enum\((.*)\)$/', $typePembayaran, $matchesPembayaran);
        $enumPembayaran = array_map(function($value){ return trim($value, "'"); }, explode(',', $matchesPembayaran[1]));

        $typeOperasional = DB::select("SHOW COLUMNS FROM pesan WHERE Field = 'status_operasional'")[0]->Type;
        preg_match('/^enum\((.*)\)$/', $typeOperasional, $matchesOperasional);
        $enumOperasional = array_map(function($value){ return trim($value, "'"); }, explode(',', $matchesOperasional[1]));

        return Inertia::render('Pesan/Index', [
            'pesanan' => $pesanan,
            'enumPembayaran' => $enumPembayaran,
            'enumOperasional' => $enumOperasional,
            'filters' => $request->only(['search', 'status_pembayaran', 'status_operasional'])
        ]);
    }

    /**
     * Menampilkan halaman riwayat log / audit trail pesanan
     */
    public function logRiwayat($id_pesan)
    {
        // Ambil data pesanan beserta customer-nya
        // Dan tarik semua histori log beserta data staf yang melakukan aksi
        $pesanan = Pesan::with([
            'customer.user',
            'logs.staf.user' // Sesuaikan jika relasi nama di model lu berbeda (misal cuma 'logs.staf')
        ])->findOrFail($id_pesan);

        // Jika pesanan tidak punya log sama sekali (misal data lama), kembalikan dengan pesan
        if ($pesanan->logs->isEmpty()) {
            return back()->with('info', 'Belum ada riwayat log yang tercatat untuk pesanan ini.');
        }

        return inertia('Pesan/LogRiwayat', [
            'pesanan' => $pesanan
        ]);
    }

    public function detail($id_pesan)
    {
        $pesanan = Pesan::with([
                'customer.user',
                'customer.alamat',
                'pesananItem.pesananItemFinishing.skuFinishing',
                'alamat',
                'pembayaran'
            ])
            ->findOrFail($id_pesan);

        $rincian = PesanService::kalkulasiRincianPesanan($pesanan);

        $typePembayaran = DB::select("SHOW COLUMNS FROM pesan WHERE Field = 'status_pembayaran'")[0]->Type;
        preg_match('/^enum\((.*)\)$/', $typePembayaran, $matchesPembayaran);
        $enumPembayaran = array_map(fn($value) => trim($value, "'"), explode(',', $matchesPembayaran[1]));

        $typeOperasional = DB::select("SHOW COLUMNS FROM pesan WHERE Field = 'status_operasional'")[0]->Type;
        preg_match('/^enum\((.*)\)$/', $typeOperasional, $matchesOperasional);
        $enumOperasional = array_map(fn($value) => trim($value, "'"), explode(',', $matchesOperasional[1]));

        $kurirRajaOngkir = PengaturanWeb::where('grup', 'kurir_rajaongkir')
            ->get()
            ->mapWithKeys(function ($item) {
                return [$item->kunci => json_decode($item->nilai, true)];
            });

        $kurirLainnya = PengaturanWeb::where('grup', 'kurir_lainnya')
            ->get()
            ->mapWithKeys(function ($item) {
                return [$item->kunci => json_decode($item->nilai, true)];
            });

        return Inertia::render('Pesan/Detail', [
            'pesanan'         => $pesanan,
            'total_tagihan'   => $rincian['subtotal'],
            'kode_unik'       => $rincian['kode_unik'],
            'total_transfer'  => $rincian['grand_total'],
            'total_dibayar'   => $rincian['total_dibayar'],
            'sisa_tagihan'    => $rincian['sisa_tagihan'],
            'enumPembayaran'  => $enumPembayaran,
            'enumOperasional' => $enumOperasional,
            'kurirRajaOngkir' => $kurirRajaOngkir,
            'kurirLainnya'    => $kurirLainnya,
        ]);
    }

    public function posKasir()
    {
        $customers = Customer::with(['user', 'alamat', 'roleCustomer'])->get();

        $vouchers = Voucher::where('is_active', true)
            ->where('berlaku_dari', '<=', now())
            ->where('berlaku_sampai', '>=', now())
            ->where(function($query) {
                $query->whereNull('kuota_penggunaan')
                    ->orWhere('kuota_penggunaan', '>', 0);
            })
            ->get();

        $typePembayaran = DB::select("SHOW COLUMNS FROM pesan WHERE Field = 'status_pembayaran'")[0]->Type;
        preg_match('/^enum\((.*)\)$/', $typePembayaran, $matchesPembayaran);
        $enumPembayaran = array_map(function($value){ return trim($value, "'"); }, explode(',', $matchesPembayaran[1]));

        // 1. Ambil Kurir RajaOngkir (Filter berdasarkan GRUP)
        $kurirRajaOngkir = PengaturanWeb::where('grup', 'kurir_rajaongkir')
            ->get()
            ->mapWithKeys(function ($item) {
                return [$item->kunci => json_decode($item->nilai, true)];
            });

        // 2. Ambil Kurir Lokal / Lainnya (Filter berdasarkan GRUP juga)
        $kurirLainnya = PengaturanWeb::where('grup', 'kurir_lainnya')
            ->get()
            ->mapWithKeys(function ($item) {
                return [$item->kunci => json_decode($item->nilai, true)];
            });

        return Inertia::render('Pesan/PosKasir', [
            'customers' => $customers,
            'vouchers' => $vouchers,
            'enumPembayaran' => $enumPembayaran,
            'kurirRajaOngkir' => $kurirRajaOngkir,
            'kurirLainnya' => $kurirLainnya,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'id_customer' => 'required|exists:customer,id_customer',
            'id_alamat' => 'required|string',
            'status_pembayaran' => 'required|in:belum_lunas,dibayar_sebagian,lunas',
            'nominal_bayar' => 'nullable|numeric|min:0',

            'kode_voucher' => 'nullable|string',
            'diskon_voucher_nominal' => 'nullable|numeric|min:0',

            'ekspedisi_nama' => 'required|string',
            'ekspedisi_layanan' => 'nullable|string',
            'harga_ongkir' => 'nullable|numeric|min:0',

            'items' => 'required|array|min:1',
            'items.*.id_sku' => 'required|exists:produk_sku,id_sku',
            'items.*.jumlah' => 'required|numeric|min:1',
            'items.*.nama_produk_snapshot' => 'required|string',
            'items.*.harga_satuan_snapshot' => 'required|numeric',

            'items.*.harga_dasar_awal_snapshot' => 'nullable|numeric',
            'items.*.total_diskon_snapshot' => 'nullable|numeric',

            'items.*.atribut_custom_snapshot' => 'nullable',

            'items.*.file_desain' => 'nullable',
            'items.*.tipe_file' => 'nullable|string|in:upload,link,email',
            'items.*.link_file' => 'nullable|string'
        ]);

        try {
            DB::beginTransaction();

            $id_pesan = PesanService::generateId();
            $kode_transaksi = PesanService::generateKodeTransaksi();

            $waktuDeadline = in_array($request->status_pembayaran, ['dibayar_sebagian', 'lunas'])
                ? PesanService::hitungDeadlineKerja($request->items)
                : null;

            $pesanan = Pesan::create([
                'id_pesan' => $id_pesan,
                'kode_transaksi' => $kode_transaksi,
                'id_customer' => $request->id_customer,
                'id_alamat' => $request->id_alamat,
                'sumber_pesanan' => 'pos_kasir',
                'status_operasional' => 'menunggu_diproses',
                'status_pembayaran' => $request->status_pembayaran,
                'waktu_deadline' => $waktuDeadline,

                'kode_voucher' => $request->kode_voucher,
                'diskon_voucher_nominal' => $request->diskon_voucher_nominal ?? 0,

                'ekspedisi_nama' => $request->ekspedisi_nama,
                'ekspedisi_layanan' => $request->ekspedisi_layanan,
                'harga_ongkir' => $request->harga_ongkir ?? 0,
            ]);

            foreach ($request->items as $index => $item) {
                $isCustom = $item['id_sku'] === 'PRD-0001-SKU-001';

                $finishing = isset($item['finishing']) ? json_decode($item['finishing'], true) : [];
                $selectedFinishingIds = [];

                if (!$isCustom && !empty($finishing) && is_array($finishing)) {
                    foreach ($finishing as $fin) {
                        $skuFin = SkuFinishing::find($fin['id_sku_finishing']);
                        if ($skuFin && $skuFin->id_pilihan_finishing) {
                            $selectedFinishingIds[] = $skuFin->id_pilihan_finishing;
                        }
                    }
                }

                // 2. PARSE ATRIBUT CUSTOM ANTI-GAGAL
                $atributCustomRaw = $item['atribut_custom_snapshot'] ?? null;
                $atributCustomArray = [];

                if (is_string($atributCustomRaw)) {
                    $atributCustomArray = json_decode($atributCustomRaw, true);
                    if (!is_array($atributCustomArray)) $atributCustomArray = [];
                } elseif (is_array($atributCustomRaw)) {
                    $atributCustomArray = $atributCustomRaw;
                    $atributCustomRaw = json_encode($atributCustomArray);
                }

                // 3. Set Berat Total & HPP
                $totalBeratItem = $isCustom ? 0 : PesanService::hitungBeratTotalItem($item['id_sku'], $item['jumlah'], $selectedFinishingIds, $atributCustomArray);

                $hppSatuan = 0;
                if (!$isCustom) {
                    $multiplierBahanUtama = 1;

                    if (isset($atributCustomArray['Jumlah Halaman'])) {
                        $multiplierBahanUtama = max(1, (int) $atributCustomArray['Jumlah Halaman']);
                    }
                    elseif (isset($atributCustomArray['Panjang']) && isset($atributCustomArray['Lebar'])) {
                        $panjang = (float) str_replace(',', '.', $atributCustomArray['Panjang']);
                        $lebar = (float) str_replace(',', '.', $atributCustomArray['Lebar']);
                        $multiplierBahanUtama = $panjang * $lebar;
                    }

                    $komposisiDasar = Komposisi::where('id_sku', $item['id_sku'])
                        ->whereNull('id_pilihan_finishing')
                        ->get();

                    foreach ($komposisiDasar as $kd) {
                        $hppSatuan += ($kd->hpp * $multiplierBahanUtama);
                    }
                }

                // 4. File Upload Logic
                $fileDesainData = null;
                if ($request->hasFile("items.{$index}.file_desain")) {
                    $file = $request->file("items.{$index}.file_desain");
                    if (is_array($file)) $file = $file[0];

                    $filename = "{$id_pesan}-" . \Illuminate\Support\Str::random(6) . "." . $file->getClientOriginalExtension();
                    $path = $file->storeAs('desain_pesanan', $filename, 'public');

                    $fileDesainData = ['tipe' => 'upload', 'nilai' => $path];
                } elseif (isset($item['tipe_file']) && $item['tipe_file'] === 'link') {
                    $fileDesainData = ['tipe' => 'link', 'nilai' => $item['link_file'] ?? ''];
                } elseif (isset($item['tipe_file']) && $item['tipe_file'] === 'email') {
                    $fileDesainData = ['tipe' => 'email', 'nilai' => 'Akan dikirim oleh customer melalui Email.'];
                }

                $rincianDiskonArray = null;
                if (isset($item['rincian_diskon_snapshot']) && !empty($item['rincian_diskon_snapshot'])) {
                    $rincianDiskonArray = is_string($item['rincian_diskon_snapshot'])
                        ? json_decode($item['rincian_diskon_snapshot'], true)
                        : $item['rincian_diskon_snapshot'];
                }

                $pesananItem = PesananItem::create([
                    'id_pesan' => $id_pesan,
                    'id_sku' => $item['id_sku'],
                    'nama_produk_snapshot' => $item['nama_produk_snapshot'],
                    'jumlah' => $item['jumlah'],

                    'harga_dasar_awal_snapshot' => $item['harga_dasar_awal_snapshot'] ?? $item['harga_satuan_snapshot'],
                    'total_diskon_snapshot' => $item['total_diskon_snapshot'] ?? 0,
                    'rincian_diskon_snapshot' => $rincianDiskonArray,

                    'harga_satuan_snapshot' => $item['harga_satuan_snapshot'],
                    'hpp_satuan_snapshot' => $hppSatuan,
                    'estimasi_pengerjaan_snapshot' => $item['estimasi_pengerjaan'] ?? 'Reguler',
                    'harga_pengerjaan_snapshot' => $item['harga_pengerjaan_snapshot'] ?? 0,
                    'total_berat_snapshot' => $totalBeratItem,
                    'file_desain' => $fileDesainData,
                    'catatan' => $item['catatan'] ?? null,

                    'atribut_custom_snapshot' => empty($atributCustomArray) ? null : $atributCustomRaw
                ]);

                // 5. FINISHING LOOP: SIMPAN JUGA TIPE & KALI JUMLAH PESAN
                if (!$isCustom && !empty($finishing) && is_array($finishing)) {
                    foreach ($finishing as $fin) {
                        $skuFinishingAsli = SkuFinishing::find($fin['id_sku_finishing']);
                        $idPilihanFinishing = $skuFinishingAsli
                            ? $skuFinishingAsli->id_pilihan_finishing
                            : $fin['id_sku_finishing'];

                        $hppFinishing = Komposisi::where('id_sku', $item['id_sku'])
                            ->where('id_pilihan_finishing', $idPilihanFinishing)
                            ->sum('hpp');

                        PesananItemFinishing::create([
                            'id_pesanan_item'         => $pesananItem->id,
                            'id_sku_finishing'        => $fin['id_sku_finishing'],
                            'nama_finishing_snapshot' => $fin['nama_finishing_snapshot'],
                            'harga_finishing_snapshot'=> $fin['harga_finishing_snapshot'],
                            'hpp_finishing_snapshot'  => $hppFinishing,
                            // 👇 TAMBAHAN KOLOM AGAR KALKULASI BACKEND AMAN 👇
                            'tipe'                    => $fin['tipe'] ?? 'nominal',
                            'kali_jumlah_pesan'       => $fin['kali_jumlah_pesan'] ?? false,
                        ]);
                    }
                }
            }

            PembayaranService::catatPembayaranKasir(
                $pesanan,
                $request->status_pembayaran,
                $request->nominal_bayar,
                auth()->user()?->staf?->id_staf
            );

            // 🌟 HITUNG RINCIAN PESANAN MENGGUNAKAN METHOD YANG SUDAH ADA 🌟
            $rincian = PesanService::kalkulasiRincianPesanan($pesanan->load('pesananItem.pesananItemFinishing', 'pembayaran'));

            $dataBaru = PesanService::getSnapshotPesanan($pesanan->id_pesan);

            PesanService::catatLog(
                $pesanan->id_pesan,
                'buat_pesanan',
                'Pesanan dibuat melalui POS Kasir',
                null,
                $dataBaru
            );

            $rekening = [
                'bank' => env('BANK_NAME'),
                'nomor' => env('BANK_NUMBER'),
                'atas_nama' => env('BANK_OWNER'),
            ];

            // 🌟 KIRIM NOTIFIKASI CHECKOUT DENGAN PARAMETER YANG BENAR 🌟
            PesanService::kirimNotifikasiCheckout(
                $pesanan,
                (int) $rincian['subtotal'],
                (int) $rincian['kode_unik'],
                $rekening
            );

            if ($request->kode_voucher && $request->diskon_voucher_nominal > 0) {
                $dipakai = Voucher::where('kode_voucher', $request->kode_voucher)
                                  ->whereNotNull('kuota_penggunaan')
                                  ->where('kuota_penggunaan', '>', 0)
                                  ->first();

                if ($dipakai) {
                    $dipakai->decrement('kuota_penggunaan');
                }
            }

            DB::commit();

            return redirect()->route('pesan.index')->with('success', 'Pesanan berhasil dibuat!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal membuat pesanan: ' . $e->getMessage());
            return back()->with('error', 'Gagal membuat pesanan: ' . $e->getMessage());
        }
    }

    public function updateResi(Request $request, $id_pesan)
    {
        $request->validate([
            'nomor_resi' => 'required|string|max:50'
        ]);

        $pesanan = Pesan::findOrFail($id_pesan);
        $pesanan->nomor_resi = strtoupper($request->nomor_resi);
        $pesanan->save();

        return back()->with('success', 'Nomor Resi berhasil disimpan!');
    }

    public function cetakNota($id_pesan)
    {
        $pesanan = Pesan::with([
            'pesananItem.pesananItemFinishing.skuFinishing',
            'customer.user',
            'alamat',
            'pembayaran'
        ])->where('id_pesan', $id_pesan)->firstOrFail();

        $rincian = PesanService::kalkulasiRincianPesanan($pesanan);

        $pengaturan = PengaturanWeb::all()->keyBy('kunci')->map(function ($item) {
            return $item->nilai_parsed;
        });

        return inertia('Pesan/CetakNota', [
            'pesanan'       => $pesanan,
            'kode_unik'     => $rincian['kode_unik'],
            'grand_total'   => $rincian['grand_total'],
            'total_dibayar' => $rincian['total_dibayar'],
            'sisa_tagihan'  => $rincian['sisa_tagihan'],
            'pengaturan'    => $pengaturan,

            'bank_name'     => env('BANK_NAME', 'BCA'),
            'bank_number'   => env('BANK_NUMBER', '1930566086'),
            'bank_owner'    => env('BANK_OWNER', 'Mohammad Chairul Anam'),
        ]);
    }

    public function cetakLabel($id_pesan)
    {
        $pesanan = Pesan::with([
            'pesananItem.pesananItemFinishing.skuFinishing',
            'customer.user',
            'alamat'
        ])->where('id_pesan', $id_pesan)->firstOrFail();

        return inertia('Pesan/CetakLabel', [
            'pesanan' => $pesanan
        ]);
    }

    public function cetakLabelItem($id)
    {
        $item = PesananItem::with([
            'pesananItemFinishing',
            'pesan.customer.user',
            'pesan.alamat'
        ])->findOrFail($id);

        return inertia('Pesan/CetakLabelItem', [
            'item' => $item
        ]);
    }

    private function cekBisaDiedit(Pesan $pesanan)
    {
        $statusDilarang = ['proses_pengerjaan', 'proses_pengantaran', 'selesai', 'batal'];

        if (in_array($pesanan->status_operasional, $statusDilarang)) {
            throw new HttpResponseException(
                redirect()->back()->with('error', 'Pesanan sudah masuk tahap pengerjaan/selesai dan tidak dapat diubah lagi.')
            );
        }
    }

    public function lemparKeProduksi(Request $request, $id_pesan)
    {
        try {
            DB::beginTransaction();

            $pesan = Pesan::with('pesananItem')->findOrFail($id_pesan);

            if ($pesan->status_pembayaran === 'belum_lunas' && is_null($pesan->waktu_deadline)) {
                $dataLama = PesanService::getSnapshotPesanan($id_pesan);

                $pesan->waktu_deadline = PesanService::hitungDeadlineKerja($pesan->pesananItem);;

                $pesan->status_operasional = 'menunggu_diproses';
                $pesan->save();

                $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

                PesanService::catatLog(
                    $pesan->id_pesan,
                    'pindah_produksi',
                    'Pesanan Tempo dimasukkan ke antrean produksi (Set Waktu Deadline)',
                    $dataLama,
                    $dataBaru
                );

                event(new ProduksiBaruEvent($pesan));
            }

            DB::commit();
            return back()->with('success', 'Pesanan Tempo berhasil dimasukkan ke antrean produksi.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal melempar pesanan ke produksi: ' . $e->getMessage());
            return back()->with('error', 'Gagal memproses pesanan: ' . $e->getMessage());
        }
    }

    public function updateAlamat(Request $request, $id_pesan)
    {
        $validated = $request->validate([
            'id_alamat' => 'required|exists:alamat,id_alamat',
            'ekspedisi_nama' => 'required|string',
            'ekspedisi_layanan' => 'required|string',
            'harga_ongkir' => 'required|numeric|min:0',
        ]);

        $pesanan = Pesan::findOrFail($id_pesan);
        $statusTerlarang = [
            'proses_pengantaran',
            'selesai',
            'batal',
        ];

        if (in_array($pesanan->status_operasional, $statusTerlarang, true)) {
            return back()->with(
                'error',
                'Alamat dan pengiriman tidak dapat diubah karena pesanan sudah masuk tahap pengantaran atau telah selesai.'
            );
        }

        DB::beginTransaction();

        try {
            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            // Normalisasi nama ekspedisi
            $isAmbilDiToko = strtolower(trim($validated['ekspedisi_nama']))
                === 'ambil di toko';

            $ekspedisiNama = $isAmbilDiToko
                ? 'Ambil di Toko'
                : strtoupper(trim($validated['ekspedisi_nama']));

            $ekspedisiLayanan = $isAmbilDiToko
                ? 'Ambil Sendiri'
                : $validated['ekspedisi_layanan'];

            $hargaOngkir = $isAmbilDiToko
                ? 0
                : (float) $validated['harga_ongkir'];

            // Update data pengiriman satu kali
            DB::table('pesan')
                ->where('id_pesan', $pesanan->id_pesan)
                ->update([
                    'id_alamat' => $validated['id_alamat'],
                    'ekspedisi_nama' => $ekspedisiNama,
                    'ekspedisi_layanan' => $ekspedisiLayanan,
                    'harga_ongkir' => $hargaOngkir,
                    'updated_at' => now(),
                ]);

            // Sinkronisasi total tagihan
            $this->sinkronisasiKeuanganPesanan($pesanan->id_pesan);

            // Ambil data terbaru setelah sinkronisasi
            $pesananTerbaru = DB::table('pesan')
                ->where('id_pesan', $pesanan->id_pesan)
                ->first();

            Log::info('HASIL UPDATE ALAMAT DAN PENGIRIMAN', [
                'id_pesan' => $pesanan->id_pesan,
                'payload' => $validated,
                'hasil_database' => [
                    'id_alamat' => $pesananTerbaru->id_alamat ?? null,
                    'ekspedisi_nama' => $pesananTerbaru->ekspedisi_nama ?? null,
                    'ekspedisi_layanan' => $pesananTerbaru->ekspedisi_layanan ?? null,
                    'harga_ongkir' => $pesananTerbaru->harga_ongkir ?? null,
                ],
            ]);

            $dataBaru = PesanService::getSnapshotPesanan($pesanan->id_pesan);

            PesanService::catatLog(
                $pesanan->id_pesan,
                'edit_pesanan',
                'Staf mengubah Alamat dan/atau Ekspedisi Pengiriman',
                $dataLama,
                $dataBaru
            );

            DB::commit();

            return back()->with(
                'success',
                'Alamat & Pengiriman berhasil diperbarui!'
            );

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error('Gagal update alamat dan pengiriman', [
                'id_pesan' => $id_pesan,
                'payload' => $request->all(),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return back()->with(
                'error',
                'Gagal memperbarui alamat pengiriman: ' . $e->getMessage()
            );
        }
    }

    public function addItem(Request $request)
    {
        $pesanan = Pesan::findOrFail($request->id_pesan);

        $this->cekBisaDiedit($pesanan);

        DB::beginTransaction();
        try {
            $dataLama = PesanService::getSnapshotPesanan($request->id_pesan);

            $item = $this->saveItem($request);
            $this->sinkronisasiKeuanganPesanan($request->id_pesan);

            $dataBaru = PesanService::getSnapshotPesanan($request->id_pesan);

            PesanService::catatLog(
                $request->id_pesan,
                'tambah_item',
                'Staf menambahkan item baru ke dalam pesanan',
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Item berhasil ditambahkan.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal tambah item: '.$e->getMessage());
            return back()->with('error', 'Gagal tambah item: '.$e->getMessage());
        }
    }

    public function updateItem(Request $request, $id)
    {
        $item = PesananItem::findOrFail($id);
        $pesanan = Pesan::findOrFail($item->id_pesan);

        $this->cekBisaDiedit($pesanan);

        DB::beginTransaction();
        try {
            $dataLama = PesanService::getSnapshotPesanan($pesanan->id_pesan);

            $this->saveItem($request, $item);
            $this->sinkronisasiKeuanganPesanan($pesanan->id_pesan);

            $dataBaru = PesanService::getSnapshotPesanan($pesanan->id_pesan);

            PesanService::catatLog(
                $pesanan->id_pesan,
                'edit_item',
                'Staf mengubah rincian produk/finishing pada item pesanan',
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Item berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal update item: '.$e->getMessage());
            return back()->with('error', 'Gagal update item: '.$e->getMessage());
        }
    }

    public function deleteItem($id)
    {
        $item = PesananItem::findOrFail($id);
        $pesanan = Pesan::findOrFail($item->id_pesan);

        $this->cekBisaDiedit($pesanan);

        DB::beginTransaction();
        try {
            $id_pesan = $item->id_pesan;

            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            $item->pesananItemFinishing()->delete();
            $item->delete();

            $this->sinkronisasiKeuanganPesanan($id_pesan);

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

            PesanService::catatLog(
                $id_pesan,
                'hapus_item',
                'Staf menghapus item dari keranjang pesanan',
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Item berhasil dihapus.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return back()->with(
                'error',
                'Gagal menghapus item.'
            );
        }
    }

    private function saveItem(Request $request, PesananItem $item = null)
    {
        $request->validate([
            'id_pesan' => 'required|exists:pesan,id_pesan',
            'id_sku' => 'required|exists:produk_sku,id_sku',
            'jumlah' => 'required|numeric|min:1',
            'harga_satuan_snapshot' => 'required|numeric',
            'harga_dasar_awal_snapshot' => 'nullable|numeric',
            'total_diskon_snapshot' => 'nullable|numeric',
            'estimasi_pengerjaan' => 'required',
            'harga_pengerjaan_snapshot' => 'nullable|numeric',

            'atribut_custom_snapshot' => 'nullable',

            'file' => 'nullable',
            'tipe_file' => 'nullable|string|in:upload,link,email',
            'link_file' => 'nullable|string',
        ]);

        $finishing = isset($request->finishing)
            ? json_decode($request->finishing, true)
            : [];

        $selectedFinishingIds = [];
        if (!empty($finishing)) {
            foreach ($finishing as $fin) {
                $skuFin = SkuFinishing::find($fin['id_sku_finishing']);
                if ($skuFin && $skuFin->id_pilihan_finishing) {
                    $selectedFinishingIds[] = $skuFin->id_pilihan_finishing;
                }
            }
        }

        // 1. PARSE ATRIBUT CUSTOM
        $atributCustomArray = null;
        $atributCustomRaw = $request->atribut_custom_snapshot;

        if (!empty($atributCustomRaw)) {
            $atributCustomArray = is_string($atributCustomRaw)
                ? json_decode($atributCustomRaw, true)
                : $atributCustomRaw;
        }

        // 2. LOGIKA HALAMAN (LANGSUNG AMBIL HALAMAN, TANPA DIBAGI SISI)
        $jumlahHalaman = isset($atributCustomArray['Jumlah Halaman']) ? max(1, (int)$atributCustomArray['Jumlah Halaman']) : 1;

        // 3. HITUNG BERAT (Akan menggunakan fungsi yang sudah diperbaiki di bawah)
        $totalBeratItem = PesanService::hitungBeratTotalItem(
            $request->id_sku,
            $request->jumlah,
            $selectedFinishingIds,
            $atributCustomArray ?? []
        );

        // 4. HITUNG HPP SATUAN (HPP Komposisi x Jumlah Halaman)
        $hppSatuan = 0;
        $komposisiDasar = Komposisi::where('id_sku', $request->id_sku)
            ->whereNull('id_pilihan_finishing')
            ->get();

        foreach ($komposisiDasar as $kd) {
            $hppSatuan += ($kd->hpp * $jumlahHalaman);
        }

        // 5. URUSAN FILE UPLOAD
        $fileDesainData = $item?->file_desain;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $filename = $request->id_pesan . '-' . Str::random(6) . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('desain_pesanan', $filename, 'public');
            $fileDesainData = ['tipe' => 'upload', 'nilai' => $path];
        } elseif ($request->tipe_file === 'link') {
            $fileDesainData = ['tipe' => 'link', 'nilai' => $request->link_file ?? ''];
        } elseif ($request->tipe_file === 'email') {
            $fileDesainData = ['tipe' => 'email', 'nilai' => 'Akan dikirim oleh customer melalui Email.'];
        }

        $rincianDiskonArray = null;
        if ($request->filled('rincian_diskon_snapshot')) {
            $rincianDiskonArray = is_string($request->rincian_diskon_snapshot)
                ? json_decode($request->rincian_diskon_snapshot, true)
                : $request->rincian_diskon_snapshot;
        }

        // Siapkan string JSON untuk DB
        $atributStringUntukDB = empty($atributCustomArray) ? null : (is_string($atributCustomRaw) ? $atributCustomRaw : json_encode($atributCustomArray));

        $data = [
            'id_pesan' => $request->id_pesan,
            'id_sku' => $request->id_sku,
            'nama_produk_snapshot' => $request->nama_produk_snapshot,
            'jumlah' => $request->jumlah,

            'harga_dasar_awal_snapshot' => $request->harga_dasar_awal_snapshot ?? $request->harga_satuan_snapshot,
            'total_diskon_snapshot' => $request->total_diskon_snapshot ?? 0,
            'rincian_diskon_snapshot' => $rincianDiskonArray,

            'harga_satuan_snapshot' => $request->harga_satuan_snapshot,
            'hpp_satuan_snapshot' => $hppSatuan,

            'estimasi_pengerjaan_snapshot' => $request->estimasi_pengerjaan,
            'harga_pengerjaan_snapshot' => $request->harga_pengerjaan_snapshot ?? 0,

            'total_berat_snapshot' => $totalBeratItem,
            'file_desain' => $fileDesainData,

            'catatan' => $request->catatan,
            'atribut_custom_snapshot' => $atributStringUntukDB,
        ];

        if ($item) {
            $item->update($data);
        } else {
            $item = PesananItem::create($data);
        }

        // 6. FINISHING (Tambah tipe & kali_jumlah_pesan)
        $item->pesananItemFinishing()->delete();
        if (!empty($finishing)) {
            foreach ($finishing as $fin) {
                $skuFinishing = SkuFinishing::find($fin['id_sku_finishing']);
                $idPilihanFinishing = $skuFinishing
                    ? $skuFinishing->id_pilihan_finishing
                    : $fin['id_sku_finishing'];

                $hppFinishing = Komposisi::where('id_sku', $request->id_sku)
                    ->where('id_pilihan_finishing', $idPilihanFinishing)
                    ->sum('hpp');

                $kaliQty = false;
                if (array_key_exists('kali_jumlah_pesan', $fin)) {
                    $kaliQty = filter_var($fin['kali_jumlah_pesan'], FILTER_VALIDATE_BOOLEAN);
                } elseif ($skuFinishing) {
                    $kaliQty = filter_var($skuFinishing->kali_jumlah_pesan, FILTER_VALIDATE_BOOLEAN);
                }

                $item->pesananItemFinishing()->create([
                    'id_sku_finishing' => $fin['id_sku_finishing'],
                    'nama_finishing_snapshot' => $fin['nama_finishing_snapshot'],
                    'harga_finishing_snapshot' => $fin['harga_finishing_snapshot'],

                    'tipe' => $fin['tipe'] ?? ($skuFinishing->tipe ?? 'nominal'),
                    'kali_jumlah_pesan' => $kaliQty,

                    'hpp_finishing_snapshot' => $hppFinishing,
                ]);
            }
        }

        return $item;
    }

    private function sinkronisasiKeuanganPesanan($id_pesan)
    {
        $pesanan = Pesan::with(['pesananItem.pesananItemFinishing', 'pembayaran'])->findOrFail($id_pesan);

        $rincian = PesanService::kalkulasiRincianPesanan($pesanan);

        $totalTagihan = $rincian['grand_total'];
        $totalDibayar = $rincian['total_dibayar'];

        if ($totalTagihan <= 0) {
            $pesanan->status_pembayaran = 'belum_lunas';
        } elseif ($totalDibayar >= $totalTagihan) {
            $pesanan->status_pembayaran = 'lunas';
        } elseif ($totalDibayar > 0) {
            $pesanan->status_pembayaran = 'dibayar_sebagian';
        } else {
            $pesanan->status_pembayaran = 'belum_lunas';
        }

        $pesanan->save();
    }
}
