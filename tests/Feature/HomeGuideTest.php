<?php

namespace Tests\Feature;

use App\Enums\ElectionMode;
use App\Enums\StaffRole;
use App\Filament\Pages\DevicesPage;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\Elections\ElectionResource;
use App\Filament\Resources\Elections\Pages\CreateElection;
use App\Filament\Resources\Voters\VoterResource;
use App\Filament\Support\Workspace;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Ballot;
use App\Models\Candidate;
use App\Models\Election;
use App\Models\ElectionStaff;
use App\Models\Unit;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Voting\ElectionLifecycle;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HomeGuideTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Election $election;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Filament::setCurrentPanel('admin');

        $this->superAdmin = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $this->election = Election::factory()->create(['name' => 'Penjaringan Calon RW']);
        Candidate::factory()->for(Ballot::factory()->for($this->election))->create(['number' => 1]);
        app(ElectionLifecycle::class)->markReady($this->election, $this->superAdmin);
    }

    private function makeUser(string $role, ?StaffRole $staffRole = null, ?Unit $unit = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['must_change_password' => false, 'has_email_authentication' => true, 'unit_id' => $unit?->id])->save();
        $user->assignRole($role);

        if ($staffRole !== null) {
            $staff = new ElectionStaff(['user_id' => $user->id, 'role' => $staffRole]);
            $staff->election()->associate($this->election);
            $staff->save();
        }

        return $user;
    }

    public function test_super_admin_chooses_mode_first(): void
    {
        $this->actingAs($this->superAdmin)->get('/admin')
            ->assertOk()
            ->assertSee('Mau mengurus pemilihan yang mana?')
            ->assertSee('Mode Dadakan')
            ->assertSee('Mode Resmi')
            ->assertSee(route('workspace.switch', 'dadakan'), false)
            ->assertDontSee('Meja Pintu')
            ->assertDontSee('Meja Izin');
    }

    public function test_dadakan_workspace_shows_current_stage_button_and_only_dadakan_menu(): void
    {
        $this->actingAs($this->superAdmin)->get(route('workspace.switch', 'dadakan'))->assertRedirect(url('/admin'));

        // Super Admin memilih pemilihan dulu (kartu), baru masuk ke dashboard pemilihan itu.
        $this->get('/admin')
            ->assertOk()
            ->assertSee('Pemilihan mana yang mau dikerjakan?')
            ->assertSee(route('workspace.election', $this->election->public_id), false)
            ->assertDontSee('Sudah siap. Petugas pintu sudah bisa mendata');

        $this->get(route('workspace.election', $this->election->public_id))->assertRedirect(url('/admin'));

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Ganti pemilihan')
            ->assertSee('Mode Dadakan')
            ->assertSee('Ganti mode')
            ->assertSee('Penjaringan Calon RW')
            ->assertSee('Sudah siap. Petugas pintu sudah bisa mendata')
            ->assertSee('Buka Ruang Kendali (Mulai Pemilihan)')
            ->assertSee('Hadir terdata')
            ->assertSee('Akses cepat')
            ->assertSee('Langkah sekarang')
            ->assertSee(ElectionResource::getUrl('edit', ['record' => $this->election]), false)
            ->assertSee('Panduan langkah Mode Dadakan', false)
            ->assertSee('Meja Pintu')
            ->assertDontSee('Meja Izin')
            ->assertDontSee('Data Pemilih');
    }

    public function test_resmi_workspace_shows_election_list_first_and_menus_after_entering(): void
    {
        $resmi = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan RT Contoh']);

        // Awal: hanya daftar pemilihan, menu pemilihan belum ada.
        $this->actingAs($this->superAdmin)
            ->withSession([Workspace::SESSION_KEY => ElectionMode::Resmi->value])
            ->get('/admin')
            ->assertSee('Mode Resmi')
            ->assertSee('Pemilihan RT Contoh')
            ->assertDontSee(VoterResource::getUrl(), false)
            ->assertDontSee(DevicesPage::getUrl(), false)
            ->assertDontSee('Meja Pintu')
            ->assertDontSee('Penjaringan Calon RW');

        $this->get(route('workspace.election', $resmi->public_id));
        $this->get('/admin')
            ->assertSee(VoterResource::getUrl(), false)
            ->assertSee(DevicesPage::getUrl(), false)
            ->assertDontSee('Meja Pintu');
    }

    public function test_door_staff_goes_straight_to_dadakan_and_cannot_switch_to_resmi(): void
    {
        $door = $this->makeUser(User::ROLE_STAFF, StaffRole::PetugasPintu);

        $this->actingAs($door)->get('/admin')
            ->assertOk()
            ->assertSee('Penjaringan Calon RW')
            ->assertSee('Buka Meja Pintu')
            ->assertSee('Meja Pintu: daftarkan yang hadir')
            ->assertDontSee('Ruang Kendali: buka voting')
            ->assertSee('pemilihan dimulai oleh Super Admin')
            ->assertDontSee('klik Mulai Pemilihan')
            ->assertDontSee('Ganti mode');

        $this->actingAs($door)->get(route('workspace.switch', 'resmi'))->assertForbidden();
    }

    public function test_admin_rt_goes_straight_to_resmi(): void
    {
        $adminRt = $this->makeUser(User::ROLE_ADMIN_RT, unit: Unit::query()->firstOrFail());
        $adminRt->givePermissionTo([User::PERMISSION_MANAGE_VOTERS, User::PERMISSION_DESK]);
        Election::factory()->create(['name' => 'Pemilihan RT dan RW', 'mode' => ElectionMode::Resmi]);

        $this->actingAs($adminRt)->get('/admin')
            ->assertOk()
            ->assertSee('Pemilihan RT dan RW')
            ->assertDontSee('Penjaringan Calon RW')
            ->assertSee('Isi data pemilih per RT')
            ->assertDontSee('Meja Pintu')
            ->assertDontSee('Ganti mode');
    }

    public function test_create_form_uses_current_mode_without_asking(): void
    {
        $this->actingAs($this->superAdmin)->withSession([Workspace::SESSION_KEY => ElectionMode::Resmi->value]);

        Livewire::test(CreateElection::class)
            ->assertFormFieldHidden('mode')
            ->fillForm(['name' => 'Pemilihan RT dan RW 2026'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(ElectionMode::Resmi, Election::query()->where('name', 'Pemilihan RT dan RW 2026')->firstOrFail()->mode);
    }

    public function test_chosen_mode_is_remembered_in_a_cookie(): void
    {
        $this->actingAs($this->superAdmin)->get(route('workspace.switch', 'dadakan'))
            ->assertCookie(Workspace::SESSION_KEY, ElectionMode::Dadakan->value);

        $this->actingAs($this->superAdmin)->get(route('workspace.switch', 'pilih'))
            ->assertCookieExpired(Workspace::SESSION_KEY);
    }

    public function test_dadakan_mode_can_be_hidden_leaving_only_resmi(): void
    {
        $this->actingAs($this->superAdmin);
        $this->assertSame([ElectionMode::Dadakan, ElectionMode::Resmi], Workspace::allowedModes($this->superAdmin));
        $this->view('public.partials.guide')->assertSee('Di lokasi acara, lewat HP');

        Livewire::test(SiteSettings::class)
            ->assertFormSet([AppSetting::DADAKAN_ENABLED => true])
            ->fillForm([AppSetting::DADAKAN_ENABLED => false])
            ->call('save')
            ->assertHasNoFormErrors();

        // Hanya Mode Resmi: tanpa pilihan mode dan tanpa Ganti mode; panduan publik hanya cara di TPS.
        $this->assertSame([ElectionMode::Resmi], Workspace::allowedModes($this->superAdmin));
        $this->assertSame(ElectionMode::Resmi, Workspace::current());
        $this->assertFalse(Workspace::canSwitch());
        $this->view('public.partials.guide')->assertDontSee('Di lokasi acara, lewat HP')->assertSee('Di TPS RT, di bilik suara');

        // Bisa dinyalakan lagi.
        Livewire::test(SiteSettings::class)->fillForm([AppSetting::DADAKAN_ENABLED => true])->call('save');
        $this->assertTrue(AppSetting::dadakanEnabled());
    }

    public function test_display_settings_change_texts_and_are_super_admin_only(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(SiteSettings::class)
            ->fillForm([
                AppSetting::SITE_NAME => 'Pemilihan Warga RW 05',
                AppSetting::AREA_NAME => 'RW 05 Kelurahan Sukamaju',
                AppSetting::PUBLIC_NOTICE => 'Pemilihan Ketua RW tanggal 10 Oktober.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(AuditLog::query()->where('action', 'settings.display_updated')->exists());

        // Nama aplikasi diterapkan saat aplikasi dimulai; tiru dengan menjalankan ulang boot provider.
        (new AppServiceProvider($this->app))->boot();
        $this->get(route('public.index'))
            ->assertOk()
            ->assertSee('Pemilihan Warga RW 05')
            ->assertSee('RW 05 Kelurahan Sukamaju')
            ->assertSee('Pemilihan Ketua RW tanggal 10 Oktober.');

        $committee = $this->makeUser(User::ROLE_STAFF, StaffRole::Panitia);
        $this->actingAs($committee)->get(SiteSettings::getUrl())->assertForbidden();
    }

    public function test_super_admin_uploads_and_removes_logo_used_across_the_app(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->actingAs($this->superAdmin);

        // Tanpa logo: kotak merah bawaan dan ikon tab bawaan.
        $this->get(route('public.index'))->assertOk()->assertSee(asset(AppSetting::DEFAULT_FAVICON), false);

        // Belum ada logo: tombol "Pasang logo", tombol Hapus belum ada.
        Livewire::test(SiteSettings::class)
            ->assertActionVisible('uploadLogo')
            ->assertActionHidden('removeLogo')
            ->callAction('uploadLogo', ['logo' => UploadedFile::fake()->image('logo-rw.png', 800, 400)])
            ->assertHasNoFormErrors()
            ->assertRedirect(SiteSettings::getUrl());

        $first = AppSetting::get(AppSetting::LOGO_PATH);
        $this->assertNotNull($first);
        $this->assertStringEndsWith('.webp', $first);
        Storage::disk('public')->assertExists($first);
        $this->assertTrue(AuditLog::query()->where('action', 'settings.logo_replaced')->exists());

        // Logo dipakai di header portal dan sebagai ikon tab.
        $logoUrl = Storage::disk('public')->url($first);
        $this->get(route('public.index'))
            ->assertSee('masthead__logo--image', false)
            ->assertSee('<link rel="icon" href="'.$logoUrl.'">', false);

        // Logo baru menggantikan yang lama (file lama dihapus). Simpan teks tidak menyentuh logo.
        Livewire::test(SiteSettings::class)
            ->assertSee('Ganti logo')
            ->callAction('uploadLogo', ['logo' => UploadedFile::fake()->image('logo-baru.jpg', 300, 300)]);

        $second = AppSetting::get(AppSetting::LOGO_PATH);
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        Livewire::test(SiteSettings::class)->call('save');
        $this->assertSame($second, AppSetting::get(AppSetting::LOGO_PATH));

        // Hapus logo → kembali ke bawaan.
        Livewire::test(SiteSettings::class)
            ->assertActionVisible('removeLogo')
            ->callAction('removeLogo');

        $this->assertNull(AppSetting::get(AppSetting::LOGO_PATH));
        Storage::disk('public')->assertMissing($second);
        $this->get(route('public.index'))->assertDontSee('masthead__logo--image', false);
    }

    public function test_logo_upload_rejects_files_that_are_not_images(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->actingAs($this->superAdmin);

        Livewire::test(SiteSettings::class)
            ->callAction('uploadLogo', ['logo' => UploadedFile::fake()->create('logo.png.php', 10, 'application/x-php')])
            ->assertHasFormErrors(['logo']);

        $this->assertNull(AppSetting::get(AppSetting::LOGO_PATH));
    }

    public function test_public_portal_links_to_admin_and_lists_running_elections(): void
    {
        // Mode Dadakan tidak tampil di portal kecuali Super Admin menyalakannya.
        $this->get(route('public.index'))
            ->assertOk()
            ->assertSee('Masuk panitia dan pengurus')
            ->assertDontSee('Penjaringan Calon RW');

        $this->election->forceFill(['settings' => ['show_public' => true]])->save();

        $this->get(route('public.index'))
            ->assertOk()
            ->assertSee('Masuk panitia dan pengurus')
            ->assertSee(url('/admin'), false)
            ->assertSee('Penjaringan Calon RW')
            ->assertSee('Segera dimulai');
    }
}
