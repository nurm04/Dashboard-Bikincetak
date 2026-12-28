<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pesan;
use App\Models\PesananItem;
use App\Models\PesananItemFinishing;
use App\Models\RekomendasiChat;
use App\Services\PesanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RekomendasiChatController extends Controller
{
    public function show(Request $request, string $id_rekomendasi): JsonResponse
    {
        $customer = $request->user()?->customer;
        $rek = RekomendasiChat::with(['room', 'items.finishing'])->findOrFail($id_rekomendasi);

        if (!$customer || $rek->room?->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $rek->items->each(function ($item) {
            $item->makeHidden(['hpp_satuan_snapshot']);
            $item->finishing->each->makeHidden(['hpp_finishing_snapshot']);
        });

        return response()->json([
            'success' => true,
            'data' => $rek,
        ]);
    }

    public function respon(Request $request, string $id_rekomendasi): JsonResponse
    {
        $validated = $request->validate([
            'status_respon' => 'required|in:disetujui,ditolak',
        ]);

        $customer = $request->user()?->customer;
        $rek = RekomendasiChat::with('room')->findOrFail($id_rekomendasi);

        if (!$customer || $rek->room?->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $rek->update(['status_respon' => $validated['status_respon']]);

        return response()->json([
            'success' => true,
            'message' => 'Respon rekomendasi tersimpan.',
            'data' => $rek->fresh(),
        ]);
    }

    public function terimaJadiPesanan(Request $request, string $id_rekomendasi): JsonResponse
    {
        $validated = $request->validate([
            'id_alamat' => 'nullable|string|exists:alamat,id_alamat',
        ]);

        $customer = $request->user()?->customer;
        if (!$customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $rekCheck = RekomendasiChat::with('room')->findOrFail($id_rekomendasi);
        if ($rekCheck->room?->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        if (!empty($validated['id_alamat'])) {
            $alamatMilikCustomer = DB::table('alamat')
                ->where('id_alamat', $validated['id_alamat'])
                ->where('id_customer', $customer->id_customer)
                ->exists();

            if (!$alamatMilikCustomer) {
                return response()->json([
                    'success' => false,
                    'message' => 'Alamat tidak valid untuk customer ini.',
                ], 422);
            }
        }

        try {
            DB::beginTransaction();

            $rek = RekomendasiChat::with(['room', 'items.finishing'])
                ->lockForUpdate()
                ->findOrFail($id_rekomendasi);

            if ($rek->id_pesan_terkait) {
                DB::commit();
                $existing = Pesan::where('id_pesan', $rek->id_pesan_terkait)->first();

                return response()->json([
                    'success' => true,
                    'message' => 'Rekomendasi sudah menjadi pesanan.',
                    'data' => [
                        'id_pesan' => $rek->id_pesan_terkait,
                        'kode_transaksi' => $existing?->kode_transaksi,
                    ],
                ]);
            }

            $idPesan = PesanService::generateId();
            $kodeTransaksi = PesanService::generateKodeTransaksi();

            $pesan = Pesan::create([
                'id_pesan' => $idPesan,
                'kode_transaksi' => $kodeTransaksi,
                'id_customer' => $customer->id_customer,
                'id_alamat' => $validated['id_alamat'] ?? $rek->id_alamat ?? null,
                'tanggal_pesan' => now(),
                'sumber_pesanan' => 'live_chat',
                'status_operasional' => 'menunggu_pembayaran',
                'status_pembayaran' => 'belum_lunas',
                'ekspedisi_nama' => $rek->ekspedisi_nama,
                'ekspedisi_layanan' => $rek->ekspedisi_layanan,
                'harga_ongkir' => (int) ($rek->harga_ongkir ?? 0),
                'kode_voucher' => $rek->kode_voucher,
                'diskon_voucher_nominal' => (float) ($rek->diskon_voucher_nominal ?? 0),
                'catatan' => $rek->catatan_rekomendasi,
                'total_tagihan' => 0,
                'total_dibayar' => 0,
                'sisa_tagihan' => 0,
            ]);

            $totalProduk = 0;
            $totalSla = 0;

            foreach ($rek->items as $item) {
                $tipeKalkulasi = DB::table('produk_sku')
                    ->where('id_sku', $item->id_sku)
                    ->value('tipe_kalkulasi') ?? 'standard';

                $qty = max(1, (int) ($item->jumlah ?? 1));
                $hargaSatuan = (float) ($item->harga_satuan_snapshot ?? 0);
                $hargaSla = (float) ($item->harga_pengerjaan_snapshot ?? 0);

                $attr = is_array($item->atribut_custom_snapshot)
                    ? $item->atribut_custom_snapshot
                    : (json_decode((string) $item->atribut_custom_snapshot, true) ?: []);

                if ($tipeKalkulasi === 'cetak_buku' && isset($attr['Jumlah Halaman'])) {
                    $hal = max(1, (int) $attr['Jumlah Halaman']);
                    $nama = strtolower((string) $item->nama_produk_snapshot);
                    $sisi = (str_contains($nama, '2 sisi') || str_contains($nama, 'dua sisi') || str_contains($nama, 'bolak')) ? 2 : 1;
                    $hargaSatuan += max(0, $hal - 1) * $sisi * 1500;
                } elseif ($tipeKalkulasi === 'cetak_meteran' && isset($attr['Luas Dihargai (m2)'])) {
                    $luas = max(1, (float) $attr['Luas Dihargai (m2)']);
                    $hargaSatuan *= $luas;
                }

                $pesananItem = PesananItem::create([
                    'id_pesan' => $idPesan,
                    'id_sku' => $item->id_sku,
                    'nama_produk_snapshot' => $item->nama_produk_snapshot,
                    'jumlah' => $qty,
                    'tipe_kalkulasi' => $tipeKalkulasi,
                    'atribut_custom_snapshot' => $item->atribut_custom_snapshot,
                    'harga_dasar_awal_snapshot' => $item->harga_dasar_awal_snapshot,
                    'total_diskon_snapshot' => $item->total_diskon_snapshot ?? 0,
                    'rincian_diskon_snapshot' => $item->rincian_diskon_snapshot,
                    'harga_satuan_snapshot' => $item->harga_satuan_snapshot,
                    'hpp_satuan_snapshot' => $item->hpp_satuan_snapshot ?? 0,
                    'estimasi_pengerjaan_snapshot' => $item->estimasi_pengerjaan_snapshot,
                    'harga_pengerjaan_snapshot' => $hargaSla,
                    'total_berat_snapshot' => $item->total_berat_snapshot ?? 0,
                    'file_desain' => $item->file_desain,
                    'catatan' => $item->catatan,
                ]);

                $totalFinishing = 0;
                foreach ($item->finishing as $fin) {
                    $tipeFin = $fin->tipe ?? 'nominal';
                    $kaliQty = (bool) ($fin->kali_jumlah_pesan ?? false);
                    $nilaiFin = (float) ($fin->harga_finishing_snapshot ?? 0);

                    PesananItemFinishing::create([
                        'id_pesanan_item' => $pesananItem->id,
                        'id_sku_finishing' => $fin->id_sku_finishing,
                        'nama_finishing_snapshot' => $fin->nama_finishing_snapshot,
                        'harga_finishing_snapshot' => $fin->harga_finishing_snapshot,
                        'hpp_finishing_snapshot' => $fin->hpp_finishing_snapshot ?? 0,
                        'tipe' => $tipeFin,
                        'kali_jumlah_pesan' => $kaliQty,
                    ]);

                    $biayaFin = $tipeFin === 'persen' ? ($hargaSatuan * ($nilaiFin / 100)) : $nilaiFin;
                    $totalFinishing += $kaliQty ? ($biayaFin * $qty) : $biayaFin;
                }

                $totalProduk += ($hargaSatuan * $qty) + $totalFinishing + $hargaSla;
                $totalSla += $hargaSla;
            }

            $ongkir = (float) ($rek->harga_ongkir ?? 0);
            $diskonVoucher = (float) ($rek->diskon_voucher_nominal ?? 0);
            $grandTotal = max(0, $totalProduk + $ongkir - $diskonVoucher);

            $pesan->update([
                'total_tagihan' => $grandTotal,
                'sisa_tagihan' => $grandTotal,
            ]);

            if ($rek->kode_voucher && $diskonVoucher > 0 && class_exists(\App\Models\Voucher::class)) {
                \App\Models\Voucher::where('kode_voucher', $rek->kode_voucher)
                    ->whereNotNull('kuota_penggunaan')
                    ->where('kuota_penggunaan', '>', 0)
                    ->decrement('kuota_penggunaan');
            }

            $rek->update([
                'status_respon' => 'disetujui',
                'id_pesan_terkait' => $idPesan,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pesanan berhasil dibuat dari rekomendasi chat.',
                'data' => [
                    'id_pesan' => $idPesan,
                    'kode_transaksi' => $kodeTransaksi,
                    'total_tagihan' => $grandTotal,
                ],
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('API terimaJadiPesanan gagal: ' . $e->getMessage(), [
                'id_rekomendasi' => $id_rekomendasi,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat pesanan dari rekomendasi.',
            ], 500);
        }
    }
}
