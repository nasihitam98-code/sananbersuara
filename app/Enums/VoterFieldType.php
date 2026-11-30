<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Jenis isian kolom data pemilih yang bisa ditambah Super Admin.
 */
enum VoterFieldType: string implements HasLabel
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Select = 'select';

    public function getLabel(): string
    {
        return match ($this) {
            self::Text => 'Teks (mis. NIM, jurusan)',
            self::Number => 'Angka (mis. angkatan 2023)',
            self::Date => 'Tanggal',
            self::Select => 'Pilihan (daftar tetap)',
        };
    }
}
