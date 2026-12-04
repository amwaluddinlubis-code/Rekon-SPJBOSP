<?php

namespace Tests\Feature;

use App\Livewire\SpjPreparationFilter;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\Transaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\SeedsArkasMirror;
use Tests\TestCase;

class SpjPreparationItemsModalTest extends TestCase
{
    use SeedsArkasMirror;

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

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP']);
        FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        FiscalYear::query()->create(['id' => 2, 'year' => 2027, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        session([
            'active_fiscal_year_id' => 1,
            'active_fund_source_id' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('school');
        parent::tearDown();
    }

    public function test_rincian_text_becomes_a_link_that_opens_the_items_modal(): void
    {
        $transaction = $this->transactionWithItems('BPU-101');

        Livewire::test(SpjPreparationFilter::class)
            ->assertSeeHtml('wire:click="openItems('.$transaction->id.')"')
            ->call('openItems', $transaction->id)
            ->assertSet('itemsModal.no_bukti', 'BPU-101')
            ->assertSet('itemsModal.kategori', 'Barang')
            ->assertSet('itemsModal.total', 150000.0)
            ->assertSee('Rincian Barang')
            ->assertSee('Kertas HVS F4')
            ->assertSee('Spidol Whiteboard')
            ->call('closeItems')
            ->assertSet('itemsModal', null);
    }

    public function test_open_items_ignores_a_transaction_outside_the_active_context(): void
    {
        $outside = $this->mirrorTransaction([
            'fiscal_year_id' => 2,
            'fund_source_id' => 1,
            'no_bukti' => 'BPU-202',
            'transaction_date' => '2027-01-11',
            'gross_amount' => 50000,
            'net_amount' => 50000,
            'spj_category' => 'BARANG',
            'source_status' => 'ACTIVE',
        ]);
        $this->mirrorItem($outside, [
            'description' => 'Barang luar konteks',
            'item_description' => 'Barang luar konteks',
            'quantity' => 1,
            'unit' => 'buah',
            'unit_price' => 50000,
            'amount' => 50000,
        ]);

        Livewire::test(SpjPreparationFilter::class)
            ->call('openItems', $outside->id)
            ->assertSet('itemsModal', null)
            ->assertDontSee('Barang luar konteks');
    }

    private function transactionWithItems(string $noBukti): Transaction
    {
        $transaction = $this->mirrorTransaction([
            'fiscal_year_id' => 1,
            'fund_source_id' => 1,
            'no_bukti' => $noBukti,
            'transaction_date' => '2026-01-11',
            'gross_amount' => 150000,
            'net_amount' => 150000,
            'spj_category' => 'BARANG',
            'source_status' => 'ACTIVE',
        ]);

        $this->mirrorItem($transaction, [
            'description' => 'Kertas HVS F4',
            'item_description' => 'Kertas HVS F4',
            'quantity' => 2,
            'unit' => 'rim',
            'unit_price' => 50000,
            'amount' => 100000,
        ]);
        $this->mirrorItem($transaction, [
            'description' => 'Spidol Whiteboard',
            'item_description' => 'Spidol Whiteboard',
            'quantity' => 5,
            'unit' => 'buah',
            'unit_price' => 10000,
            'amount' => 50000,
        ]);

        return $transaction;
    }
}
