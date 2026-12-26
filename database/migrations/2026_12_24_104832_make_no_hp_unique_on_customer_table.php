<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Normalisasi format nomor HP (08xxx / 8xxx -> 628xxx, hapus non-digit)
        $rows = DB::table('customer')
            ->select('id_customer', 'no_hp', 'created_at')
            ->orderBy('created_at')
            ->get();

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

        // 2. Cek apakah masih ada duplikat no_hp (setelah dinormalisasi)
        $hasDuplicates = DB::table('customer')
            ->select('no_hp')
            ->whereNotNull('no_hp')
            ->where('no_hp', '!=', '')
            ->groupBy('no_hp')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicates) {
            // Jangan hapus data customer. Pasang index biasa agar query/lookup tetap cepat,
            // lalu pasang UNIQUE setelah duplikat dirapikan di luar migration.
            $hasIndex = DB::selectOne("
                SELECT COUNT(1) AS cnt
                FROM information_schema.statistics
                WHERE table_schema = DATABASE()
                  AND table_name = 'customer'
                  AND index_name = 'customer_no_hp_index'
            ");

            if ((int) ($hasIndex->cnt ?? 0) === 0) {
                Schema::table('customer', function (Blueprint $table) {
                    $table->index('no_hp', 'customer_no_hp_index');
                });
            }

            return;
        }

        // 3. Jika sudah tidak ada duplikat, pasang UNIQUE constraint
        $hasUnique = DB::selectOne("
            SELECT COUNT(1) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'customer'
              AND index_name = 'customer_no_hp_unique'
        ");

        if ((int) ($hasUnique->cnt ?? 0) === 0) {
            Schema::table('customer', function (Blueprint $table) {
                $table->unique('no_hp', 'customer_no_hp_unique');
            });
        }
    }

    public function down(): void
    {
        $hasUnique = DB::selectOne("
            SELECT COUNT(1) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'customer'
              AND index_name = 'customer_no_hp_unique'
        ");

        if ((int) ($hasUnique->cnt ?? 0) > 0) {
            Schema::table('customer', function (Blueprint $table) {
                $table->dropUnique('customer_no_hp_unique');
            });
        }

        $hasIndex = DB::selectOne("
            SELECT COUNT(1) AS cnt
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'customer'
              AND index_name = 'customer_no_hp_index'
        ");

        if ((int) ($hasIndex->cnt ?? 0) > 0) {
            Schema::table('customer', function (Blueprint $table) {
                $table->dropIndex('customer_no_hp_index');
            });
        }
    }
};
