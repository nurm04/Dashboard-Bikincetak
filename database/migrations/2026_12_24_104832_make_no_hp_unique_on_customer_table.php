<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Normalisasi format nomor HP (08xxx -> 628xxx, hapus non-digit)
        $rows = DB::table('customer')->select('id_customer', 'user_id', 'no_hp', 'created_at')->orderBy('created_at')->get();

        foreach ($rows as $row) {
            $clean = preg_replace('/[^0-9]/', '', (string) $row->no_hp);
            if (str_starts_with($clean, '0')) {
                $clean = '62' . substr($clean, 1);
            } elseif (str_starts_with($clean, '8')) {
                $clean = '62' . $clean;
            }

            if ($clean !== $row->no_hp) {
                DB::table('customer')
                    ->where('id_customer', $row->id_customer)
                    ->update(['no_hp' => $clean]);
            }
        }

        // 2. Tangani duplikat no_hp sebelum pasang UNIQUE index
        // Simpan customer pertama (terlama) per no_hp, hapus duplikat customer
        // (Jika user duplikat mau ikut dihapus, aktifkan blok opsional di bawah)
        $duplicates = DB::table('customer')
            ->select('no_hp')
            ->groupBy('no_hp')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('no_hp');

        foreach ($duplicates as $phone) {
            $customers = DB::table('customer')
                ->where('no_hp', $phone)
                ->orderBy('created_at')
                ->orderBy('id_customer')
                ->get();

            $keep = $customers->first();
            $removeIds = $customers->skip(1)->pluck('id_customer');
            $removeUserIds = $customers->skip(1)->pluck('user_id');

            DB::table('customer')->whereIn('id_customer', $removeIds)->delete();

            // Opsional: hapus juga akun users duplikat hasil testing OTP jika tidak punya transaksi
            // DB::table('users')->whereIn('id', $removeUserIds)->where('id', '!=', $keep->user_id)->delete();
        }

        // 3. Pasang unique constraint pada kolom no_hp
        Schema::table('customer', function (Blueprint $table) {
            $table->unique('no_hp', 'customer_no_hp_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer', function (Blueprint $table) {
            $table->dropUnique('customer_no_hp_unique');
        });
    }
};