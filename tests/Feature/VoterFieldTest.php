<?php

namespace Tests\Feature;

use App\Enums\ElectionMode;
use App\Enums\VoterFieldType;
use App\Filament\Resources\VoterFields\Pages\ManageVoterFields;
use App\Filament\Resources\VoterFields\VoterFieldResource;
use App\Filament\Resources\Voters\Pages\CreateVoter;
use App\Filament\Resources\Voters\Pages\EditVoter;
use App\Filament\Resources\Voters\Pages\ListVoters;
use App\Models\AuditLog;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voter;
use App\Models\VoterField;
use App\Services\Voters\VoterFieldManager;
use App\Services\Voters\VoterImport;
use App\Services\Voting\VotingException;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VoterFieldTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Unit $rt03;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Filament::setCurrentPanel('admin');

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->forceFill(['must_change_password' => false, 'has_email_authentication' => true])->save();
        $this->superAdmin->assignRole(User::ROLE_SUPER_ADMIN);
        $this->election = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan RT']);
        $this->rt03 = Unit::query()->where('code', '03')->firstOrFail();
    }

    private Election $election;

    private function addField(string $label, VoterFieldType $type = VoterFieldType::Text, array $extra = [], ?Election $election = null): VoterField
    {
        return app(VoterFieldManager::class)->create($election ?? $this->election, ['label' => $label, 'type' => $type, ...$extra], $this->superAdmin);
    }

    public function test_each_election_has_its_own_columns(): void
    {
        $kampus = Election::factory()->create(['mode' => ElectionMode::Resmi, 'name' => 'Pemilihan BEM']);

        // Setiap pemilihan Resmi baru mendapat kolom bawaannya sendiri.
        $this->assertSame(5, $kampus->voterFields()->count());
        $this->addField('NIM', election: $kampus);
        $this->assertSame('nim', $this->addField('NIM')->key);

        $this->assertSame(['address', 'gender', 'birth_date', 'nik', 'phone', 'nim'], $kampus->voterFields()->pluck('key')->all());
        $this->assertSame(6, $this->election->voterFields()->count());
        $this->assertTrue($this->election->is_active);
        $this->assertFalse($kampus->fresh()->is_active);
        $this->assertSame($this->election->id, $this->rt03->fresh()->election_id);
    }

    public function test_super_admin_adds_column_and_it_is_asked_shown_and_searchable(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ManageVoterFields::class)
            ->assertSee('Alamat')
            ->callAction('create', ['label' => 'NIM', 'type' => VoterFieldType::Text->value, 'is_required' => true, 'show_on_desk' => true, 'is_active' => true])
            ->assertHasNoActionErrors();

        $field = VoterField::query()->where('label', 'NIM')->sole();
        $this->assertSame('nim', $field->key);
        $this->assertFalse($field->is_builtin);
        $this->assertTrue(AuditLog::query()->where('action', 'voter_field.created')->exists());

        // Wajib: ditanyakan di form Buat.
        Livewire::test(CreateVoter::class)
            ->fillForm(['name' => 'Rina Mahasiswi', 'unit_id' => $this->rt03->id])
            ->call('create')
            ->assertHasFormErrors(['extra_data.nim' => 'required']);

        Livewire::test(CreateVoter::class)
            ->fillForm(['name' => 'Rina Mahasiswi', 'unit_id' => $this->rt03->id, 'extra_data' => ['nim' => '215150700111001']])
            ->call('create')
            ->assertHasNoFormErrors();

        $rina = Voter::query()->where('name', 'Rina Mahasiswi')->sole();
        $this->assertSame(['nim' => '215150700111001'], $rina->extra_data);
        Voter::factory()->for($this->rt03)->create(['name' => 'Warga Lain']);

        Livewire::test(ListVoters::class)
            ->set('activeTab', '03')
            ->assertSee('215150700111001')
            ->searchTable('2151507')
            ->assertSee('Rina Mahasiswi')
            ->assertDontSee('Warga Lain');
    }

    public function test_same_label_gets_a_unique_key_and_reserved_names_are_avoided(): void
    {
        $this->assertSame('angkatan', $this->addField('Angkatan')->key);
        $this->assertSame('angkatan_2', $this->addField('Angkatan')->key);
        $this->assertSame('program_studi', $this->addField('Program Studi')->key);
        $this->assertSame('alamat_lain', $this->addField('Alamat')->key);
    }

    public function test_import_and_template_follow_the_active_columns(): void
    {
        $this->addField('NIM', extra: ['is_required' => true]);
        $this->addField('Angkatan', VoterFieldType::Select, ['options' => ['2022', '2023']]);
        VoterField::query()->where('key', 'birth_date')->update(['is_active' => false]);

        $import = app(VoterImport::class);
        $this->assertSame(['nama', 'rt', 'alamat', 'jenis_kelamin', 'nik', 'no_hp', 'nim', 'angkatan'], $import->headers());

        // Judul boleh nama tampilan ("Angkatan"); kolom nonaktif (tanggal_lahir) diabaikan.
        $path = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($path, "nama,rt,NIM,Angkatan,tanggal_lahir\nBudi Kampus,03,2201,2023,31-12-1970\nSiti Kampus,03,2202,2030,\nTanpa Nim,03,,2022,\n");
        $rows = $import->preview($path, 'csv', $this->superAdmin);

        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame('NIM: 2201 · Angkatan: 2023', $rows[0]['extra']);
        $this->assertSame(['Angkatan harus salah satu: 2022, 2023'], $rows[1]['errors']);
        $this->assertSame(['NIM wajib diisi'], $rows[2]['errors']);

        $this->assertSame(['imported' => 1, 'skipped' => 2], $import->import($rows, $this->superAdmin, false));
        $budi = Voter::query()->where('name', 'Budi Kampus')->sole();
        $this->assertSame(['nim' => '2201', 'angkatan' => '2023'], $budi->extra_data);
        $this->assertNull($budi->birth_date);

        $this->actingAs($this->superAdmin)->get(route('voters.template'))->assertOk();
    }

    public function test_turned_off_column_is_hidden_but_its_data_is_kept(): void
    {
        $this->actingAs($this->superAdmin);
        $nim = $this->addField('NIM');
        $voter = Voter::factory()->for($this->rt03)->create(['name' => 'Data Lama', 'address' => 'Jl. Kenanga 5']);
        $voter->forceFill(['extra_data' => ['nim' => '9999']])->save();

        VoterField::query()->whereIn('key', ['address', $nim->key])->update(['is_active' => false]);

        Livewire::test(EditVoter::class, ['record' => $voter->public_id])
            ->assertDontSee('Jl. Kenanga 5')
            ->fillForm(['name' => 'Data Lama Benar'])
            ->call('save')
            ->assertHasNoFormErrors();

        $voter->refresh();
        $this->assertSame('Data Lama Benar', $voter->name);
        $this->assertSame('Jl. Kenanga 5', $voter->address);
        $this->assertSame(['nim' => '9999'], $voter->extra_data);
    }

    public function test_deleting_a_column_clears_its_values_and_builtin_columns_cannot_be_deleted(): void
    {
        $this->actingAs($this->superAdmin);
        $nim = $this->addField('NIM');
        $angkatan = $this->addField('Angkatan', VoterFieldType::Number);
        $voter = Voter::factory()->for($this->rt03)->create();
        $voter->forceFill(['extra_data' => ['nim' => '1', 'angkatan' => '2023']])->save();
        $address = VoterField::query()->where('key', 'address')->sole();

        Livewire::test(ManageVoterFields::class)
            ->assertActionHidden(TestAction::make('delete')->table($address))
            ->callAction(TestAction::make('delete')->table($nim))
            ->assertNotified('Kolom dihapus.');

        $this->assertNull(VoterField::query()->find($nim->id));
        $this->assertSame(['angkatan' => '2023'], $voter->refresh()->extra_data);
        $this->assertNotNull($angkatan->fresh());

        $this->expectException(VotingException::class);
        app(VoterFieldManager::class)->delete($address, $this->superAdmin);
    }

    public function test_only_super_admin_manages_columns(): void
    {
        $adminRt = User::factory()->create();
        $adminRt->forceFill(['has_email_authentication' => true, 'unit_id' => $this->rt03->id])->save();
        $adminRt->assignRole(User::ROLE_ADMIN_RT);
        $adminRt->givePermissionTo(User::PERMISSION_MANAGE_VOTERS);

        $this->actingAs($adminRt)->get(VoterFieldResource::getUrl())->assertForbidden();
        $this->actingAs($this->superAdmin)->get(VoterFieldResource::getUrl())->assertOk()->assertSee('Kolom Data Pemilih');
    }
}
