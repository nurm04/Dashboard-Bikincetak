<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rekomendasi_chat', function (Blueprint $table) {
            $table->string('id_rekomendasi', 40)->primary();
            $table->string('id_pesan_chat', 40);
            $table->string('id_room', 40);
            $table->string('id_staf', 40)->nullable();

            $table->enum('status_respon', [
                'menunggu',
                'disetujui',
                'ditolak',
            ])->default('menunggu');

            $table->string('id_penawaran_terkait')->nullable();
            $table->string('id_pesan_terkait')->nullable();

            $table->string('kode_voucher')->nullable();
            $table->float('diskon_voucher_nominal')->default(0);
            $table->string('ekspedisi_nama')->nullable();
            $table->string('ekspedisi_layanan')->nullable();
            $table->integer('harga_ongkir')->default(0);
            $table->text('catatan_rekomendasi')->nullable();

            $table->foreign('id_pesan_chat')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->cascadeOnDelete();

            $table->foreign('id_room')
                ->references('id_room')
                ->on('room_chat')
                ->cascadeOnDelete();

            $table->foreign('id_staf')
                ->references('id_staf')
                ->on('staf')
                ->nullOnDelete();

            $table->foreign('id_penawaran_terkait')
                ->references('id_penawaran')
                ->on('penawaran')
                ->nullOnDelete();

            $table->foreign('id_pesan_terkait')
                ->references('id_pesan')
                ->on('pesan')
                ->nullOnDelete();

            $table->unique('id_pesan_chat', 'rekomendasi_chat_pesan_unique');
            $table->index(['id_room', 'status_respon']);
        });

        Schema::create('rekomendasi_chat_item', function (Blueprint $table) {
            $table->id();
            $table->string('id_rekomendasi', 40);
            $table->string('id_sku');
            $table->string('nama_produk_snapshot');
            $table->integer('jumlah');

            $table->json('atribut_custom_snapshot')->nullable();
            $table->float('harga_dasar_awal_snapshot')->default(0);
            $table->float('total_diskon_snapshot')->default(0);
            $table->json('rincian_diskon_snapshot')->nullable();
            $table->float('harga_satuan_snapshot');
            $table->float('hpp_satuan_snapshot')->default(0);

            $table->string('estimasi_pengerjaan_snapshot')->nullable();
            $table->float('harga_pengerjaan_snapshot')->default(0);
            $table->float('total_berat_snapshot')->default(0);

            $table->text('file_desain')->nullable();
            $table->text('catatan')->nullable();

            $table->foreign('id_rekomendasi')
                ->references('id_rekomendasi')
                ->on('rekomendasi_chat')
                ->cascadeOnDelete();

            $table->foreign('id_sku')
                ->references('id_sku')
                ->on('produk_sku');

            $table->timestamps();
        });

        Schema::create('rekomendasi_chat_item_finishing', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_rekomendasi_chat_item')
                ->constrained('rekomendasi_chat_item')
                ->cascadeOnDelete();
            $table->string('id_sku_finishing');
            $table->string('nama_finishing_snapshot');
            $table->float('harga_finishing_snapshot');
            $table->float('hpp_finishing_snapshot')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rekomendasi_chat_item_finishing');
        Schema::dropIfExists('rekomendasi_chat_item');
        Schema::dropIfExists('rekomendasi_chat');
    }
};