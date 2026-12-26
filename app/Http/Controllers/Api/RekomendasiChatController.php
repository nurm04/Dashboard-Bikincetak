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
        $customer = $request->user()->customer;
        $rek = RekomendasiChat::with(['room', 'items.finishing'])->findOrFail($id_rekomendasi);

        if (!$customer || $rek->room->id_customer !== $customer->id_customer) {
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

        $customer = $request->user()->customer;
        $rek = RekomendasiChat::with('room')->findOrFail($id_rekomendasi);

        if (!$customer || $rek->room->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $rek->update(['status_respon' => $validated['status_respon']]);

        return response()->json([
            'success' => true,
            'message' => 'Respon rekomendasi tersimpan.',
            'data' => $rek,
        ]);
    }

    public function terimaJadiPesanan(Request $request, string $id_rekomendasi): JsonResponse
    {
        $validated = $request->validate([
            'id_alamat' => 'nullable|string|exists:alamat,id_alamat',
        ]);

        $customer = $request->user()->customer;
        $rek = RekomendasiChat::with(['room', 'items.finishing'])->findOrFail($id_rekomendasi);

        if (!$customer || $rek->room->id_customer !== $customer->id_customer) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        if ($rek->id_pesan_terkait) {
            return response()->json([
                'success' => true,
                'message' => 'Rekomendasi sudah menjadi pesanan.',
                'data' => ['id_pesan' => $rek->id_pesan_terkait],
            ]);
        }

        try {
            DB::beginTransaction();

            $idPesan = PesanService::generateId();
            $kodeTransaksi = PesanService::generateKodeTransaksi();

            Pesan::create([
                'id_pesan' => $idPesan,
                'kode_transaksi' => $kodeTransaksi,
                'id_customer' => $customer->id_customer,
                'id_alamat' => $validated['id_alamat'] ?? null,
                'tanggal_pesan' => now(),
                'sumber_pesanan' => 'live_chat',
                'status_operasional' => 'menunggu_pembayaran',
                'status_pembayaran' => 'belum_lunas',
                'ekspedisi_nama' => $rek->ekspedisi_nama,
                'ekspedisi_layanan' => $rek->ekspedisi_layanan,
                'harga_ongkir' => $rek->harga_ongkir ?? 0,
                'kode_voucher' => $rek->kode_voucher,
                'diskon_voucher_nominal' => $rek->diskon_voucher_nominal ?? 0,
            ]);

            $totalProduk = 0;

            foreach ($rek->items as $item) {
                $pesananItem = PesananItem::create([
                    'id_pesan' => $idPesan,
                    'id_sku' => $item->id_sku,
                    'nama_produk_snapshot' => $item->nama_produk_snapshot,
                    'jumlah' => $item->jumlah,
                    'atribut_custom_snapshot' => $item->atribut_custom_snapshot,
                    'harga_dasar_awal_snapshot' => $item->harga_dasar_awal_snapshot,
                    'total_diskon_snapshot' => $item->total_diskon_snapshot ?? 0,
                    'rincian_diskon_snapshot' => $item->rincian_diskon_snapshot,
                    'harga_satuan_snapshot' => $item->harga_satuan_snapshot,
                    'hpp_satuan_snapshot' => $item->hpp_satuan_snapshot ?? 0,
                    'estimasi_pengerjaan_snapshot' => $item->estimasi_pengerjaan_snapshot,
                    'harga_pengerjaan_snapshot' => $item->harga_pengerjaan_snapshot ?? 0,
                    'total_berat_snapshot' => $item->total_berat_snapshot ?? 0,
                    'file_desain' => $item->file_desain,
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

                $totalProduk += ($item->harga_satuan_snapshot * $item->jumlah)
                    + $totalFinishing
                    + ($item->harga_pengerjaan_snapshot ?? 0);
            }

            $grandTotal = $totalProduk + ($rek->harga_ongkir ?? 0) - ($rek->diskon_voucher_nominal ?? 0);

            Pesan::where('id_pesan', $idPesan)->update([
                'total_tagihan' => $grandTotal,
                'sisa_tagihan' => $grandTotal,
            ]);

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
                ],
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('API terimaJadiPesanan gagal: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat pesanan dari rekomendasi.',
            ], 500);
        }
    }
}
