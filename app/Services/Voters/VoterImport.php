<?php

namespace App\Services\Voters;

use App\Enums\VoterFieldType;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\VoterField;
use App\Services\AuditLogger;
use App\Services\Voting\VotingException;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Import pemilih dari Excel/CSV (bagian 5.8): baca -> validasi per baris -> pratinjau -> konfirmasi -> simpan.
 * Tidak ada data yang tersimpan sebelum pengguna menekan konfirmasi.
 */
class VoterImport
{
    public const MAX_ROWS = 5000;

    /** @var Collection<int, VoterField>|null */
    private ?Collection $fields = null;

    private ?Election $election = null;

    /**
     * Pemilihan yang datanya diimpor (kolomnya). Tanpa ini: pemilihan aktif.
     */
    public function forElection(?Election $election): static
    {
        $this->election = $election;
        $this->fields = null;

        return $this;
    }

    public function __construct(
        private VoterRegistry $registry,
        private AuditLogger $audit,
    ) {}

    /**
     * Kolom aktif (Kolom Data Pemilih), dibaca sekali per import.
     *
     * @return Collection<int, VoterField>
     */
    public function fields(): Collection
    {
        return $this->fields ??= VoterField::activeFields($this->election ?? Election::active());
    }

    /**
     * Judul kolom template/file: nama dan rt (wajib), lalu kolom aktif sesuai urutannya.
     *
     * @return array<int, string>
     */
    public function headers(): array
    {
        return ['nama', 'rt', ...$this->fields()->map(fn (VoterField $field): string => $field->importHeader())->all()];
    }

    /**
     * Contoh isi satu baris template, searah dengan headers().
     *
     * @return array<int, string>
     */
    public function exampleRow(?string $unitCode): array
    {
        return ['Budi Santoso', $unitCode ?? '01', ...$this->fields()->map(fn (VoterField $field): string => match (true) {
            $field->key === 'address' => 'Jl. Mawar 12',
            $field->key === 'gender' => 'L',
            $field->key === 'birth_date' => '31-12-1970',
            $field->is_builtin => '',
            $field->type === VoterFieldType::Select => (string) array_key_first($field->choices()),
            $field->type === VoterFieldType::Number => '2023',
            $field->type === VoterFieldType::Date => '01-01-2000',
            default => '',
        })->all()];
    }

    /**
     * Judul kolom di file diseragamkan: "No. HP" dan "no_hp" sama, "Program Studi" menjadi "program_studi".
     */
    public static function normalizeHeader(mixed $header): string
    {
        return Str::of(Str::ascii((string) $header))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();
    }

    /**
     * @return array<int, array{line: int, name: string, unit: string, address: string, extra: string, data: array<string, mixed>, unit_id: ?int, nik: ?string, errors: array<int, string>, warnings: array<int, string>}>
     */
    public function preview(string $absolutePath, string $extension, User $actor): array
    {
        $rows = $this->read($absolutePath, $extension);

        if ($rows === []) {
            throw VotingException::invalidState('File kosong atau baris judul tidak sesuai template.');
        }

        if (count($rows) > self::MAX_ROWS) {
            throw VotingException::invalidState('Maksimal '.self::MAX_ROWS.' baris per file.');
        }

        return $this->check($rows, $actor);
    }

    /**
     * Tambah banyak pemilih dari teks tempelan: satu orang per baris, "Nama | RT 03", "Nama<TAB>03" (dari Excel),
     * atau nama saja (memakai RT bawaan). Pemeriksaan sama dengan import file.
     *
     * @return array<int, array{line: int, name: string, unit: string, address: string, extra: string, data: array<string, mixed>, unit_id: ?int, nik: ?string, errors: array<int, string>, warnings: array<int, string>}>
     */
    public function previewText(string $text, ?string $defaultUnitCode, User $actor): array
    {
        $rows = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $index => $line) {
            $columns = array_values(array_filter(array_map('trim', preg_split('/\t|;|\|/u', $line) ?: []), fn (string $column): bool => $column !== ''));

            if ($columns === []) {
                continue;
            }

            $rows[$index + 1] = ['nama' => $columns[0], 'rt' => $columns[1] ?? $defaultUnitCode, 'alamat' => $columns[2] ?? null];
        }

        if ($rows === []) {
            throw VotingException::invalidState('Belum ada nama. Tempel satu nama per baris.');
        }

        if (count($rows) > self::MAX_ROWS) {
            throw VotingException::invalidState('Maksimal '.self::MAX_ROWS.' baris sekaligus.');
        }

