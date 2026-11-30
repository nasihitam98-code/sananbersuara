<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom data pemilih yang bisa diatur Super Admin (RT, kampus, organisasi): kolom bawaan bisa dimatikan/diganti
     * namanya, kolom tambahan (mis. NIM, angkatan) bisa ditambah/dihapus. Nilai kolom tambahan disimpan di voters.extra_data.
     */
    public function up(): void
    {
        Schema::create('voter_fields', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('label', 120);
            $table->string('type', 20)->default('text');
            $table->json('options')->nullable();
            $table->boolean('is_builtin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_required')->default(false);
            $table->boolean('show_on_desk')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();

        // Kolom bawaan yang sudah ada di tabel voters; aktif semua agar perilaku lama tidak berubah.
        DB::table('voter_fields')->insert(collect([
            ['key' => 'address', 'label' => 'Alamat', 'type' => 'text', 'show_on_desk' => true],
            ['key' => 'gender', 'label' => 'Jenis kelamin', 'type' => 'select', 'show_on_desk' => false],
            ['key' => 'birth_date', 'label' => 'Tanggal lahir', 'type' => 'date', 'show_on_desk' => false],
            ['key' => 'nik', 'label' => 'NIK', 'type' => 'text', 'show_on_desk' => false],
            ['key' => 'phone', 'label' => 'No. HP', 'type' => 'text', 'show_on_desk' => false],
        ])->values()->map(fn (array $field, int $index): array => [
            ...$field,
            'is_builtin' => true,
            'is_active' => true,
            'is_required' => false,
            'sort' => $index + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        Schema::table('voters', function (Blueprint $table) {
            $table->json('extra_data')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('voters', function (Blueprint $table) {
            $table->dropColumn('extra_data');
        });

        Schema::dropIfExists('voter_fields');
    }
};
