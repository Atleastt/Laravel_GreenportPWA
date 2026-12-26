<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ★ Prioritas 3 — Integritas Dokumen (Checksum SHA-256)
 *
 * Menambahkan kolom verifikasi integritas end-to-end pada tabel buktis:
 * - hash_client      : hash SHA-256 yang dihitung browser SAAT file masuk
 *                      antrean offline (sebelum sinkronisasi).
 * - checksum_sha256  : hash SHA-256 yang dihitung server SETELAH file
 *                      diterima (sesudah sinkronisasi).
 * - integrity_status : hasil perbandingan keduanya.
 *   verified   = hash sama → integritas terjaga
 *   mismatch   = hash beda → dokumen ditolak
 *   unverified = unggah online biasa tanpa hash_client
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buktis', function (Blueprint $table) {
            $table->string('hash_client', 64)->nullable()->after('file_path')
                ->comment('SHA-256 dari browser (sebelum sinkronisasi)');
            $table->string('checksum_sha256', 64)->nullable()->after('hash_client')
                ->comment('SHA-256 dari server (sesudah sinkronisasi)');
            $table->enum('integrity_status', ['pending', 'verified', 'mismatch', 'unverified'])
                ->default('unverified')->after('checksum_sha256');
        });
    }

    public function down(): void
    {
        Schema::table('buktis', function (Blueprint $table) {
            $table->dropColumn(['hash_client', 'checksum_sha256', 'integrity_status']);
        });
    }
};
