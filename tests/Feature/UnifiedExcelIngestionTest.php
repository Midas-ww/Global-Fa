<?php

namespace Tests\Feature;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\User;
use App\Services\GlobalFinance\ExcelIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class UnifiedExcelIngestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Seed basic units
        GlobalBusinessUnit::firstOrCreate(['code' => 'fmcg'], ['name' => 'Unilever', 'data_source' => 'excel', 'is_active' => true]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'aqua'], ['name' => 'AQUA', 'data_source' => 'excel', 'is_active' => true]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'xtrans'], ['name' => 'Xtrans', 'data_source' => 'excel', 'is_active' => true]);
    }

    public function test_it_detects_multi_unit_excel_file(): void
    {
        $filePath = 'D:/excel global fa/PL & BS Oct 26 MJP,MJX,dan MJS.xlsx';
        if (! file_exists($filePath)) {
            $this->markTestSkipped("Test file not found at {$filePath}");
        }

        $service = new ExcelIngestionService;
        $detected = $service->detectFileType($filePath);

        $this->assertEquals('unified_multi_unit', $detected['type']);
        $this->assertStringContainsString('Unilever (MJP)', $detected['label']);
        $this->assertStringContainsString('AQUA (MJS)', $detected['label']);
        $this->assertStringContainsString('Xtrans (MJX)', $detected['label']);
    }

    public function test_it_ingests_multi_unit_file_through_unified_service(): void
    {
        $filePath = 'D:/excel global fa/PL & BS Oct 26 MJP,MJX,dan MJS.xlsx';
        if (! file_exists($filePath)) {
            $this->markTestSkipped("Test file not found at {$filePath}");
        }

        $service = new ExcelIngestionService;
        $result = $service->ingestUnifiedFile($filePath, 'PL & BS Oct 26 MJP,MJX,dan MJS.xlsx', true);

        $this->assertTrue($result['success']);
        $this->assertGreaterThan(500, $result['records_inserted']);
        $this->assertArrayHasKey('fmcg', $result['units_processed']);
        $this->assertArrayHasKey('aqua', $result['units_processed']);
        $this->assertArrayHasKey('xtrans', $result['units_processed']);

        // Verify records in database for October 2026
        $fmcgCount = GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('period', '2026-10-01')->count();
        $aquaCount = GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('period', '2026-10-01')->count();
        $xtransCount = GlobalFinancialRecord::where('business_unit_code', 'xtrans')->where('period', '2026-10-01')->count();

        $this->assertGreaterThan(0, $fmcgCount);
        $this->assertGreaterThan(0, $aquaCount);
        $this->assertGreaterThan(0, $xtransCount);

        // Verify Balance Sheets exist
        $this->assertTrue(GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->exists());
        $this->assertTrue(GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->exists());
        $this->assertTrue(GlobalFinancialRecord::where('business_unit_code', 'xtrans')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->exists());

        // Verify Xtrans October 2026 P&L does not double-count subtotal/parent rows and matches leaf sum (-193,376,202.27)
        $this->assertDatabaseMissing('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'account_code' => '5000',
        ]);
        $this->assertDatabaseMissing('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'account_code' => '6000',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'account_code' => '6000-02-038',
            'account_name' => 'Biaya LAKA',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'account_code' => '9000-001',
            'account_name' => 'Pendapatan Atas Bunga Bank',
        ]);

        $xtransTotals = GlobalFinancialRecord::where('business_unit_code', 'xtrans')
            ->where('period', '2026-10-01')
            ->where('report_type', 'pnl')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $netProfit = (float) ($xtransTotals['revenue'] ?? 0)
            - (float) ($xtransTotals['cogs'] ?? 0)
            - (float) ($xtransTotals['opex'] ?? 0)
            + (float) ($xtransTotals['other_income'] ?? 0)
            - (float) ($xtransTotals['other_expense'] ?? 0);

        $this->assertEqualsWithDelta(-193376202.27, $netProfit, 1.0);

        // Verify AQUA October 2026 P&L excludes 'a Head Office Cost adjustment' (-375.23M) so OPEX & Net Profit match Excel (AF116)
        $aquaTotals = GlobalFinancialRecord::where('business_unit_code', 'aqua')
            ->where('period', '2026-10-01')
            ->where('report_type', 'pnl')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $aquaNetProfit = (float) ($aquaTotals['revenue'] ?? 0)
            - (float) ($aquaTotals['cogs'] ?? 0)
            - (float) ($aquaTotals['opex'] ?? 0)
            + (float) ($aquaTotals['other_income'] ?? 0)
            - (float) ($aquaTotals['other_expense'] ?? 0);

        $this->assertEqualsWithDelta(8236196161.93, (float) ($aquaTotals['opex'] ?? 0), 0.05);
        $this->assertEqualsWithDelta(2431733305.89, $aquaNetProfit, 0.05);
    }

    public function test_it_allows_upload_via_controller_endpoint(): void
    {
        $filePath = 'D:/excel global fa/PL & BS Oct 26 MJP,MJX,dan MJS.xlsx';
        if (! file_exists($filePath)) {
            $this->markTestSkipped("Test file not found at {$filePath}");
        }

        $user = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);

        $uploadedFile = new UploadedFile(
            $filePath,
            'PL & BS Oct 26 MJP,MJX,dan MJS.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->actingAs($user)->post(route('finance.sync.excel'), [
            'type' => 'auto',
            'file' => $uploadedFile,
            'overwrite' => '1',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();
        $response->assertSessionHas('success');
    }

    public function test_it_ingests_ho_cost_prorate_without_account_code_in_mjsm_ccod_and_department_files(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheetCcod = $spreadsheet->getActiveSheet();
        $sheetCcod->setTitle('PL Depo Sept 26 CCOD');
        $sheetCcod->setCellValue('I6', 'CCOD PTI');
        $sheetCcod->setCellValue('A41', '6000-01-01-001');
        $sheetCcod->setCellValue('E41', 'Biaya Gaji + Tunjangan Tetap');
        $sheetCcod->setCellValue('I41', 68809400);
        // Baris HO Cost Prorate memiliki kolom A kosong dan nama akun di kolom E
        $sheetCcod->setCellValue('E84', 'HO Cost Prorate');
        $sheetCcod->setCellValue('I84', 29981402.76);

        $tempPath = tempnam(sys_get_temp_dir(), 'test_mjsm_ho_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $service = new ExcelIngestionService;
        $service->ingestMjsmCcodFile($tempPath, 'PL & BS MJSM+CCOD Jan-Sept 26.xlsx');

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_PATI',
            'period' => '2026-09-01',
            'category' => 'opex',
            'account_name' => 'HO Cost Prorate',
            'amount' => 29981402.76,
        ]);

        // Juga pastikan format department standalone tetap membaca HO Cost Prorate
        $deptRows = [
            1 => [],
            2 => [],
            3 => ['A' => 'From 01 Sep 2026 to 30 Sep 2026'],
            4 => [],
            5 => ['A' => 'GL Account No.', 'B' => 'Descriptions', 'C' => 'CCOD PATI'],
            6 => ['A' => '', 'B' => 'HO Cost Prorate', 'C' => 29981402.76],
        ];
        $service->ingestFmcgDepartmentFile($deptRows, 'ccod_dept.xlsx');

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_PATI',
            'period' => '2026-09-01',
            'category' => 'opex',
            'account_name' => 'HO Cost Prorate',
            'amount' => 29981402.76,
        ]);

        if (file_exists($tempPath)) {
            @unlink($tempPath);
        }
    }

    public function test_aqua_summary_ingestion_only_replaces_matching_periods(): void
    {
        // Data AQUA Oktober 2026 yang sudah ada sebelumnya
        GlobalFinancialRecord::insert([
            [
                'business_unit_code' => 'aqua',
                'entity_code' => 'MJS',
                'period' => '2026-10-01',
                'report_type' => 'pnl',
                'category' => 'revenue',
                'account_code' => '4000-01-001',
                'account_name' => 'Penjualan Oktober',
                'amount' => 100000000,
                'source_type' => 'excel_upload',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'business_unit_code' => 'aqua',
                'entity_code' => 'MJS',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => 'asset',
                'account_code' => 'A.1',
                'account_name' => 'Kas Oktober',
                'amount' => 50000000,
                'source_type' => 'excel_upload',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Buat file ringkas AQUA hanya untuk September 2026 (2026-09-01)
        $spreadsheet = new Spreadsheet;
        $plSheet = $spreadsheet->getActiveSheet();
        $plSheet->setTitle('PL');
        $plSheet->setCellValue('A5', 'Account No');
        $plSheet->setCellValue('B5', 'Account Name');
        $plSheet->setCellValue('C5', '2026-09-01');
        $plSheet->setCellValue('A6', '4000-01-001');
        $plSheet->setCellValue('B6', 'Penjualan September');
        $plSheet->setCellValue('C6', 80000000);

        $bsSheet = $spreadsheet->createSheet();
        $bsSheet->setTitle('BS');
        $bsSheet->setCellValue('C6', 'A.1');
        $bsSheet->setCellValue('D6', 'Kas September');
        $bsSheet->setCellValue('G6', 25000000);

        $tempPath = tempnam(sys_get_temp_dir(), 'test_aqua_sept_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $service = new ExcelIngestionService;
        $service->ingestAquaFile($tempPath, 'MJS SEPT 26.xlsx');

        // September ter-insert, Oktober tetap utuh
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'aqua',
            'entity_code' => 'MJS',
            'period' => '2026-09-01',
            'report_type' => 'pnl',
            'amount' => 80000000,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'aqua',
            'entity_code' => 'MJS',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'account_name' => 'Penjualan Oktober',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'aqua',
            'entity_code' => 'MJS',
            'period' => '2026-10-01',
            'report_type' => 'balance_sheet',
            'account_name' => 'Kas Oktober',
        ]);

        if (file_exists($tempPath)) {
            @unlink($tempPath);
        }
    }

    public function test_mjx_monthly_ingestion_sums_fleet_columns_skips_subtotals_and_reads_col_f(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('PL Detail November 26 MJX');

        $sheet->setCellValue('D3', '1 November 2026 s/d 30 November 2026');
        $sheet->setCellValue('A5', 'GL Account No.');
        $sheet->setCellValue('C5', 'Description');
        $sheet->setCellValue('H5', 'HO');
        $sheet->setCellValue('I5', 'TRUCK-1');
        $sheet->setCellValue('J5', 'TRUCK-2');
        $sheet->setCellValue('K5', 'x');

        // Parent / subtotal rows that must be skipped
        $sheet->setCellValue('A7', '4000');
        $sheet->setCellValue('C7', 'Pendapatan');
        $sheet->setCellValue('H7', 1000);
        $sheet->setCellValue('K7', 'x');
        $sheet->setCellValue('FM7', 1000);

        // Leaf revenue
        $sheet->setCellValue('A8', '4000-01');
        $sheet->setCellValue('D8', 'Pendapatan Ekspedisi');
        $sheet->setCellValue('H8', 100);
        $sheet->setCellValue('I8', 500);
        $sheet->setCellValue('J8', 400);
        $sheet->setCellValue('K8', 'x');
        $sheet->setCellValue('FM8', 600); // Simulasi FM ketinggalan truk terakhir

        // Parent COGS
        $sheet->setCellValue('A10', '5000');
        $sheet->setCellValue('C10', 'HPP');
        $sheet->setCellValue('H10', 300);

        // Leaf COGS
        $sheet->setCellValue('A11', '5000-018');
        $sheet->setCellValue('E11', 'Biaya Bahan Bakar');
        $sheet->setCellValue('I11', 200);
        $sheet->setCellValue('J11', 100);

        // Parent Opex & sub-parent
        $sheet->setCellValue('A13', '6000');
        $sheet->setCellValue('C13', 'BIAYA Operasional');
        $sheet->setCellValue('H13', 250);

        $sheet->setCellValue('A14', '6000-02');
        $sheet->setCellValue('E14', 'Biaya Operasional & Administrasi');
        $sheet->setCellValue('H14', 250);

        // Leaf Opex dengan nama di kolom F & FM bernilai 0
        $sheet->setCellValue('A15', '6000-02-038');
        $sheet->setCellValue('F15', 'Biaya LAKA');
        $sheet->setCellValue('H15', 250);
        $sheet->setCellValue('FM15', 0);

        // Leaf Other Income & Other Expense di kolom F
        $sheet->setCellValue('A17', '9000-001');
        $sheet->setCellValue('F17', 'Pendapatan Atas Bunga Bank');
        $sheet->setCellValue('H17', 50);
        $sheet->setCellValue('FM17', 0);

        $sheet->setCellValue('A18', '8000-002');
        $sheet->setCellValue('F18', 'Biaya Administrasi Bank');
        $sheet->setCellValue('H18', 20);
        $sheet->setCellValue('FM18', 0);

        $service = new ExcelIngestionService;
        $service->ingestMjxMonthlySheets($spreadsheet, 'PL & BS Nov 26 MJX.xlsx', true);

        // Re-import periode yang sama harus menimpa bersih tanpa duplikasi
        $service->ingestMjxMonthlySheets($spreadsheet, 'PL & BS Nov 26 MJX.xlsx', true);

        $this->assertEquals(5, GlobalFinancialRecord::where('business_unit_code', 'xtrans')->where('period', '2026-11-01')->where('report_type', 'pnl')->count());

        $this->assertDatabaseMissing('global_financial_records', ['business_unit_code' => 'xtrans', 'period' => '2026-11-01', 'account_code' => '4000']);
        $this->assertDatabaseMissing('global_financial_records', ['business_unit_code' => 'xtrans', 'period' => '2026-11-01', 'account_code' => '5000']);
        $this->assertDatabaseMissing('global_financial_records', ['business_unit_code' => 'xtrans', 'period' => '2026-11-01', 'account_code' => '6000']);
        $this->assertDatabaseMissing('global_financial_records', ['business_unit_code' => 'xtrans', 'period' => '2026-11-01', 'account_code' => '6000-02']);

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-11-01',
            'account_code' => '4000-01',
            'account_name' => 'Pendapatan Ekspedisi',
            'amount' => 1000,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-11-01',
            'account_code' => '6000-02-038',
            'account_name' => 'Biaya LAKA',
            'amount' => 250,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-11-01',
            'account_code' => '9000-001',
            'category' => 'other_income',
            'account_name' => 'Pendapatan Atas Bunga Bank',
            'amount' => 50,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'period' => '2026-11-01',
            'account_code' => '8000-002',
            'category' => 'other_expense',
            'account_name' => 'Biaya Administrasi Bank',
            'amount' => 20,
        ]);
    }

    public function test_it_parses_and_reimports_mohala_and_sangria_pnl_and_neraca_idempotently(): void
    {
        $service = new ExcelIngestionService;

        // 1. Uji format sintetis Mohala PNL (termasuk Omset to Sangria negatif & Biaya THR negatif)
        $mohalaPnl = new Spreadsheet;
        $shM = $mohalaPnl->getActiveSheet();
        $shM->setTitle('PNL');
        $shM->setCellValue('A2', 'PNL');
        $shM->setCellValue('A3', 'MOHALA BAKERY');
        $shM->setCellValue('A4', 'JANUARI 2026');
        $shM->setCellValue('A7', 'Omset');
        $shM->setCellValue('E7', 1000000);
        $shM->setCellValue('A8', 'Omset to Sangria');
        $shM->setCellValue('E8', 250000);
        $shM->setCellValue('A9', 'Omset Lain-lain');
        $shM->setCellValue('E9', 50000);
        $shM->setCellValue('A18', 'HPP');
        $shM->setCellValue('F18', 300000);
        $shM->setCellValue('A21', 'BIAYA');
        $shM->setCellValue('A22', 'Biaya Gaji');
        $shM->setCellValue('E22', 120000);
        $shM->setCellValue('A23', 'Biaya THR 2026');
        $shM->setCellValue('E23', -20000);
        $shM->setCellValue('A24', 'TOTAL BIAYA');
        $shM->setCellValue('A25', 'Biaya Packing dan Perlengkapan Resto');
        $shM->setCellValue('E25', -5000);
        $shM->setCellValue('A27', 'Laba Bersih');
        $shM->setCellValue('F27', 405000);
        $shM->setCellValue('A35', 'Pendapatan Lain-lain:');
        $shM->setCellValue('E35', 999999); // Detail di bawah Laba Bersih harus diabaikan

        $tmpMohalaPnl = tempnam(sys_get_temp_dir(), 'mohala_pnl_').'.xlsx';
        (new Xlsx($mohalaPnl))->save($tmpMohalaPnl);

        $detectedMohalaPnl = $service->detectFileType($tmpMohalaPnl);
        $this->assertEquals('mohala_pnl', $detectedMohalaPnl['type']);

        $resM = $service->ingestSangriaMohalaPnlFile($tmpMohalaPnl, 'mohala', 'test_mohala_pnl.xlsx');
        $service->ingestSangriaMohalaPnlFile($tmpMohalaPnl, 'mohala', 'test_mohala_pnl.xlsx');

        $revM = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-01-01')->where('category', 'revenue')->sum('amount');
        $cogsM = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-01-01')->where('category', 'cogs')->sum('amount');
        $opexM = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-01-01')->where('category', 'opex')->sum('amount');
        $oiM = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-01-01')->where('category', 'other_income')->sum('amount');

        $this->assertEquals(['2026-01-01'], $resM['periods']);
        $this->assertEquals(800000.0, $revM);
        $this->assertEquals(300000.0, $cogsM);
        $this->assertEquals(95000.0, $opexM);
        $this->assertEquals(0.0, $oiM);
        $this->assertEquals(405000.0, ($revM - $cogsM - $opexM + $oiM));
        $this->assertEquals(7, GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('report_type', 'pnl')->count());

        @unlink($tmpMohalaPnl);

        // 2. Uji format sintetis Sangria Neraca multi-sheet
        $sangriaBs = new Spreadsheet;
        $shS1 = $sangriaBs->getActiveSheet();
        $shS1->setTitle('OKT 26');
        $shS1->setCellValue('B1', 'NERACA');
        $shS1->setCellValue('B2', 'SANGRIA RESTO');
        $shS1->setCellValue('B3', 'OKTOBER 2026');
        $shS1->setCellValue('B5', 'Kas');
        $shS1->setCellValue('D5', 1500000);
        $shS1->setCellValue('B6', 'TOTAL AKTIVA');
        $shS1->setCellValue('D6', 1500000);
        $shS1->setCellValue('F5', 'Hutang Supplier');
        $shS1->setCellValue('H5', 500000);
        $shS1->setCellValue('F6', 'Modal');
        $shS1->setCellValue('H6', 800000);
        $shS1->setCellValue('F7', 'Laba 2026');
        $shS1->setCellValue('H7', 200000);
        $shS1->setCellValue('F8', 'TOTAL PASIVA');
        $shS1->setCellValue('H8', 1500000);

        $tmpSangriaBs = tempnam(sys_get_temp_dir(), 'sangria_bs_').'.xlsx';
        (new Xlsx($sangriaBs))->save($tmpSangriaBs);

        $detectedSangriaBs = $service->detectFileType($tmpSangriaBs);
        $this->assertEquals('sangria_bs', $detectedSangriaBs['type']);

        $resS = $service->ingestUnifiedFile($tmpSangriaBs, 'test_sangria_neraca.xlsx', true);
        $this->assertEquals(['2026-10-01'], $resS['periods']);
        $this->assertEquals(1500000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('report_type', 'balance_sheet')->where('category', 'asset')->sum('amount'));
        $this->assertEquals(500000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('report_type', 'balance_sheet')->where('category', 'liability')->sum('amount'));
        $this->assertEquals(1000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('report_type', 'balance_sheet')->where('category', 'equity')->sum('amount'));

        @unlink($tmpSangriaBs);
    }

    public function test_it_ingests_real_mohala_and_sangria_pnl_workbooks_with_zero_discrepancy(): void
    {
        $mohalaPath = 'D:/Excel Global Fa/2026 10 PNL MOHALA BAKERY.xlsx';
        $sangriaPath = 'D:/Excel Global Fa/2026 10 PNL SANGRIA RESTO.xlsx';

        if (! file_exists($mohalaPath) || ! file_exists($sangriaPath)) {
            $this->markTestSkipped('Real Mohala/Sangria PNL workbooks not found.');
        }

        $service = new ExcelIngestionService;

        $this->assertEquals('mohala_pnl', $service->detectFileType($mohalaPath)['type']);
        $this->assertEquals('sangria_pnl', $service->detectFileType($sangriaPath)['type']);

        $resM = $service->ingestSangriaMohalaPnlFile($mohalaPath, 'mohala');
        $resS = $service->ingestSangriaMohalaPnlFile($sangriaPath, 'sangria');

        $this->assertCount(10, $resM['periods']);
        $this->assertCount(10, $resS['periods']);

        $octMohalaRev = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-10-01')->where('category', 'revenue')->sum('amount');
        $octMohalaCogs = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-10-01')->where('category', 'cogs')->sum('amount');
        $octMohalaOpex = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-10-01')->where('category', 'opex')->sum('amount');
        $octMohalaOi = (float) GlobalFinancialRecord::where('business_unit_code', 'mohala')->where('period', '2026-10-01')->where('category', 'other_income')->sum('amount');

        $this->assertEqualsWithDelta(31556095.00, $octMohalaRev, 0.01);
        $this->assertEqualsWithDelta(9991488.00, $octMohalaCogs, 0.01);
        $this->assertEqualsWithDelta(22377108.75, $octMohalaOpex, 0.01);
        $this->assertEqualsWithDelta(0.00, $octMohalaOi, 0.01);
        $this->assertEqualsWithDelta(-812501.75, ($octMohalaRev - $octMohalaCogs - $octMohalaOpex + $octMohalaOi), 0.01);

        $octSangriaRev = (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('period', '2026-10-01')->where('category', 'revenue')->sum('amount');
        $octSangriaCogs = (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('period', '2026-10-01')->where('category', 'cogs')->sum('amount');
        $octSangriaOpex = (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('period', '2026-10-01')->where('category', 'opex')->sum('amount');
        $octSangriaOi = (float) GlobalFinancialRecord::where('business_unit_code', 'sangria')->where('period', '2026-10-01')->where('category', 'other_income')->sum('amount');

        $this->assertEqualsWithDelta(112359500.00, $octSangriaRev, 0.01);
        $this->assertEqualsWithDelta(51035060.00, $octSangriaCogs, 0.01);
        $this->assertEqualsWithDelta(107843701.55, $octSangriaOpex, 0.01);
        $this->assertEqualsWithDelta(2186074.00, $octSangriaOi, 0.01);
        $this->assertEqualsWithDelta(-44333187.55, ($octSangriaRev - $octSangriaCogs - $octSangriaOpex + $octSangriaOi), 0.01);
    }

    public function test_it_shows_mohala_sangria_satu_pintu_and_processes_preview_and_upload(): void
    {
        $admin = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'mohala'], ['name' => 'Mohala', 'data_source' => 'excel', 'is_active' => true]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'sangria'], ['name' => 'Sangria', 'data_source' => 'excel', 'is_active' => true]);

        $syncResp = $this->actingAs($admin)->get(route('finance.sync'));
        $syncResp->assertOk();
        $syncResp->assertSee('Satu Pintu — Ferdinand Winoto');
        $syncResp->assertSee('Satu Pintu — Viona Delian (Mohala Bakery x Sangria Resto)');
        $syncResp->assertSee('Satu Pintu — Fransiska Lia (Kandang PT MJKB)');

        $spreadsheet = new Spreadsheet;
        $sh = $spreadsheet->getActiveSheet();
        $sh->setTitle('PNL');
        $sh->setCellValue('A2', 'PNL');
        $sh->setCellValue('A3', 'MOHALA BAKERY');
        $sh->setCellValue('A4', 'OKTOBER 2026');
        $sh->setCellValue('A7', 'Omset');
        $sh->setCellValue('E7', 500000);
        $sh->setCellValue('A18', 'HPP');
        $sh->setCellValue('F18', 200000);
        $sh->setCellValue('A27', 'Laba Bersih');
        $sh->setCellValue('F27', 300000);

        $tmpFile = tempnam(sys_get_temp_dir(), 'ms_pintu_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpFile);

        // File Mohala harus cocok di kotak Satu Pintu Viona, dan ditolak di kotak Satu Pintu Ferdinand
        $previewFerdinandMismatch = $this->actingAs($admin)->postJson(route('finance.sync.preview'), [
            'file' => new UploadedFile($tmpFile, '2026 10 PNL MOHALA BAKERY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'ferdinand_satu_pintu',
        ]);
        $previewFerdinandMismatch->assertOk();
        $previewFerdinandMismatch->assertJson([
            'is_type_match' => false,
            'detected_type' => 'mohala_pnl',
        ]);

        $previewResp = $this->actingAs($admin)->postJson(route('finance.sync.preview'), [
            'file' => new UploadedFile($tmpFile, '2026 10 PNL MOHALA BAKERY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'mohala_sangria',
        ]);
        $previewResp->assertOk();
        $previewResp->assertJson([
            'is_type_match' => true,
            'detected_type' => 'mohala_pnl',
        ]);

        $uploadResp = $this->actingAs($admin)->post(route('finance.sync.excel'), [
            'file' => new UploadedFile($tmpFile, '2026 10 PNL MOHALA BAKERY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'mohala_sangria',
        ]);
        $uploadResp->assertRedirect();
        $uploadResp->assertSessionHas('success');

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'mohala',
            'period' => '2026-10-01',
            'account_code' => '4001',
            'amount' => 500000,
        ]);

        @unlink($tmpFile);

        // Uji juga upload lewat Satu Pintu Ferdinand & Viona untuk berkas real jika tersedia
        $ferdinandFile = 'D:/Excel Global Fa/PL & BS Oct 26 MJP,MJX,dan MJS.xlsx';
        if (file_exists($ferdinandFile)) {
            $respFerdinand = $this->actingAs($admin)->post(route('finance.sync.excel'), [
                'file' => new UploadedFile($ferdinandFile, 'PL & BS Oct 26 MJP,MJX,dan MJS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'type' => 'ferdinand_satu_pintu',
                'overwrite' => '1',
            ]);
            $respFerdinand->assertRedirect();
            $respFerdinand->assertSessionHas('success');
        }

        $sangriaPnlFile = 'D:/Excel Global Fa/2026 10 PNL SANGRIA RESTO.xlsx';
        if (file_exists($sangriaPnlFile)) {
            $respViona = $this->actingAs($admin)->post(route('finance.sync.excel'), [
                'file' => new UploadedFile($sangriaPnlFile, '2026 10 PNL SANGRIA RESTO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                'type' => 'mohala_sangria',
                'overwrite' => '1',
            ]);
            $respViona->assertRedirect();
            $respViona->assertSessionHas('success');
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'sangria',
                'period' => '2026-10-01',
                'report_type' => 'pnl',
                'account_code' => '4001',
            ]);
        }
    }

    public function test_it_detects_previews_and_ingests_dkk_pnl_and_balance_sheet_via_controller(): void
    {
        $admin = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'dkk'], ['name' => 'Café DKK', 'data_source' => 'excel', 'is_active' => true]);

        $syncResp = $this->actingAs($admin)->get(route('finance.sync'));
        $syncResp->assertOk();
        $syncResp->assertSee('Café DKK - PT Mekar Jetayu Auto Boga');

        // 1. Buat workbook PNL Café DKK sintetis (2 sheet bulanan)
        $pnlSpreadsheet = new Spreadsheet;
        $shJan = $pnlSpreadsheet->getActiveSheet();
        $shJan->setTitle('JANUARI26');
        $shJan->setCellValue('A1', 'PNL');
        $shJan->setCellValue('A2', 'CAFÉ DKK');
        $shJan->setCellValue('A3', 46023); // 2026-01-01
        $shJan->setCellValue('B5', 'KITCHEN');
        $shJan->setCellValue('C5', 'BAR');
        $shJan->setCellValue('D5', 'GELATO');
        $shJan->setCellValue('E5', 'TOTAL');
        $shJan->setCellValue('A6', 'Omset');
        $shJan->setCellValue('B6', 1000000);
        $shJan->setCellValue('C6', 500000);
        $shJan->setCellValue('D6', 250000);
        $shJan->setCellValue('E6', 1750000);
        $shJan->setCellValue('A16', 'HPP');
        $shJan->setCellValue('B16', 400000);
        $shJan->setCellValue('C16', 150000);
        $shJan->setCellValue('D16', 50000);
        $shJan->setCellValue('E16', 600000);
        $shJan->setCellValue('A21', 'BIAYA');
        $shJan->setCellValue('A22', 'Biaya Gaji');
        $shJan->setCellValue('E22', 300000);
        $shJan->setCellValue('A32', 'Total Biaya');
        $shJan->setCellValue('E32', 300000);
        $shJan->setCellValue('A33', 'Biaya Packing dan Perlengkapan Resto');
        $shJan->setCellValue('E33', -50000);
        $shJan->setCellValue('A36', 'Pendapatan Lain-lain:');
        $shJan->setCellValue('E36', 25000);
        $shJan->setCellValue('A38', 'Sisa Anggaran Thr 2026');
        $shJan->setCellValue('E38', 100000);
        $shJan->setCellValue('A39', 'Laba Bersih');

        $shInfo = $pnlSpreadsheet->createSheet();
        $shInfo->setTitle('RINCIAN BIAYA');
        $shInfo->setCellValue('A1', 'RINCIAN BIAYA JANUARI 26');

        $tmpPnl = tempnam(sys_get_temp_dir(), 'dkk_pnl_').'.xlsx';
        (new Xlsx($pnlSpreadsheet))->save($tmpPnl);

        // File DKK harus ditolak di Ferdinand Satu Pintu, tapi cocok di kotak DKK
        $mismatchPreview = $this->actingAs($admin)->postJson(route('finance.sync.preview'), [
            'file' => new UploadedFile($tmpPnl, 'PNL_2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'ferdinand_satu_pintu',
        ]);
        $mismatchPreview->assertOk()->assertJson([
            'is_type_match' => false,
            'detected_type' => 'dkk_pnl',
        ]);

        $previewPnl = $this->actingAs($admin)->postJson(route('finance.sync.preview'), [
            'file' => new UploadedFile($tmpPnl, 'PNL_2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'dkk',
        ]);
        $previewPnl->assertOk()->assertJson([
            'is_type_match' => true,
            'detected_type' => 'dkk_pnl',
        ]);

        $uploadPnl = $this->actingAs($admin)->post(route('finance.sync.excel'), [
            'file' => new UploadedFile($tmpPnl, 'PNL_2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'dkk',
        ]);
        $uploadPnl->assertRedirect()->assertSessionHas('success');

        $rev = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'revenue')->sum('amount');
        $cogs = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'cogs')->sum('amount');
        $opex = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'opex')->sum('amount');
        $oi = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'other_income')->sum('amount');

        $this->assertEquals(1750000.0, $rev);
        $this->assertEquals(600000.0, $cogs);
        $this->assertEquals(250000.0, $opex);
        $this->assertEquals(125000.0, $oi);
        $this->assertEquals(1025000.0, $rev - $cogs - $opex + $oi);

        // 2. Buat workbook Neraca vertikal Café DKK sintetis
        $bsSpreadsheet = new Spreadsheet;
        $shLr = $bsSpreadsheet->getActiveSheet();
        $shLr->setTitle('LR18');
        $shLr->setCellValue('A1', 'Laporan Laba Rugi');
        $shLr->setCellValue('A2', 'Café DKK');

        $shNeraca = $bsSpreadsheet->createSheet();
        $shNeraca->setTitle('Neraca');
        // Blok 1: Per 30 SEPTEMBER2020 (tanpa spasi sebelum tahun)
        $shNeraca->setCellValue('A1', 'NERACA');
        $shNeraca->setCellValue('A2', 'Café DKK');
        $shNeraca->setCellValue('A3', 'Per 30 SEPTEMBER2020');
        $shNeraca->setCellValue('A5', 'AKTIVA');
        $shNeraca->setCellValue('E5', 'PASIVA');
        $shNeraca->setCellValue('A6', 'Kas Kasir');
        $shNeraca->setCellValue('C6', 1500000);
        $shNeraca->setCellValue('E6', 'Modal');
        $shNeraca->setCellValue('G6', 1000000);
        $shNeraca->setCellValue('E7', 'Hutang Gaji');
        $shNeraca->setCellValue('G7', 500000);
        $shNeraca->setCellValue('A9', 'Total Aktiva');
        $shNeraca->setCellValue('C9', 1500000);
        $shNeraca->setCellValue('E9', 'Total Pasiva');
        $shNeraca->setCellValue('G9', 1500000);

        // Blok 2: Per 31 OKTOBER 2026
        $shNeraca->setCellValue('A12', 'NERACA');
        $shNeraca->setCellValue('A13', 'Café DKK');
        $shNeraca->setCellValue('A14', 'Per 31 OKTOBER 2026');
        $shNeraca->setCellValue('A16', 'AKTIVA');
        $shNeraca->setCellValue('E16', 'PASIVA');
        $shNeraca->setCellValue('A17', 'Kas Besar');
        $shNeraca->setCellValue('C17', 3000000);
        $shNeraca->setCellValue('E17', 'Laba ditahan');
        $shNeraca->setCellValue('G17', 2200000);
        $shNeraca->setCellValue('E18', 'Hutang Belanja Gudang Besar');
        $shNeraca->setCellValue('G18', 800000);
        $shNeraca->setCellValue('A20', 'Total Aktiva');
        $shNeraca->setCellValue('C20', 3000000);
        $shNeraca->setCellValue('E20', 'Total Pasiva');
        $shNeraca->setCellValue('G20', 3000000);

        $tmpBs = tempnam(sys_get_temp_dir(), 'dkk_bs_').'.xlsx';
        (new Xlsx($bsSpreadsheet))->save($tmpBs);

        $uploadBs = $this->actingAs($admin)->post(route('finance.sync.excel'), [
            'file' => new UploadedFile($tmpBs, 'neraca_dkk.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'type' => 'dkk',
        ]);
        $uploadBs->assertRedirect()->assertSessionHas('success');

        $this->assertEquals(1500000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2020-09-01')->where('report_type', 'balance_sheet')->where('category', 'asset')->sum('amount'));
        $this->assertEquals(3000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'asset')->sum('amount'));
        $this->assertEquals(2200000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'equity')->sum('amount'));
        $this->assertEquals(800000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'liability')->sum('amount'));

        // 3. Pastikan halaman laporan P&L dan Neraca DKK tampil normal
        $this->actingAs($admin)->get(route('finance.pnl', ['business_unit' => 'dkk', 'period' => '2026-01-01']))->assertOk()->assertSee('Omset Kitchen');
        $this->actingAs($admin)->get(route('finance.balance-sheet', ['business_unit' => 'dkk', 'period' => '2026-10-01']))->assertOk()->assertSee('Kas Besar');

        @unlink($tmpPnl);
        @unlink($tmpBs);
    }

    public function test_it_ingests_real_dkk_pnl_and_neraca_workbooks_with_zero_discrepancy(): void
    {
        $pnlPath = 'C:/Users/arisc/.gemini/antigravity/brain/15ebc671-41f6-4a53-8913-811d5d344d40/.user_uploaded/media_1796003034117_96ce322e.xlsx';
        $bsPath = 'C:/Users/arisc/.gemini/antigravity/brain/15ebc671-41f6-4a53-8913-811d5d344d40/.user_uploaded/media_1796003034117_ba77dcd7.xlsx';

        if (! file_exists($pnlPath) || ! file_exists($bsPath)) {
            $this->markTestSkipped('Real Café DKK workbooks not found.');
        }

        $service = new ExcelIngestionService;

        $this->assertEquals('dkk_pnl', $service->detectFileType($pnlPath)['type']);
        $this->assertEquals('dkk_bs', $service->detectFileType($bsPath)['type']);

        $resPnl = $service->ingestDkkPnlFile($pnlPath, 'PNL_2026.xlsx');
        $this->assertCount(10, $resPnl['periods']);

        // Verifikasi Januari 2026
        $janRev = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'revenue')->sum('amount');
        $janCogs = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'cogs')->sum('amount');
        $janOpex = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'opex')->sum('amount');
        $janOi = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-01-01')->where('category', 'other_income')->sum('amount');
        $this->assertEqualsWithDelta(176311000.00, $janRev, 0.01);
        $this->assertEqualsWithDelta(69563959.20, $janCogs, 0.01);
        $this->assertEqualsWithDelta(-23604626.53, ($janRev - $janCogs - $janOpex + $janOi), 0.02);

        // Verifikasi Maret 2026 (termasuk Sisa Anggaran Thr 2026)
        $marRev = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-03-01')->where('category', 'revenue')->sum('amount');
        $marCogs = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-03-01')->where('category', 'cogs')->sum('amount');
        $marOpex = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-03-01')->where('category', 'opex')->sum('amount');
        $marOi = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-03-01')->where('category', 'other_income')->sum('amount');
        $this->assertEqualsWithDelta(106056200.27, ($marRev - $marCogs - $marOpex + $marOi), 0.02);

        // Verifikasi Oktober 2026
        $octRev = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('category', 'revenue')->sum('amount');
        $octCogs = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('category', 'cogs')->sum('amount');
        $octOpex = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('category', 'opex')->sum('amount');
        $octOi = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('category', 'other_income')->sum('amount');
        $this->assertEqualsWithDelta(211521200.00, $octRev, 0.01);
        $this->assertEqualsWithDelta(83109022.67, $octCogs, 0.01);
        $this->assertEqualsWithDelta(17847757.01, ($octRev - $octCogs - $octOpex + $octOi), 0.02);

        // Verifikasi Neraca (81 periode: Feb 2019 - Okt 2026)
        $resBs = $service->ingestDkkBalanceSheetFile($bsPath, 'neraca_dkk.xlsx');
        $this->assertCount(81, $resBs['periods']);

        $octAsset = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'asset')->sum('amount');
        $octLiab = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'liability')->sum('amount');
        $octEq = (float) GlobalFinancialRecord::where('business_unit_code', 'dkk')->where('period', '2026-10-01')->where('report_type', 'balance_sheet')->where('category', 'equity')->sum('amount');

        $this->assertEqualsWithDelta(6612779221.93, $octAsset, 0.05);
        $this->assertEqualsWithDelta(6612779222.27, ($octLiab + $octEq), 0.05);
    }

    public function test_mjx_monthly_balance_sheet_uses_cached_formula_labels_for_external_links(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('BS Oct 26 MJX');

        $sheet->getCell('B7')->setValue("='[3]BS Det.'!A7")->setCalculatedValue('A.1');
        $sheet->getCell('C7')->setValue("='[3]BS Det.'!B7")->setCalculatedValue('Kas Kecil dan Kas Besar');
        $sheet->setCellValue('E7', 366177);

        $sheet->setCellValue('H7', 'H');
        $sheet->setCellValue('I7', 'Hutang Dagang');
        $sheet->setCellValue('K7', 366177);

        $service = new ExcelIngestionService;
        $result = $service->ingestMjxMonthlySheets($spreadsheet, 'PL & BS Oct 26 MJP,MJX,dan MJS (Revisi).xlsx', true);

        $this->assertSame('2026-10-01', $result['period']);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-10-01',
            'report_type' => 'balance_sheet',
            'category' => 'asset',
            'account_code' => 'A.1',
            'account_name' => 'Kas Kecil dan Kas Besar',
            'amount' => 366177,
        ]);

        $rawFormulaRows = GlobalFinancialRecord::where('business_unit_code', 'xtrans')
            ->where('period', '2026-10-01')
            ->where(function ($q): void {
                $q->where('account_code', 'like', '=%')
                    ->orWhere('account_name', 'like', '=%');
            })
            ->count();
        $this->assertSame(0, $rawFormulaRows);
    }

    public function test_combined_mjsm_oct_format_previews_and_ingests_abc_ccod_and_bs_cleanly(): void
    {
        $user = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'abc'], ['name' => 'ABC', 'data_source' => 'excel', 'is_active' => true]);
        GlobalBusinessUnit::firstOrCreate(['code' => 'ccod'], ['name' => 'CCOD', 'data_source' => 'excel', 'is_active' => true]);

        $spreadsheet = new Spreadsheet;
        $pl = $spreadsheet->getActiveSheet();
        $pl->setTitle('PL Depo October 26');
        $pl->setCellValue('F1', 'PT. Mekar Jaya Sentosa Multikarya');
        $pl->setCellValue('F2', 'Profit & Loss Depo');
        $pl->setCellValue('F3', 'October 2026');
        $pl->setCellValue('A5', 'GL Account No.');
        $pl->setCellValue('B5', 'Descriptions');
        $pl->setCellValue('I5', 'Oct 2026');
        $pl->setCellValue('I6', 'SMG');
        $pl->setCellValue('J6', 'CCOD PTI');
        $pl->setCellValue('K6', 'CCOD CRB');
        $pl->setCellValue('L6', 'HO');
        $pl->setCellValue('M6', 'Total');

        $pl->setCellValue('A10', '4000-01-01');
        $pl->setCellValue('E10', 'Penjualan Reguler');
        $pl->setCellValue('I10', 1000000000);
        $pl->setCellValue('J10', 2500000000);
        $pl->setCellValue('K10', 1500000000);
        $pl->setCellValue('L10', 0);
        $pl->setCellValue('M10', 5000000000);

        $pl->setCellValue('A29', '4000-09-06');
        $pl->setCellValue('E29', 'Pendapatan atas Claim Insentif');
        $pl->setCellValue('L29', 100000000);
        $pl->setCellValue('M29', 100000000);

        $pl->setCellValue('A34', '5000');
        $pl->setCellValue('C34', 'Distributor Buying Price (COGS)');
        $pl->setCellValue('I34', 800000000);
        $pl->setCellValue('J34', 2000000000);

        $pl->setCellValue('A41', '6000-01-01-001');
        $pl->setCellValue('E41', 'Biaya Gaji + Tunjangan Tetap');
        $pl->setCellValue('L41', 100000000);

        $pl->setCellValue('E84', 'HO Cost Prorate');
        $pl->setCellValue('I84', 25000000);
        $pl->setCellValue('J84', 35000000);
        $pl->setCellValue('L84', -60000000);

        $bs = $spreadsheet->createSheet();
        $bs->setTitle('BS');
        $bs->setCellValue('C1', 'PT. MEKAR JAYA SENTOSA MULTIKARYA');
        $bs->setCellValue('C2', 'BALANCE SHEET');
        $bs->getCell('C3')->setValue("='[1]BS Det.'!D3")->setCalculatedValue('Untuk Periode yang berakhir 31 October 2026');
        $bs->setCellValue('C6', 'Kas Kecil');
        $bs->setCellValue('D6', 900000000);
        $bs->setCellValue('C8', 'Piutang Outlet');
        $bs->setCellValue('D8', 1100000000);
        $bs->setCellValue('H6', 'Hutang Dagang');
        $bs->setCellValue('I6', 1500000000);
        $bs->setCellValue('H10', 'Modal');
        $bs->setCellValue('I10', 250100000);
        $bs->setCellValue('H11', 'Laba ditahan + Adj');
        $bs->setCellValue('I11', 249900000);

        $tempPath = tempnam(sys_get_temp_dir(), 'mjsm_oct_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        try {
            $service = new ExcelIngestionService;
            $detected = $service->detectFileType($tempPath);
            $this->assertSame('mjsm_ccod', $detected['type']);

            $preview = $service->previewFile($tempPath, 'abc', 'PL & BS Detail MJSM Oct 26.xlsx');
            $this->assertTrue($preview['can_import']);
            $this->assertSame(['2026-10-01'], $preview['summary']['periods']);
            $this->assertEqualsWithDelta(5100000000.0, $preview['summary']['total_revenue_latest'], 0.01);

            $uploaded = new UploadedFile(
                $tempPath,
                'PL & BS Detail MJSM Oct 26.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $response = $this->actingAs($user)->post(route('finance.sync.excel'), [
                'type' => 'ferdinand_satu_pintu',
                'file' => $uploaded,
            ]);
            $response->assertSessionHasNoErrors();
            $response->assertSessionHas('success');

            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'ABC_SMG',
                'period' => '2026-10-01',
                'account_code' => '4000-01-01',
                'amount' => 1000000000,
            ]);
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'ABC_HO',
                'period' => '2026-10-01',
                'account_code' => '4000-09-06',
                'amount' => 100000000,
            ]);
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'ccod',
                'entity_code' => 'CCOD_PATI',
                'period' => '2026-10-01',
                'account_code' => '4000-01-01',
                'amount' => 2500000000,
            ]);
            $this->assertDatabaseMissing('global_financial_records', [
                'business_unit_code' => 'ccod',
                'entity_code' => 'CCOD_HO',
                'period' => '2026-10-01',
            ]);
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'account_code' => '1101',
                'amount' => 900000000,
            ]);
            $this->assertDatabaseHas('global_ingestion_logs', [
                'business_unit_code' => 'abc',
                'filename' => 'PL & BS Detail MJSM Oct 26.xlsx',
                'status' => 'success',
            ]);
            $this->assertDatabaseHas('global_ingestion_logs', [
                'business_unit_code' => 'ccod',
                'filename' => 'PL & BS Detail MJSM Oct 26.xlsx',
                'status' => 'success',
            ]);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_it_detects_previews_and_ingests_consolidated_cv_mjp_pl_bs_file(): void
    {
        $buFmcg = GlobalBusinessUnit::where('code', 'fmcg')->firstOrFail();
        $depo = GlobalEntity::firstOrCreate(
            ['code' => 'BMG'],
            ['business_unit_id' => $buFmcg->id, 'name' => 'Depo Banyumas (BMG)', 'is_active' => true]
        );

        // Pastikan histori bulan sebelumnya tidak terhapus saat revisi Oktober di-upload
        GlobalFinancialRecord::insert([
            'business_unit_code' => 'fmcg',
            'entity_code' => $depo->code,
            'period' => '2026-09-01',
            'report_type' => 'pnl',
            'category' => 'revenue',
            'account_code' => '4000-01-001',
            'account_name' => 'Penjualan',
            'amount' => 1000000,
            'status' => 'final',
            'source_type' => 'excel_upload',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $spreadsheet = new Spreadsheet;
        $pl = $spreadsheet->getActiveSheet();
        $pl->setTitle('PL');
        $pl->setCellValue('B1', 'CV Mekar Jaya Perkasa');
        $pl->setCellValue('B2', 'Income Statement');
        $pl->setCellValue('B3', 'Year 2026');
        $pl->setCellValue('A5', 'Account No');
        $pl->setCellValue('B5', 'Account Name');
        $pl->setCellValue('C5', 46266); // 2026-09-01
        $pl->setCellValue('D5', 46296); // 2026-10-01
        $pl->setCellValue('E5', 'Year 2026 Total');

        $pl->setCellValue('B6', 'Revenue');
        $pl->setCellValue('A7', '4000-01-001');
        $pl->setCellValue('B7', 'Penjualan');
        $pl->setCellValue('C7', 2000000);
        $pl->setCellValue('D7', 3000000);
        $pl->setCellValue('E7', 5000000);
        $pl->setCellValue('B8', 'Total Revenue');
        $pl->setCellValue('D8', 3000000);

        $pl->setCellValue('B9', 'Cost of Good Sold');
        $pl->setCellValue('A10', '5000-001');
        $pl->setCellValue('B10', 'Harga Pokok Penjualan');
        $pl->setCellValue('D10', 2200000);
        $pl->setCellValue('B11', 'Total Cost of Good Sold');
        $pl->setCellValue('D11', 2200000);

        $pl->setCellValue('B12', 'Operational Cost');
        $pl->setCellValue('A13', '6000-01-001');
        $pl->setCellValue('B13', 'Biaya gaji');
        $pl->setCellValue('D13', 300000);
        $pl->setCellValue('B14', 'Total Operational Cost');
        $pl->setCellValue('D14', 300000);

        $pl->setCellValue('B15', 'Other Income');
        $pl->setCellValue('A16', '9000-001');
        $pl->setCellValue('B16', 'Pendapatan atas bunga bank');
        $pl->setCellValue('D16', 50000);
        $pl->setCellValue('A17', '6000-02-033');
        $pl->setCellValue('B17', 'Adjustment audit lebih/(kurang) inventory');
        $pl->setCellValue('D17', -10000);
        $pl->setCellValue('B18', 'Total Other Income');
        $pl->setCellValue('D18', 40000);

        $pl->setCellValue('B19', 'Other Expenses');
        $pl->setCellValue('A20', '8000-004');
        $pl->setCellValue('B20', 'Biaya Bunga Kpd Owner');
        $pl->setCellValue('D20', 15000);
        $pl->setCellValue('B21', 'Total Other Income');
        $pl->setCellValue('D21', 15000);

        $bs = $spreadsheet->createSheet();
        $bs->setTitle('BS');
        $bs->setCellValue('A1', 'CV Mekar Jaya Perkasa');
        $bs->setCellValue('A2', 'Balance Sheet');
        $bs->setCellValue('A3', 'Untuk Periode yang Berakhir 31 October 2026');
        $bs->setCellValue('A4', 'Aktiva');
        $bs->setCellValue('F4', 'Passiva');
        $bs->setCellValue('A6', 'A.3');
        $bs->setCellValue('B6', 'Kas Di Bank');
        $bs->setCellValue('D6', 1000000);
        $bs->setCellValue('F6', 'E');
        $bs->setCellValue('G6', 'Hutang Dagang');
        $bs->setCellValue('I6', 400000);
        $bs->setCellValue('F7', 'I');
        $bs->setCellValue('G7', 'Equities');
        $bs->setCellValue('G8', 'Current year income (nett)');
        $bs->setCellValue('I8', 525000);
        $bs->setCellValue('G9', 'Retained Earning');
        $bs->setCellValue('I9', 74999.50);
        $bs->setCellValue('D10', 1000000);
        $bs->setCellValue('I10', 999999.50);

        $tempPath = tempnam(sys_get_temp_dir(), 'mjp_pl_bs_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        try {
            $service = new ExcelIngestionService;
            $detected = $service->detectFileType($tempPath);
            $this->assertSame('fmcg_mjp_pl_bs', $detected['type']);

            $previewFmcg = $service->previewFile($tempPath, 'fmcg', 'PL & BS MJP Oct 26 Revisi.xlsx');
            $this->assertTrue($previewFmcg['can_import']);
            $this->assertSame(['2026-10-01'], $previewFmcg['summary']['periods']);
            $this->assertEqualsWithDelta(3000000.0, $previewFmcg['summary']['total_revenue_latest'], 0.01);

            $previewFerdinand = $service->previewFile($tempPath, 'ferdinand_satu_pintu', 'PL & BS MJP Oct 26 Revisi.xlsx');
            $this->assertTrue($previewFerdinand['can_import']);

            $user = User::factory()->create(['email' => 'superadmin@mjg.com']);
            $uploaded = new UploadedFile(
                $tempPath,
                'PL & BS MJP Oct 26 Revisi.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $response = $this->actingAs($user)->post(route('finance.sync.excel'), [
                'type' => 'fmcg',
                'file' => $uploaded,
            ]);
            $response->assertSessionHasNoErrors();
            $response->assertSessionHas('success');

            // Data September per-depo tetap terjaga
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'fmcg',
                'entity_code' => 'BMG',
                'period' => '2026-09-01',
                'amount' => 1000000,
            ]);

            // 6000-02-033 di bawah section Other Income masuk kategori other_income
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'fmcg',
                'entity_code' => 'MJP',
                'period' => '2026-10-01',
                'account_code' => '6000-02-033',
                'category' => 'other_income',
                'amount' => -10000,
            ]);

            // Retained Earning otomatis diseimbangkan (+0.50) agar total aktiva = total pasiva
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'fmcg',
                'entity_code' => 'MJP',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'account_name' => 'Retained Earning',
                'amount' => 75000,
            ]);

            $this->assertDatabaseHas('global_ingestion_logs', [
                'business_unit_code' => 'fmcg',
                'filename' => 'PL & BS MJP Oct 26 Revisi.xlsx',
                'status' => 'success',
            ]);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_it_ingests_real_pl_bs_mjp_oct_26_revisi_file_accurately(): void
    {
        $realPath = 'D:/Excel Global Fa/ABC & CCOD MJSM/PL & BS MJP Oct 26 Revisi.xlsx';
        if (! file_exists($realPath)) {
            $this->markTestSkipped("Test file not found at {$realPath}");
        }

        $service = new ExcelIngestionService;
        $detected = $service->detectFileType($realPath);
        $this->assertSame('fmcg_mjp_pl_bs', $detected['type']);

        $res = $service->ingestMjpConsolidatedPlBsFile($realPath, 'PL & BS MJP Oct 26 Revisi.xlsx');
        $this->assertTrue($res['success']);
        $this->assertSame(['2026-10-01'], $res['periods']);

        $pnlSums = GlobalFinancialRecord::query()
            ->where('business_unit_code', 'fmcg')
            ->where('period', '2026-10-01')
            ->where('report_type', 'pnl')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $this->assertEqualsWithDelta(30870454109.50, (float) ($pnlSums['revenue'] ?? 0), 1.0);
        $this->assertEqualsWithDelta(28466062792.67, (float) ($pnlSums['cogs'] ?? 0), 1.0);
        $this->assertEqualsWithDelta(2059935466.49, (float) ($pnlSums['opex'] ?? 0), 1.0);
        $this->assertEqualsWithDelta(7063079.20, (float) ($pnlSums['other_income'] ?? 0), 1.0);
        $this->assertEqualsWithDelta(15128771.70, (float) ($pnlSums['other_expense'] ?? 0), 1.0);

        $netProfit = (float) ($pnlSums['revenue'] ?? 0)
            - (float) ($pnlSums['cogs'] ?? 0)
            - (float) ($pnlSums['opex'] ?? 0)
            + (float) ($pnlSums['other_income'] ?? 0)
            - (float) ($pnlSums['other_expense'] ?? 0);
        $this->assertEqualsWithDelta(336390157.84, $netProfit, 1.0);

        $bsSums = GlobalFinancialRecord::query()
            ->where('business_unit_code', 'fmcg')
            ->where('period', '2026-10-01')
            ->where('report_type', 'balance_sheet')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $diff = (float) ($bsSums['asset'] ?? 0) - ((float) ($bsSums['liability'] ?? 0) + (float) ($bsSums['equity'] ?? 0));
        $this->assertEqualsWithDelta(0.0, $diff, 0.01);
    }

    public function test_it_detects_previews_and_ingests_mjsm_ccod_nov_style_sheets(): void
    {
        $spreadsheet = new Spreadsheet;
        $pl = $spreadsheet->getActiveSheet();
        $pl->setTitle('PL MJSM + CCOD Nov 26');
        $pl->setCellValue('F1', 'PT. Mekar Jaya Sentosa Multikarya');
        $pl->setCellValue('F2', 'Profit & Loss Depo');
        $pl->setCellValue('F3', 'November 2026');
        $pl->setCellValue('A5', 'GL Account No.');
        $pl->setCellValue('B5', 'Descriptions');
        $pl->setCellValue('I6', 'SMG');
        $pl->setCellValue('J6', 'CCOD PTI');
        $pl->setCellValue('K6', 'HO');
        $pl->setCellValue('L6', 'Total');

        $pl->setCellValue('A10', '4000-01-01');
        $pl->setCellValue('E10', 'Penjualan Reguler');
        $pl->setCellValue('I10', 1200000000);
        $pl->setCellValue('J10', 2300000000);
        $pl->setCellValue('K10', 0);

        $pl->setCellValue('A34', '5000');
        $pl->setCellValue('E34', 'Distributor Buying Price (COGS)');
        $pl->setCellValue('I34', 900000000);
        $pl->setCellValue('J34', 1800000000);

        $pl->setCellValue('E84', 'HO Cost Prorate');
        $pl->setCellValue('I84', 15000000);
        $pl->setCellValue('J84', 25000000);
        $pl->setCellValue('K84', -40000000);

        $bs = $spreadsheet->createSheet();
        $bs->setTitle('BS MJSM + CCOD Nov 26');
        $bs->setCellValue('C1', 'PT. MEKAR JAYA SENTOSA MULTIKARYA');
        $bs->setCellValue('C2', 'BALANCE SHEET');
        $bs->setCellValue('C3', 'Untuk Periode yang berakhir 30 November 2026');
        $bs->setCellValue('B6', 'A.1.');
        $bs->setCellValue('C6', 'Kas Kecil');
        $bs->setCellValue('D6', 150000000);
        $bs->setCellValue('G6', 'E.');
        $bs->setCellValue('H6', 'Hutang Dagang');
        $bs->setCellValue('I6', 100000000);
        $bs->setCellValue('G7', 'I.');
        $bs->setCellValue('H7', 'Modal');
        $bs->setCellValue('I7', 50000000);

        $tempPath = tempnam(sys_get_temp_dir(), 'mjsm_nov_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        try {
            $service = new ExcelIngestionService;
            $detected = $service->detectFileType($tempPath);
            $this->assertSame('mjsm_ccod', $detected['type']);

            $preview = $service->previewFile($tempPath, 'ferdinand_satu_pintu', 'PL & BS MJSM+CCOD Nov 26.xlsx');
            $this->assertTrue($preview['can_import']);
            $this->assertSame(['2026-11-01'], $preview['summary']['periods']);
            $this->assertEqualsWithDelta(3500000000.0, $preview['summary']['total_revenue_latest'], 0.01);

            $user = User::factory()->create(['email' => 'superadmin@mjg.com']);
            $uploaded = new UploadedFile(
                $tempPath,
                'PL & BS MJSM+CCOD Nov 26.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $response = $this->actingAs($user)->post(route('finance.sync.excel'), [
                'type' => 'ferdinand_satu_pintu',
                'file' => $uploaded,
            ]);
            $response->assertSessionHasNoErrors();
            $response->assertSessionHas('success');

            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'ABC_SMG',
                'period' => '2026-11-01',
                'account_code' => '4000-01-01',
                'amount' => 1200000000,
            ]);
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'ccod',
                'entity_code' => 'CCOD_PATI',
                'period' => '2026-11-01',
                'account_code' => '4000-01-01',
                'amount' => 2300000000,
            ]);
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-11-01',
                'report_type' => 'balance_sheet',
                'account_code' => '1101',
                'amount' => 150000000,
            ]);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_it_ingests_real_pl_bs_mjsm_ccod_nov_26_and_previews_unified_nov_26_accurately(): void
    {
        $mjsmPath = 'D:/Excel Global Fa/PL & BS MJSM+CCOD Nov 26.xlsx';
        $unifiedPath = 'D:/Excel Global Fa/PL & BS MJP,MJS,MJX Nov 26.xlsx';
        if (! file_exists($mjsmPath) || ! file_exists($unifiedPath)) {
            $this->markTestSkipped('Real Nov 26 files not found in D:/Excel Global Fa.');
        }

        $service = new ExcelIngestionService;

        // 1. Verifikasi preview dinamis file MJP,MJS,MJX Nov 26 (tidak hardcoded Oktober / NaN)
        $unifiedPreview = $service->previewFile($unifiedPath, 'ferdinand_satu_pintu', 'PL & BS MJP,MJS,MJX Nov 26.xlsx');
        $this->assertTrue($unifiedPreview['can_import']);
        $this->assertSame(['2026-11-01'], $unifiedPreview['summary']['periods']);
        $this->assertStringContainsString('November 2026', $unifiedPreview['summary']['period_range']);
        $this->assertNotEmpty($unifiedPreview['summary']['total_revenue_formatted']);
        $this->assertNotSame('-', $unifiedPreview['summary']['total_revenue_formatted']);
        foreach ($unifiedPreview['summary']['sample_rows'] as $row) {
            $this->assertIsNumeric($row['amount']);
            $this->assertStringStartsWith('Rp ', $row['formatted_amount']);
        }

        // 2. Verifikasi deteksi, preview, dan ingest file PL & BS MJSM+CCOD Nov 26
        $detected = $service->detectFileType($mjsmPath);
        $this->assertSame('mjsm_ccod', $detected['type']);

        $mjsmPreview = $service->previewFile($mjsmPath, 'ferdinand_satu_pintu', 'PL & BS MJSM+CCOD Nov 26.xlsx');
        $this->assertTrue($mjsmPreview['can_import']);
        $this->assertSame(['2026-11-01'], $mjsmPreview['summary']['periods']);
        $this->assertEqualsWithDelta(41000251064.10, (float) $mjsmPreview['summary']['total_revenue_latest'], 5.0);

        $res = $service->ingestMjsmCcodFile($mjsmPath, 'PL & BS MJSM+CCOD Nov 26.xlsx');
        $this->assertTrue($res['success']);
        $this->assertSame(['2026-11-01'], $res['periods']);

        $pnlSums = GlobalFinancialRecord::query()
            ->whereIn('business_unit_code', ['abc', 'ccod'])
            ->where('period', '2026-11-01')
            ->where('report_type', 'pnl')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $rev = (float) ($pnlSums['revenue'] ?? 0);
        $cogs = (float) ($pnlSums['cogs'] ?? 0);
        $opex = (float) ($pnlSums['opex'] ?? 0);
        $othInc = (float) ($pnlSums['other_income'] ?? 0);
        $othExp = (float) ($pnlSums['other_expense'] ?? 0);
        $net = $rev - $cogs - $opex + $othInc - $othExp;

        $this->assertEqualsWithDelta(41000251064.10, $rev, 5.0);
        $this->assertEqualsWithDelta(37160512828.23, $cogs, 5.0);
        $this->assertEqualsWithDelta(3739051649.88, $opex, 5.0);
        $this->assertEqualsWithDelta(280412928.14, $othInc, 5.0);
        $this->assertEqualsWithDelta(389260.78, $othExp, 5.0);
        $this->assertEqualsWithDelta(380710253.35, $net, 5.0);

        $bsSums = GlobalFinancialRecord::query()
            ->where('business_unit_code', 'abc')
            ->where('entity_code', 'MJSM')
            ->where('period', '2026-11-01')
            ->where('report_type', 'balance_sheet')
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $this->assertEqualsWithDelta(87893614413.85, (float) ($bsSums['asset'] ?? 0), 5.0);
        $diff = (float) ($bsSums['asset'] ?? 0) - ((float) ($bsSums['liability'] ?? 0) + (float) ($bsSums['equity'] ?? 0));
        $this->assertLessThan(10.0, abs($diff));
    }
}