        return $this->check($rows, $actor);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  nomor baris => nilai per kolom template
     * @return array<int, array{line: int, name: string, unit: string, address: string, extra: string, data: array<string, mixed>, unit_id: ?int, nik: ?string, errors: array<int, string>, warnings: array<int, string>}>
     */
    private function check(array $rows, User $actor): array
    {
        $units = Unit::query()->ofElection($this->election ?? Election::active())->get()->keyBy(fn (Unit $unit): string => ltrim($unit->code, '0') ?: '0');
        $seenNik = [];
        $seenIdentity = [];
        $result = [];
        $allowed = array_flip($this->headers());

        foreach ($rows as $line => $values) {
            $errors = [];
            $warnings = [];
            // Kolom yang sedang dimatikan diabaikan walau ada di file.
            $values = array_intersect_key($values, $allowed);

            $name = $this->clean($values['nama'] ?? '');
            $address = $this->clean($values['alamat'] ?? '');
            $unitCode = ltrim(preg_replace('/\D/', '', (string) ($values['rt'] ?? '')), '0') ?: '';
            $unit = $units->get($unitCode);
            $gender = Str::upper(Str::substr(trim((string) ($values['jenis_kelamin'] ?? '')), 0, 1)) ?: null;
            $birthDate = $this->parseDate($values['tanggal_lahir'] ?? null);
            $nik = $this->digits($values['nik'] ?? null);
            $phone = $this->digits($values['no_hp'] ?? null);

            if (mb_strlen($name) < 3) {
                $errors[] = 'Nama kosong/terlalu pendek';
            }

            if ($unit === null) {
                $errors[] = 'RT tidak dikenal';
            } elseif (! $actor->canManageVotersOf($unit->id)) {
                $errors[] = 'Anda hanya boleh mengimpor pemilih RT sendiri';
            }

            if ($gender !== null && ! in_array($gender, ['L', 'P'], true)) {
                $errors[] = 'Jenis kelamin harus L atau P';
            }

            if (filled($values['tanggal_lahir'] ?? null) && $birthDate === null) {
                $errors[] = 'Tanggal lahir tidak terbaca (pakai format 31-12-1970)';
            }

            if ($nik !== null && strlen($nik) !== 16) {
                $errors[] = 'NIK harus 16 digit';
            }

            if ($phone !== null && (strlen($phone) < 8 || strlen($phone) > 15)) {
                $errors[] = 'No. HP tidak valid';
            }

            if ($nik !== null) {
                if (isset($seenNik[$nik])) {
                    $errors[] = "NIK sama dengan baris {$seenNik[$nik]}";
                }

                $seenNik[$nik] = $line;
            }

            $identityKey = Str::lower($name).'|'.($birthDate ?? '');

            if ($birthDate !== null && isset($seenIdentity[$identityKey])) {
                $errors[] = "Nama + tanggal lahir sama dengan baris {$seenIdentity[$identityKey]}";
            }

            $seenIdentity[$identityKey] = $line;

            $extra = [];

            foreach ($this->fields() as $field) {
                $raw = $values[$field->importHeader()] ?? null;

                if ($this->isBlank($raw)) {
                    if ($field->is_required) {
                        $errors[] = "{$field->label} wajib diisi";
                    }

                    continue;
                }

                if ($field->isCustom()) {
                    [$value, $error] = $this->customValue($field, $raw);

                    if ($error !== null) {
                        $errors[] = $error;
                    } else {
                        $extra[$field->key] = $value;
                    }
                }
            }

            $data = ['name' => $name, 'address' => $address, 'gender' => $gender, 'birth_date' => $birthDate, 'phone' => $phone, 'extra_data' => $extra];

            if ($errors === [] && $unit !== null) {
                $check = $this->registry->checkDuplicates($data, $unit->id, $nik);

                if ($check['blocked'] !== null) {
                    $errors[] = $check['blocked'];
                } elseif ($check['similar'] !== []) {
                    $warnings[] = 'Nama sama sudah terdaftar: '.implode('; ', $check['similar']);
                }
            }

            $result[] = [
                'line' => $line,
                'name' => $name,
                'unit' => $unit?->name ?? (string) ($values['rt'] ?? ''),
                'address' => $address,
                'extra' => $this->fields()->filter(fn (VoterField $field): bool => isset($extra[$field->key]))->map(fn (VoterField $field): string => "{$field->label}: {$extra[$field->key]}")->implode(' · '),
                'data' => $data,
                'unit_id' => $unit?->id,
                'nik' => $nik,
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        return $result;
    }

    /**
     * Menyimpan baris valid. Baris dengan peringatan nama sama hanya disimpan jika dikonfirmasi.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{imported: int, skipped: int}
     */
    public function import(array $rows, User $actor, bool $includeWarnings): array
    {
        if ($this->registry->liveResmiElection($this->election ?? Election::active()) !== null) {
            throw VotingException::invalidState('Pemilihan sedang berlangsung: import dibekukan. Gunakan Tambah Pemilih Darurat.');
        }

        $imported = 0;
        $skipped = 0;
        // Ratusan baris sekaligus: jangan terpotong batas waktu PHP, dan simpan dalam satu transaksi (cepat, utuh).
        set_time_limit(0);

        DB::transaction(function () use ($rows, $actor, $includeWarnings, &$imported, &$skipped): void {
            foreach ($rows as $row) {
                if ($row['errors'] !== [] || ($row['warnings'] !== [] && ! $includeWarnings)) {
                    $skipped++;

                    continue;
                }

                try {
                    $this->registry->create($row['data'], (int) $row['unit_id'], $actor, $row['nik'], confirmedDifferentPerson: $includeWarnings);
                    $imported++;
                } catch (VotingException|DuplicateNameWarning) {
                    $skipped++;
                }
            }
        });

        $this->audit->log('voter.imported', meta: ['imported' => $imported, 'skipped' => $skipped], actor: $actor);

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * @return array<int, array<string, mixed>> nomor baris file => nilai per kolom template
     */
    private function read(string $path, string $extension): array
    {
        $reader = Str::lower($extension) === 'xlsx' ? new XlsxReader : new CsvReader($this->csvOptions($path));
        $rows = [];
        $allowed = $this->headers();

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                $headers = null;
                $line = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $line++;
                    $cells = $row->toArray();

                    if ($headers === null) {
                        // Judul kolom tambahan boleh memakai nama tampilannya (mis. "Program Studi") atau kuncinya.
                        $aliases = $this->fields()->mapWithKeys(fn (VoterField $field): array => [static::normalizeHeader($field->label) => $field->importHeader()])->all();
                        $headers = array_map(fn ($cell): string => in_array($normalized = static::normalizeHeader($cell), $allowed, true) ? $normalized : ($aliases[$normalized] ?? $normalized), $cells);

                        if (! in_array('nama', $headers, true)) {
                            return [];
                        }

                        continue;
                    }

                    if (collect($cells)->filter(fn ($cell): bool => filled($cell))->isEmpty()) {
                        continue;
                    }

                    $values = [];

                    foreach ($headers as $index => $header) {
                        if (in_array($header, $allowed, true)) {
                            $values[$header] = $cells[$index] ?? null;
                        }
                    }

                    $rows[$line] = $values;
                }

                break;
            }
        } catch (Throwable) {
            throw VotingException::invalidState('File tidak bisa dibaca. Gunakan template Excel (.xlsx) atau CSV.');
        } finally {
            $reader->close();
        }

        return $rows;
    }

