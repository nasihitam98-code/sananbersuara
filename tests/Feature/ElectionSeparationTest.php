<?php

namespace Tests\Feature;

use App\Enums\ElectionMode;
use App\Enums\ElectionStatus;
use App\Filament\Pages\DeskPage;
use App\Filament\Pages\DevicesPage;
use App\Filament\Pages\MonitoringPage;
use App\Filament\Resources\Elections\ElectionResource;
use App\Filament\Resources\Units\Pages\ManageUnits;
use App\Filament\Resources\Voters\Pages\ListVoters;
use App\Filament\Resources\Voters\VoterResource;
use App\Filament\Support\ElectionChecklist;
use App\Filament\Support\Workspace;
use App\Filament\Widgets\HomeGuide;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Ballot;
use App\Models\Candidate;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voter;
use App\Models\VoterField;
use App\Services\Voters\VoterRegistry;
use App\Services\Voting\ElectionActivator;
use App\Services\Voting\ElectionLifecycle;
use App\Services\Voting\VotingException;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ElectionSeparationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Election $rt;

    private Election $kampus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Filament::setCurrentPanel('admin');

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->forceFill(['must_change_password' => false, 'has_email_authentication' => true])->save();
        $this->superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        $this->actingAs($this->superAdmin);
        session([Workspace::SESSION_KEY => ElectionMode::Resmi->value]);

        // Pemilihan RT memiliki RT 01–09 bawaan dan aktif; pemilihan kampus punya kelompoknya sendiri.
        $this->rt = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan RT 2026']);
        $this->kampus = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan BEM']);
        $teknik = $this->kampus->units()->create(['code' => '01', 'name' => 'Fakultas Teknik', 'sort' => 1]);
        Voter::factory()->for($teknik)->create(['name' => 'Mahasiswa Teknik']);
        Voter::factory()->for(Unit::query()->ofElection($this->rt)->where('code', '03')->firstOrFail())->create(['name' => 'Warga RT Tiga']);
    }

    public function test_only_one_election_is_active_and_a_running_one_cannot_be_switched(): void
    {
        $this->assertTrue(Election::active()->is($this->rt));

        Livewire::test(HomeGuide::class)
            ->assertSee('Pemilihan BEM')
            ->callAction(TestAction::make('toggleActive')->arguments(['election' => $this->kampus->public_id]))
            ->assertNotified('"Pemilihan BEM" sekarang aktif.');

        $this->assertTrue(Election::active()->is($this->kampus));
        $this->assertFalse($this->rt->fresh()->is_active);
        $this->assertSame(1, Election::query()->where('is_active', true)->count());

        $this->kampus->forceFill(['status' => ElectionStatus::Berlangsung])->save();

        $this->expectException(VotingException::class);
        app(ElectionActivator::class)->activate($this->rt, $this->superAdmin);
    }

    public function test_menus_and_lists_follow_the_entered_election(): void
    {
        // Sebelum Masuk: hanya daftar pemilihan.
        $this->get('/admin')->assertSee('Pemilihan BEM')->assertDontSee(VoterResource::getUrl(), false);

        $this->get(route('workspace.election', $this->kampus->public_id));
        $this->get('/admin')->assertSee(VoterResource::getUrl(), false);

        Livewire::test(ManageUnits::class)
            ->assertSee('Fakultas Teknik')
            ->assertDontSee('RT 03')
            ->callAction('create', ['code' => '02', 'name' => 'Fakultas Hukum', 'sort' => 2])
            ->assertHasNoActionErrors();

        $this->assertSame($this->kampus->id, Unit::query()->where('name', 'Fakultas Hukum')->sole()->election_id);

        Livewire::test(ListVoters::class)
            ->assertSee('Mahasiswa Teknik')
            ->assertDontSee('Warga RT Tiga');

        // Kolom data pemilih juga milik pemilihan ini.
        $this->assertSame(5, VoterField::query()->where('election_id', $this->kampus->id)->count());
    }

    public function test_admin_rt_works_in_the_election_of_their_rt_without_choosing(): void
    {
        $teknik = Unit::query()->ofElection($this->kampus)->sole();
        $adminFakultas = User::factory()->create();
        $adminFakultas->forceFill(['must_change_password' => false, 'has_email_authentication' => true, 'unit_id' => $teknik->id])->save();
        $adminFakultas->assignRole(User::ROLE_ADMIN_RT);
        $adminFakultas->givePermissionTo(User::PERMISSION_MANAGE_VOTERS);

        $this->actingAs($adminFakultas);
        $this->assertTrue(Workspace::election()->is($this->kampus));
        $this->assertTrue(Workspace::managedElection()->is($this->kampus));

        Livewire::test(ListVoters::class)
            ->assertSee('Mahasiswa Teknik')
            ->assertDontSee('Warga RT Tiga');
    }

    public function test_purge_removes_the_election_with_its_groups_voters_and_columns(): void
    {
        $rt03 = Unit::query()->ofElection($this->rt)->where('code', '03')->firstOrFail();
        $adminRt = User::factory()->create();
        $adminRt->forceFill(['unit_id' => $rt03->id])->save();
        $adminRt->assignRole(User::ROLE_ADMIN_RT);
        Candidate::factory()->for(Ballot::factory()->for($this->rt))->create(['number' => 1]);
        $this->rt->forceFill(['status' => ElectionStatus::Published, 'started_at' => now()])->save();

        Livewire::test(HomeGuide::class)
            ->callAction(TestAction::make('purgeElection')->arguments(['election' => $this->rt->public_id]), ['confirm_name' => 'Salah Nama', 'current_password' => 'password'])
            ->assertNotified('Nama tidak sama. Ketik persis: Pemilihan RT 2026');
        $this->assertModelExists($this->rt);

        Livewire::test(HomeGuide::class)
            ->callAction(TestAction::make('purgeElection')->arguments(['election' => $this->rt->public_id]), ['confirm_name' => 'Pemilihan RT 2026', 'current_password' => 'password'])
            ->assertNotified('Pemilihan "Pemilihan RT 2026" dihapus.');

        $this->assertModelMissing($this->rt);
        $this->assertSame(0, Unit::query()->where('election_id', $this->rt->id)->count());
        $this->assertSame(0, Voter::query()->where('name', 'Warga RT Tiga')->count());
        $this->assertSame(0, VoterField::query()->where('election_id', $this->rt->id)->count());
        $this->assertSame(0, Candidate::query()->count());
        $this->assertNull($adminRt->fresh()->unit_id);
        $this->assertFalse($adminRt->fresh()->is_active);
        $this->assertTrue(AuditLog::query()->where('action', 'election.purged')->exists());

        // Pemilihan lain tidak tersentuh.
        $this->assertSame(1, Voter::query()->where('name', 'Mahasiswa Teknik')->count());
    }

    public function test_hari_h_pages_follow_the_entered_or_own_election(): void
    {
        $this->rt->forceFill(['status' => ElectionStatus::Ready])->save();
        $this->kampus->forceFill(['status' => ElectionStatus::Ready])->save();

        // Super Admin: pemilihan yang dimasuki (bukan sekadar yang terbaru).
        $this->get(route('workspace.election', $this->rt->public_id));
        $this->assertTrue(Livewire::test(MonitoringPage::class)->instance()->election()->is($this->rt));
        $this->assertTrue(Livewire::test(DevicesPage::class)->instance()->election()->is($this->rt));

        // Admin kelompok kampus: selalu pemilihan kelompoknya.
        $adminFakultas = User::factory()->create();
        $adminFakultas->forceFill(['must_change_password' => false, 'has_email_authentication' => true, 'unit_id' => Unit::query()->ofElection($this->kampus)->sole()->id])->save();
        $adminFakultas->assignRole(User::ROLE_ADMIN_RT);
        $this->actingAs($adminFakultas);

        $this->assertTrue((new DeskPage)->election()->is($this->kampus));
    }

    public function test_only_the_active_election_can_start_and_show_on_the_public_page(): void
    {
        $this->rt->forceFill(['status' => ElectionStatus::Ready])->save();
        $this->kampus->forceFill(['status' => ElectionStatus::Ready])->save();

        $this->get('/')->assertSee('Pemilihan RT 2026')->assertDontSee('Pemilihan BEM');

        try {
            app(ElectionLifecycle::class)->start($this->kampus, $this->superAdmin);
            $this->fail('Pemilihan yang belum aktif tidak boleh dimulai.');
        } catch (VotingException $exception) {
            $this->assertStringContainsString('belum aktif', $exception->getMessage());
        }

        app(ElectionActivator::class)->activate($this->kampus, $this->superAdmin);
        $this->get('/')->assertSee('Pemilihan BEM')->assertDontSee('Pemilihan RT 2026');
    }

    public function test_preparing_one_election_is_not_frozen_while_another_runs(): void
    {
        $this->rt->forceFill(['status' => ElectionStatus::Berlangsung])->save();
        $teknik = Unit::query()->ofElection($this->kampus)->sole();

        $voter = app(VoterRegistry::class)->create(['name' => 'Mahasiswa Baru'], $teknik->id, $this->superAdmin);

        $this->assertSame($teknik->id, $voter->unit_id);
    }

    public function test_groups_columns_voters_and_accounts_can_be_copied_from_another_election(): void
    {
        $rt03 = Unit::query()->ofElection($this->rt)->where('code', '03')->firstOrFail();
        $adminRt = User::factory()->create();
        $adminRt->forceFill(['unit_id' => $rt03->id])->save();
        $adminRt->assignRole(User::ROLE_ADMIN_RT);
        $this->rt->voterFields()->forceCreate(['key' => 'angkatan', 'label' => 'Angkatan', 'type' => 'number', 'sort' => 9]);
        $this->rt->voterFields()->where('key', 'nik')->update(['is_required' => true]);

        $this->get(route('workspace.election', $this->kampus->public_id));
        $copy = fn () => Livewire::test(ManageUnits::class)
            ->callAction('copyFromElection', ['source' => $this->rt->id, 'with_voters' => true, 'move_accounts' => true])
            ->assertNotified('Disalin dari "Pemilihan RT 2026".');

        $copy();

        $kampusUnits = Unit::query()->ofElection($this->kampus);
        // Kode 01 sudah ada (Fakultas Teknik) dipakai; 02–09 dibuat.
        $this->assertSame(9, $kampusUnits->count());
        $this->assertSame('Fakultas Teknik', Unit::query()->ofElection($this->kampus)->where('code', '01')->value('name'));
        $kampusRt03 = Unit::query()->ofElection($this->kampus)->where('code', '03')->sole();
        $this->assertSame(1, Voter::query()->where('unit_id', $kampusRt03->id)->where('name', 'Warga RT Tiga')->count());
        $this->assertSame(1, Voter::query()->where('unit_id', $rt03->id)->count(), 'Data pemilihan sumber tetap ada.');
        $this->assertSame($kampusRt03->id, $adminRt->fresh()->unit_id);
        $this->assertTrue(VoterField::query()->where('election_id', $this->kampus->id)->where('key', 'angkatan')->exists());
        $this->assertTrue(VoterField::query()->where('election_id', $this->kampus->id)->where('key', 'nik')->value('is_required'));

        // Menyalin lagi tidak membuat pemilih dobel.
        $copy();
        $this->assertSame(1, Voter::query()->where('unit_id', $kampusRt03->id)->count());
    }

    public function test_checklist_and_summary_count_only_the_election_own_voters(): void
    {
        $empty = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan Kosong']);

        $voterStep = collect(ElectionChecklist::steps($empty))->firstWhere('title', 'Data pemilih');
        $this->assertFalse($voterStep['done']);
        $this->assertStringStartsWith('Belum ada', $voterStep['detail']);

        $kampusStep = collect(ElectionChecklist::steps($this->kampus))->firstWhere('title', 'Data pemilih');
        $this->assertStringStartsWith('1 pemilih aktif', $kampusStep['detail']);

        $summary = collect((new HomeGuide)->preparationSummary($empty))->firstWhere('label', 'Pemilih terdaftar');
        $this->assertSame(0, $summary['value']);
    }

    public function test_each_election_can_have_its_own_display_name_and_logo(): void
    {
        AppSetting::put([AppSetting::SITE_NAME => 'Pemilihan Warga RW 05']);
        $this->kampus->forceFill(['settings' => ['branding' => [AppSetting::SITE_NAME => 'Pemilihan BEM FKH UB']]])->save();

        app(ElectionActivator::class)->activate($this->rt, $this->superAdmin);
        $this->assertSame('Pemilihan Warga RW 05', AppSetting::get(AppSetting::SITE_NAME));

        app(ElectionActivator::class)->activate($this->kampus, $this->superAdmin);
        $this->assertSame('Pemilihan BEM FKH UB', AppSetting::get(AppSetting::SITE_NAME));
        $this->assertSame('Pemilihan Warga RW 05', AppSetting::global(AppSetting::SITE_NAME));

        // Simpan "Nama & pengaturan" tanpa logo baru: logo pemilihan yang sudah ada tetap.
        $merged = ElectionResource::mergeSettings(
            ['branding' => [AppSetting::SITE_NAME => 'BEM FKH', AppSetting::AREA_NAME => '']],
            ['branding' => [AppSetting::SITE_NAME => 'Lama', AppSetting::LOGO_PATH => 'tampilan/logo-x.webp']],
        );
        $this->assertSame(['logo_path' => 'tampilan/logo-x.webp', 'site_name' => 'BEM FKH'], $merged['branding']);
    }

    public function test_each_election_names_its_groups_itself(): void
    {
        $this->kampus->forceFill(['settings' => ['group_label' => 'Fakultas']])->save();

        $this->get(route('workspace.election', $this->kampus->public_id));
        $this->get('/admin')->assertSee('Daftar Fakultas');
        Livewire::test(ManageUnits::class)->assertSee('Tambah Fakultas');

        $this->get(route('workspace.election', $this->rt->public_id));
        Livewire::test(ManageUnits::class)->assertSee('Tambah RT')->assertDontSee('Tambah Fakultas');
    }

    public function test_running_election_cannot_be_purged(): void
    {
        $this->kampus->forceFill(['status' => ElectionStatus::Berlangsung])->save();

        Livewire::test(HomeGuide::class)
            ->assertActionHidden(TestAction::make('purgeElection')->arguments(['election' => $this->kampus->public_id]));
    }
}
