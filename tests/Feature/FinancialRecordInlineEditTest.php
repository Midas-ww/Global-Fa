<?php

namespace Tests\Feature;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalFinancialRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialRecordInlineEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $units = [
            ['code' => 'aqua', 'name' => 'AQUA', 'data_source' => 'excel', 'sort_order' => 1],
            ['code' => 'fmcg', 'name' => 'Unilever', 'data_source' => 'excel', 'sort_order' => 2],
            ['code' => 'xtrans', 'name' => 'Xtrans', 'data_source' => 'excel', 'sort_order' => 3],
            ['code' => 'spbu', 'name' => 'SPBU', 'data_source' => 'database', 'sort_order' => 4],
            ['code' => 'iqos', 'name' => 'IQOS', 'data_source' => 'database', 'sort_order' => 5],
            ['code' => 'kandang', 'name' => 'Kandang', 'data_source' => 'excel', 'sort_order' => 6],
            ['code' => 'onbold', 'name' => 'On Bold', 'data_source' => 'database', 'sort_order' => 7],
            ['code' => 'sangria', 'name' => 'Sangria', 'data_source' => 'excel', 'sort_order' => 8],
            ['code' => 'mohala', 'name' => 'Mohala', 'data_source' => 'excel', 'sort_order' => 9],
            ['code' => 'ccod', 'name' => 'CCOD', 'data_source' => 'excel', 'sort_order' => 10],
            ['code' => 'abc', 'name' => 'ABC', 'data_source' => 'excel', 'sort_order' => 11],
            ['code' => 'dkk', 'name' => 'Café DKK', 'data_source' => 'excel', 'sort_order' => 13],
        ];

        foreach ($units as $unit) {
            GlobalBusinessUnit::updateOrCreate(['code' => $unit['code']], $unit);
        }
    }

    public function test_business_units_order_places_aqua_first_and_ccod_abc_dkk_at_end(): void
    {
        $units = GlobalBusinessUnit::orderBy('sort_order')->pluck('code')->toArray();

        $this->assertEquals('aqua', $units[0], 'AQUA must be in 1st position');
        $this->assertEquals('fmcg', $units[1], 'Unilever (fmcg) must be in 2nd position');

        $total = count($units);
        $this->assertEquals('ccod', $units[$total - 3], 'CCOD must be placed before ABC');
        $this->assertEquals('abc', $units[$total - 2], 'ABC must be placed before DKK');
        $this->assertEquals('dkk', $units[$total - 1], 'DKK must be in last position');
    }

    public function test_authorized_user_can_edit_imported_excel_record(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'admin@mekarjaya.com'],
            ['name' => 'Admin Holding', 'password' => bcrypt('password')]
        );

        $record = GlobalFinancialRecord::create([
            'business_unit_code' => 'fmcg',
            'entity_code' => 'BMG',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'category' => 'operating_expense',
            'account_code' => '6000-02-031',
            'account_name' => 'Biaya telepon, data seluler & internet',
            'amount' => 7536746,
            'source_type' => 'excel_upload',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->postJson(route('finance.records.save'), [
            'id' => $record->id,
            'period' => '2026-10-01',
            'business_unit_code' => 'fmcg',
            'report_type' => 'pnl',
            'category' => 'operating_expense',
            'account_code' => '6000-02-031',
            'account_name' => 'Biaya telepon, data seluler & internet (Revisi)',
            'amount' => 8000000,
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $record->refresh();
        $this->assertEquals(8000000, (float) $record->amount);
        $this->assertEquals('Biaya telepon, data seluler & internet (Revisi)', $record->account_name);
    }

    public function test_authorized_user_can_delete_imported_excel_record(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'admin@mekarjaya.com'],
            ['name' => 'Admin Holding', 'password' => bcrypt('password')]
        );

        $record = GlobalFinancialRecord::create([
            'business_unit_code' => 'fmcg',
            'entity_code' => 'BMG',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'category' => 'operating_expense',
            'account_code' => '6000-02-035',
            'account_name' => 'Biaya Klaim Dummy',
            'amount' => 500000,
            'source_type' => 'excel_upload',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->deleteJson(route('finance.records.delete', ['id' => $record->id]));

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $this->assertDatabaseMissing('global_financial_records', [
            'id' => $record->id,
        ]);
    }
}