    private function csvOptions(string $path): CsvOptions
    {
        $options = new CsvOptions;
        $handle = fopen($path, 'r');
        $firstLine = $handle === false ? '' : (string) fgets($handle);

        if ($handle !== false) {
            fclose($handle);
        }

        // Excel berbahasa Indonesia biasanya menyimpan CSV dengan titik-koma.
        $options->FIELD_DELIMITER = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        return $options;
    }

    /**
     * Membersihkan teks, termasuk karakter pemicu rumus spreadsheet di awal sel.
     */
    private function clean(mixed $value): string
    {
        return Str::of((string) $value)->squish()->ltrim('=+@')->trim()->limit(190, '')->toString();
    }

    private function isBlank(mixed $value): bool
    {
        return ! $value instanceof DateTimeInterface && trim((string) $value) === '';
    }

    /**
     * Nilai kolom tambahan dari sel file sesuai jenisnya, atau pesan error.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function customValue(VoterField $field, mixed $raw): array
    {
        // Excel menyimpan NIM/angka panjang sebagai bilangan: tulis utuh, bukan 2.15E+14.
        $text = match (true) {
            is_int($raw) => (string) $raw,
            is_float($raw) && floor($raw) === $raw => number_format($raw, 0, '', ''),
            default => $this->clean($raw instanceof DateTimeInterface ? Carbon::instance($raw)->format('d-m-Y') : $raw),
        };

        return match ($field->type) {
            VoterFieldType::Number => is_numeric($text) ? [$text, null] : [null, "{$field->label} harus angka"],
            VoterFieldType::Date => ($date = $this->parseDate($raw)) !== null ? [$date, null] : [null, "{$field->label}: tanggal tidak terbaca (pakai format 31-12-2000)"],
            VoterFieldType::Select => ($choice = collect($field->choices())->first(fn (string $option): bool => Str::lower($option) === Str::lower($text))) !== null
                ? [$choice, null]
                : [null, "{$field->label} harus salah satu: ".implode(', ', $field->choices())],
            default => [$text, null],
        };
    }

    private function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', is_float($value) ? number_format($value, 0, '', '') : (string) $value);

        return $digits === '' ? null : $digits;
    }

    private function parseDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->format('Y-m-d');
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        foreach (['d-m-Y', 'd/m/Y', 'Y-m-d', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);

                if ($date !== false && $date->format($format) === $value && $date->year > 1900 && $date->isPast()) {
                    return $date->format('Y-m-d');
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }
}
