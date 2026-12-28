<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rekomendasi_chat', function (Blueprint $table) {
            $table->string('id_alamat', 40)->nullable()->after('id_room');

            $table->foreign('id_alamat')
                ->references('id_alamat')
                ->on('alamat')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rekomendasi_chat', function (Blueprint $table) {
            $table->dropForeign(['id_alamat']);
            $table->dropColumn('id_alamat');
        });
    }
};
