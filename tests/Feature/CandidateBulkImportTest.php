<?php

namespace Tests\Feature;

use App\Enums\BallotScope;
use App\Enums\ElectionStatus;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\EditCandidate;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Models\AuditLog;
use App\Models\Ballot;
use App\Models\Candidate;
use App\Models\Election;
use App\Models\GalleryPhoto;
use App\Models\Unit;
use App\Models\User;
use App\Services\Candidates\CandidateBulkImporter;
use App\Services\Voting\ElectionLifecycle;
use App\Services\Voting\VotingException;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CandidateBulkImportTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Ballot $ballot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Filament::setCurrentPanel('admin');

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->forceFill(['must_change_password' => false, 'has_email_authentication' => true])->save();
        $this->superAdmin->assignRole(User::ROLE_SUPER_ADMIN);

        $this->ballot = Ballot::factory()->for(Election::factory())->create(['max_candidates' => 27]);
    }

    /**
     * RT bawaan menjadi milik pemilihan tes ini (pilihan RT/asal RT hanya dari pemilihan aktif/yang dimasuki).
     */
    private function ownUnits(Election $election): void
    {
        Unit::query()->update(['election_id' => $election->id]);
        $election->forceFill(['is_active' => true])->save();
    }

    private function importer(): CandidateBulkImporter
    {
        return app(CandidateBulkImporter::class);
    }

    public function test_parses_plain_numbered_and_excel_lines(): void
    {
        $rows = $this->importer()->parse("Bapak Sutrisno\n\n5. Ibu Sumiati\n6\tBapak Ahmad Fauzi\n7 - H. Muhammad Nur\n  Ibu  Dewi  ");

        $this->assertSame([
            ['line' => 1, 'number' => null, 'name' => 'Bapak Sutrisno', 'rt' => null],
            ['line' => 3, 'number' => 5, 'name' => 'Ibu Sumiati', 'rt' => null],
            ['line' => 4, 'number' => 6, 'name' => 'Bapak Ahmad Fauzi', 'rt' => null],
            ['line' => 5, 'number' => 7, 'name' => 'H. Muhammad Nur', 'rt' => null],
            ['line' => 6, 'number' => null, 'name' => 'Ibu Dewi', 'rt' => null],
        ], $rows);
    }

    public function test_import_continues_numbering_after_existing_candidates(): void
    {
        Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Sudah Ada']);

        $count = $this->importer()->import($this->ballot, null, "Ibu Sumiati\nBapak Ahmad\n10. Bapak Joko\nIbu Dewi", $this->superAdmin);

        $this->assertSame(4, $count);
        $this->assertSame(
            [1 => 'Sudah Ada', 2 => 'Ibu Sumiati', 3 => 'Bapak Ahmad', 10 => 'Bapak Joko', 11 => 'Ibu Dewi'],
            $this->ballot->candidates()->orderBy('number')->pluck('name', 'number')->all(),
        );
    }

    public function test_duplicate_number_or_over_limit_saves_nothing(): void
    {
        Candidate::factory()->for($this->ballot)->create(['number' => 1]);

        try {
            $this->importer()->import($this->ballot, null, "Ibu Sumiati\n1. Kembar", $this->superAdmin);
            $this->fail('Nomor kembar harus ditolak.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('nomor 1 sudah dipakai', $exception->getMessage());
        }

        $this->ballot->update(['max_candidates' => 2]);

        try {
            $this->importer()->import($this->ballot, null, "A Satu\nB Dua", $this->superAdmin);
            $this->fail('Melebihi batas harus ditolak.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('melebihi batas 2 calon', $exception->getMessage());
        }

        $this->assertSame(1, $this->ballot->candidates()->count());
    }

    public function test_origin_rt_column_is_read_for_rw_ballots(): void
    {
        $this->ownUnits($this->ballot->election);
        $rt03 = Unit::query()->where('code', '03')->firstOrFail();
        $rt05 = Unit::query()->where('code', '05')->firstOrFail();

        $this->importer()->import($this->ballot, null, "1 | Bapak Joko | RT 03\nIbu Dewi;5\n3\tBapak Agus", $this->superAdmin);

        $candidates = $this->ballot->candidates()->orderBy('number')->get();
        $this->assertSame([1, 2, 3], $candidates->pluck('number')->all());
        $this->assertSame([$rt03->id, $rt05->id, null], $candidates->pluck('origin_unit_id')->all());
        $this->assertSame('Bapak Joko (RT 03)', $candidates->first()->nameWithOrigin());

        try {
            $this->importer()->import($this->ballot, null, 'Ibu Baru | RT 77', $this->superAdmin);
            $this->fail('RT tidak dikenal harus ditolak.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('RT "RT 77" tidak dikenal', $exception->getMessage());
        }

        // Surat suara per RT: RT di baris menentukan RT calon (bukan asal RT), mengalahkan RT yang dipilih.
        $perRt = Ballot::factory()->for(Election::factory())->create(['scope' => BallotScope::PerRt]);
        $this->ownUnits($perRt->election);
        $this->importer()->import($perRt, $rt03->id, 'Calon RT | RT 05', $this->superAdmin);
        $candidate = $perRt->candidates()->firstOrFail();
        $this->assertNull($candidate->origin_unit_id, 'Surat suara per RT tidak memakai asal RT');
        $this->assertSame('05', $candidate->unit->code);
    }

    public function test_saving_a_candidate_returns_to_the_table_which_shows_the_origin_rt(): void
    {
        $this->ownUnits($this->ballot->election);
        $this->actingAs($this->superAdmin);
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Calon RW Satu']);
        $rt02 = Unit::query()->where('code', '02')->firstOrFail();

        Livewire::test(EditCandidate::class, ['record' => $candidate->getRouteKey()])
            ->fillForm(['origin_unit_id' => $rt02->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(CandidateResource::getUrl('index'));

        Livewire::test(ListCandidates::class)->assertSee('Asal RT 02');
    }

    public function test_checked_candidates_are_deleted_at_once_only_while_editable(): void
    {
        $this->actingAs($this->superAdmin);
        $candidates = collect([1, 2, 3])->map(fn (int $number) => Candidate::factory()->for($this->ballot)->create(['number' => $number]));

        Livewire::test(ListCandidates::class)
            ->selectTableRecords($candidates->take(2)->pluck('id')->all())
            ->callAction(TestAction::make('deleteSelected')->table()->bulk())
            ->assertNotified('2 calon dihapus.');

        $this->assertSame([3], Candidate::query()->where('ballot_id', $this->ballot->id)->pluck('number')->all());
        $this->assertSame(2, AuditLog::query()->where('action', 'candidate.deleted')->count());

        // Setelah pemilihan dimulai: tidak ada yang terhapus.
        app(ElectionLifecycle::class)->markReady($this->ballot->election, $this->superAdmin);
        app(ElectionLifecycle::class)->start($this->ballot->election, $this->superAdmin);

        Livewire::test(ListCandidates::class)
            ->selectTableRecords([$candidates->last()->id])
            ->callAction(TestAction::make('deleteSelected')->table()->bulk())
            ->assertNotified('0 calon dihapus. 1 dilewati (pemilihan sudah dimulai).');
        $this->assertModelExists($candidates->last());
    }

    public function test_rt_candidates_of_several_rts_can_be_pasted_at_once(): void
    {
        $perRt = Ballot::factory()->for(Election::factory())->create(['scope' => BallotScope::PerRt]);
        $this->ownUnits($perRt->election);
        $rt01 = Unit::query()->where('code', '01')->firstOrFail();

        $count = $this->importer()->import($perRt, null, "Budi | RT 01\nSiti | RT 01\nAgus | RT 2\nDewi | 02", $this->superAdmin);

        $this->assertSame(4, $count);
        // Nomor urut dihitung per RT.
        $this->assertSame(
            ['01' => [1, 2], '02' => [1, 2]],
            $perRt->candidates()->with('unit')->get()->groupBy(fn (Candidate $candidate): string => $candidate->unit->code)->map(fn ($group) => $group->pluck('number')->sort()->values()->all())->sortKeys()->all(),
        );

        // Baris tanpa RT memakai RT yang dipilih; tanpa pilihan RT ditolak dengan petunjuk.
        $this->importer()->import($perRt, $rt01->id, 'Joko', $this->superAdmin);
        $this->assertSame(3, $perRt->candidates()->where('unit_id', $rt01->id)->count());

        try {
            $this->importer()->import($perRt, null, 'Tanpa RT', $this->superAdmin);
            $this->fail('Baris tanpa RT harus ditolak bila RT calon tidak dipilih.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('tulis RT-nya', $exception->getMessage());
        }
    }

    public function test_names_with_or_without_honorifics_count_as_the_same_person(): void
    {
        $this->assertSame('sutrisno', Candidate::coreName('Bapak Sutrisno'));
        $this->assertSame('sutrisno', Candidate::coreName('H. Sutrisno'));
        $this->assertSame('sutrisno', Candidate::coreName('PAK  sutrisno'));
        $this->assertSame('bapak', Candidate::coreName('Bapak'), 'Nama yang hanya berupa sapaan tetap utuh');
        $this->assertSame('sutrisno rt 03', Candidate::coreName('Ibu Sutrisno (RT 03)'));

        Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Bapak Sutrisno']);

        foreach (['Sutrisno', 'Pak Sutrisno', 'H. Sutrisno'] as $variant) {
            try {
                $this->importer()->import($this->ballot, null, $variant, $this->superAdmin);
                $this->fail("\"{$variant}\" harus dianggap sama dengan Bapak Sutrisno.");
            } catch (VotingException $exception) {
                $this->assertStringContainsString('sama/mirip dengan "Bapak Sutrisno" (nomor 01)', $exception->getMessage());
            }
        }

        $this->assertSame(1, $this->importer()->import($this->ballot, null, 'Ibu Sutrisno (RT 03)', $this->superAdmin));
    }

    public function test_default_origin_rt_applies_to_rows_without_rt(): void
    {
        $this->ownUnits($this->ballot->election);
        $rt02 = Unit::query()->where('code', '02')->firstOrFail();
        $rt07 = Unit::query()->where('code', '07')->firstOrFail();

        $this->importer()->import($this->ballot, null, "Bapak Joko\nIbu Dewi | RT 07", $this->superAdmin, $rt02->id);

        $this->assertSame(
            ['Bapak Joko' => $rt02->id, 'Ibu Dewi' => $rt07->id],
            $this->ballot->candidates()->pluck('origin_unit_id', 'name')->all(),
        );
    }

    public function test_duplicate_names_are_rejected_in_bulk_and_single_form(): void
    {
        Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Bapak Hartono']);

        try {
            $this->importer()->import($this->ballot, null, "Ibu Sumiati\nbapak  HARTONO\nIbu Sumiati", $this->superAdmin);
            $this->fail('Nama kembar harus ditolak.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('baris 2: nama "bapak HARTONO" sama/mirip dengan "Bapak Hartono" (nomor 01)', $exception->getMessage());
            $this->assertStringContainsString('baris 3: nama "Ibu Sumiati" sama/mirip dengan baris 1', $exception->getMessage());
        }

        $this->assertSame(1, $this->ballot->candidates()->count());

        $this->actingAs($this->superAdmin);
        Livewire::test(CreateCandidate::class)
            ->fillForm(['ballot_id' => $this->ballot->id, 'number' => 2, 'name' => 'Bapak Hartono'])
            ->call('create')
            ->assertHasFormErrors(['name']);

        Livewire::test(CreateCandidate::class)
            ->fillForm(['ballot_id' => $this->ballot->id, 'number' => 2, 'name' => 'Bapak Hartono (RT 03)'])
            ->call('create')
            ->assertHasNoFormErrors();
    }

    public function test_per_rt_ballot_needs_rt_and_started_election_is_locked(): void
    {
        $perRt = Ballot::factory()->for(Election::factory())->create(['scope' => BallotScope::PerRt]);
        $this->ownUnits($perRt->election);

        try {
            $this->importer()->import($perRt, null, 'Calon RT', $this->superAdmin);
            $this->fail('Surat suara per RT butuh RT.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('tulis RT-nya', $exception->getMessage());
        }

        $this->assertSame(1, $this->importer()->import($perRt, Unit::query()->firstOrFail()->id, 'Calon RT', $this->superAdmin));

        Candidate::factory()->for($this->ballot)->create(['number' => 1]);
        app(ElectionLifecycle::class)->markReady($this->ballot->election, $this->superAdmin);
        app(ElectionLifecycle::class)->start($this->ballot->election, $this->superAdmin);

        $this->expectExceptionMessage('sudah dimulai');
        $this->importer()->import($this->ballot->fresh(), null, 'Penyusup', $this->superAdmin);
    }

    public function test_candidate_list_shows_one_election_at_a_time_defaulting_to_the_one_being_prepared(): void
    {
        $this->actingAs($this->superAdmin);
        $closedElection = Election::factory()->create(['name' => 'Latihan Lama']);
        $closedBallot = Ballot::factory()->for($closedElection)->create();
        $old = Candidate::factory()->for($closedBallot)->create(['number' => 1, 'name' => 'Calon Lama']);
        $closedElection->forceFill(['status' => ElectionStatus::Ditutup])->save();
        $current = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Calon Baru']);

        Livewire::test(ListCandidates::class)
            ->assertTableFilterExists('election')
            ->assertCanSeeTableRecords([$current])
            ->assertCanNotSeeTableRecords([$old])
            ->filterTable('election', $closedElection->id)
            ->assertCanSeeTableRecords([$old])
            ->assertCanNotSeeTableRecords([$current]);
    }

    public function test_candidate_list_hides_candidates_of_cancelled_elections(): void
    {
        $this->actingAs($this->superAdmin);
        $active = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Calon Aktif']);
        $cancelledElection = Election::factory()->create();
        $old = Candidate::factory()->for(Ballot::factory()->for($cancelledElection))->create(['number' => 1, 'name' => 'Calon Lama']);
        $cancelledElection->forceFill(['status' => ElectionStatus::Cancelled])->save();

        Livewire::test(ListCandidates::class)
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$old]);
    }

    public function test_delete_from_list_removes_candidate_photo_and_is_audited(): void
    {
        Storage::fake('local');
        Storage::fake(config('voting.photo.disk'));
        $this->actingAs($this->superAdmin);
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Salah Ketik']);
        $path = UploadedFile::fake()->image('1.jpg', 200, 200)->store('unggahan-sementara', 'local');
        $this->importer()->attachPhotos($this->ballot, null, [$path => '1.jpg'], $this->superAdmin);
        $this->assertNotEmpty(Storage::disk(config('voting.photo.disk'))->allFiles());

        Livewire::test(ListCandidates::class)
            ->assertActionVisible(TestAction::make('delete')->table($candidate))
            ->callAction(TestAction::make('delete')->table($candidate))
            ->assertNotified('Calon dihapus.');

        $this->assertModelMissing($candidate);
        $this->assertSame([], Storage::disk(config('voting.photo.disk'))->allFiles(), 'File foto ikut dihapus');
        $this->assertTrue(AuditLog::query()->where('action', 'candidate.deleted')->exists());
    }

    public function test_quick_edit_in_table_validates_and_is_audited(): void
    {
        $this->ownUnits($this->ballot->election);
        $this->actingAs($this->superAdmin);
        $first = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Salah Ketik']);
        Candidate::factory()->for($this->ballot)->create(['number' => 2, 'name' => 'Ibu Sumiati']);
        $rt03 = Unit::query()->where('code', '03')->firstOrFail();

        $page = Livewire::test(ListCandidates::class);
        $page->call('updateTableColumnState', 'name', (string) $first->getKey(), 'Bapak Sutrisno')
            ->assertNotified('Tersimpan: Nama calon nomor 01.');
        $page->call('updateTableColumnState', 'origin_unit_id', (string) $first->getKey(), (string) $rt03->id);
        $page->call('updateTableColumnState', 'name', (string) $first->getKey(), 'ibu  SUMIATI');
        $page->call('updateTableColumnState', 'number', (string) $first->getKey(), '2');

        $first->refresh();
        $this->assertSame('Bapak Sutrisno', $first->name, 'Nama kembar ditolak, nama sebelumnya tetap');
        $this->assertSame(1, $first->number, 'Nomor kembar ditolak');
        $this->assertSame($rt03->id, $first->origin_unit_id);
        $this->assertSame(2, AuditLog::query()->where('action', 'candidate.updated')->count());

        app(ElectionLifecycle::class)->markReady($this->ballot->election, $this->superAdmin);
        app(ElectionLifecycle::class)->start($this->ballot->election, $this->superAdmin);

        Livewire::test(ListCandidates::class)->call('updateTableColumnState', 'name', (string) $first->getKey(), 'Penyusup');
        $this->assertSame('Bapak Sutrisno', $first->fresh()->name, 'Setelah dimulai, edit di tabel ditolak server');
    }

    public function test_delete_is_hidden_after_election_starts(): void
    {
        $this->actingAs($this->superAdmin);
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 1]);
        app(ElectionLifecycle::class)->markReady($this->ballot->election, $this->superAdmin);
        app(ElectionLifecycle::class)->start($this->ballot->election, $this->superAdmin);

        Livewire::test(ListCandidates::class)
            ->assertActionHidden(TestAction::make('delete')->table($candidate));
    }

    public function test_bulk_add_action_from_candidate_list(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ListCandidates::class)
            ->callAction('bulkAdd', ['ballot_id' => $this->ballot->id, 'names' => "Bapak Sutrisno\nIbu Sumiati\nBapak Ahmad Fauzi"])
            ->assertHasNoFormErrors()
            ->assertNotified('3 calon ditambahkan.');

        $this->assertSame(3, $this->ballot->candidates()->count());
    }

    public function test_photos_without_number_are_matched_by_candidate_name(): void
    {
        Storage::fake('local');
        Storage::fake(config('voting.photo.disk'));
        $sutrisno = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Bapak Sutrisno']);
        $sumiati = Candidate::factory()->for($this->ballot)->create(['number' => 2, 'name' => 'Ibu Sumiati']);
        Candidate::factory()->for($this->ballot)->create(['number' => 3, 'name' => 'Bapak Joko Susilo']);
        Candidate::factory()->for($this->ballot)->create(['number' => 4, 'name' => 'Ibu Joko Lestari']);

        $files = [];

        foreach (['IBU_SUMIATI.jpg', 'sutrisno.png', 'Joko.jpg', 'Orang Lain.jpg'] as $name) {
            $path = UploadedFile::fake()->image($name, 200, 200)->store('unggahan-sementara', 'local');
            $files[$path] = $name;
        }

        $result = $this->importer()->attachPhotos($this->ballot, null, $files, $this->superAdmin);

        $this->assertCount(2, $result['matched']);
        $this->assertNotNull($sumiati->fresh()->photo_key);
        $this->assertNotNull($sutrisno->fresh()->photo_key);
        $this->assertSame([
            'Joko.jpg (cocok dengan lebih dari satu calon; beri nomor di nama file; tersimpan di Media)',
            'Orang Lain.jpg (tidak ada calon dengan nama ini; tersimpan di Media)',
        ], $result['skipped']);
    }

    public function test_bulk_photo_action_keeps_original_file_names_for_matching(): void
    {
        Storage::fake('local');
        Storage::fake(config('voting.photo.disk'));
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 3]);
        $this->actingAs($this->superAdmin);

        Livewire::test(ListCandidates::class)
            ->callAction('bulkPhotos', [
                'ballot_id' => $this->ballot->id,
                'photos' => [UploadedFile::fake()->image('03 - Bapak Ahmad.jpg', 300, 300)],
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('1 foto terpasang.');

        $this->assertNotNull($candidate->fresh()->photo_key);
    }

    public function test_photo_position_can_be_moved_later_without_uploading_again(): void
    {
        $this->actingAs($this->superAdmin);
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 1, 'name' => 'Calon Geser', 'photo_key' => 'fotoutuh']);

        Livewire::test(ListCandidates::class)
            ->callAction(TestAction::make('photoFocus')->table($candidate), ['photo_focus' => 30])
            ->assertNotified('Posisi foto disimpan.');

        $this->assertSame(30, (int) $candidate->fresh()->photo_focus);
        $this->assertSame('focus-30', $candidate->fresh()->photoFocusClass());
        $this->assertStringContainsString('portrait__img focus-30', view('public.partials.portrait', ['candidate' => $candidate->fresh()])->render());
        $this->assertStringContainsString('photo focus-30', view('voter.partials.photo', ['candidate' => $candidate->fresh()])->render());
    }

    public function test_large_phone_photo_keeps_its_shape_in_three_sizes(): void
    {
        Storage::fake('local');
        Storage::fake(config('voting.photo.disk'));
        $candidate = Candidate::factory()->for($this->ballot)->create(['number' => 1]);
        $path = UploadedFile::fake()->image('01.jpg', 4000, 3000)->store('unggahan-sementara', 'local');

        $this->importer()->attachPhotos($this->ballot, null, [$path => '01.jpg'], $this->superAdmin);

        $key = $candidate->fresh()->photo_key;
        $this->assertNotNull($key);

        foreach (config('voting.photo.sizes') as $size => $pixels) {
            $file = Storage::disk(config('voting.photo.disk'))->path(config('voting.photo.directory')."/{$key}-{$size}.webp");
            // Tidak dipotong: sisi terpanjang = ukuran, perbandingan 4:3 asli tetap.
            $this->assertSame([$pixels, (int) round($pixels * 3 / 4)], array_slice(getimagesize($file) ?: [], 0, 2), "Ukuran {$size}");
        }
    }

    public function test_photos_are_matched_by_number_in_file_name(): void
    {
        Storage::fake('local');
        Storage::fake(config('voting.photo.disk'));
        $first = Candidate::factory()->for($this->ballot)->create(['number' => 1]);
        $second = Candidate::factory()->for($this->ballot)->create(['number' => 2]);

        $files = [];

        foreach (['01.jpg', '2 - Ibu Sumiati.png', '99.jpg'] as $name) {
            $path = UploadedFile::fake()->image($name, 300, 200)->store('unggahan-sementara', 'local');
            $files[$path] = $name;
        }

        $result = $this->importer()->attachPhotos($this->ballot, null, $files, $this->superAdmin);

        $this->assertCount(2, $result['matched']);
        $this->assertSame(['99.jpg (tidak ada calon nomor 99; tersimpan di Media)'], $result['skipped']);
        $this->assertNotNull($first->fresh()->photo_key);
        $this->assertSame(3, GalleryPhoto::query()->count(), 'Semua foto masuk Media, termasuk yang tidak cocok');
        $this->assertNotNull($second->fresh()->photo_key);
        $this->assertSame([], Storage::disk('local')->files('unggahan-sementara'), 'File sementara dibersihkan');
    }
}
