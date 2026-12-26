<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. room_chat (1 customer = 1 room permanen)
        Schema::create('room_chat', function (Blueprint $table) {
            $table->string('id_room', 40)->primary();
            $table->string('id_customer', 40);
            $table->string('id_staf', 40)->nullable();
            $table->string('status_penanganan', 25)->default('menunggu'); // menunggu | ditangani
            $table->timestamp('diambil_pada')->nullable();
            $table->string('id_riwayat_aktif', 40)->nullable();
            $table->string('status', 20)->default('open'); // open | pending | closed
            $table->string('id_pesan_chat_terakhir', 40)->nullable();
            $table->text('ringkasan_pesan_terakhir')->nullable();
            $table->timestamp('waktu_pesan_terakhir')->nullable()->index();
            $table->unsignedInteger('belum_dibaca_customer')->default(0);
            $table->unsignedInteger('belum_dibaca_staf')->default(0);
            $table->timestamps();

            $table->foreign('id_customer')
                ->references('id_customer')
                ->on('customer')
                ->cascadeOnDelete();

            $table->foreign('id_staf')
                ->references('id_staf')
                ->on('staf')
                ->nullOnDelete();

            $table->unique('id_customer', 'room_chat_customer_unique');
            $table->index(['id_staf', 'waktu_pesan_terakhir']);
            $table->index(['status_penanganan', 'waktu_pesan_terakhir'], 'room_chat_status_waktu_idx');
        });

        // 2. riwayat_penanganan_room_chat (audit ambil / lepas / alih staf)
        Schema::create('riwayat_penanganan_room_chat', function (Blueprint $table) {
            $table->string('id_riwayat', 40)->primary();
            $table->string('id_room', 40);
            $table->string('id_staf', 40)->nullable();
            $table->string('aksi', 25); // ambil | lepas_order | lepas_admin | alih_admin
            $table->string('status_sebelumnya', 25)->nullable();
            $table->string('status_sesudahnya', 25);
            $table->foreignId('dilakukan_oleh_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('alasan', 255)->nullable();
            $table->timestamp('mulai_ditangani_pada')->nullable();
            $table->timestamp('selesai_ditangani_pada')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->foreign('id_room')
                ->references('id_room')
                ->on('room_chat')
                ->cascadeOnDelete();

            $table->foreign('id_staf')
                ->references('id_staf')
                ->on('staf')
                ->nullOnDelete();

            $table->index(['id_room', 'created_at']);
            $table->index(['id_staf', 'aksi']);
        });

        Schema::table('room_chat', function (Blueprint $table) {
            $table->foreign('id_riwayat_aktif')
                ->references('id_riwayat')
                ->on('riwayat_penanganan_room_chat')
                ->nullOnDelete();
        });

        // 3. pesan_chat (PK: id_pesan_chat agar tidak bentrok dengan tabel pesan)
        Schema::create('pesan_chat', function (Blueprint $table) {
            $table->string('id_pesan_chat', 40)->primary();
            $table->string('id_room', 40);
            $table->foreignId('id_pengirim_user')->constrained('users')->cascadeOnDelete();
            $table->string('tipe_pengirim', 20); // customer | staf
            $table->string('jenis_pesan', 30)->default('text'); // text | gambar | video | dokumen | lokasi | rekomendasi_produk | sistem
            $table->text('isi_pesan')->nullable();
            $table->string('balas_ke_id_pesan_chat', 40)->nullable();

            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('nama_lokasi', 150)->nullable();
            $table->string('alamat_lokasi', 255)->nullable();

            $table->timestamp('waktu_terkirim')->nullable();
            $table->timestamp('waktu_dibaca')->nullable();
            $table->timestamp('waktu_diedit')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->foreign('id_room')
                ->references('id_room')
                ->on('room_chat')
                ->cascadeOnDelete();

            $table->foreign('balas_ke_id_pesan_chat')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->nullOnDelete();

            $table->index(['id_room', 'created_at']);
        });

        Schema::table('room_chat', function (Blueprint $table) {
            $table->foreign('id_pesan_chat_terakhir')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->nullOnDelete();
        });

        // 4. lampiran_chat
        Schema::create('lampiran_chat', function (Blueprint $table) {
            $table->string('id_lampiran', 40)->primary();
            $table->string('id_pesan_chat', 40);
            $table->string('disk', 30)->default('public');
            $table->string('path_file', 500);
            $table->string('path_thumbnail', 500)->nullable();
            $table->string('nama_file', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('ukuran_byte')->default(0);
            $table->unsignedInteger('lebar_px')->nullable();
            $table->unsignedInteger('tinggi_px')->nullable();
            $table->unsignedInteger('durasi_detik')->nullable();
            $table->string('sumber_ambil', 20)->default('upload'); // upload | kamera
            $table->timestamps();

            $table->foreign('id_pesan_chat')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->cascadeOnDelete();

            $table->index('id_pesan_chat');
        });

        // 5. pesan_bintang_chat
        Schema::create('pesan_bintang_chat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('id_pesan_chat', 40);
            $table->timestamp('dibintangi_pada')->useCurrent();

            $table->foreign('id_pesan_chat')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->cascadeOnDelete();

            $table->unique(['user_id', 'id_pesan_chat'], 'pesan_bintang_user_pesan_unique');
            $table->index(['user_id', 'dibintangi_pada']);
        });

        // 6. baca_pesan_chat
        Schema::create('baca_pesan_chat', function (Blueprint $table) {
            $table->id();
            $table->string('id_pesan_chat', 40);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('dibaca_pada')->useCurrent();

            $table->foreign('id_pesan_chat')
                ->references('id_pesan_chat')
                ->on('pesan_chat')
                ->cascadeOnDelete();

            $table->unique(['id_pesan_chat', 'user_id'], 'baca_pesan_pesan_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('baca_pesan_chat');
        Schema::dropIfExists('pesan_bintang_chat');
        Schema::dropIfExists('lampiran_chat');

        Schema::table('room_chat', function (Blueprint $table) {
            $table->dropForeign(['id_pesan_chat_terakhir']);
            $table->dropForeign(['id_riwayat_aktif']);
        });

        Schema::dropIfExists('pesan_chat');
        Schema::dropIfExists('riwayat_penanganan_room_chat');
        Schema::dropIfExists('room_chat');
    }
};