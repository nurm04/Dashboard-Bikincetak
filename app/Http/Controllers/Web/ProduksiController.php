<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\BahanBaku;
use App\Models\BukuBesar;
use App\Models\Komposisi;
use App\Models\PengaturanWeb;
use App\Models\Pesan;
use App\Models\PesananItem;
use App\Models\PesananItemProduksi;
use App\Models\Staf;
use App\Models\Vendor;
use App\Services\PesanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ProduksiController extends Controller
{
    /**
     * FASE 1: Menampilkan Halaman Dashboard Produksi
     * Mengurutkan data berdasarkan deadline paling mepet (Revisi 9)
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $vendorId = null;
        $search = $request->query('search');

        if ($user->role === 'vendor') {
            $vendorId = Vendor::where('user_id', $user->id)->value('id_vendor');
        }

        $query = Pesan::query()
            ->where(function ($q) {
                $q->whereIn('status_operasional', ['menunggu_diproses', 'proses_pengerjaan'])
                ->orWhereHas('pesananItem.pesananItemProduksi', function ($q2) {
                    $q2->where('status_pengerjaan', 'menunggu');
                });
            })
            ->where(function ($q) {
                $q->whereNotNull('waktu_deadline')
                ->orWhereIn('status_pembayaran', ['dibayar_sebagian', 'lunas']);
            });

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('id_pesan', 'like', "%{$search}%")
                ->orWhere('kode_transaksi', 'like', "%{$search}%")
                ->orWhere('kode_voucher', 'like', "%{$search}%")
                ->orWhere('ekspedisi_nama', 'like', "%{$search}%")
                ->orWhere('ekspedisi_layanan', 'like', "%{$search}%")
                ->orWhere('nomor_resi', 'like', "%{$search}%")

                ->orWhereHas('customer.user', function ($qUser) use ($search) {
                    $qUser->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                })

                ->orWhereHas('pesananItem', function ($qPesananItem) use ($search) {
                    $qPesananItem->where('id_sku', 'like', "%{$search}%")
                                ->orWhere('nama_produk_snapshot', 'like', "%{$search}%")
                                ->orWhere('estimasi_pengerjaan_snapshot', 'like', "%{$search}%");
                })

                ->orWhereHas('pembayaran', function ($qPembayaran) use ($search) {
                    $qPembayaran->where('metode_pembayaran', 'like', "%{$search}%");
                })

                ->orWhereHas('alamat', function ($qAlamat) use ($search) {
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

        if ($user->role === 'vendor') {
            $query->whereHas('pesananItem.pesananItemProduksi', function ($q) use ($vendorId) {
                $q->where('id_vendor', $vendorId);
            });

            $query->with([
                'customer.user',
                'customer.alamat',
                'pesananItem' => function ($q) use ($vendorId) {
                    $q->whereHas('pesananItemProduksi', function ($q2) use ($vendorId) {
                        $q2->where('id_vendor', $vendorId);
                    })->with([
                        'pesananItemProduksi' => function ($q3) use ($vendorId) {
                            $q3->where('id_vendor', $vendorId)->with('vendor');
                        },
                        'pesananItemFinishing'
                    ]);
                }
            ]);
        } else {
            $query->with([
                'customer.user',
                'customer.alamat',
                'pesananItem.pesananItemProduksi.vendor',
                'pesananItem.pesananItemFinishing'
            ]);
        }

        $pesananProduksi = $query->orderBy('waktu_deadline', 'asc')->get();
        $vendors = Vendor::where('is_active', true)->get();
        $stafs = Staf::with('user')->get();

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

        return Inertia::render('Produksi/Index', [
            'pesananProduksi' => $pesananProduksi,
            'vendors' => $vendors,
            'currentVendorId' => $vendorId,
            'stafs' => $stafs,
            'kurirRajaOngkir' => $kurirRajaOngkir,
            'kurirLainnya' => $kurirLainnya,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * FASE 2: Aksi Ubah ke Proses Pengerjaan & Alokasi Tugas Multi-Vendor
     */
    public function alokasiProduksi(Request $request, $id_pesan)
    {
        $request->validate([
            'alokasi' => 'required|array|min:1',
            'alokasi.*.id_pesanan_item' => 'required|exists:pesanan_item,id',
            'alokasi.*.is_rejected' => 'nullable|boolean',
            'alokasi.*.rejected_ids' => 'nullable|array',
            'alokasi.*.rejected_ids.*' => 'integer',
            'alokasi.*.skema' => 'required|array|min:1',
            'alokasi.*.skema.*.id_jadwal' => 'nullable|integer',
            'alokasi.*.skema.*.kategori_produksi' => 'required|in:digital,offset,indoor,outdoor,sablon,desain',
            'alokasi.*.skema.*.tipe_pengerjaan' => 'required|in:sendiri,vendor',
            'alokasi.*.skema.*.id_vendor' => 'nullable|required_if:alokasi.*.skema.*.tipe_pengerjaan,vendor|exists:vendor,id_vendor',
            'alokasi.*.skema.*.id_staf_pelaksana' => 'nullable|required_if:alokasi.*.skema.*.tipe_pengerjaan,sendiri|exists:staf,id_staf',
            'alokasi.*.skema.*.qty_dikerjakan' => 'required|numeric|min:1',
            'alokasi.*.skema.*.instruksi_pengerjaan' => 'nullable|string'
        ]);

        $pesanan = Pesan::findOrFail($id_pesan);

        try {
            DB::beginTransaction();

            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            foreach ($request->alokasi as $itemAlokasi) {
                $item = PesananItem::findOrFail($itemAlokasi['id_pesanan_item']);
                $isPartialReallocation = !empty($itemAlokasi['is_rejected']) || !empty($itemAlokasi['rejected_ids']);

                $totalQtyInput = collect($itemAlokasi['skema'])->sum('qty_dikerjakan');

                if ($isPartialReallocation) {
                    $rejectedQuery = PesananItemProduksi::where('id_pesanan_item', $item->id)
                        ->where('status_pengerjaan', 'menunggu');

                    if (!empty($itemAlokasi['rejected_ids'])) {
                        $rejectedQuery->whereIn('id', $itemAlokasi['rejected_ids']);
                    }

                    $targetQty = (float) $rejectedQuery->sum('qty_dikerjakan');
                    if ($targetQty <= 0) {
                        $targetQty = (float) $item->jumlah;
                    }

                    if ($totalQtyInput != $targetQty) {
                        throw new \Exception("Total alokasi ulang Qty untuk produk {$item->nama_produk_snapshot} ({$totalQtyInput}) tidak sama dengan Qty yang ditolak ({$targetQty}).");
                    }

                    $rejectedQuery->delete();
                } else {
                    if ($totalQtyInput != $item->jumlah) {
                        throw new \Exception("Total alokasi Qty untuk produk {$item->nama_produk_snapshot} ({$totalQtyInput}) tidak sama dengan total order ({$item->jumlah}).");
                    }

                    PesananItemProduksi::where('id_pesanan_item', $item->id)->delete();
                }

                foreach ($itemAlokasi['skema'] as $skema) {
                    $isVendor = $skema['tipe_pengerjaan'] === 'vendor';

                    PesananItemProduksi::create([
                        'id_pesanan_item' => $item->id,
                        'kategori_produksi' => $skema['kategori_produksi'],
                        'tipe_pengerjaan' => $skema['tipe_pengerjaan'],
                        'id_vendor' => $isVendor ? $skema['id_vendor'] : null,
                        'id_staf_pelaksana' => !$isVendor ? $skema['id_staf_pelaksana'] : null,
                        'qty_dikerjakan' => $skema['qty_dikerjakan'],
                        'status_pengerjaan' => $isVendor ? 'menunggu' : 'sedang_diproses',
                        'instruksi_pengerjaan' => $skema['instruksi_pengerjaan'] ?? null,
                        'deskripsi_pengerjaan' => null
                    ]);
                }
            }

            if ($pesanan->status_operasional === 'menunggu_diproses') {
                $pesanan->status_operasional = 'proses_pengerjaan';
                $pesanan->save();
            }

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

            PesanService::catatLog(
                $id_pesan,
                'alokasi_pekerjaan',
                'Staf mengatur alokasi pengerjaan produksi (In-House / Vendor) dan mengubah status ke Proses Pengerjaan',
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Alokasi produksi berhasil disimpan dan status diubah ke Proses Pengerjaan.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal Alokasi Produksi: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    public function alokasiUlangSchedule(Request $request, $id_item_produksi)
    {
        $user = auth()->user()->load('staf', 'vendor');
        $isAdmin = $user->role === 'staf' && optional($user->staf)->id_role_staf === 'ROLE-STAF-ADMIN';

        if (!$isAdmin) {
            return back()->with('error', 'Akses ditolak! Fitur alokasi ulang hanya tersedia untuk Admin.');
        }

        $request->validate([
            'kategori_produksi' => 'required|in:digital,offset,indoor,outdoor,sablon,desain',
            'tipe_pengerjaan' => 'required|in:sendiri,vendor',
            'id_vendor' => 'nullable|required_if:tipe_pengerjaan,vendor|exists:vendor,id_vendor',
            'id_staf_pelaksana' => 'nullable|required_if:tipe_pengerjaan,sendiri|exists:staf,id_staf',
            'qty_dikerjakan' => 'required|numeric|min:1',
            'instruksi_pengerjaan' => 'nullable|string',
        ]);

        $schedule = PesananItemProduksi::with('pesananItem')->findOrFail($id_item_produksi);
        $item = $schedule->pesananItem;
        $id_pesan = $item->id_pesan;

        try {
            DB::beginTransaction();

            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            $isVendor = $request->tipe_pengerjaan === 'vendor';
            $stafId = !$isVendor
                ? ($request->id_staf_pelaksana ?? ($user->staf->id_staf ?? null))
                : null;

            // Jika status sebelumnya 'selesai' dan dipindah/dialokasikan ulang, kembalikan ke aktif sesuai tipe
            $statusBaru = $isVendor ? 'menunggu' : 'sedang_diproses';

            $schedule->update([
                'kategori_produksi' => $request->kategori_produksi,
                'tipe_pengerjaan' => $request->tipe_pengerjaan,
                'id_vendor' => $isVendor ? $request->id_vendor : null,
                'id_staf_pelaksana' => $stafId,
                'qty_dikerjakan' => $request->qty_dikerjakan,
                'instruksi_pengerjaan' => $request->instruksi_pengerjaan,
                'status_pengerjaan' => $statusBaru,
                'deskripsi_pengerjaan' => null,
                'total_tagihan_vendor' => null,
                'file_nota' => null,
            ]);

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);
            $pelaksanaLabel = $isVendor
                ? 'Vendor #' . $request->id_vendor
                : 'In-House';

            PesanService::catatLog(
                $id_pesan,
                'alokasi_ulang_pekerjaan',
                "Admin melakukan alokasi ulang tugas '{$request->kategori_produksi}' ({$request->qty_dikerjakan} qty) untuk item '{$item->nama_produk_snapshot}' ke {$pelaksanaLabel}",
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Alokasi ulang tugas berhasil disimpan.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal Alokasi Ulang Schedule: ' . $e->getMessage());
            return back()->with('error', 'Gagal memproses alokasi ulang: ' . $e->getMessage());
        }
    }

    /**
     * Konfirmasi Vendor: Terima atau Tolak Tugas Produksi/Desain
     */
    public function responVendorProduksi(Request $request, $id_item_produksi)
    {
        $request->validate([
            'aksi' => 'required|in:terima,tolak',
            'alasan_tolak' => 'nullable|string|max:500',
        ]);

        $schedule = PesananItemProduksi::with('pesananItem.pesan', 'vendor')
            ->findOrFail($id_item_produksi);

        $user = auth()->user()->load('vendor');
        $vendorId = $user->vendor ? $user->vendor->id_vendor : null;

        if (
            $schedule->tipe_pengerjaan !== 'vendor' ||
            (!$vendorId && $user->role === 'vendor') ||
            ($user->role === 'vendor' && $vendorId !== $schedule->id_vendor)
        ) {
            return back()->with('error', 'Akses ditolak! Tugas ini bukan milik vendor Anda.');
        }

        try {
            DB::beginTransaction();

            $item = $schedule->pesananItem;
            $id_pesan = $item->id_pesan;
            $dataLama = PesanService::getSnapshotPesanan($id_pesan);
            $namaVendor = $schedule->vendor->nama_vendor ?? 'Vendor';

            if ($request->aksi === 'terima') {
                $schedule->update([
                    'status_pengerjaan' => 'sedang_diproses',
                ]);

                $pesanLog = "Vendor '{$namaVendor}' menerima tugas {$schedule->kategori_produksi} untuk item '{$item->nama_produk_snapshot}'";
                $flashMsg = 'Tugas diterima dan status diubah menjadi Sedang Diproses.';
            } else {
                $alasan = trim((string) $request->input('alasan_tolak', ''));
                $catatanTolak = "[DITOLAK VENDOR: {$namaVendor}]" . ($alasan !== '' ? " Alasan: {$alasan}" : '');

                $schedule->update([
                    'status_pengerjaan' => 'menunggu',
                    'id_vendor' => null,
                    'deskripsi_pengerjaan' => $catatanTolak,
                ]);

                $pesanLog = "Vendor '{$namaVendor}' menolak tugas {$schedule->kategori_produksi} untuk item '{$item->nama_produk_snapshot}' dan dikembalikan ke Alokasi";
                $flashMsg = 'Tugas ditolak dan dikembalikan ke Tab Alokasi untuk dialokasikan ulang.';
            }

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);
            PesanService::catatLog(
                $id_pesan,
                $request->aksi === 'terima' ? 'vendor_terima_tugas' : 'vendor_tolak_tugas',
                $pesanLog,
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', $flashMsg);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal merespon tugas vendor: ' . $e->getMessage());
            return back()->with('error', 'Gagal memproses respon vendor: ' . $e->getMessage());
        }
    }

    /**
     * FASE 3: Aksi Ketika Vendor atau In-house Menyelesaikan Tugasnya
     */
    public function selesaikanItemProduksi(Request $request, $id_item_produksi)
    {
        $request->validate([
            'deskripsi_pengerjaan' => 'nullable|string',
            'total_tagihan_vendor' => 'nullable|numeric|min:0',
            'file_nota' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
            'hasil_desain' => 'nullable|file|max:204800',
            'tipe_file_desain' => 'nullable|in:upload,link,email,wa',
            'file_desain_upload' => 'nullable|file|max:204800',
            'link_file_desain' => 'nullable|string|max:1000',
            'keterangan_file_desain' => 'nullable|string|max:500',
        ]);

        $schedule = PesananItemProduksi::with('pesananItem.pesananItemFinishing.skuFinishing')->findOrFail($id_item_produksi);

        $user = auth()->user()->load('staf', 'vendor');
        $isAdmin = in_array($user->role, ['admin', 'administrator']) ||
                ($user->staf && in_array($user->staf->role, ['admin', 'administrator']));
        $isInternal = $isAdmin || $user->role === 'staf' || $user->staf !== null;
        $vendorId = $user->vendor ? $user->vendor->id_vendor : null;

        if ($schedule->tipe_pengerjaan === 'vendor') {
            if (!$isInternal && $vendorId !== $schedule->id_vendor) {
                return back()->with('error', 'Akses ditolak! Hanya Staf Internal atau Vendor terkait yang berhak mengubah data ini.');
            }
        } else {
            if ($schedule->status_pengerjaan === 'selesai' && !$isAdmin) {
                return back()->with('error', 'Akses ditolak! Data yang telah diselesaikan hanya dapat diedit oleh Admin.');
            }
        }

        try {
            DB::beginTransaction();

            $item = $schedule->pesananItem;
            $id_pesan = $item->id_pesan;

            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            if ($schedule->tipe_pengerjaan === 'sendiri' && $schedule->status_pengerjaan !== 'selesai' && $item->id_sku !== 'PRD-0001-SKU-001') {
                $atributStr = $item->atribut_custom_snapshot;
                $atribut = is_string($atributStr) ? json_decode($atributStr, true) : $atributStr;

                $jumlahHalaman = 1;
                if (is_array($atribut) && isset($atribut['Jumlah Halaman'])) {
                    $hal = (int) $atribut['Jumlah Halaman'];
                    if ($hal > 0) $jumlahHalaman = $hal;
                }

                $sisi = 1;
                $finishingTerpilih = [];
                $mapKaliJumlahPesan = [];

                foreach ($item->pesananItemFinishing ?? [] as $f) {
                    $idPilihan = $f->skuFinishing->id_pilihan_finishing ?? null;
                    if ($idPilihan) {
                        $finishingTerpilih[] = $idPilihan;
                        $mapKaliJumlahPesan[$idPilihan] = (bool) ($f->skuFinishing->kali_jumlah_pesan ?? true);
                    }

                    $namaFin = strtolower($f->nama_finishing_snapshot ?? '');
                    if (str_contains($namaFin, 'dua sisi') || str_contains($namaFin, '2 sisi') || str_contains($namaFin, 'bolak')) {
                        $sisi = 2;
                    }
                }

                $pengaliBahanUtama = 1;

                if (is_array($atribut) && isset($atribut['Jumlah Halaman'])) {
                    $hal = max(1, (int) $atribut['Jumlah Halaman']);
                    $pengaliBahanUtama = ceil($hal / $sisi);
                } elseif (is_array($atribut) && isset($atribut['Panjang']) && isset($atribut['Lebar'])) {
                    $panjang = (float) str_replace(',', '.', $atribut['Panjang']);
                    $lebar = (float) str_replace(',', '.', $atribut['Lebar']);
                    $pengaliBahanUtama = $panjang * $lebar;
                }

                $semuaKomposisi = Komposisi::where('id_sku', $item->id_sku)->get();

                foreach ($semuaKomposisi as $komp) {
                    $isBahanBakuUtama = is_null($komp->id_pilihan_finishing);
                    $isBahanFinishingTerpilih = in_array($komp->id_pilihan_finishing, $finishingTerpilih);

                    if ($isBahanBakuUtama || $isBahanFinishingTerpilih) {
                        $bahan = BahanBaku::lockForUpdate()->findOrFail($komp->id_bahan_baku);
                        $qtyPengerjaan = (float) $schedule->qty_dikerjakan;

                        if ($isBahanBakuUtama) {
                            $qty_dipakai = $komp->jumlah_pakai * $pengaliBahanUtama * $qtyPengerjaan;
                        } else {
                            $isKaliQty = $mapKaliJumlahPesan[$komp->id_pilihan_finishing] ?? true;

                            if ($isKaliQty) {
                                $qty_dipakai = $komp->jumlah_pakai * $qtyPengerjaan;
                            } else {
                                $qty_dipakai = $komp->jumlah_pakai;
                            }
                        }

                        $bahan->stok_sekarang -= $qty_dipakai;
                        $bahan->save();
                    }
                }
            }

            $pathNota = $schedule->file_nota;
            if ($request->hasFile('file_nota')) {
                $file = $request->file('file_nota');
                $filename = "NOTA-VND-" . time() . "-" . uniqid() . "." . $file->getClientOriginalExtension();
                $pathNota = $file->storeAs('nota_vendor', $filename, 'public');
            }

            $pathHasil = $schedule->hasil_desain;
            if ($request->hasFile('hasil_desain')) {
                $file = $request->file('hasil_desain');
                $filename = "HASIL-" . time() . "-" . uniqid() . "-" . $file->getClientOriginalName();
                $pathHasil = $file->storeAs('hasil_desain_produksi', $filename, 'public');
            }

            $schedule->update([
                'status_pengerjaan' => 'selesai',
                'deskripsi_pengerjaan' => $request->deskripsi_pengerjaan,
                'total_tagihan_vendor' => $schedule->tipe_pengerjaan === 'vendor' ? $request->total_tagihan_vendor : null,
                'file_nota' => $pathNota,
                'hasil_desain' => $pathHasil,
            ]);

            // Update file_desain pada PesananItem jika kategori tugas adalah 'desain'
            if ($item && strtolower((string) $schedule->kategori_produksi) === 'desain') {
                $tipeFileDesain = $request->input('tipe_file_desain');
                $fileDesainData = null;

                if ($request->hasFile('file_desain_upload')) {
                    $file = $request->file('file_desain_upload');
                    if (is_array($file)) {
                        $file = $file[0];
                    }
                    $originalName = $file->getClientOriginalName();
                    $folder = "desain_pesanan/{$id_pesan}-" . Str::random(6);
                    $path = $file->storeAs($folder, $originalName, 'public');
                    $fileDesainData = ['tipe' => 'upload', 'nilai' => $path];
                } elseif ($tipeFileDesain === 'link') {
                    $fileDesainData = [
                        'tipe' => 'link',
                        'nilai' => trim((string) $request->input('link_file_desain', '')),
                    ];
                } elseif ($tipeFileDesain === 'email') {
                    $ket = trim((string) $request->input('keterangan_file_desain', ''));
                    $fileDesainData = [
                        'tipe' => 'email',
                        'nilai' => $ket !== '' ? $ket : 'Dikirim / diterima melalui Email.',
                    ];
                } elseif ($tipeFileDesain === 'wa') {
                    $ket = trim((string) $request->input('keterangan_file_desain', ''));
                    $fileDesainData = [
                        'tipe' => 'wa',
                        'nilai' => $ket !== '' ? $ket : 'Dikirim / diterima melalui WhatsApp.',
                    ];
                }

                if ($fileDesainData !== null) {
                    $item->update([
                        'file_desain' => $fileDesainData,
                    ]);
                }
            }

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

            $labelTipe = $schedule->tipe_pengerjaan === 'vendor' ? 'Vendor' : 'In-House';
            $namaProduk = $item->nama_produk_snapshot;

            PesanService::catatLog(
                $id_pesan,
                'selesai_produksi',
                "Pengerjaan item '{$namaProduk}' oleh {$labelTipe} telah diselesaikan",
                $dataLama,
                $dataBaru
            );

            DB::commit();
            return back()->with('success', 'Progress item produksi berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal menyelesaikan item produksi: ' . $e->getMessage());
            return back()->with('error', 'Gagal memproses data: ' . $e->getMessage());
        }
    }

    public function updateItemSpec(Request $request, $id_item)
    {
        $item = PesananItem::findOrFail($id_item);

        $validated = $request->validate([
            'catatan' => ['nullable', 'string'],
            'tipe_file_desain' => ['nullable', 'in:upload,link,email,wa'],
            'link_file_desain' => ['nullable', 'string', 'max:1000'],
            'keterangan_file_desain' => ['nullable', 'string', 'max:500'],
            'existing_files' => ['nullable', 'array'],
            'existing_files.*' => ['string'],
            'new_files' => ['nullable', 'array'],
            'new_files.*' => ['file', 'max:204800'],
        ]);

        $oldRaw = $item->file_desain;
        if (is_string($oldRaw)) {
            $decoded = json_decode($oldRaw, true);
            $oldRaw = json_last_error() === JSON_ERROR_NONE ? $decoded : $oldRaw;
        }

        $oldFiles = [];
        if (is_array($oldRaw)) {
            if (array_is_list($oldRaw)) {
                $oldFiles = array_values(array_filter($oldRaw, fn($v) => is_string($v) && $v !== ''));
            } elseif (($oldRaw['tipe'] ?? null) === 'upload' && !empty($oldRaw['nilai'])) {
                $oldFiles = [(string) $oldRaw['nilai']];
            }
        }

        $tipeMode = $validated['tipe_file_desain'] ?? null;

        // Jika memakai salah satu dari 4 cara (upload, link, email, wa)
        if (in_array($tipeMode, ['upload', 'link', 'email', 'wa'], true)) {
            if ($tipeMode === 'upload') {
                $keptFiles = $validated['existing_files'] ?? [];
                $removedFiles = array_diff($oldFiles, $keptFiles);
                foreach ($removedFiles as $removedPath) {
                    if (is_string($removedPath) && $removedPath !== '' && !str_starts_with($removedPath, 'http')) {
                        $cleanPath = preg_replace('#^storage/#', '', ltrim($removedPath, '/'));
                        Storage::disk('public')->delete($cleanPath);
                    }
                }

                $uploadedPaths = [];
                if ($request->hasFile('new_files')) {
                    foreach ($request->file('new_files') as $file) {
                        $originalName = $file->getClientOriginalName();
                        $folder = "desain_pesanan/{$item->id_pesan}-" . Str::random(6);
                        $uploadedPaths[] = $file->storeAs($folder, $originalName, 'public');
                    }
                }

                $finalFiles = array_values(array_unique(array_merge($keptFiles, $uploadedPaths)));
                $item->update([
                    'file_desain' => $finalFiles,
                    'catatan' => $validated['catatan'] ?? null,
                ]);

                return back();
            }

            // Hapus file upload lama jika beralih ke link / email / wa
            foreach ($oldFiles as $oldPath) {
                if (!str_starts_with($oldPath, 'http')) {
                    $cleanPath = preg_replace('#^storage/#', '', ltrim($oldPath, '/'));
                    Storage::disk('public')->delete($cleanPath);
                }
            }

            if ($tipeMode === 'link') {
                $fileDesainPayload = [
                    'tipe' => 'link',
                    'nilai' => trim((string) ($validated['link_file_desain'] ?? '')),
                ];
            } elseif ($tipeMode === 'email') {
                $ket = trim((string) ($validated['keterangan_file_desain'] ?? ''));
                $fileDesainPayload = [
                    'tipe' => 'email',
                    'nilai' => $ket !== '' ? $ket : 'Dikirim / diterima melalui Email.',
                ];
            } else {
                $ket = trim((string) ($validated['keterangan_file_desain'] ?? ''));
                $fileDesainPayload = [
                    'tipe' => 'wa',
                    'nilai' => $ket !== '' ? $ket : 'Dikirim / diterima melalui WhatsApp.',
                ];
            }

            $item->update([
                'file_desain' => $fileDesainPayload,
                'catatan' => $validated['catatan'] ?? null,
            ]);

            return back();
        }

        // Default multi-file upload (kompatibel dengan form edit spesifikasi/catatan)
        $keptFiles = $validated['existing_files'] ?? [];
        $removedFiles = array_diff($oldFiles, $keptFiles);
        foreach ($removedFiles as $removedPath) {
            if (is_string($removedPath) && $removedPath !== '' && !str_starts_with($removedPath, 'http')) {
                $cleanPath = preg_replace('#^storage/#', '', ltrim($removedPath, '/'));
                Storage::disk('public')->delete($cleanPath);
            }
        }

        $uploadedPaths = [];
        if ($request->hasFile('new_files')) {
            foreach ($request->file('new_files') as $file) {
                $originalName = $file->getClientOriginalName();
                $folder = "desain_pesanan/{$item->id_pesan}-" . Str::random(6);
                $uploadedPaths[] = $file->storeAs($folder, $originalName, 'public');
            }
        }

        $finalFiles = array_values(array_unique(array_merge($keptFiles, $uploadedPaths)));

        $item->update([
            'file_desain' => $finalFiles,
            'catatan' => $validated['catatan'] ?? null,
        ]);

        return back();
    }

    public function updateBerat(Request $request, $id_pesan)
    {
        $request->validate([
            'items' => 'required|array',
            'items.*.id_pesanan_item' => 'required|exists:pesanan_item,id',
            'items.*.berat' => 'required|numeric|min:1',
        ]);

        foreach ($request->items as $item) {
            PesananItem::where('id', $item['id_pesanan_item'])->update([
                'total_berat_snapshot' => $item['berat']
            ]);
        }
        return back()->with('success', 'Berat produk custom berhasil disimpan.');
    }

    public function prosesPengantaran(Request $request, $id_pesan)
    {
        $request->validate([
            'ekspedisi_nama'     => 'required|string',
            'ekspedisi_layanan'  => 'nullable|string',
            'harga_ongkir'       => 'required|numeric|min:0',
            'ekspedisi_estimasi' => 'nullable|string',
        ]);

        DB::beginTransaction();

        try {
            $pesanan = Pesan::with(['pesananItem.pesananItemFinishing', 'pembayaran'])
                ->where('id_pesan', $id_pesan)
                ->firstOrFail();

            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            // 1. Update data pengiriman dan status operasional
            $pesanan->update([
                'ekspedisi_nama'     => $request->ekspedisi_nama,
                'ekspedisi_layanan'  => $request->ekspedisi_layanan,
                'harga_ongkir'       => $request->harga_ongkir,
                'ekspedisi_estimasi' => $request->ekspedisi_estimasi,
                'status_operasional' => 'proses_pengantaran',
            ]);

            // 2. Wajib refresh model agar kalkulasi sisa tagihan membaca harga ongkir terbaru
            $pesanan->refresh();

            // 3. Logic Jurnal Piutang (Anti-Double & Anti-Skip)
            if (in_array($pesanan->status_pembayaran, ['belum_lunas', 'dibayar_sebagian'])) {

                $rincian = PesanService::kalkulasiRincianPesanan($pesanan);
                $sisaTagihan = $rincian['sisa_tagihan'] ?? 0;

                if ($sisaTagihan > 0) {
                    $akunPiutang    = BukuBesarController::getAkunId('Piutang Usaha (Customer)');
                    $akunPendapatan = BukuBesarController::getAkunId('Pendapatan Jasa Percetakan');

                    // Cegah silent fails! Biar keluar alert merah kalau seeder belum sempurna
                    if (!$akunPiutang || !$akunPendapatan) {
                        throw new \Exception("Akun Piutang atau Pendapatan tidak ditemukan. Cek lagi Seeder lu, Bang!");
                    }

                    // Cek apakah jurnal piutang untuk transaksi ini sudah ada (Biar gak double walau di-submit 2x)
                    $jurnalSudahAda = BukuBesar::where('id_referensi', $pesanan->id_pesan)
                        ->where('id_akun', $akunPiutang)
                        ->where('keterangan', 'like', '%Piutang%')
                        ->exists();

                    if (!$jurnalSudahAda) {
                        // Jurnal Debit: Piutang Bertambah
                        BukuBesarController::catatJurnal(
                            $akunPiutang,
                            $pesanan->id_pesan,
                            'PENDAPATAN', // Sengaja pakai UPPERCASE mengikuti screenshot image_2608b8.jpg
                            "Piutang Pesanan Tempo #{$pesanan->id_pesan}",
                            $sisaTagihan,
                            0
                        );

                        // Jurnal Kredit: Pendapatan Diakui (Belum Tertagih)
                        BukuBesarController::catatJurnal(
                            $akunPendapatan,
                            $pesanan->id_pesan,
                            'PENDAPATAN',
                            "Pendapatan Penjualan (Tempo) #{$pesanan->id_pesan}",
                            0,
                            $sisaTagihan
                        );
                    }
                }
            }

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

            PesanService::catatLog(
                $id_pesan,
                'pindah_pengantaran',
                'Pesanan masuk ke tahap pengantaran / siap diambil, dan rincian ekspedisi diperbarui',
                $dataLama,
                $dataBaru
            );

            $rekening = [
                'bank' => env('BANK_NAME'),
                'nomor' => env('BANK_NUMBER'),
                'atas_nama' => env('BANK_OWNER'),
            ];

            PesanService::kirimNotifikasiStatus(
                $pesanan,
                "proses_pengantaran"
            );

            DB::commit();
            return back()->with('success', 'Pesanan berhasil diproses dan masuk ke tahap pengantaran.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal memproses pengantaran: ' . $e->getMessage());
            return back()->with('error', 'Terjadi kesalahan: ' . $e->getMessage());
        }
    }

    public function kirimPesanan(Request $request, $id_pesan)
    {
        // 1. Tambahkan relasi yang dibutuhkan untuk kalkulasi tagihan (finishing & pembayaran)
        $pesanan = Pesan::with([
            'pesananItem.pesananItemProduksi',
            'pesananItem.pesananItemFinishing',
            'pembayaran'
        ])->findOrFail($id_pesan);

        $allSchedules = $pesanan->pesananItem->flatMap(function($item) {
            return $item->pesananItemProduksi;
        });

        if ($allSchedules->isEmpty()) {
            return back()->with('error', 'Pesanan ini belum dialokasikan ke jadwal produksi manapun.');
        }

        $belumSelesai = $allSchedules->contains(function($value) {
            return $value->status_pengerjaan !== 'selesai';
        });

        if ($belumSelesai) {
            return back()->with('error', 'Gagal! Masih ada item produksi yang belum selesai dikerjakan.');
        }

        $request->validate([
            'nomor_resi' => 'nullable|string|max:255'
        ]);

        // Mulai Transaksi Database
        DB::beginTransaction();

        try {
            $dataLama = PesanService::getSnapshotPesanan($id_pesan);

            // 2. Update status operasional & resi
            $pesanan->status_operasional = 'proses_pengantaran';

            if ($request->filled('nomor_resi')) {
                $pesanan->nomor_resi = $request->nomor_resi;
            }

            $pesanan->save();

            // 3. Logic Jurnal Piutang untuk Buku Besar
            if (in_array($pesanan->status_pembayaran, ['belum_lunas', 'dibayar_sebagian'])) {

                $rincian = PesanService::kalkulasiRincianPesanan($pesanan);
                $sisaTagihan = $rincian['sisa_tagihan'] ?? 0;

                if ($sisaTagihan > 0) {
                    $akunPiutang    = BukuBesarController::getAkunId('Piutang Usaha (Customer)');
                    $akunPendapatan = BukuBesarController::getAkunId('Pendapatan Jasa Percetakan');

                    if (!$akunPiutang || !$akunPendapatan) {
                        throw new \Exception("Akun Piutang atau Pendapatan tidak ditemukan. Cek lagi Seeder lu, Bang!");
                    }

                    // Cek biar nggak double
                    $jurnalSudahAda = BukuBesar::where('id_referensi', $pesanan->id_pesan)
                        ->where('id_akun', $akunPiutang)
                        ->where('keterangan', 'like', '%Piutang%')
                        ->exists();

                    if (!$jurnalSudahAda) {
                        // Jurnal Debit: Piutang Bertambah
                        BukuBesarController::catatJurnal(
                            $akunPiutang,
                            $pesanan->id_pesan,
                            'PENDAPATAN',
                            "Piutang Pesanan Tempo #{$pesanan->id_pesan}",
                            $sisaTagihan,
                            0
                        );

                        // Jurnal Kredit: Pendapatan Diakui
                        BukuBesarController::catatJurnal(
                            $akunPendapatan,
                            $pesanan->id_pesan,
                            'PENDAPATAN',
                            "Pendapatan Penjualan (Tempo) #{$pesanan->id_pesan}",
                            0,
                            $sisaTagihan
                        );
                    }
                }
            }

            $dataBaru = PesanService::getSnapshotPesanan($id_pesan);

            $keteranganLog = "Pesanan reguler dikirim dan status berubah menjadi Proses Pengantaran.";
            if ($request->filled('nomor_resi')) {
                $keteranganLog .= " (No. Resi: {$request->nomor_resi})";
            }

            PesanService::catatLog(
                $id_pesan,
                'kirim_pesanan',
                $keteranganLog,
                $dataLama,
                $dataBaru
            );

            $rekening = [
                'bank' => env('BANK_NAME'),
                'nomor' => env('BANK_NUMBER'),
                'atas_nama' => env('BANK_OWNER'),
            ];

            PesanService::kirimNotifikasiStatus(
                $pesanan,
                "proses_pengantaran"
            );

            DB::commit();
            return back()->with('success', 'Status pesanan berhasil diubah ke Proses Pengantaran & Piutang Tercatat!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Gagal memproses kirim pesanan reguler: ' . $e->getMessage());
            return back()->with('error', 'Terjadi kesalahan: ' . $e->getMessage());
        }
    }

    public function histori(Request $request)
    {
        $user = auth()->user();
        $vendorId = null;
        $search = $request->query('search');

        if ($user->role === 'vendor') {
            $vendorId = Vendor::where('user_id', $user->id)->value('id_vendor');
        }

        $query = Pesan::query()
            ->whereIn('status_operasional', ['proses_pengantaran', 'selesai', 'diambil']);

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

        if ($user->role === 'vendor') {
            $query->whereHas('pesananItem.pesananItemProduksi', function ($q) use ($vendorId) {
                $q->where('id_vendor', $vendorId);
            });

            $query->with([
                'customer.user',
                'pesananItem' => function ($q) use ($vendorId) {
                    $q->whereHas('pesananItemProduksi', function ($q2) use ($vendorId) {
                        $q2->where('id_vendor', $vendorId);
                    })->with([
                        'pesananItemProduksi' => function ($q3) use ($vendorId) {
                            $q3->where('id_vendor', $vendorId)->with(['vendor', 'tagihanVendor']);
                        },
                        'pesananItemFinishing'
                    ]);
                }
            ]);
        } else {
            $query->with([
                'customer.user',
                'pesananItem.pesananItemProduksi.vendor',
                'pesananItem.pesananItemProduksi.tagihanVendor',
                'pesananItem.pesananItemFinishing'
            ]);
        }

        $pesananHistori = $query->orderBy('updated_at', 'desc')->paginate(10)->withQueryString();

        return Inertia::render('Produksi/History', [
            'pesananHistori' => $pesananHistori,
            'currentVendorId' => $vendorId,
            'filters' => $request->only(['search'])
        ]);
    }
}
