<?php

namespace Tests\Feature;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\User;
use App\Services\GlobalFinance\IqosSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IqosApiSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $bu = GlobalBusinessUnit::firstOrCreate(
            ['code' => 'iqos'],
            ['name' => 'IQOS', 'data_source' => 'database', 'is_active' => true]
        );

        GlobalEntity::firstOrCreate(
            ['code' => 'IQOS_RETAIL'],
            ['business_unit_id' => $bu->id, 'name' => 'IQOS Retail Store', 'is_active' => true]
        );
    }

    public function test_it_syncs_all_periods_from_sir_iqos_api_and_logs_sync(): void
    {
        config([
            'services.iqos.url' => 'https://iqos.example.test',
            'services.iqos.token' => 'secret-iqos-token',
        ]);

        Http::fake([
            'https://iqos.example.test/api/global-fa/reports' => Http::response([
                'success' => true,
                'periods_count' => 2,
                'reports' => [
                    [
                        'period' => '2026-08',
                        'is_finalized' => true,
                        'sales_regular' => 63954000,
                        'sales_promo_items' => [
                            ['name' => 'Subsidi Principle (Support HMS) Grosir', 'amount' => 1000000],
                        ],
                        'cogs' => 64406091.11,
                        'operating_expenses' => 29193222.71,
                        'operating_expenses_detail' => [],
                        'program_incomes' => [
                            ['title' => 'Back Margin Consumable', 'name' => 'Back Margin Consumable', 'amount' => 450000],
                        ],
                        'net_profit' => -28789313.82,
                        'bank_bri' => 102570385,
                        'bank_bca' => 0,
                        'kas_cash' => 0,
                        'stock_value' => 38379643.84,
                        'debt_iqos' => 50000000,
                        'debt_payment_iqos' => 0,
                        'total_retained_earnings' => 90950028.84,
                    ],
                    [
                        'period' => '2026-11',
                        'is_finalized' => false,
                        'sales_regular' => 113402000,
                        'sales_promo_items' => [
                            ['name' => 'Subsidi Principle (Support HMS) Grosir', 'amount' => 4200000],
                        ],
                        'cogs' => 115003624.91,
                        'operating_expenses' => 15000,
                        'operating_expenses_detail' => [
                            ['name' => 'Beban Administrasi & Bank (6 Transaksi)', 'category' => 'Administrasi & Bank', 'amount' => 15000],
                        ],
                        'program_incomes' => [
                            ['title' => 'Support Brand Ambassador HMS', 'name' => 'Support Brand Ambassador HMS', 'amount' => 1500000],
                            ['title' => 'Back Margin Consumable', 'name' => 'Back Margin Consumable', 'amount' => 900000],
                        ],
                        'net_profit' => 4983375.09,
                        'bank_bri' => 120000000,
                        'bank_bca' => 5000000,
                        'kas_cash' => 1000000,
                        'stock_value' => 45000000,
                        'debt_iqos' => 40000000,
                        'debt_payment_iqos' => 10000000,
                        'total_retained_earnings' => 121000000,
                    ],
                ],
            ], 200),
        ]);

        $admin = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);

        $resp = $this->actingAs($admin)->post(route('finance.sync.database'), [
            'target' => 'iqos',
        ]);

        $resp->assertRedirect()->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://iqos.example.test/api/global-fa/reports'
                && $request->hasHeader('Authorization', 'Bearer secret-iqos-token');
        });

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'iqos',
            'period' => '2026-11-01',
            'report_type' => 'pnl',
            'account_name' => 'Back Margin Consumable',
            'amount' => 900000.00,
            'status' => 'running',
        ]);

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'iqos',
            'period' => '2026-11-01',
            'report_type' => 'balance_sheet',
            'account_name' => 'Kas di Bank BCA Retail',
            'amount' => 5000000.00,
        ]);

        $this->assertDatabaseHas('global_ingestion_logs', [
            'business_unit_code' => 'iqos',
            'filename' => 'sir_iqos.api (/api/global-fa/reports)',
            'records_count' => 2,
            'status' => 'success',
        ]);
    }

    public function test_it_throws_clear_exception_when_sir_iqos_api_returns_unauthorized(): void
    {
        config([
            'services.iqos.url' => 'https://iqos.example.test',
            'services.iqos.token' => 'wrong-token',
        ]);

        Http::fake([
            'https://iqos.example.test/api/global-fa/reports' => Http::response([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        $records = GlobalFinancialRecord::count();
        $this->assertEquals(0, $records);

        (new IqosSyncService)->sync();
    }
}
