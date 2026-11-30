<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pemilihan mandiri (keputusan pemilik 2026-11-30): daftar kelompok (RT/fakultas) dan kolom data pemilih milik satu
     * pemilihan, sehingga pemilihnya ikut terpisah per pemilihan. Hanya satu pemilihan yang aktif (dipakai hari-H).
     * Data lama dipindah ke pemilihan Resmi terbaru, tidak dihapus.
     */
    public function up(): void
    {
        Schema::table('elections', function (Blueprint $table) {
            $table->boolean('is_active')->default(false)->after('status')->index();
        });

        Schema::table('units', function (Blueprint $table) {
            $table->foreignId('election_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->dropUnique(['code']);
            $table->unique(['election_id', 'code']);
        });

        Schema::table('voter_fields', function (Blueprint $table) {
            $table->foreignId('election_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->dropUnique(['key']);
            $table->unique(['election_id', 'key']);
        });

        // NIK unik per pemilihan (diperiksa aplikasi): warga yang sama boleh ada di pemilihan tahun depan.
        Schema::table('voters', function (Blueprint $table) {
            $table->dropUnique(['nik_hash']);
            $table->index('nik_hash');
        });

        $activeId = DB::table('elections')
            ->where('mode', 'RESMI')
            ->whereNotIn('status', ['CANCELLED', 'ARCHIVED'])
            ->orderByDesc('id')
            ->value('id');

        if ($activeId !== null) {
            DB::table('elections')->where('id', $activeId)->update(['is_active' => true]);
            DB::table('units')->whereNull('election_id')->update(['election_id' => $activeId]);
            DB::table('voter_fields')->whereNull('election_id')->update(['election_id' => $activeId]);
        }

        // Pemilihan baru membuat kolom bawaannya sendiri; sisa tanpa pemilihan (instalasi baru) tidak dipakai.
        DB::table('voter_fields')->whereNull('election_id')->delete();
    }

    public function down(): void
    {
        Schema::table('voters', function (Blueprint $table) {
            $table->dropIndex(['nik_hash']);
            $table->unique('nik_hash');
        });

        Schema::table('voter_fields', function (Blueprint $table) {
            $table->dropUnique(['election_id', 'key']);
            $table->unique('key');
            $table->dropConstrainedForeignId('election_id');
        });

        Schema::table('units', function (Blueprint $table) {
            $table->dropUnique(['election_id', 'code']);
            $table->unique('code');
            $table->dropConstrainedForeignId('election_id');
        });

        Schema::table('elections', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
