<?php

namespace App\Filament\Support;

use App\Enums\VoterFieldType;
use App\Models\Voter;
use App\Models\VoterField;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Collection;

/**
 * Isian form untuk kolom data pemilih yang aktif (Kolom Data Pemilih). Kolom tambahan disimpan di extra_data.{key}.
 */
class VoterFieldInputs
{
    /**
     * @param  Collection<int, VoterField>  $fields
     * @return array<int, Field>
     */
    public static function for(Collection $fields): array
    {
        return $fields->map(fn (VoterField $field): Field => static::input($field))->values()->all();
    }

    public static function input(VoterField $field): Field
    {
        $input = match ($field->key) {
            'address' => TextInput::make('address')->maxLength(190),
            'gender' => Select::make('gender')->options($field->choices()),
            'birth_date' => DatePicker::make('birth_date')->native(false)->displayFormat('d-m-Y')->maxDate(now()),
            'nik' => TextInput::make('nik')
                ->helperText(fn (?Voter $record): string => 'Tidak disimpan penuh, hanya 4 digit terakhir dan sidik acak untuk cek duplikat.'.($record?->nik_last4 ? ' Saat ini: '.$record->maskedNik().'. Kosongkan jika tidak diubah.' : ''))
                ->length(16)
                ->numeric()
                ->autocomplete(false),
            'phone' => TextInput::make('phone')->tel()->maxLength(15),
            default => static::customInput($field),
        };

        // NIK yang sudah tersimpan tidak dimuat ke form: boleh dikosongkan saat mengubah.
        $required = $field->key === 'nik'
            ? fn (?Voter $record): bool => $field->is_required && $record?->nik_last4 === null
            : $field->is_required;

        return $input->label($field->label)->required($required);
    }

    private static function customInput(VoterField $field): Field
    {
        $name = 'extra_data.'.$field->key;

        return match ($field->type) {
            VoterFieldType::Number => TextInput::make($name)->numeric(),
            VoterFieldType::Date => DatePicker::make($name)->native(false)->displayFormat('d-m-Y'),
            VoterFieldType::Select => Select::make($name)->options($field->choices()),
            default => TextInput::make($name)->maxLength(190),
        };
    }
}
