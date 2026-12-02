<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calon berpasangan (mis. Ketua & Wakil Ketua BEM): satu nomor urut, dua nama dan dua foto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->string('running_mate_name', 120)->nullable()->after('name');
            $table->string('running_mate_photo_key', 40)->nullable()->after('photo_key');
        });
    }

    public function down(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->dropColumn(['running_mate_name', 'running_mate_photo_key']);
        });
    }
};
