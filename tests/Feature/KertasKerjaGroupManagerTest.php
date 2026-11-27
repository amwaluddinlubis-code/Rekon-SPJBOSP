<?php

namespace Tests\Feature;

use App\Livewire\KertasKerjaGroupManager;
use App\Models\School;
use App\Models\User;
use App\Services\KertasKerjaAccountGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class KertasKerjaGroupManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.school.database', ':memory:');
        config()->set('database.connections.school.journal_mode', null);
        DB::purge('school');

        Artisan::call('migrate', [
            '--database' => 'school',
            '--path' => 'database/migrations/school',
            '--force' => true,
        ]);

        $school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-KK',
            'name' => 'SD NEGERI 316 RANTO PANJANG',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]));
    }

    private function definitions()
    {
        return DB::connection('school')->table('account_hierarchies')->whereNotNull('group_key');
    }

    public function test_mount_seeds_default_definitions(): void
    {
        Livewire::test(KertasKerjaGroupManager::class);

        $this->assertSame(9, $this->definitions()->count());
        $this->assertTrue($this->definitions()->where('account_code', '5.1.02.01#konsumsi')->exists());
    }

    public function test_create_edit_delete_definition(): void
    {
        $component = Livewire::test(KertasKerjaGroupManager::class)
            ->set('parentCode', '5.1.02.02')
            ->set('groupKey', 'transportasi')
            ->set('accountName', 'Belanja Transportasi')
            ->set('matchKeywords', 'transportasi,bensin')
            ->set('matchCodes', '')
            ->set('sortOrder', 6)
            ->set('checkOrder', 6)
            ->call('save')
            ->assertHasNoErrors();

        $row = $this->definitions()->where('account_code', '5.1.02.02#transportasi')->first();
        $this->assertNotNull($row);
        $this->assertSame('Belanja Transportasi', $row->account_name);

        $component->call('edit', (int) $row->id)
            ->assertSet('accountName', 'Belanja Transportasi')
            ->set('accountName', 'Belanja Transportasi Lokal')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Belanja Transportasi Lokal', $this->definitions()->where('id', $row->id)->value('account_name'));

        $component->call('delete', (int) $row->id);
        $this->assertNull($this->definitions()->where('id', $row->id)->first());
    }

    public function test_duplicate_group_key_on_same_parent_is_rejected(): void
    {
        Livewire::test(KertasKerjaGroupManager::class)
            ->set('parentCode', '5.1.02.01')
            ->set('groupKey', 'konsumsi')
            ->set('accountName', 'Duplikat')
            ->call('save')
            ->assertHasErrors('groupKey');
    }

    public function test_seed_missing_does_not_overwrite_user_edits(): void
    {
        Livewire::test(KertasKerjaGroupManager::class);
        $this->definitions()->where('account_code', '5.1.02.01#konsumsi')
            ->update(['account_name' => 'Nama Hasil Edit Pengguna']);

        KertasKerjaAccountGroups::seedMissing();

        $this->assertSame('Nama Hasil Edit Pengguna', $this->definitions()->where('account_code', '5.1.02.01#konsumsi')->value('account_name'));
    }

    public function test_reset_defaults_restores_nine_definitions(): void
    {
        $component = Livewire::test(KertasKerjaGroupManager::class);
        $this->definitions()->where('account_code', '5.1.02.01#konsumsi')->update(['account_name' => 'Berubah']);
        $this->definitions()->where('account_code', '5.1.02.02#sewa')->delete();
        $this->assertSame(8, $this->definitions()->count());

        $component->call('resetDefaults');

        $this->assertSame(9, $this->definitions()->count());
        $this->assertSame('Belanja Konsumsi / Makan Minum', $this->definitions()->where('account_code', '5.1.02.01#konsumsi')->value('account_name'));
    }

    public function test_non_admin_cannot_save(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'OPERATOR']));

        try {
            Livewire::test(KertasKerjaGroupManager::class)
                ->set('groupKey', 'baru')
                ->set('accountName', 'Belanja Baru')
                ->call('save');
        } catch (HttpException) {
            // Livewire dapat meneruskan 403 sebagai pengecualian.
        }

        $this->assertNull($this->definitions()->where('account_code', '5.1.02.01#baru')->first());
    }
}
