<?php

namespace Tests\Feature;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalFinancialRecord;
use App\Models\GlobalIngestionLog;
use App\Models\User;
use App\Models\UserBusinessUnit;
use App\Services\GlobalFinance\ConsolidationReportService;
use App\Services\GlobalFinance\ExcelIngestionService;
use App\Services\GlobalFinance\TempImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TempImportTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $scopedStaff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
        ]);

        $this->scopedStaff = User::factory()->create([
            'email' => 'fransiskalia21@gmail.com',
            'name' => 'Fransiska Lia',
        ]);

        foreach ([
            ['code' => 'aqua', 'name' => 'AQUA', 'sort_order' => 1],
            ['code' => 'fmcg', 'name' => 'Unilever', 'sort_order' => 2],
            ['code' => 'xtrans', 'name' => 'Xtrans', 'sort_order' => 3],
            ['code' => 'kandang', 'name' => 'Kandang', 'sort_order' => 6],
            ['code' => 'mohala', 'name' => 'Mohala', 'sort_order' => 11],
            ['code' => 'sangria', 'name' => 'Sangria', 'sort_order' => 12],
            ['code' => 'ccod', 'name' => 'CCOD', 'sort_order' => 13],
            ['code' => 'abc', 'name' => 'ABC', 'sort_order' => 14],
            ['code' => 'dkk', 'name' => 'Café DKK', 'sort_order' => 15],
        ] as $bu) {
            GlobalBusinessUnit::firstOrCreate(
                ['code' => $bu['code']],
                [
                    'name' => $bu['name'],
                    'data_source' => 'excel',
                    'sort_order' => $bu['sort_order'],
                    'is_active' => true,
                ]
            );
        }

        UserBusinessUnit::updateOrCreate(
            ['user_id' => $this->scopedStaff->id, 'business_unit_code' => 'kandang'],
            ['can_edit' => true]
        );
    }

    public function test_only_super_admin_can_access_temp_import_menu_and_endpoints(): void
    {
        $this->actingAs($this->scopedStaff)
            ->get(route('finance.temp-import'))
            ->assertForbidden();

        $this->actingAs($this->superAdmin)
            ->get(route('finance.temp-import'))
            ->assertOk()
            ->assertSee('Menu Import Sementara')
            ->assertSee('Mode Import Biasa')
            ->assertSee('btnSwitchModeBasket')
            ->assertSee('hoop-side-backboard')
            ->assertSee('hoopVerifyModal');
    }

    public function test_kandang_raw_files_preview_filters_internal_transfers_and_kasbon(): void
    {
        $mutasiPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws1 = $ss->getActiveSheet();
            $ws1->setTitle('BCA(111)mjkb');
            $ws1->fromArray(['Tgl.', 'Keterangan', 'Kat', 'Debit', 'Kredit'], null, 'A7');
            $ws1->fromArray([46350, 'Cemerlang unggas L (1) mjkb pml', '', 493852518, 0], null, 'A9');

            $ws2 = $ss->createSheet();
            $ws2->setTitle('MANDIRI(800)bambang');
            $ws2->fromArray(['Tgl.', 'Keterangan', 'Kat', 'Debit', 'Kredit'], null, 'A7');
            $ws2->fromArray([46339, 'Gaji staf kd 1 pemalang', 'biaya', 0, 7000000], null, 'A9');
            $ws2->fromArray([46335, 'Pemindahan dr bca albertus', 'pemindahan', 100000000, 0], null, 'A10');
            $ws2->fromArray([46356, 'Ganti kasbon kandang ayam pemalang', 'biaya', 0, 15000000], null, 'A11');
        }, 'Mutasi kandang ayam.xlsx');

        $biayaPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Sheet1');
            $ws->fromArray(['NO', 'TANGGAL', 'KETERANGAN', 'TYPE', 'MASUK', 'KELUAR'], null, 'A3');
            $ws->fromArray([1, 46330, 'Kas bon', 'BON MJKB', 4000000, 0], null, 'A5');
            $ws->fromArray([2, 46335, 'Bongkar Panen', 'BM PANEN', 0, 2500000], null, 'A6');
        }, 'Biaya Period 33 Kandang 1 okt,nov26.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'kandang',
            'period' => '2026-11',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'files' => [
                new UploadedFile($mutasiPath, 'Mutasi kandang ayam.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($biayaPath, 'Biaya Period 33 Kandang 1 okt,nov26.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $summary = $res->json('preview.summary');

        $this->assertEquals(493852518.0, $summary['revenue']);
        $this->assertEquals(9500000.0, $summary['opex']);
    }

    public function test_aqua_dbe_and_bkubtu_preview_parses_dpp_and_filters_draft_and_inventory(): void
    {
        $dbePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Id Do', 'Tanggal DO', 'STATUS', 'DPP', 'Pajak', 'Tipe_ItemOrder'], null, 'A1');
            $ws->fromArray(['DO-1', 46357, 'Applied', 1000000, 110000, 'JUAL'], null, 'A2');
            $ws->fromArray(['DO-2', 46357, 'Applied', 50000, 5500, 'RETUR'], null, 'A3');
            $ws->fromArray(['DO-3', 46357, 'Applied', 0, 0, 'PRODSUPP'], null, 'A4');
        }, 'DBE DES 2026.xlsx');

        $bkuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['szDocStatus', 'dtmDoc', 'BKU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $ws->fromArray(['Applied', 46357, 'OUT', '811003', 300000, 'BBM'], null, 'A2');
            $ws->fromArray(['Draft', 46357, 'OUT', '811003', 999999, 'BBM'], null, 'A3');
            $ws->fromArray(['Applied', 46357, 'OUT', '822006', 5000000, 'PEMBELIAN INVENTARIS KANTOR'], null, 'A4');
        }, 'BKUBTU MJS DES 2026.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'aqua',
            'period' => '2026-12',
            'files' => [
                new UploadedFile($dbePath, 'DBE DES 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bkuPath, 'BKUBTU MJS DES 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $summary = $res->json('preview.summary');

        $this->assertEquals(950000.0, $summary['revenue']);
        $this->assertEquals(300000.0, $summary['opex']);
    }

    public function test_fmcg_data_extract_and_dkk_kas_kasir_preview_work_without_double_counting(): void
    {
        $fmcgPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Data Source');
            $ws->fromArray(['INVNumber', 'Billing Type', 'INVDate', 'GSV', 'Discount', 'Tax'], null, 'A1');
            $ws->fromArray(['INV-1', 'Cashmemo Normal', 46357, 500000, 25000, 52250], null, 'A2');
            $ws->fromArray(['INV-2', 'Cashmemo Normal (Full Return)', 46357, -50000, 0, -5500], null, 'A3');
        }, 'Data Extract Des.xlsx');

        $fmcgRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'fmcg',
            'period' => '2026-12',
            'files' => [
                new UploadedFile($fmcgPath, 'Data Extract Des.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);
        $fmcgRes->assertOk();
        $this->assertEquals(425000.0, $fmcgRes->json('preview.summary.revenue'));

        $kasKasirPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('kas kasir');
            $ws->fromArray([46327, 'pemasukan', 3000000, 0], null, 'A2');
            $ws->fromArray([46327, 'setor', 0, 2000000], null, 'A3');
        }, 'Kas Kasir DKK.xlsx');

        $kasBesarPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('KAS BESAR');
            $ws->fromArray(['Tanggal', 'Ket', 'Cat', 'Type', 'Debet', 'Kredit'], null, 'A5');
            $ws->fromArray([46327, 'Shift Pagi', '', 'omset', 2000000, 0], null, 'A7');
            $ws->fromArray([46327, 'Listrik DKK', '', 'biaya', 0, 450000], null, 'A8');
        }, 'Kas Besar DKK.xlsx');

        $dkkRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'dkk',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($kasKasirPath, 'Kas Kasir DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($kasBesarPath, 'Kas Besar DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);
        $dkkRes->assertOk();
        $this->assertEquals(3000000.0, $dkkRes->json('preview.summary.revenue'));
        $this->assertEquals(450000.0, $dkkRes->json('preview.summary.opex'));
    }

    public function test_commit_saves_running_shows_sementara_badges_protects_final_and_cleans_on_closing(): void
    {
        // 1. Commit data sementara untuk DKK Nov 2026
        $commitRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'dkk',
            'filename_label' => 'Kas Kasir DKK Nov.xlsx',
            'mode' => 'dkk',
            'records' => [
                [
                    'entity_code' => 'DKK',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'revenue',
                    'account_code' => '4000-01',
                    'account_name' => 'Omset Kasir Café DKK (Sementara)',
                    'amount' => 171991400,
                ],
                [
                    'entity_code' => 'DKK',
                    'period' => '2026-11-01',
                    'report_type' => 'balance_sheet',
                    'category' => 'asset',
                    'account_code' => '1101',
                    'account_name' => 'Kas Kasir Sementara',
                    'amount' => 25000000,
                ],
            ],
        ]);

        $commitRes->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'dkk',
            'period' => '2026-11-01',
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);

        // 2. Pastikan P&L & Neraca & Dashboard menampilkan keterangan Sementara
        $this->actingAs($this->superAdmin)
            ->get(route('finance.pnl', ['business_unit' => 'dkk', 'period' => '2026-11-01']))
            ->assertOk()
            ->assertSee('Data Sementara (Belum Closing)')
            ->assertSee('(Sementara)');

        $this->actingAs($this->superAdmin)
            ->get(route('finance.balance-sheet', ['business_unit' => 'dkk', 'period' => '2026-11-01']))
            ->assertOk()
            ->assertSee('Data Sementara (Belum Closing)');

        $this->actingAs($this->superAdmin)
            ->get(route('finance.dashboard', ['period' => '2026-11-01']))
            ->assertOk()
            ->assertSee('Sementara');

        // 3. Rollback log menghapus record excel_temp
        $log = GlobalIngestionLog::where('source_type', 'excel_temp')->firstOrFail();
        $this->actingAs($this->superAdmin)
            ->delete(route('finance.sync.delete-log', $log->id))
            ->assertRedirect();
        $this->assertDatabaseCount('global_financial_records', 0);

        // 4. Commit lagi lalu timpa dengan closing resmi (ingestUniversalTemplate -> final)
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'dkk',
            'filename_label' => 'Kas Kasir DKK Nov.xlsx',
            'mode' => 'dkk',
            'records' => [
                [
                    'entity_code' => 'DKK',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'revenue',
                    'account_code' => '4000-01',
                    'account_name' => 'Omset Kasir Café DKK (Sementara)',
                    'amount' => 171991400,
                ],
            ],
        ])->assertOk();

        $closingTemplatePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Laporan Keuangan');
            $ws->fromArray(['Kode Cabang', 'Periode', 'Tipe Laporan', 'Kategori Akun', 'Kode Akun', 'Nama Akun', 'Nominal', 'Catatan'], null, 'A4');
            $ws->fromArray(['DKK', '2026-11-01', 'pnl', 'revenue', '4000-01', 'Penjualan Resmi DKK', 210000000, 'Closing Nov'], null, 'A5');
        }, 'Closing_DKK_Nov.xlsx');

        app(ExcelIngestionService::class)->ingestUniversalTemplate($closingTemplatePath, 'dkk', 'Closing_DKK_Nov.xlsx');

        $this->assertDatabaseMissing('global_financial_records', [
            'business_unit_code' => 'dkk',
            'period' => '2026-11-01',
            'status' => 'running',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'dkk',
            'period' => '2026-11-01',
            'status' => 'final',
            'account_name' => 'Penjualan Resmi DKK',
        ]);

        // 5. Mencoba import sementara lagi pada periode yang sudah Final harus ditolak
        $blocked = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'dkk',
            'filename_label' => 'Kas Kasir DKK Nov.xlsx',
            'mode' => 'dkk',
            'records' => [
                [
                    'entity_code' => 'DKK',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'revenue',
                    'account_code' => '4000-01',
                    'account_name' => 'Omset Sementara',
                    'amount' => 100000,
                ],
            ],
        ]);
        $blocked->assertStatus(422);
    }

    public function test_aqua_btu_cash_receipt_file_is_automatically_skipped_and_never_recorded_as_opex(): void
    {
        $btuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['szDocStatus', 'dtmDoc', 'BTU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $ws->fromArray(['Applied', 46335, 'IN', '130112', 41098623315, 'PIUTANG DAGANG DIRECT TUNAI'], null, 'A2');
        }, 'BTU 1 november-4 desember 2026.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'aqua',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($btuPath, 'BTU 1 november-4 desember 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(0.0, $res->json('preview.summary.opex'));
        $this->assertEmpty($res->json('preview.records'));
        $this->assertStringContainsString('BTU', implode(' ', $res->json('preview.warnings')));
    }

    public function test_chunked_upload_assembles_valid_xlsx_rejects_corrupt_and_cleans_up(): void
    {
        $dbePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Id Do', 'Tanggal DO', 'STATUS', 'DPP', 'Pajak', 'Tipe_ItemOrder'], null, 'A1');
            $ws->fromArray(['DO-1', 46335, 'Applied', 2500000, 275000, 'JUAL'], null, 'A2');
        }, 'DBE NOV 2026.xlsx');

        $rawBytes = (string) file_get_contents($dbePath);
        $totalSize = strlen($rawBytes);
        $mid = (int) floor($totalSize / 2);
        $part0 = substr($rawBytes, 0, $mid);
        $part1 = substr($rawBytes, $mid);

        $tmp0 = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('chunk0_').'.part';
        $tmp1 = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('chunk1_').'.part';
        file_put_contents($tmp0, $part0);
        file_put_contents($tmp1, $part1);

        $uploadId = '11111111-1111-4111-8111-111111111111';

        $this->actingAs($this->superAdmin)->postJson(route('finance.uploads.chunk'), [
            'upload_id' => $uploadId,
            'filename' => 'DBE NOV 2026.xlsx',
            'chunk_index' => 0,
            'total_chunks' => 2,
            'total_size' => $totalSize,
            'chunk' => new UploadedFile($tmp0, 'DBE NOV 2026.xlsx.part', 'application/octet-stream', null, true),
        ])->assertOk()->assertJsonPath('completed', false);

        $this->actingAs($this->superAdmin)->postJson(route('finance.uploads.chunk'), [
            'upload_id' => $uploadId,
            'filename' => 'DBE NOV 2026.xlsx',
            'chunk_index' => 1,
            'total_chunks' => 2,
            'total_size' => $totalSize,
            'chunk' => new UploadedFile($tmp1, 'DBE NOV 2026.xlsx.part', 'application/octet-stream', null, true),
        ])->assertOk()->assertJsonPath('completed', true)->assertJsonPath('upload_id', $uploadId);

        $bkuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['szDocStatus', 'dtmDoc', 'BKU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $ws->fromArray(['Applied', 46335, 'OUT', '811003', 400000, 'BBM'], null, 'A2');
        }, 'BKU 1 november-4 desember 2026.xlsx');

        $previewRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'aqua',
            'period' => '2026-11',
            'filter_period' => true,
            'chunked_upload_ids' => [$uploadId],
            'files' => [
                new UploadedFile($bkuPath, 'BKU 1 november-4 desember 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $previewRes->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(2500000.0, $previewRes->json('preview.summary.revenue'));
        $this->assertEquals(400000.0, $previewRes->json('preview.summary.opex'));

        // Direktori sementara chunk harus otomatis terhapus setelah preview
        $this->assertDirectoryDoesNotExist(storage_path("app/private/chunk_uploads/{$this->superAdmin->id}/{$uploadId}"));

        // Uji penolakan jika potongan file korup (bukan ZIP valid)
        $badTmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('badchunk_').'.part';
        file_put_contents($badTmp, 'NOT_A_VALID_XLSX_ZIP_CONTENT');
        $this->actingAs($this->superAdmin)->postJson(route('finance.uploads.chunk'), [
            'upload_id' => '22222222-2222-4222-8222-222222222222',
            'filename' => 'corrupt.xlsx',
            'chunk_index' => 0,
            'total_chunks' => 1,
            'total_size' => strlen('NOT_A_VALID_XLSX_ZIP_CONTENT'),
            'chunk' => new UploadedFile($badTmp, 'corrupt.xlsx.part', 'application/octet-stream', null, true),
        ])->assertStatus(422);

        @unlink($tmp0);
        @unlink($tmp1);
        @unlink($badTmp);
    }

    public function test_dkk_ignores_hidden_kandang_date_range_and_filters_target_month_only(): void
    {
        $kasKasirPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('kas kasir');
            // 46296 = 2026-10-01, 46327 = 2026-11-01, 46357 = 2026-12-01
            $ws->fromArray([46296, 'pemasukan', 9000000, 0], null, 'A2');
            $ws->fromArray([46327, 'pemasukan', 3000000, 0], null, 'A3');
            $ws->fromArray([46357, 'pemasukan', 1500000, 0], null, 'A4');
        }, 'Kas Kasir DKK.xlsx');

        $kasBesarPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('KAS BESAR');
            $ws->fromArray(['Tanggal', 'Ket', 'Cat', 'Type', 'Debet', 'Kredit'], null, 'A5');
            $ws->fromArray([46296, 'Biaya Okt', '', 'biaya', 0, 800000], null, 'A7');
            $ws->fromArray([46327, 'Listrik DKK Nov', '', 'biaya', 0, 450000], null, 'A8');
            $ws->fromArray([46357, 'Biaya Des', '', 'biaya', 0, 250000], null, 'A9');
        }, 'Kas Besar DKK.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'dkk',
            'period' => '2026-11',
            'date_from' => '2026-10-01',
            'date_to' => '2026-12-05',
            'files' => [
                new UploadedFile($kasKasirPath, 'Kas Kasir DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($kasBesarPath, 'Kas Besar DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(3000000.0, $res->json('preview.summary.revenue'));
        $this->assertEquals(450000.0, $res->json('preview.summary.opex'));
        $this->assertEquals([
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ], $res->json('preview.date_range'));
    }

    public function test_mohala_and_sangria_separate_modes_preview_guard_mismatch_and_commit(): void
    {
        $mohalaPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $wsKas = $ss->getActiveSheet();
            $wsKas->setTitle('KAS BESAR');
            $wsKas->fromArray(['TGL', 'KETERANGAN', 'CAT', 'D', 'K', 'SALDO'], null, 'A1');
            $wsKas->fromArray([46330, 46329, 'Setoran', 400000, 0, 400000], null, 'A2');
            $wsKas->fromArray([46330, 'Albertus Adrian Devianto', 'Sinarmas', 0, 1000000, 0], null, 'A3');
            $wsKas->fromArray([46335, 'UM Chef', 'Biaya', 0, 150000, 0], null, 'A4');

            $wsPend = $ss->createSheet();
            $wsPend->setTitle('PENDAPATAN');
            $wsPend->setCellValue('A1', 'TGL SETOR')->setCellValue('B1', 'SETORAN TGL')->setCellValue('Q1', 'JUMLAH');
            $wsPend->setCellValue('A2', 46328)->setCellValue('B2', 46327)->setCellValue('Q2', 7500000);
        }, 'KAS BESAR HO MOHALA BAKERY.xlsx');

        $sangriaPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $wsKas = $ss->getActiveSheet();
            $wsKas->setTitle('KAS BESAR');
            $wsKas->fromArray(['TGL', 'KETERANGAN', 'CAT', 'D', 'K', 'SALDO'], null, 'A1');
            $wsKas->fromArray([46330, 46329, 'Setoran', 900000, 0, 900000], null, 'A2');
            $wsKas->fromArray([46331, 'Belanja', 'mba ulil', 0, 2200000, 0], null, 'A3');
            $wsKas->fromArray([46332, 'Audit Sangria', 'Biaya', 0, 180000, 0], null, 'A4');
            $wsKas->fromArray([46333, 'Albertus Adrian Devianto', 'BCA', 0, 346008, 0], null, 'A5');

            $wsPend = $ss->createSheet();
            $wsPend->setTitle('PENDAPATAN');
            $wsPend->setCellValue('A1', 'TGL SETOR')->setCellValue('B1', 'SETORAN TGL')->setCellValue('T1', 'TOTAL');
            $wsPend->setCellValue('A2', 46328)->setCellValue('B2', 46327)->setCellValue('T2', 14000000);
        }, 'KAS BESAR HO SANGRIA RESTO.xlsx');

        $bankPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $simasM = $ss->getActiveSheet();
            $simasM->setTitle('SIMAS M');
            $simasM->fromArray(['SINARMAS', 'Albertus', '00 3333 2017'], null, 'A1');
            $simasM->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Type', 'Signed', 'Debit', 'Kredit', 'Saldo', 'Periode'], null, 'A3');
            $simasM->fromArray([46328, 'Hie Carolina', 'Kacang Jambu', 'Belanja', -551000, 551000, 0, 10000000, 'Nov'], null, 'A4');
            $simasM->fromArray([46329, 'Albertus', 'Pemda Mohala', 'Biaya', -2133864, 2133864, 0, 7866136, 'Nov'], null, 'A5');
            $simasM->fromArray([46330, 'Setoran Harian', 'Roti RS QIM', 'Lain-lain', 385500, 0, 385500, 8251636, 'Okt'], null, 'A6');
            $simasM->fromArray([46331, 'Setoran Harian', 'Roti RS QIM', 'Lain-lain', 302000, 0, 302000, 8553636, 'Nov'], null, 'A7');
            $simasM->fromArray([46335, 'Bambang Soegiharto', 'Gaji', 'Bayar Hutang', -12549992, 12549992, 0, 0, 'Nov'], null, 'A8');
            $simasM->fromArray([46340, 'Credit Interest', 'Biaya Admin', 'Biaya', 3000, 0, 3000, 3000, 'Nov'], null, 'A9');

            $edcM = $ss->createSheet();
            $edcM->setTitle('EDC & QR M');
            $edcM->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Masuk Bank', 'Debit', 'Kredit'], null, 'A2');
            $edcM->fromArray([46328, 'Biaya QR', 'Biaya', 0, 25000, 0], null, 'A3');

            $bcaPt = $ss->createSheet();
            $bcaPt->setTitle('BCA PT');
            $bcaPt->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Type', 'Signed', 'Debit', 'Kredit'], null, 'A3');
            $bcaPt->fromArray([46329, 'Monica Pratiwanggana', 'Roti KS Mart', 'Lain - lain', 1112400, 0, 1112400], null, 'A4');
            $bcaPt->fromArray([46330, 'QR', '46329', 'Mohala', 300000, 0, 300000], null, 'A5');

            $bca = $ss->createSheet();
            $bca->setTitle('BCA');
            $bca->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Type', 'Signed', 'Debit', 'Kredit'], null, 'A3');
            $bca->fromArray([46328, 'Fortune Jaya Makmur', 'Collata', 'Gudang', -2500000, 2500000, 0], null, 'A4');
            $bca->fromArray([46330, 'Linggawati', 'BPJS KS Sangria', 'Biaya', -541704, 541704, 0], null, 'A5');
            $bca->fromArray([46331, 'Bambang', 'Listrik', 'Bayar Hutang', -16547500, 16547500, 0], null, 'A6');

            $briS = $ss->createSheet();
            $briS->setTitle('BRI S');
            $briS->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'D', 'E', 'F', 'Debit', 'Kredit'], null, 'A3');
            $briS->fromArray([46332, 'Pembayaran BRIVA ke IQOS Partner', 'Pembelian IQOS', 'Pembayaran', 'IQOS', -15000000, 15000000, 0], null, 'A4');
        }, 'MUTASI REKENING SANGRIA RESTO, MOHALA BAKERY & IQOS.xlsx');

        // 1. Kartu Mohala: file Sangria tertolak halus + Mutasi Bank memisahkan transaksi Mohala saja
        $mohalaPreview = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'mohala',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($mohalaPath, 'KAS BESAR HO MOHALA BAKERY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($sangriaPath, 'KAS BESAR HO SANGRIA RESTO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bankPath, 'MUTASI REKENING SANGRIA RESTO, MOHALA BAKERY & IQOS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $mohalaPreview->assertOk()->assertJsonPath('preview.business_unit_code', 'mohala');
        // Revenue = 7.500.000 (Kas Besar) + 302.000 (SIMAS M Nov, Okt 385.500 diskip) + 1.112.400 (BCA PT) = 8.914.400
        $this->assertEquals(8914400.0, $mohalaPreview->json('preview.summary.revenue'));
        $this->assertEquals(551000.0, $mohalaPreview->json('preview.summary.cogs'));
        // Opex = 150.000 (Kas Besar) + 2.133.864 (Pemda) + 25.000 (MDR) = 2.308.864
        $this->assertEquals(2308864.0, $mohalaPreview->json('preview.summary.opex'));
        $this->assertEquals(3000.0, $mohalaPreview->json('preview.summary.other_income'));
        $this->assertStringContainsString('SANGRIA', implode(' ', $mohalaPreview->json('preview.warnings')));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'mohala',
            'filename_label' => 'KAS BESAR HO MOHALA BAKERY.xlsx',
            'mode' => 'mohala',
            'records' => $mohalaPreview->json('preview.records'),
        ])->assertOk();

        // 2. Kartu Sangria terpisah dengan file mutasi bank gabungan yang sama (IQOS & Bayar Hutang otomatis diskip)
        $sangriaPreview = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'sangria',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($sangriaPath, 'KAS BESAR HO SANGRIA RESTO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bankPath, 'MUTASI REKENING SANGRIA RESTO, MOHALA BAKERY & IQOS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $sangriaPreview->assertOk()->assertJsonPath('preview.business_unit_code', 'sangria');
        $this->assertEquals(14000000.0, $sangriaPreview->json('preview.summary.revenue'));
        // COGS = 2.200.000 (Kas Besar) + 2.500.000 (Gudang BCA) = 4.700.000 (IQOS 15jt diskip!)
        $this->assertEquals(4700000.0, $sangriaPreview->json('preview.summary.cogs'));
        // Opex = 180.000 (Kas Besar) + 541.704 (BPJS KS BCA) = 721.704 (Listrik Bayar Hutang 16.547.500 diskip!)
        $this->assertEquals(721704.0, $sangriaPreview->json('preview.summary.opex'));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'sangria',
            'filename_label' => 'KAS BESAR HO SANGRIA RESTO.xlsx',
            'mode' => 'sangria',
            'records' => $sangriaPreview->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'mohala',
            'entity_code' => 'MOHALA',
            'period' => '2026-11-01',
            'category' => 'revenue',
            'amount' => 7500000,
            'status' => 'running',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'sangria',
            'entity_code' => 'SANGRIA',
            'period' => '2026-11-01',
            'category' => 'cogs',
            'amount' => 2200000,
            'status' => 'running',
        ]);
    }

    public function test_mba_vio_all_in_one_template_parses_pendapatan_kas_besar_and_mutasi_bank_cleanly(): void
    {
        $decSerial = 46358; // 02/12/2026
        $sangriaTplPath = $this->createTempXlsx(function (Spreadsheet $ss) use ($decSerial): void {
            $wsPend = $ss->getActiveSheet();
            $wsPend->setTitle('PENDAPATAN');
            $wsPend->setCellValue('A1', 'TGL SETOR')->setCellValue('B1', 'SETORAN TGL')->setCellValue('T1', 'TOTAL')->setCellValue('U1', 'PENDAPATAN LAIN-LAIN');
            $wsPend->setCellValue('A2', $decSerial)->setCellValue('B2', $decSerial)->setCellValue('T2', 12000000)->setCellValue('U2', 0);

            $wsKas = $ss->createSheet();
            $wsKas->setTitle('KAS BESAR');
            $wsKas->fromArray(['TANGGAL', 'KETERANGAN', 'KATEGORI', 'DEBET (MASUK)', 'KREDIT (KELUAR)', 'SALDO'], null, 'A1');
            $wsKas->fromArray([$decSerial, 'Belanja Pasar Harian', 'Belanja / Mba Ulil', 0, 1500000, 0], null, 'A2');

            $wsBank = $ss->createSheet();
            $wsBank->setTitle('MUTASI BANK');
            $wsBank->fromArray(['Tanggal', 'Rekening Bank', 'Uraian Transaksi', 'Jenis Transaksi', 'Uang Masuk (Rp)', 'Uang Keluar (Rp)', 'Untuk Periode', 'Catatan Tambahan'], null, 'A4');
            $wsBank->fromArray([$decSerial, 'BCA 238 1622 888', 'Transfer QR POS', 'Setoran POS Harian (Sudah di PENDAPATAN)', 5000000, 0, 'Bulan Berjalan', ''], null, 'A5');
            $wsBank->fromArray([$decSerial, 'BCA 238 1622 888', 'Catur Berkat Toffin', 'Belanja Bahan / Gudang (HPP)', 0, 800000, 'Bulan Berjalan', ''], null, 'A6');
            $wsBank->fromArray([$decSerial, 'BCA 238 1622 888', 'BPJS TK Des', 'Biaya BPJS Ketenagakerjaan', 0, 1100000, 'Bulan Berjalan', ''], null, 'A7');
            $wsBank->fromArray([$decSerial, 'BCA 238 1622 888', 'MDR QRIS', 'Biaya EDC / QR / Grab / Shopee', 0, 45000, 'Bulan Berjalan', ''], null, 'A8');
            $wsBank->fromArray([$decSerial, 'BCA 238 1622 888', 'Bayar Listrik Nov', 'Bayar Hutang Bulan Lalu', 0, 16500000, 'Bulan Sebelumnya (Piutang Lalu)', ''], null, 'A9');
            $wsBank->fromArray([$decSerial, 'Danamon 7700 216 117', 'Bunga Bank', 'Pendapatan Bunga Bank', 25000, 0, 'Bulan Berjalan', ''], null, 'A10');
        }, 'TEMPLATE KEUANGAN DESEMBER 2026 SANGRIA RESTO.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('sangria', [
            ['path' => $sangriaTplPath, 'name' => basename($sangriaTplPath)],
        ], ['period' => '2026-12']);

        $this->assertEquals(12000000.0, $preview['summary']['revenue']);
        $this->assertEquals(2300000.0, $preview['summary']['cogs']);
        $this->assertEquals(1145000.0, $preview['summary']['opex']);
        $this->assertEquals(25000.0, $preview['summary']['other_income']);
        $this->assertEmpty($preview['warnings']);

        @unlink($sangriaTplPath);
    }

    public function test_fmcg_supports_multiple_semicolon_delimited_uid_extract_files(): void
    {
        $headerLine = 'DistID;DistName;Salesman;SalesmaneNama;INVNumber;Billing Type;INVDate;Outlet;SubChannel;Outlet Name;Business Type;OutletAddress;Sub_division;Category;Market;SKUCode;ProductName;Case;Dozen;Pieces;Weight;TotalQuantity(PCS);PriceCase;GSV;Discount;Tax;Net';

        $depo1Path = $this->createTempXlsx(function (Spreadsheet $ss) use ($headerLine): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('UID Extract Secondary Sale Data');
            $ws->setCellValue('A1', $headerLine);
            $ws->setCellValue('A3', '15094890;CV.MEKAR JAYA PERKASA;57;S1;INV-101;Cashmemo Normal;01/12/2026;O1;TT;TOKO A;B2B;ADDR;PC;ORAL;TP;SKU1;PROD1;0;0;1;10;1;100,000.00;1,000,000.00;-50,000.00;104,500.00;1,054,500.00');
            $ws->setCellValue('A4', '15094890;CV.MEKAR JAYA PERKASA;57;S1;INV-102;Cashmemo Normal (partial Return);02/12/2026;O1;TT;TOKO A;B2B;ADDR;PC;ORAL;TP;SKU1;PROD1;0;0;-1;10;-1;100,000.00;-100,000.00;5,000.00;-10,450.00;-105,450.00');
        }, 'UID Extract Secondary Sale Data Report 01122026 - 05122026 BANYUMAS.xlsx');

        $depo2Path = $this->createTempXlsx(function (Spreadsheet $ss) use ($headerLine): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('UID Extract Secondary Sale Data');
            $ws->setCellValue('A1', $headerLine);
            $ws->setCellValue('A2', '15094890;CV.MEKAR JAYA PERKASA;88;S2;INV-201;B2B Order;03/12/2026;O2;MT;TOKO B;B2B;ADDR;PC;ORAL;TP;SKU2;PROD2;1;0;0;20;12;500,000.00;500,000.00;-25,000.00;52,250.00;527,250.00');
        }, 'UID Extract Secondary Sale Data Report 01122026 - 05122026 PML.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'fmcg',
            'period' => '2026-12',
            'filter_period' => '1',
            'files' => [
                new UploadedFile($depo1Path, 'UID Extract BANYUMAS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($depo2Path, 'UID Extract PML.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('preview.business_unit_code', 'fmcg')
            ->assertJsonPath('preview.period', '2026-12-01');

        // GSV Sales: 1.000.000 + 500.000 = 1.500.000
        // GSV Return: -100.000
        // Net Discount: -50.000 - 25.000 + 5.000 = -70.000
        // Total Net Revenue: 1.330.000 (Tax excluded)
        $this->assertEquals(1330000.0, $res->json('preview.summary.revenue'));
        $this->assertCount(2, $res->json('preview.files_summary'));

        // Pastikan commit menerima label gabungan >250 karakter dari 7 file depo Unilever sekaligus
        $longLabel = str_repeat('UID Extract Secondary Sale Data Report 01112026 - 30112026 DEPO.xlsx, ', 7);
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'fmcg',
            'filename_label' => $longLabel,
            'mode' => 'fmcg',
            'records' => $res->json('preview.records'),
        ])->assertOk();
    }

    public function test_abc_data_master_zip_filters_period_merges_channels_and_excludes_cancelled(): void
    {
        $zipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('abc_master_').'.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $salesHeader = "invoice_date,pod_date,invoice_number,sales_order_number,outlet_code,outlet_name,category_code,category_name,rep_code,product_business_group,product_code,product_description,invoice_quantity_ctn,invoice_quantity_ea,original_amount,discount_amount,earnings_before_tax,tax_amount,net_amount,price_group_variance_value,remarks,invoice_status\n";
        $zip->addFromString(
            '2026 11 MJSM Data Master All Depo/SMG GT/sales inv.csv',
            $salesHeader
            ."2026-11-05,2026-11-06,IN-1,SO-1,O1,TOKO 1,CAT,CAT,S1,GRP,SKU1,ABC KCP,1,0,1100,100,1000000.00,110000,1110000,0,,Closed\n"
            ."2026-11-06,2026-11-06,IN-2,SO-2,O1,TOKO 1,CAT,CAT,S1,GRP,SKU1,ABC KCP,1,0,500,0,500000.00,55000,555000,0,,Cancelled\n"
            ."2026-10-28,2026-10-29,IN-0,SO-0,O1,TOKO 1,CAT,CAT,S1,GRP,SKU1,ABC KCP,1,0,900,0,900000.00,99000,999000,0,,Closed\n"
        );
        $zip->addFromString(
            '2026 11 MJSM Data Master All Depo/SMG MT/sales inv mt.csv',
            $salesHeader."2026-11-10,2026-11-11,IN-3,SO-3,O2,TOKO 2,CAT,CAT,S2,GRP,SKU2,ABC SAM,1,0,500,0,500000.00,55000,555000,0,,Closed\n"
        );
        $retHeader = "grn_date,grn_number,invoice_number,credit_note_number,outlet_code,outlet_name,category_code,category_name,rep_code,product_business_group,product_code,product_description,quantity_ctn,quantity_ea,return_code,gross_amount,tax_amount,net_amount\n";
        $zip->addFromString(
            '2026 11 MJSM Data Master All Depo/SKH/MR001 - RETUR.csv',
            $retHeader
            ."2026-11-12,GRN1,IN-9,CN-1,O3,TOKO 3,CAT,CAT,S3,GRP,SKU3,ABC RET,1,0,202,250000.00,27500,277500.00\n"
            ."2026-10-15,GRN0,IN-8,CN-0,O3,TOKO 3,CAT,CAT,S3,GRP,SKU3,ABC RET,1,0,202,99000.00,10890,109890.00\n"
        );
        $zip->close();

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'abc',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($zipPath, '2026 11 MJSM Data Master All Depo.zip', 'application/zip', null, true),
            ],
        ]);
        @unlink($zipPath);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('preview.business_unit_code', 'abc')
            ->assertJsonPath('preview.period', '2026-11-01');

        // ABC_SMG = 1,000,000 (GT) + 500,000 (MT) = 1,500,000 (Cancelled & Oct ignored)
        // ABC_SKH = -250,000 (Oct ignored) -> Net = 1,250,000
        $this->assertEquals(1250000.0, $res->json('preview.summary.revenue'));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'abc',
            'filename_label' => '2026 11 MJSM Data Master All Depo.zip',
            'mode' => 'abc',
            'records' => $res->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'abc',
            'entity_code' => 'ABC_SMG',
            'period' => '2026-11-01',
            'account_code' => '4000-01-01',
            'amount' => 1500000,
            'status' => 'running',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'abc',
            'entity_code' => 'ABC_SKH',
            'period' => '2026-11-01',
            'account_code' => '4000-04-01',
            'amount' => -250000,
            'status' => 'running',
        ]);
    }

    public function test_ccod_data_master_nested_zip_deduplicates_and_supports_chunked_zip_upload(): void
    {
        $salesCsvHdr = '"Distributor Code","Distributor Name","Invoice Number","Invoice Date","Invoice Cancel Reason","Transaction Type","Outlet Code","Outlet Name","Article Code","Article Name","Article Total Discount","Article Total Amount"'."\n";
        $purchaseListSalesHdr = '"Distributor Code","Distributor Name","Invoice Date","Invoice Number","Outlet Code","Outlet Name","Article Code","Article Name","Article Total Amount","Total Disc","Transaction Type","Invoice Cancellation Reason"'."\n";
        $grnHdr = '"Distributor Code","Distributor Name","Purchase Invoice No","GRN Date","Document Date","Item Code","Item Name","Total Amount","DPP","PPN"'."\n";

        $bdgZipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('bdg_').'.zip';
        $zBdg = new \ZipArchive;
        $zBdg->open($bdgZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zBdg->addFromString('Sales Invoice List November.csv', $salesCsvHdr.'"7308338","CCOD CIBIRU","INV-1","10-Nov-2026","Not Cancelled","Sales Invoice","O1","TOKO A","9701","ADES","0","1110000"'."\n");
        $zBdg->addFromString('Sales Invoice CCOD cibiru BDG Nov 26.csv', $salesCsvHdr
            .'"7308338","CCOD CIBIRU","INV-1","10-Nov-2026","Not Cancelled","Sales Invoice","O1","TOKO A","9701","ADES","0","1110000"'."\n"
            .'"7308338","CCOD CIBIRU","INV-2","12-Nov-2026","Not Cancelled","Sales Invoice","O2","TOKO B","9702","COLA","0","2220000"'."\n"
            .'"7308338","CCOD CIBIRU","INV-0","25-Oct-2026","Not Cancelled","Sales Invoice","O1","TOKO A","9701","ADES","0","999000"'."\n");
        $zBdg->addFromString('Purchase Invoice List November.csv', $purchaseListSalesHdr.'"7308338","CCOD CIBIRU","10-Nov-2026","INV-1","O1","TOKO A","9701","ADES","1110000","0","Sales Invoice","Not Cancelled"'."\n");
        $zBdg->addFromString('Purchase Invoice CCOD Cibiru BDG Nov 26.csv', $grnHdr.'"7308338","CCOD CIBIRU","6035","05-11-2026","04-11-2026","9701","ADES","5550000","5000000","550000"'."\n");
        $zBdg->close();

        $smgZipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('smg_').'.zip';
        $zSmg = new \ZipArchive;
        $zSmg->open($smgZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zSmg->addFromString('CLOSINGAN CCOD TUGU KENDAL_NOVEMBER 2026/COLA/CCID_test.csv', $salesCsvHdr
            .'"7302190","CCOD TUGU KENDAL","SIV-1","11-Nov-26","Not Cancelled","Sales Invoice","O9","TOKO Z","9710","SPRITE","0","1110000"'."\n"
            .'"7302190","CCOD TUGU KENDAL","SIV-2","12-Nov-26","Duplicate Order","Sales Invoice","O9","TOKO Z","9710","SPRITE","0","888000"'."\n");
        $zSmg->close();

        $mglXlsxPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Distributor Code', 'Distributor Name', 'Invoice Number', 'Invoice Date', 'Invoice Cancel Reason', 'Transaction Type', 'Outlet Code', 'Article Code', 'Article Total Amount'], null, 'A1');
            $ws->fromArray(['7309', 'CCOD MAGELANG', 'MGL-1', '15-Nov-2026', 'Not Cancelled', 'Sales Invoice', 'O5', '9705', 1110000], null, 'A2');
        }, 'SALES INVOICE LIST BULAN NOVEMBER 2026.xlsx');

        $outerZipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('mjsm_ccod_').'.zip';
        $zOut = new \ZipArchive;
        $zOut->open($outerZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zOut->addFile($bdgZipPath, '2026 11 MJSM Data Master All Depo/CCOD Cibiru BANDUNG.zip');
        $zOut->addFile($smgZipPath, '2026 11 MJSM Data Master All Depo/CCOD Kenda; SEMARANG.zip');
        $zOut->addFile($mglXlsxPath, '2026 11 MJSM Data Master All Depo/CCOD MAGELANG/CLOSING/SALES INVOICE LIST BULAN NOVEMBER 2026.xlsx');
        $zOut->close();

        $rawBytes = (string) file_get_contents($outerZipPath);
        $uploadId = '33333333-3333-4333-8333-333333333333';
        $zipChunkTmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('zchunk_').'.part';
        file_put_contents($zipChunkTmp, $rawBytes);

        $this->actingAs($this->superAdmin)->postJson(route('finance.uploads.chunk'), [
            'upload_id' => $uploadId,
            'filename' => '2026 11 MJSM Data Master All Depo.zip',
            'chunk_index' => 0,
            'total_chunks' => 1,
            'total_size' => strlen($rawBytes),
            'chunk' => new UploadedFile($zipChunkTmp, 'mism.zip.part', 'application/octet-stream', null, true),
        ])->assertOk()->assertJsonPath('completed', true);

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'ccod',
            'period' => '2026-11',
            'chunked_upload_ids' => [$uploadId],
        ]);

        @unlink($bdgZipPath);
        @unlink($smgZipPath);
        @unlink($mglXlsxPath);
        @unlink($outerZipPath);
        @unlink($zipChunkTmp);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('preview.business_unit_code', 'ccod');

        // BDG: INV-1 (1,110,000 deduped across 3 files) + INV-2 (2,220,000) = 3,330,000 -> DPP 3,000,000
        // SMG: SIV-1 = 1,110,000 (cancelled SIV-2 excluded) -> DPP 1,000,000
        // MGL: MGL-1 = 1,110,000 -> DPP 1,000,000
        // Total DPP = 5,000,000
        $this->assertEquals(5000000.0, $res->json('preview.summary.revenue'));
        $this->assertDirectoryDoesNotExist(storage_path("app/private/chunk_uploads/{$this->superAdmin->id}/{$uploadId}"));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'ccod',
            'filename_label' => '2026 11 MJSM Data Master All Depo.zip',
            'mode' => 'ccod',
            'records' => $res->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_BDG',
            'period' => '2026-11-01',
            'amount' => 3000000,
            'status' => 'running',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_SMG',
            'period' => '2026-11-01',
            'amount' => 1000000,
            'status' => 'running',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_MGL',
            'period' => '2026-11-01',
            'amount' => 1000000,
            'status' => 'running',
        ]);
    }

    public function test_abc_and_ccod_cards_accept_universal_template_xlsx_directly(): void
    {
        $abcXlsx = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Laporan Keuangan');
            $ws->fromArray(['Kode Cabang', 'Periode', 'Tipe Laporan', 'Kategori', 'Kode Akun', 'Nama Akun', 'Nominal', 'Catatan'], null, 'A1');
            $ws->fromArray(['ABC_SMG', '2026-11-01', 'pnl', 'revenue', '4000-01-01', 'Penjualan ABC (DPP Sementara)', 2500000, 'Test Universal'], null, 'A2');
        }, 'ABC Nov 26 Sementara.xlsx');

        $resAbc = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'abc',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($abcXlsx, 'ABC Nov 26 Sementara.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);
        @unlink($abcXlsx);

        $resAbc->assertOk()
            ->assertJsonPath('preview.mode', 'abc')
            ->assertJsonPath('preview.business_unit_code', 'abc');
        $this->assertEquals(2500000.0, $resAbc->json('preview.summary.revenue'));
    }

    public function test_abc_and_ccod_master_preview_and_commit_support_horizontal_hpp_files(): void
    {
        $salesCsvHdr = "outlet_code,invoice_number,invoice_date,invoice_status,earnings_before_tax\n";
        $abcZipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('abc_hpp_').'.zip';
        $zAbc = new \ZipArchive;
        $zAbc->open($abcZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zAbc->addFromString('2026 11 MJSM Data Master All Depo/SMG/sales inv smg.csv', $salesCsvHdr."O1,INV-1,2026-11-10,Delivered,1500000\n");
        $zAbc->addFromString('2026 11 MJSM Data Master All Depo/BJR/sales inv bjr.csv', $salesCsvHdr."O2,INV-2,2026-11-12,Delivered,500000\n");
        $zAbc->close();

        $hppAbcPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['GL Account No.', null, 'Description', 'Tegal', 'Banjar'], null, 'A1');
            $ws->fromArray(['5.000,00', null, 'Distributor Buying Price (COGS)', 900000, 400000], null, 'A2');
            $ws->setCellValue('A3', 'Page 2 of 2');
        }, 'HPP MJSM Nov 26.xlsx');

        $resAbc = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'abc',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($abcZipPath, '2026 11 MJSM Data Master All Depo.zip', 'application/zip', null, true),
                new UploadedFile($hppAbcPath, 'HPP MJSM Nov 26.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);
        @unlink($abcZipPath);
        @unlink($hppAbcPath);

        $resAbc->assertOk()
            ->assertJsonPath('preview.business_unit_code', 'abc');
        $this->assertEquals(2000000.0, $resAbc->json('preview.summary.revenue'));
        $this->assertEquals(1300000.0, $resAbc->json('preview.summary.cogs'));
        $this->assertStringContainsString('ABC_SMG', implode(' ', $resAbc->json('preview.warnings')));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'abc',
            'filename_label' => '2026 11 MJSM Data Master All Depo.zip + HPP MJSM Nov 26.xlsx',
            'mode' => 'abc',
            'records' => $resAbc->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'abc',
            'entity_code' => 'ABC_BJR',
            'period' => '2026-11-01',
            'category' => 'cogs',
            'account_code' => '5000',
            'amount' => 400000,
        ]);

        // CCOD: Sales CSV + HPP format .xls binary
        $ccodCsvHdr = '"Distributor Code","Distributor Name","Invoice Number","Invoice Date","Invoice Cancel Reason","Transaction Type","Outlet Code","Outlet Name","Article Code","Article Name","Article Total Discount","Article Total Amount"'."\n";
        $ccodCsvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('ccod_s_').'.csv';
        file_put_contents($ccodCsvPath, $ccodCsvHdr.'"7301","CCOD PATI","C-1","10-Nov-2026","Not Cancelled","Sales Invoice","O1","TOKO","A1","ITEM","0","1110000"'."\n");

        $ssCcodHpp = new Spreadsheet;
        $wsC = $ssCcodHpp->getActiveSheet();
        $wsC->fromArray(['GL Account No.', 'Description', 'CCOD PATI', 'CCOD Salatiga'], null, 'A1');
        $wsC->fromArray([5000, 'Distributor Buying Price (COGS)', 750000, 250000], null, 'A2');
        $hppCcodXls = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('hpp_ccod_').'.xls';
        (new Xls($ssCcodHpp))->save($hppCcodXls);

        $resCcod = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'ccod',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($ccodCsvPath, 'Sales Invoice CCOD PATI Nov 26.csv', 'text/csv', null, true),
                new UploadedFile($hppCcodXls, 'HPP CCOD Nov 26.xls', 'application/vnd.ms-excel', null, true),
            ],
        ]);
        @unlink($ccodCsvPath);
        @unlink($hppCcodXls);

        $resCcod->assertOk()
            ->assertJsonPath('preview.business_unit_code', 'ccod');
        $this->assertEquals(1000000.0, $resCcod->json('preview.summary.revenue'));
        $this->assertEquals(1000000.0, $resCcod->json('preview.summary.cogs'));
    }

    public function test_abc_exported_two_page_pnl_with_indonesian_numbers_previews_and_commits_cleanly(): void
    {
        $plPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $p1 = $ss->getActiveSheet();
            $p1->setTitle('Page 1');
            $p1->setCellValue('B4', 'Description');
            $p1->setCellValue('J4', 'PEKALONGAN');
            $p1->setCellValue('N4', 'Banjar');
            $p1->setCellValue('R4', 'Cirebon');
            $p1->setCellValue('B5', 'OPERATING REVENUE');
            $p1->setCellValue('C6', 'Pendapatan');
            $p1->setCellValue('E8', 'Penjualan Reguler');
            $p1->setCellValue('J8', '1.000.000.000,50');
            $p1->setCellValue('N8', '50.000.000,00');
            $p1->setCellValue('R8', '200.000.000,00');
            $p1->setCellValue('E13', 'Retur / Revisi Reguler');
            $p1->setCellValue('J13', '-25.000.000,50');
            $p1->setCellValue('B20', 'Total OPERATING REVENUE');
            $p1->setCellValue('J20', '975.000.000,00');
            $p1->setCellValue('C22', 'Distributor Buying Price (COGS)');
            $p1->setCellValue('J22', '800.000.000,00');
            $p1->setCellValue('B24', 'Total Cost of Goods Sold');
            $p1->setCellValue('J24', '800.000.000,00');
            $p1->setCellValue('F30', 'Biaya Gaji + Tunjangan Tetap');
            $p1->setCellValue('J30', '60.000.000,00');
            $p1->setCellValue('E58', 'Biaya Sewa Gudang');
            $p1->setCellValue('J58', '4.166.667,00');
            $p1->setCellValue('B61', 'Total Operating Expenses');
            $p1->setCellValue('J61', '64.166.667,00');

            $p2 = $ss->createSheet();
            $p2->setTitle('Page 2');
            $p2->setCellValue('B1', 'Description');
            $p2->setCellValue('J1', 'TEGAL');
            $p2->setCellValue('P1', 'SEMARANG');
            $p2->setCellValue('T1', 'WONOSOBO');
            $p2->setCellValue('E8', 'Penjualan Reguler');
            $p2->setCellValue('J8', '500.000.000,00');
            $p2->setCellValue('P8', '750.000.000,00');
            $p2->setCellValue('T8', '100.000.000,00');
            $p2->setCellValue('B19', 'Total OPERATING REVENUE');
            $p2->setCellValue('C21', 'Distributor Buying Price (COGS)');
            $p2->setCellValue('P21', '650.000.000,00');
            $p2->setCellValue('B23', 'Total Cost of Goods Sold');
            $p2->setCellValue('F29', 'Biaya Gaji + Tunjangan Tetap');
            $p2->setCellValue('P29', '40.000.000,00');
            $p2->setCellValue('B53', 'Total Operating Expenses');
            $p2->setCellValue('E58', 'Pendapatan Bunga Bank');
            $p2->setCellValue('P58', '150.000,00');
            $p2->setCellValue('E63', 'Pajak Final atas Pendapatan Bunga Bank');
            $p2->setCellValue('P63', '30.000,00');
        }, 'PL NOVEMBER 2026.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'abc',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($plPath, 'PL NOVEMBER 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);
        @unlink($plPath);

        $res->assertOk()
            ->assertJsonPath('preview.business_unit_code', 'abc');
        $this->assertEquals(2575000000.0, $res->json('preview.summary.revenue'));
        $this->assertEquals(1450000000.0, $res->json('preview.summary.cogs'));
        $this->assertEquals(104166667.0, $res->json('preview.summary.opex'));
        $this->assertEquals(150000.0, $res->json('preview.summary.other_income'));
        $this->assertEquals(30000.0, $res->json('preview.summary.other_expense'));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'abc',
            'filename_label' => 'PL NOVEMBER 2026.xlsx',
            'mode' => 'abc',
            'records' => $res->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'abc',
            'entity_code' => 'ABC_SMG',
            'period' => '2026-11-01',
            'account_code' => '5000',
            'amount' => 650000000,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'abc',
            'entity_code' => 'ABC_PKL',
            'period' => '2026-11-01',
            'category' => 'opex',
            'account_code' => '6000-03-002',
            'amount' => 4166667,
        ]);
    }

    public function test_ccod_exported_accurate_pnl_with_split_header_rows_previews_and_commits_cleanly(): void
    {
        // Column indices: A=1, E=5, H=8, M=13 (CCOD PATI), S=19 (CCOD SEMARANG), W=23 (CCOD Pekalongan), BG=59 (CCOD Losarang)
        $xml = <<<'XML'
<?xml version="1.0"?>
<?mso-application progid="Excel.Sheet"?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Worksheet ss:Name="Page 1">
  <Table>
   <Row ss:Index="3">
    <Cell ss:Index="2"><Data ss:Type="String">Profit &amp; Loss by Department</Data></Cell>
   </Row>
   <Row ss:Index="5">
    <Cell ss:Index="2"><Data ss:Type="String">From 01 Nov 2026 to 30 Nov 2026</Data></Cell>
   </Row>
   <Row ss:Index="7">
    <Cell ss:Index="1"><Data ss:Type="String">GL Account No.</Data></Cell>
   </Row>
   <Row ss:Index="8">
    <Cell ss:Index="19"><Data ss:Type="String">CCOD SEMARANG</Data></Cell>
    <Cell ss:Index="23"><Data ss:Type="String">CCOD Pekalongan</Data></Cell>
   </Row>
   <Row ss:Index="12">
    <Cell ss:Index="13"><Data ss:Type="String">CCOD PATI</Data></Cell>
    <Cell ss:Index="59"><Data ss:Type="String">CCOD Losarang</Data></Cell>
   </Row>
   <Row ss:Index="13">
    <Cell ss:Index="1"><Data ss:Type="String">4000</Data></Cell>
    <Cell ss:Index="5"><Data ss:Type="String">PENJUALAN</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">1.200.000.000,50</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">950.000.000,00</Data></Cell>
    <Cell ss:Index="23"><Data ss:Type="String">400.000.000,00</Data></Cell>
    <Cell ss:Index="59"><Data ss:Type="String">150.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="14">
    <Cell ss:Index="1"><Data ss:Type="String">4000-01</Data></Cell>
    <Cell ss:Index="6"><Data ss:Type="String">Penjualan Kotor</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">1.000.000.000,50</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">950.000.000,00</Data></Cell>
    <Cell ss:Index="23"><Data ss:Type="String">400.000.000,00</Data></Cell>
    <Cell ss:Index="59"><Data ss:Type="String">150.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="15">
    <Cell ss:Index="1"><Data ss:Type="String">4000-01-01</Data></Cell>
    <Cell ss:Index="7"><Data ss:Type="String">Penjualan Reguler</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">1.000.000.000,50</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">950.000.000,00</Data></Cell>
    <Cell ss:Index="23"><Data ss:Type="String">400.000.000,00</Data></Cell>
    <Cell ss:Index="59"><Data ss:Type="String">150.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="16">
    <Cell ss:Index="1"><Data ss:Type="String">4000-02-03</Data></Cell>
    <Cell ss:Index="8"><Data ss:Type="String">Pendapatan atas Diskon CCOD Cola</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">200.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="17">
    <Cell ss:Index="1"><Data ss:Type="String">5000</Data></Cell>
    <Cell ss:Index="5"><Data ss:Type="String">Distributor Buying Price</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">900.000.000,00</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">800.000.000,00</Data></Cell>
    <Cell ss:Index="23"><Data ss:Type="String">320.000.000,00</Data></Cell>
    <Cell ss:Index="59"><Data ss:Type="String">120.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="18">
    <Cell ss:Index="1"><Data ss:Type="String">6000</Data></Cell>
    <Cell ss:Index="5"><Data ss:Type="String">BEBAN OPERASIONAL</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">75.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="19">
    <Cell ss:Index="1"><Data ss:Type="String">6000-01</Data></Cell>
    <Cell ss:Index="6"><Data ss:Type="String">Beban Karyawan</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">75.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="20">
    <Cell ss:Index="1"><Data ss:Type="String">6000-01-001</Data></Cell>
    <Cell ss:Index="8"><Data ss:Type="String">Biaya Gaji</Data></Cell>
    <Cell ss:Index="13"><Data ss:Type="String">75.000.000,00</Data></Cell>
   </Row>
   <Row ss:Index="21">
    <Cell ss:Index="1"><Data ss:Type="String">9000-01</Data></Cell>
    <Cell ss:Index="7"><Data ss:Type="String">Pendapatan Bunga Bank</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">25.000,00</Data></Cell>
   </Row>
   <Row ss:Index="22">
    <Cell ss:Index="1"><Data ss:Type="String">8000-01</Data></Cell>
    <Cell ss:Index="7"><Data ss:Type="String">Pajak Final atas Pendapatan Bunga Bank</Data></Cell>
    <Cell ss:Index="19"><Data ss:Type="String">5.000,00</Data></Cell>
   </Row>
  </Table>
 </Worksheet>
</Workbook>
XML;

        $upload = UploadedFile::fake()->createWithContent('PL ACCURATE CCOD NOV 2026.xls', $xml);

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'ccod',
            'period' => '2026-11',
            'files' => [$upload],
        ])->assertOk();

        $records = collect($res->json('preview.records'));

        // Parent summary rows (4000, 4000-01, 6000, 6000-01) must be excluded so sums don't double-count
        $this->assertFalse($records->contains('account_code', '4000'));
        $this->assertFalse($records->contains('account_code', '4000-01'));
        $this->assertFalse($records->contains('account_code', '6000'));
        $this->assertFalse($records->contains('account_code', '6000-01'));

        $this->assertEqualsWithDelta(2700000000.50, $records->where('category', 'revenue')->sum('amount'), 0.01);
        $this->assertEqualsWithDelta(2140000000.00, $records->where('category', 'cogs')->sum('amount'), 0.01);
        $this->assertEqualsWithDelta(75000000.00, $records->where('category', 'opex')->sum('amount'), 0.01);
        $this->assertEqualsWithDelta(25000.00, $records->where('category', 'other_income')->sum('amount'), 0.01);
        $this->assertEqualsWithDelta(5000.00, $records->where('category', 'other_expense')->sum('amount'), 0.01);

        $this->assertSame(
            'Pendapatan atas Diskon CCOD Cola',
            $records->firstWhere('account_code', '4000-02-03')['account_name'] ?? null
        );
        $this->assertEqualsWithDelta(
            150000000.00,
            $records->where('entity_code', 'CCOD_LSR')->where('account_code', '4000-01-01')->sum('amount'),
            0.01
        );

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'ccod',
            'filename_label' => 'PL ACCURATE CCOD NOV 2026.xls',
            'mode' => 'ccod',
            'records' => $res->json('preview.records'),
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_PATI',
            'period' => '2026-11-01',
            'category' => 'opex',
            'account_code' => '6000-01-001',
            'amount' => 75000000,
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'ccod',
            'entity_code' => 'CCOD_LSR',
            'period' => '2026-11-01',
            'account_code' => '5000',
            'amount' => 120000000,
        ]);
    }

    public function test_abc_with_bank_claims_and_ccod_pnl_builds_combined_mjsm_balance_sheet(): void
    {
        // 1. Seed October official MJSM Balance Sheet baseline
        foreach ([
            ['category' => 'asset', 'account_code' => '1102', 'account_name' => 'Kas di Bank', 'amount' => 1000000000],
            ['category' => 'asset', 'account_code' => '1103', 'account_name' => 'Piutang Outlet', 'amount' => 500000000],
            ['category' => 'asset', 'account_code' => '1104', 'account_name' => 'Piutang Claim kpd HAI', 'amount' => 200000000],
            ['category' => 'asset', 'account_code' => '1106', 'account_name' => 'Persediaan Barang Dagang Good', 'amount' => 800000000],
            ['category' => 'asset', 'account_code' => '1109', 'account_name' => 'Pendapatan yang masih harus diterima', 'amount' => 300000000],
            ['category' => 'liability', 'account_code' => '2101', 'account_name' => 'Hutang Dagang', 'amount' => 1200000000],
            ['category' => 'liability', 'account_code' => '2102', 'account_name' => 'Hutang Pajak', 'amount' => 100000000],
            ['category' => 'liability', 'account_code' => '2103', 'account_name' => 'Hutang Lancar Lainnya', 'amount' => 50000000],
            ['category' => 'equity', 'account_code' => '3101', 'account_name' => 'Modal', 'amount' => 1450000000],
            ['category' => 'equity', 'account_code' => '3202', 'account_name' => 'Laba tahun berjalan', 'amount' => 0],
        ] as $seed) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => $seed['category'],
                'account_code' => $seed['account_code'],
                'account_name' => $seed['account_name'],
                'amount' => $seed['amount'],
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]);
        }

        // 2. Seed November CCOD P&L already committed in DB (Outlet Rev 100M, Disc Rev 20M, COGS 80M, OPEX 10M -> Net 30M)
        foreach ([
            ['category' => 'revenue', 'account_code' => '4000-01-01', 'account_name' => 'Penjualan Reguler', 'amount' => 100000000],
            ['category' => 'revenue', 'account_code' => '4000-02-03', 'account_name' => 'Pendapatan atas Diskon CCOD Cola', 'amount' => 20000000],
            ['category' => 'cogs', 'account_code' => '5000', 'account_name' => 'Distributor Buying Price', 'amount' => 80000000],
            ['category' => 'opex', 'account_code' => '6000-01-001', 'account_name' => 'Biaya Gaji', 'amount' => 10000000],
        ] as $ccodPnl) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'ccod',
                'entity_code' => 'CCOD_SMG',
                'period' => '2026-11-01',
                'report_type' => 'pnl',
                'category' => $ccodPnl['category'],
                'account_code' => $ccodPnl['account_code'],
                'account_name' => $ccodPnl['account_name'],
                'amount' => $ccodPnl['amount'],
                'status' => 'running',
                'source_type' => 'excel_temp',
            ]);
        }

        // 3. Build minimal PL NOVEMBER 2026.xlsx (ABC: Outlet Rev 200M, COGS 160M, OPEX 20M -> Net 20M)
        $plBook = new Spreadsheet;
        $p1 = $plBook->getActiveSheet();
        $p1->setTitle('Page 1');
        $p1->setCellValue('B4', 'Description');
        $p1->setCellValue('J4', 'SEMARANG');
        $p1->setCellValue('N4', 'PEKALONGAN');
        $p1->setCellValue('R4', 'CIREBON');
        $p1->setCellValue('E8', 'Penjualan Reguler');
        $p1->setCellValue('J8', '200.000.000,00');
        $p1->setCellValue('C22', 'Distributor Buying Price (COGS)');
        $p1->setCellValue('J22', '160.000.000,00');
        $p1->setCellValue('B24', 'Total Cost of Goods Sold');
        $p1->setCellValue('F30', 'Biaya Gaji + Tunjangan Tetap');
        $p1->setCellValue('J30', '20.000.000,00');
        $p1->setCellValue('B35', 'Total Operating Expenses');
        $plPath = sys_get_temp_dir().'/abc_pl_'.uniqid().'.xlsx';
        (new Xlsx($plBook))->save($plPath);

        // 4. Build Bank Book (Sheet 1: BCA standard -Deb +Kre; Sheet 2: Mandiri +Deb -Kre) + overlapping Bank 2 for account dedup
        $bank1 = new Spreadsheet;
        $bca = $bank1->getActiveSheet();
        $bca->setTitle('BCA 238-8089089');
        $bca->fromArray([
            ['NO REK', '238-8089089'],
            ['TGL', 'KETERANGAN', 'DEPO', 'DEBIT', 'KREDIT', 'SALDO', 'TGL PAYMENT KAS'],
            [46326, 'SALDO AKHIR OKTOBER', null, 0, 0, 300000000, null], // 2026-10-31
            [46330, 'SETORAN OUTLET SMG', 'SMG', 0, 280000000, 580000000, 'Lap.Kas 04/11/2026'], // sales_in = 280M
            [46331, 'BAYAR HEINZ DO', 'HO', 210000000, 0, 370000000, 'BAYAR UTANG HEINZ'], // principal_paid = 210M
            [46332, 'BAYAR PPN NOV', 'HO', 10000000, 0, 360000000, 'BAYAR PAJAK PPN'], // tax_paid = 10M
        ]);

        $mandiri = $bank1->createSheet();
        $mandiri->setTitle('MANDIRI 1390027778889');
        $mandiri->fromArray([
            ['ACCOUNT', '1390027778889 MJSM'],
            ['Tanggal', 'Rincian Transaksi', 'Depo', 'Debet', 'Kredit', 'Saldo', 'TANGGAL INPT LAP KAS'],
            [46326, 'SALDO AKHIR OKTOBER', null, 0, 0, 100000000, null],
            [46331, 'INWARD RTGS KLAIM ABC', 'KLAIM ABC', 50000000, 0, 150000000, 'KLAIM ABC'], // claim_abc_in = 50M (+D)
            [46332, 'GANTI GAJI', 'HO', 0, 25000000, 125000000, 'GANTI GAJI NOV'], // opex_ho_paid = 25M (-E)
        ]);
        $bank1Path = sys_get_temp_dir().'/bank1_'.uniqid().'.xlsx';
        (new Xlsx($bank1))->save($bank1Path);

        // Duplicate BCA 238-8089089 in another workbook must NOT double-count!
        $bank2 = new Spreadsheet;
        $dup = $bank2->getActiveSheet();
        $dup->setTitle('BCA 238-8089089');
        $dup->fromArray([
            ['NO REK', '238-8089089'],
            ['TGL', 'KETERANGAN', 'DEPO', 'DEBIT', 'KREDIT', 'SALDO', 'TGL PAYMENT KAS'],
            [46326, 'SALDO AKHIR OKTOBER', null, 0, 0, 300000000, null],
            [46330, 'SETORAN OUTLET SMG', 'SMG', 0, 280000000, 580000000, 'Lap.Kas 04/11/2026'],
        ]);
        $bank2Path = sys_get_temp_dir().'/bank2_'.uniqid().'.xlsx';
        (new Xlsx($bank2))->save($bank2Path);

        // 5. Build Rekap Klaim CCOD (15M paid in Nov -> CN offset on 1109 & 2101)
        $claimBook = new Spreadsheet;
        $claimSheet = $claimBook->getActiveSheet();
        $claimSheet->setTitle('KLAIM ALL DEPO');
        $claimSheet->fromArray([
            ['NO', 'TGL KIRIM', 'NO KWITANSI', 'KWITANSI DATE', 'DESCRIPTION', 'DOME', 'NOMINAL KWITANSI', 'PAYMENT DATE'],
            [1, 46330, '001/CCOD/XI/2026', 46330, 'Klaim Nov', 'PATI', 15000000, 46335], // paid Nov
        ]);
        $claimPath = sys_get_temp_dir().'/claim_'.uniqid().'.xlsx';
        (new Xlsx($claimBook))->save($claimPath);

        // 6. Build Data Master ASN Purchase CSV (ABC 250M DPP -> +27.5M PPN = 277.5M gross)
        $asnCsv = "advance_shipping_notice_number,type,company_code,principal_code,source_site_code,retailer_code,delivery_order_number,transfer_order_number,date,delivery_date,invoice_number,credit,remarks,receive_date,principal_goods_receive_note_number,principal_return_note_number,line_count,net_value\n"
            ."80001,PRINCIPAL,MJSM-SMRG,heinz,,,80001,,2026-11-20,2026-11-21,,,REG,2026-11-21,GRN01,RN01,1,250000000\n";
        $asnPath = sys_get_temp_dir().'/asn_'.uniqid().'.csv';
        file_put_contents($asnPath, $asnCsv);

        try {
            $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
                'mode' => 'abc',
                'period' => '2026-11',
                'files' => [
                    UploadedFile::fake()->createWithContent('PL NOVEMBER 2026.xlsx', (string) file_get_contents($plPath)),
                    UploadedFile::fake()->createWithContent('ALL BANK MJSM (ABC).xlsx', (string) file_get_contents($bank1Path)),
                    UploadedFile::fake()->createWithContent('BANK BCA DUPLIKAT.xlsx', (string) file_get_contents($bank2Path)),
                    UploadedFile::fake()->createWithContent('REKAP KLAIM COCA COLA.xlsx', (string) file_get_contents($claimPath)),
                    UploadedFile::fake()->createWithContent('advance_shipping_notices.csv', $asnCsv),
                ],
            ])->assertOk();

            $records = collect($res->json('preview.records'));
            $bs = $records->where('report_type', 'balance_sheet')->keyBy('account_code');

            // Bank delta: BCA (+60M) + Mandiri (+25M) = +85M (no duplicate from bank2) -> 1,000M + 85M = 1,085M
            $this->assertEqualsWithDelta(1085000000.0, (float) $bs['1102']['amount'], 0.01);
            // AR Outlet: 500M + ((200M + 100M)*1.11 - 280M) = 553M
            $this->assertEqualsWithDelta(553000000.0, (float) $bs['1103']['amount'], 0.01);
            // Claim HAI: 200M - 50M = 150M
            $this->assertEqualsWithDelta(150000000.0, (float) $bs['1104']['amount'], 0.01);
            // Inventory Good: 800M + (250M - (160M + 80M)) = 810M
            $this->assertEqualsWithDelta(810000000.0, (float) $bs['1106']['amount'], 0.01);
            // Accrued Disc Revenue: 300M + 20M (CCOD disc) - 15M (rekap claim) = 305M
            $this->assertEqualsWithDelta(305000000.0, (float) $bs['1109']['amount'], 0.01);
            // AP Hutang Dagang: 1,200M + 277.5M (ASN*1.11) - 210M (Bank) - 15M (CCOD CN claim) = 1,252.5M
            $this->assertEqualsWithDelta(1252500000.0, (float) $bs['2101']['amount'], 0.01);
            // Tax: 100M + 33M (PPN out) - 27.5M (PPN in) - 10M (Bank) = 95.5M
            $this->assertEqualsWithDelta(95500000.0, (float) $bs['2102']['amount'], 0.01);
            // Other Liab: 50M - 25M = 25M
            $this->assertEqualsWithDelta(25000000.0, (float) $bs['2103']['amount'], 0.01);
            // Combined Current Year Profit: ABC 20M + CCOD 30M = 50M
            $this->assertEqualsWithDelta(50000000.0, (float) $bs['3202']['amount'], 0.01);

            $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
                'business_unit_code' => 'abc',
                'filename_label' => 'PL NOVEMBER + BANK + ZIP MJSM',
                'mode' => 'abc',
                'records' => $res->json('preview.records'),
            ])->assertOk();

            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-11-01',
                'report_type' => 'balance_sheet',
                'account_code' => '3202',
                'amount' => 50000000,
                'status' => 'running',
            ]);
        } finally {
            @unlink($plPath);
            @unlink($bank1Path);
            @unlink($bank2Path);
            @unlink($claimPath);
            @unlink($asnPath);
        }
    }

    public function test_unified_mjsm_mode_supports_partial_abc_only_ccod_only_and_combined_updates(): void
    {
        // Seed initial running sentinel data + Oct BS baseline
        foreach ([
            ['bu' => 'abc', 'entity' => 'ABC_SMG', 'cat' => 'revenue', 'code' => '4000-01-01', 'name' => 'Penjualan Reguler', 'amt' => 50000000, 'rt' => 'pnl', 'period' => '2026-11-01', 'status' => 'running', 'src' => 'excel_temp'],
            ['bu' => 'ccod', 'entity' => 'CCOD_SMG', 'cat' => 'revenue', 'code' => '4000-01-01', 'name' => 'Penjualan Reguler', 'amt' => 80000000, 'rt' => 'pnl', 'period' => '2026-11-01', 'status' => 'running', 'src' => 'excel_temp'],
            ['bu' => 'abc', 'entity' => 'MJSM', 'cat' => 'asset', 'code' => '1102', 'name' => 'Kas di Bank', 'amt' => 500000000, 'rt' => 'balance_sheet', 'period' => '2026-10-01', 'status' => 'final', 'src' => 'excel_upload'],
            ['bu' => 'abc', 'entity' => 'MJSM', 'cat' => 'liability', 'code' => '2101', 'name' => 'Hutang Dagang', 'amt' => 200000000, 'rt' => 'balance_sheet', 'period' => '2026-10-01', 'status' => 'final', 'src' => 'excel_upload'],
            ['bu' => 'abc', 'entity' => 'MJSM', 'cat' => 'equity', 'code' => '3101', 'name' => 'Modal', 'amt' => 300000000, 'rt' => 'balance_sheet', 'period' => '2026-10-01', 'status' => 'final', 'src' => 'excel_upload'],
            ['bu' => 'abc', 'entity' => 'MJSM', 'cat' => 'equity', 'code' => '3202', 'name' => 'Laba tahun berjalan', 'amt' => 0, 'rt' => 'balance_sheet', 'period' => '2026-10-01', 'status' => 'final', 'src' => 'excel_upload'],
        ] as $seed) {
            GlobalFinancialRecord::create([
                'business_unit_code' => $seed['bu'],
                'entity_code' => $seed['entity'],
                'period' => $seed['period'],
                'report_type' => $seed['rt'],
                'category' => $seed['cat'],
                'account_code' => $seed['code'],
                'account_name' => $seed['name'],
                'amount' => $seed['amt'],
                'status' => $seed['status'],
                'source_type' => $seed['src'],
            ]);
        }

        // Helper builders for ABC P&L, CCOD XML P&L, and Bank XLSX
        $makeAbc = function (string $revStr): string {
            $b = new Spreadsheet;
            $s = $b->getActiveSheet()->setTitle('Page 1');
            $s->setCellValue('B4', 'Description');
            $s->setCellValue('J4', 'SEMARANG');
            $s->setCellValue('N4', 'PEKALONGAN');
            $s->setCellValue('R4', 'CIREBON');
            $s->setCellValue('E8', 'Penjualan Reguler')->setCellValue('J8', $revStr);
            $s->setCellValue('C22', 'Distributor Buying Price (COGS)')->setCellValue('J22', '100.000.000,00');
            $s->setCellValue('B24', 'Total Cost of Goods Sold');
            $s->setCellValue('F30', 'Biaya Gaji + Tunjangan Tetap')->setCellValue('J30', '10.000.000,00');
            $s->setCellValue('B35', 'Total Operating Expenses');
            $p = sys_get_temp_dir().'/mjsm_abc_'.uniqid().'.xlsx';
            (new Xlsx($b))->save($p);

            return $p;
        };

        $makeCcodXml = fn (string $revStr): string => <<<XML
<?xml version="1.0"?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Worksheet ss:Name="Page 1"><Table>
  <Row ss:Index="3"><Cell ss:Index="2"><Data ss:Type="String">Profit &amp; Loss by Department</Data></Cell></Row>
  <Row ss:Index="5"><Cell ss:Index="2"><Data ss:Type="String">From 01 Nov 2026 to 30 Nov 2026</Data></Cell></Row>
  <Row ss:Index="7"><Cell ss:Index="1"><Data ss:Type="String">GL Account No.</Data></Cell></Row>
  <Row ss:Index="8"><Cell ss:Index="13"><Data ss:Type="String">CCOD SEMARANG</Data></Cell><Cell ss:Index="15"><Data ss:Type="String">CCOD PATI</Data></Cell></Row>
  <Row ss:Index="10"><Cell ss:Index="1"><Data ss:Type="String">4000-01-01</Data></Cell><Cell ss:Index="5"><Data ss:Type="String">Penjualan Reguler</Data></Cell><Cell ss:Index="13"><Data ss:Type="String">{$revStr}</Data></Cell></Row>
  <Row ss:Index="11"><Cell ss:Index="1"><Data ss:Type="String">5000</Data></Cell><Cell ss:Index="5"><Data ss:Type="String">Distributor Buying Price</Data></Cell><Cell ss:Index="13"><Data ss:Type="String">90.000.000,00</Data></Cell></Row>
  <Row ss:Index="12"><Cell ss:Index="1"><Data ss:Type="String">6000-01-001</Data></Cell><Cell ss:Index="5"><Data ss:Type="String">Biaya Gaji</Data></Cell><Cell ss:Index="13"><Data ss:Type="String">15.000.000,00</Data></Cell></Row>
 </Table></Worksheet>
</Workbook>
XML;

        $bankBook = new Spreadsheet;
        $bsSheet = $bankBook->getActiveSheet()->setTitle('BCA 238-8089089');
        $bsSheet->fromArray([
            ['NO REK', '238-8089089'],
            ['TGL', 'KETERANGAN', 'DEPO', 'DEBIT', 'KREDIT', 'SALDO', 'TGL PAYMENT KAS'],
            [46326, 'SALDO AKHIR OKT', null, 0, 0, 200000000, null],
            [46330, 'SETORAN', 'SMG', 0, 50000000, 250000000, 'Lap.Kas 04/11/2026'],
        ]);
        $bankPath = sys_get_temp_dir().'/mjsm_bank_'.uniqid().'.xlsx';
        (new Xlsx($bankBook))->save($bankPath);

        $abc1Path = $makeAbc('200.000.000,00');
        $abc2Path = $makeAbc('300.000.000,00');

        try {
            // 1. ABC-only update via mjsm: updates ABC, leaves CCOD (80M) intact
            $p1 = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
                'mode' => 'mjsm',
                'period' => '2026-11',
                'files' => [UploadedFile::fake()->createWithContent('PL NOVEMBER 2026.xlsx', (string) file_get_contents($abc1Path))],
            ])->assertOk()
                ->assertJsonPath('preview.business_unit_code', 'abc');

            $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
                'business_unit_code' => $p1->json('preview.business_unit_code'),
                'filename_label' => 'PL NOVEMBER 2026.xlsx',
                'mode' => 'mjsm',
                'records' => $p1->json('preview.records'),
            ])->assertOk();

            $this->assertEquals(200000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'abc')->whereDate('period', '2026-11-01')->where('category', 'revenue')->sum('amount'));
            $this->assertEquals(80000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'ccod')->whereDate('period', '2026-11-01')->where('category', 'revenue')->sum('amount'));

            // 2. CCOD-only update via mjsm: updates CCOD to 150M, leaves ABC (200M) intact
            $p2 = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
                'mode' => 'mjsm',
                'period' => '2026-11',
                'files' => [UploadedFile::fake()->createWithContent('PL ACCURATE CCOD NOV 2026.xls', $makeCcodXml('150.000.000,00'))],
            ])->assertOk()
                ->assertJsonPath('preview.business_unit_code', 'ccod');

            $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
                'business_unit_code' => $p2->json('preview.business_unit_code'),
                'filename_label' => 'PL ACCURATE CCOD NOV 2026.xls',
                'mode' => 'mjsm',
                'records' => $p2->json('preview.records'),
            ])->assertOk();

            $this->assertEquals(200000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'abc')->whereDate('period', '2026-11-01')->where('category', 'revenue')->sum('amount'));
            $this->assertEquals(150000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'ccod')->whereDate('period', '2026-11-01')->where('category', 'revenue')->sum('amount'));

            // 3. Combined update (ABC 300M + CCOD 250M + Bank +50M) updates both P&Ls AND combined Balance Sheet
            $p3 = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
                'mode' => 'mjsm',
                'period' => '2026-11',
                'files' => [
                    UploadedFile::fake()->createWithContent('PL NOVEMBER 2026.xlsx', (string) file_get_contents($abc2Path)),
                    UploadedFile::fake()->createWithContent('PL ACCURATE CCOD NOV 2026.xls', $makeCcodXml('250.000.000,00')),
                    UploadedFile::fake()->createWithContent('ALL BANK MJSM (ABC).xlsx', (string) file_get_contents($bankPath)),
                ],
            ])->assertOk()
                ->assertJsonPath('preview.business_unit_code', 'abc');

            $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
                'business_unit_code' => $p3->json('preview.business_unit_code'),
                'filename_label' => 'ALL MJSM NOV 2026',
                'mode' => 'mjsm',
                'records' => $p3->json('preview.records'),
            ])->assertOk();

            $this->assertEquals(300000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'abc')->whereDate('period', '2026-11-01')->where('report_type', 'pnl')->where('category', 'revenue')->sum('amount'));
            $this->assertEquals(250000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'ccod')->whereDate('period', '2026-11-01')->where('report_type', 'pnl')->where('category', 'revenue')->sum('amount'));
            // Combined Profit in BS 3202: ABC (300 - 100 - 10 = 190M) + CCOD (250 - 90 - 15 = 145M) = 335M
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-11-01',
                'report_type' => 'balance_sheet',
                'account_code' => '3202',
                'amount' => 335000000,
            ]);
            // Kas di Bank 1102: 500M + 50M = 550M
            $this->assertDatabaseHas('global_financial_records', [
                'business_unit_code' => 'abc',
                'entity_code' => 'MJSM',
                'period' => '2026-11-01',
                'report_type' => 'balance_sheet',
                'account_code' => '1102',
                'amount' => 550000000,
            ]);
        } finally {
            @unlink($abc1Path);
            @unlink($abc2Path);
            @unlink($bankPath);
        }
    }

    public function test_database_sync_records_are_not_labeled_sementara_even_when_status_is_running(): void
    {
        GlobalBusinessUnit::firstOrCreate(
            ['code' => 'iqos'],
            ['name' => 'IQOS', 'data_source' => 'database', 'sort_order' => 16, 'is_active' => true]
        );

        GlobalFinancialRecord::create([
            'business_unit_code' => 'iqos',
            'entity_code' => 'IQOS_RETAIL',
            'period' => '2026-11-01',
            'report_type' => 'pnl',
            'category' => 'revenue',
            'account_code' => '4001',
            'account_name' => 'Penjualan Reguler Retail Store',
            'amount' => 12500000,
            'status' => 'running',
            'source_type' => 'database_sync',
        ]);

        $pnlResp = $this->actingAs($this->superAdmin)->get(route('finance.pnl', [
            'business_unit' => 'iqos',
            'period' => '2026-11-01',
        ]));

        $pnlResp->assertOk()
            ->assertDontSee('November 2026 (Sementara)')
            ->assertSee('November 2026');
    }

    public function test_dkk_multi_file_parses_daily_gudang_audit_and_bank_without_double_counting(): void
    {
        // Neraca Okt 2026 di DB sebagai Stok Awal Nov (1014 + 1015 = 10.000.000)
        GlobalFinancialRecord::create([
            'business_unit_code' => 'dkk',
            'entity_code' => 'DKK',
            'period' => '2026-10-01',
            'report_type' => 'balance_sheet',
            'category' => 'asset',
            'account_code' => '1014',
            'account_name' => 'Stok Gudang',
            'amount' => 4000000,
            'status' => 'final',
            'source_type' => 'excel_upload',
        ]);
        GlobalFinancialRecord::create([
            'business_unit_code' => 'dkk',
            'entity_code' => 'DKK',
            'period' => '2026-10-01',
            'report_type' => 'balance_sheet',
            'category' => 'asset',
            'account_code' => '1015',
            'account_name' => 'Stok Bar & Dapur & Gelato',
            'amount' => 6000000,
            'status' => 'final',
            'source_type' => 'excel_upload',
        ]);

        // 1. Kas Kasir (omset 5.000.000)
        $kasirPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('kas kasir');
            $ws->fromArray([46327, 'pemasukan', 5000000, 0], null, 'A2');
        }, 'Kas Kasir DKK.xlsx');

        // 2. RINCIAN BULANAN BELANJA DAILY (BAR 1jt COGS, LAIN-LAIN 200rb OPEX)
        $rincianPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $bar = $ss->getActiveSheet();
            $bar->setTitle('BAR');
            $bar->fromArray(['', 'TGL', 'ITEM', 'QTY', 'TOTAL'], null, 'A4');
            $bar->fromArray(['', 46327, 'APEL', 1, 1000000], null, 'A5');

            $dapur = $ss->createSheet();
            $dapur->setTitle('DAPUR');
            $dapur->fromArray(['', 46327, 'TOMAT', 1, 500000], null, 'A5');

            $lain = $ss->createSheet();
            $lain->setTitle('LAIN-LAIN');
            $lain->fromArray(['', 46327, 'PARKIR', 1, 200000], null, 'A5');

            $oh = $ss->createSheet();
            $oh->setTitle('OVERHEAD');
            $oh->fromArray(['', 46327, 'BIZNET', 1, 100000], null, 'A5');
        }, 'RINCIAN BULANAN BELANJA DAILY NOVEMBER.xlsx');

        // 3. Daily mentah (harus otomatis di-skip karena RINCIAN DAILY sudah ada)
        $dailyRawPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $s00 = $ss->getActiveSheet();
            $s00->setTitle('00');
            $s00->fromArray(['', 'DKK-01', 'APEL', 'BAR'], null, 'A3');
            $sD = $ss->createSheet();
            $sD->setTitle('DAILY');
            $sD->fromArray(['', 46327, 'DKK-01', 'APEL', 'BAR', 1000000, 1, 'kg', 1000000], null, 'A5');
        }, 'Daily November.xlsx');

        // 4. RINCIAN GUDANG BESAR (BAHAN BAKU 2jt COGS, GELATO 500rb COGS, OTHER 300rb OPEX)
        $gdgPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $b = $ss->getActiveSheet();
            $b->setTitle('BAHAN BAKU');
            $b->fromArray(['', '', 46328, 'DAGING', 1, 2000000, 2000000], null, 'A6');

            $g = $ss->createSheet();
            $g->setTitle('GELATO');
            $g->fromArray(['', 46328, 'CHOCO', 1, 500000, 500000], null, 'A5');

            $o = $ss->createSheet();
            $o->setTitle('OTHER');
            $o->fromArray(['', 46328, 'MAMA LEMON', 1, 300000, 300000], null, 'A6');
        }, 'RINCIAN BULANAN GUDANG BESAR NOVEMBER.xlsx');

        // 5. Audit Stok (total akhir = 11.500.000 -> selisih Stok Awal 10jt - Akhir 11.5jt = -1.500.000 COGS)
        $auditPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $sg = $ss->getActiveSheet();
            $sg->setTitle('Stok Gudang DKK');
            $sg->fromArray([1, 'ITEM A', 1, 1, 'pcs', 500000, 10, 10], null, 'A7'); // 5.000.000

            $sk = $ss->createSheet();
            $sk->setTitle('Stok Kitchen ');
            $sk->fromArray(['', 'BAWANG', 'KG', 1000, 100000, 1000, 4500000], null, 'A7'); // 4.500.000

            $sb = $ss->createSheet();
            $sb->setTitle('Stok Bar');
            $sb->setCellValue('D5', 'SIRUP');
            $sb->setCellValue('I5', 1500000);

            $sl = $ss->createSheet();
            $sl->setTitle('Stok Gelato');
            $sl->setCellValue('B5', 'VANILA');
            $sl->setCellValue('F5', 500000);
        }, 'Laporan Hasil Audit DKK Cafe 1 Desember 2026.xlsx');

        // 6. Mutasi Bank (pelunasan Gaji Oktober 40jt harus di-skip; settlement blank-category 9jt di EDC BTN di-skip; gaji staf 1jt + lpg 600rb + listrik 400rb + bunga 50rb masuk)
        $bankPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $bca = $ss->getActiveSheet();
            $bca->setTitle('Ivan D. BCA (581)');
            $bca->fromArray(['Tgl.', 'Keterangan', '', 'Debit', 'Kredit'], null, 'A4');
            $bca->fromArray([46347, 'Biaya gaji dkk oktober', 'biaya gaji dkk oktober', 0, 40000000], null, 'A5');
            $bca->fromArray([46347, 'Biaya gaji staf', 'biaya gaji staf', 0, 1000000], null, 'A6');
            $bca->fromArray([46350, 'Biaya listrik oktober', 'biaya', 0, 400000], null, 'A7');
            $bca->fromArray([46355, 'Biaya LPG okt', 'biaya lpg', 0, 600000], null, 'A8');
            $bca->fromArray([46356, 'Bunga bank', 'bank', 50000, 0], null, 'A9');

            $btn = $ss->createSheet();
            $btn->setTitle('EDC BTN');
            $btn->fromArray(['Tanggal', 'Keterangan', '', 'Debit', 'Kredit'], null, 'A4');
            $btn->fromArray([46350, '', '', 0, 9000000], null, 'A5'); // blank cat sweep -> harus diabaikan
        }, 'Mutasi Bank DKK.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'dkk',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($kasirPath, 'Kas Kasir DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($rincianPath, 'RINCIAN BULANAN BELANJA DAILY NOVEMBER.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($dailyRawPath, 'Daily November.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($gdgPath, 'RINCIAN BULANAN GUDANG BESAR NOVEMBER.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($auditPath, 'Laporan Hasil Audit DKK Cafe 1 Desember 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bankPath, 'Mutasi Bank DKK.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        // Revenue: 5,000,000
        // COGS: 1,500,000 (Daily Bar+Dapur) + 2,500,000 (Gudang Besar) + 600,000 (LPG Bank) - 1,500,000 (Stock Adj) = 3,100,000
        // OPEX: 300,000 (Daily Lain+OH) + 300,000 (Packing Other) + 1,000,000 (Gaji Staf) + 400,000 (Listrik) = 2,000,000
        // Other Income: 50,000
        $this->assertEquals(5000000.0, $res->json('preview.summary.revenue'));
        $this->assertEquals(3100000.0, $res->json('preview.summary.cogs'));
        $this->assertEquals(2000000.0, $res->json('preview.summary.opex'));
        $this->assertEquals(50000.0, $res->json('preview.summary.other_income'));
        $this->assertStringContainsString('Daily November.xlsx otomatis dilewati', implode(' ', $res->json('preview.info')));
        $this->assertStringContainsString('40.000.000', implode(' ', $res->json('preview.info')));
    }

    public function test_fmcg_supports_laporan_biaya_mjp_xlsx_alongside_uid_extract(): void
    {
        $costPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('NOV 2026');
            $ws->setCellValue('A1', 'Laporan Biaya');
            $ws->setCellValue('A2', 'CV MJP Group (Unilever)');
            $ws->setCellValue('A3', 46327); // 2026-11-01

            $ws->fromArray([
                ['1. Pemalang GT & MT', null],
                ['Biaya Dari Kas Kecil', 35000000],
                ['Biaya Dari Bank ', 180000000],
                ['Gaji Staff ', 30000000],
                ['TOTAL', 245000000],
                [null, null],
                ['2. Randudongkal GT', null],
                ['Biaya Dari Kas Kecil', 20000000],
                ['Biaya Dari Bank ', 100000000],
                ['Gaji Staff ', 25000000],
                ['TOTAL', 145000000],
                [null, null],
                ['3. Banyumas GT', null],
                ['Biaya Dari Kas Kecil', 10000000],
                ['TOTAL', 10000000],
                [null, null],
                ['4. Purwokerto Lmt', null],
                ['Biaya Dari Bank', 150000000],
                ['TOTAL', 150000000],
                [null, null],
                ['5. Weleri', null],
                ['Gaji Staff', 24000000],
                ['TOTAL', 24000000],
                [null, null],
                ['6. Purworejo', null],
                ['Biaya Dari Kas Kecil', 38000000],
                ['TOTAL', 38000000],
                [null, null],
                ['7. Pekalongan', null],
                ['Biaya Dari Bank', 140000000],
                ['TOTAL', 140000000],
                [null, null],
                ['REKAP LAPORAN BIAYA CV MJP GROUP NOV 2026', null],
                ['NAMA DEPO', 'JUMLAH'],
                ['PEMALANG GT MT', 245000000],
                ['RANDUDONGKAL GT', 145000000],
                ['TOTAL', 752000000],
                [null, null],
                ['Kebumen Walls', null],
                ['Biaya Dari Kas Kecil', 58000000],
                ['Biaya Dari Bank ', 257000000],
                ['Gaji Staff ', 21000000],
                ['TOTAL', 336000000],
            ], null, 'A5');
        }, 'LAPORAN BIAYA NOV MJP.xlsx');

        $uidPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['DISTID;INVNUMBER;BILLING TYPE;INVDATE;GSV;DISCOUNT;TAX'], null, 'A1');
            $ws->fromArray(['15342449;INV01;SALES INVOICE;2026-11-10;500000000;10000000;53900000'], null, 'A2');
        }, 'UID Extract NOV BANYUMAS.xlsx');

        $wallsPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['DistID', 'DistName', 'INVNumber', 'Billing Type', 'INVDate', 'GSV', 'Discount', 'Tax'], null, 'A1');
            $ws->fromArray([18046674, 'MEKAR JAYA PERKASA IC', 'INV02', 'Cashmemo Normal', 46336, 250000000, 0, 27500000], null, 'A2');
        }, "Data Extract Nov'26.xlsx");

        // Simulasikan pernah ada placeholder gabungan MJP (Sementara) di DB yang harus dibersihkan otomatis saat omset per-depo masuk
        GlobalFinancialRecord::create([
            'business_unit_code' => 'fmcg',
            'entity_code' => 'MJP',
            'period' => '2026-11-01',
            'report_type' => 'pnl',
            'category' => 'revenue',
            'account_code' => '4000-01-001',
            'account_name' => 'Penjualan Gabungan Lama (Sementara)',
            'amount' => 999999999,
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);

        // 1. Gabungan UID Extract + Data Extract Wall's + LAPORAN BIAYA -> omset terpisah per depo (BMG=490jt, KBM=250jt), OPEX 1.088jt across 8 depos
        $combined = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'fmcg',
            'period' => '2026-11',
            'filter_period' => true,
            'files' => [
                new UploadedFile($uidPath, 'UID Extract NOV BANYUMAS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($wallsPath, "Data Extract Nov'26.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($costPath, 'LAPORAN BIAYA NOV MJP.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $combined->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(740000000.0, $combined->json('preview.summary.revenue'));
        $this->assertEquals(1088000000.0, $combined->json('preview.summary.opex'));

        $entities = collect($combined->json('preview.records'))->pluck('entity_code')->unique()->sort()->values()->all();
        $this->assertEquals(['BMG', 'KBM', 'PKL', 'PML_GT', 'PWJ', 'PWT', 'RDK', 'WLR'], $entities);

        // 2. Upload UID/Data Extract lebih dulu lalu upload LAPORAN BIAYA terpisah tidak saling menimpa & membersihkan placeholder MJP
        $uidOnly = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'fmcg',
            'period' => '2026-11',
            'filter_period' => true,
            'files' => [
                new UploadedFile($uidPath, 'UID Extract NOV BANYUMAS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($wallsPath, "Data Extract Nov'26.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ])->assertOk();

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'fmcg',
            'filename_label' => 'UID Extract NOV.xlsx',
            'mode' => 'fmcg',
            'records' => $uidOnly->json('preview.records'),
        ])->assertOk();

        $costOnly = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'fmcg',
            'period' => '2026-11',
            'filter_period' => true,
            'files' => [
                new UploadedFile($costPath, 'LAPORAN BIAYA NOV MJP.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ])->assertOk();

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'fmcg',
            'filename_label' => 'LAPORAN BIAYA NOV MJP.xlsx',
            'mode' => 'fmcg',
            'records' => $costOnly->json('preview.records'),
        ])->assertOk();

        $this->assertEquals(0.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('entity_code', 'MJP')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(490000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('entity_code', 'BMG')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(250000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('entity_code', 'KBM')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(336000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('entity_code', 'KBM')->where('category', 'opex')->sum('amount'));
        $this->assertEquals(1088000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('category', 'opex')->sum('amount'));
    }

    public function test_aqua_supports_underscore_dbe_headers_multisheet_bku_and_excludes_tax_payables(): void
    {
        $dbePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Id_Do', 'Tanggal_DO', 'szSTATUS', 'DPP', 'Pajak', 'Tipe_ItemOrder'], null, 'A1');
            $ws->fromArray(['047-1', '01/12/2026', 'Applied', 1200000, 132000, 'JUAL'], null, 'A2');
            $ws->fromArray(['047-2', '02/12/2026', 'Applied', 200000, 22000, 'RETUR'], null, 'A3');
            $ws->fromArray(['047-3', '02/12/2026', 'Draft', 999999, 100000, 'JUAL'], null, 'A4');
        }, 'DBE 1-5 DES 2026 MJS.xlsx');

        $bkuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $pivot = $ss->getActiveSheet();
            $pivot->setTitle('PIVOT');
            $pivot->setCellValue('A3', 'Sum of decAmount');

            $dataSheet = $ss->createSheet();
            $dataSheet->setTitle('Sheet');
            $dataSheet->fromArray(['szDocStatus', 'dtmDoc', 'BKU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $dataSheet->fromArray(['Applied', 46357, 'OUT', '811003', 500000, 'BBM'], null, 'A2');
            $dataSheet->fromArray(['Applied', 46357, 'OUT', '310801', 1233109419, 'PPN TERUTANG'], null, 'A3');
            $dataSheet->fromArray(['Applied', 46357, 'OUT', '310805', 203223800, 'PPH PSL 25 TERUTANG'], null, 'A4');
        }, '11. BKU - BTU MJS NOV 2026.xlsx');

        $res = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'aqua',
            'period' => '2026-12',
            'filter_period' => true,
            'files' => [
                new UploadedFile($dbePath, 'DBE 1-5 DES 2026 MJS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bkuPath, '11. BKU - BTU MJS NOV 2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(1000000.0, $res->json('preview.summary.revenue'));
        $this->assertEquals(500000.0, $res->json('preview.summary.opex'));
        $this->assertStringContainsString('3108xx', implode(' ', $res->json('preview.warnings')));
    }

    public function test_commit_preserves_other_categories_when_uploading_aqua_bku_without_dbe(): void
    {
        // 1. Upload DBE (revenue) lebih dulu
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => 'DBE NOV 2026.xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'revenue',
                    'account_code' => '4000-01-001',
                    'account_name' => 'Penjualan AQUA (DPP Sementara)',
                    'amount' => 51253821365.09,
                ],
            ],
        ])->assertOk();

        // 2. Upload BKU (opex) saja secara terpisah tidak menghapus revenue MJS yang sudah ada
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => '11. BKU - BTU MJS NOV 2026.xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'opex',
                    'account_code' => '821001',
                    'account_name' => '821001 - GAJI DAN TUNJANGAN',
                    'amount' => 3588829193,
                ],
            ],
        ])->assertOk();

        // 3. Upload BKU lagi mengganti opex lama (bukan dobel) dan tetap menjaga revenue
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => '11. BKU - BTU MJS NOV 2026 (Revisi).xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'opex',
                    'account_code' => '821001',
                    'account_name' => '821001 - GAJI DAN TUNJANGAN',
                    'amount' => 9589105373,
                ],
            ],
        ])->assertOk();

        $this->assertEquals(51253821365.09, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('entity_code', 'MJS')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(9589105373.0, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('entity_code', 'MJS')->where('category', 'opex')->sum('amount'));
    }

    public function test_temp_import_rollback_preserves_other_categories_and_newer_uploads(): void
    {
        // 1. Commit DBE (revenue) dan BKU v1 (opex)
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => 'DBE MJS NOV 2026.xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'revenue',
                    'account_code' => '400001',
                    'account_name' => 'Penjualan AQUA (DBE DPP)',
                    'amount' => 50000000,
                ],
            ],
        ])->assertOk();

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => 'BKU_v1.xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'opex',
                    'account_code' => '821001',
                    'account_name' => 'Gaji v1',
                    'amount' => 1000000,
                ],
            ],
        ])->assertOk();

        // 2. Upload revisi BKU_v2.xlsx dengan nama file berbeda (menimpa opex v1)
        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'aqua',
            'filename_label' => 'BKU_v2.xlsx',
            'mode' => 'aqua',
            'records' => [
                [
                    'entity_code' => 'MJS',
                    'period' => '2026-11-01',
                    'report_type' => 'pnl',
                    'category' => 'opex',
                    'account_code' => '821001',
                    'account_name' => 'Gaji v2',
                    'amount' => 2500000,
                ],
            ],
        ])->assertOk();

        $oldBkuLog = GlobalIngestionLog::where('filename', 'BKU_v1.xlsx')->firstOrFail();
        $newBkuLog = GlobalIngestionLog::where('filename', 'BKU_v2.xlsx')->firstOrFail();

        // Hapus log BKU lama (nama file berbeda) tidak boleh menghapus BKU v2 maupun DBE revenue
        $this->actingAs($this->superAdmin)
            ->delete(route('finance.sync.delete-log', $oldBkuLog->id))
            ->assertRedirect();

        $this->assertEquals(50000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(2500000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('category', 'opex')->sum('amount'));

        // Hapus log BKU terbaru hanya menghapus opex dan tetap menjaga DBE revenue
        $this->actingAs($this->superAdmin)
            ->delete(route('finance.sync.delete-log', $newBkuLog->id))
            ->assertRedirect();

        $this->assertEquals(50000000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('category', 'revenue')->sum('amount'));
        $this->assertEquals(0.0, (float) GlobalFinancialRecord::where('business_unit_code', 'aqua')->where('category', 'opex')->sum('amount'));
    }

    public function test_xtrans_oa_list_preview_and_commit_parses_galon_and_sps_without_double_counting(): void
    {
        $galonPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $summary = $ss->getActiveSheet();
            $summary->setTitle('Summary Omset');
            $summary->setCellValue('A1', 'Summary');

            $master = $ss->createSheet();
            $master->setTitle('Master Data');
            $master->setCellValue('A1', 'PT Mekar Jaya Xtrans Jaya');
            $master->setCellValue('A3', 'Periode November 2026');
            // Header total pada baris 3 tidak boleh ikut terhitung ulang
            $master->setCellValue('K3', 999999999);
            $master->setCellValue('L3', 999999999);

            $master->fromArray(
                ['No', 'Nama Produk', 'No. Pol', 'Driver', 'Srt Jln', 'Tgl', 'NO CO.', 'Tujuan', 'Varian', 'O A', 'Total', 'BORONGAN'],
                null,
                'A5'
            );
            $master->fromArray([1, 'GALLON AQUA', 'G 8202 OA', 'MERGO', '5072', 46327, '220', 'WNSMJN', 1008, 1766.02, 2000000, 1000000], null, 'A6');
            $master->fromArray([2, 'RETUR AQUA BOTOL KOSONG', 'G 8202 OA', 'MERGO', '5073', 46328, '221', 'WNSMJN', 1008, 500, 500000, 0], null, 'A7');
            // Baris bulan Desember harus tersaring saat filter_period=1
            $master->fromArray([3, 'GALLON AQUA', 'G 8202 OA', 'MERGO', '5074', 46357, '222', 'WNSMJN', 1008, 500, 8000000, 4000000], null, 'A8');
        }, '2026 11 NOVEMBER MJX OA List Galon.xlsx');

        $spsPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $summary = $ss->getActiveSheet();
            $summary->setTitle('Summary Borongan');
            $summary->setCellValue('A1', 'Summary');

            $master = $ss->createSheet();
            $master->setTitle('Master Data');
            $master->fromArray(
                ['No', 'Nama Produk', 'No. Pol', 'Driver', 'Srt Jln', 'Tgl', 'NO CO.', 'Tujuan', 'Varian', 'OA', 'Total', 'BORONGAN'],
                null,
                'A5'
            );
            $master->fromArray([1, 'AQUA 550ML', 'B 9157 UEW', 'HARIS', '9051', 46337, '905', 'KNGPRW', 1560, 1688, 3000000, 1500000], null, 'A6');
            $master->fromArray([2, 'VIT 200ML', 'B 9157 UEW', 'HARIS', '9052', 46340, '906', 'AMBMJN', 2800, 1200, 1500000, 700000], null, 'A7');
        }, '2026 11 NOVEMBER MJX OA LIST SPS.xlsx');

        $previewRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'xtrans',
            'period' => '2026-11',
            'filter_period' => '1',
            'files' => [
                new UploadedFile($galonPath, '2026 11 NOVEMBER MJX OA List Galon.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($spsPath, '2026 11 NOVEMBER MJX OA LIST SPS.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $previewRes->assertOk();
        $preview = $previewRes->json('preview');
        $this->assertSame('xtrans', $preview['business_unit_code']);
        $this->assertEquals(7000000.0, (float) $preview['summary']['revenue']);
        $this->assertEquals(3200000.0, (float) $preview['summary']['cogs']);
        $this->assertEquals(3800000.0, (float) $preview['summary']['gross_profit']);

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'xtrans',
            'filename_label' => $preview['filename_label'],
            'mode' => 'xtrans',
            'records' => $preview['records'],
        ])->assertOk();

        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-11-01',
            'category' => 'revenue',
            'account_code' => '4000-03',
            'amount' => 2000000,
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);
        $this->assertDatabaseHas('global_financial_records', [
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-11-01',
            'category' => 'cogs',
            'account_code' => '5000-001',
            'amount' => 1500000,
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);

        @unlink($galonPath);
        @unlink($spsPath);

        // Uji juga kedua berkas real November Xtrans jika tersedia di disk lokal
        $realGalon = 'D:/Excel Global Fa/Satu Pintu & Xtrans/2026 11 NOVEMBER MJX OA List Galon.xlsx';
        $realSps = 'D:/Excel Global Fa/Satu Pintu & Xtrans/2026 11 NOVEMBER MJX OA LIST SPS.xlsx';
        if (file_exists($realGalon) && file_exists($realSps)) {
            $realRes = app(TempImportService::class)->previewTempImport('xtrans', [
                ['path' => $realGalon, 'name' => basename($realGalon)],
                ['path' => $realSps, 'name' => basename($realSps)],
            ], ['period' => '2026-11', 'filter_period' => true]);

            $this->assertEqualsWithDelta(3792182674.12, (float) $realRes['summary']['revenue'], 1.0);
            $this->assertEqualsWithDelta(1876197967.00, (float) $realRes['summary']['cogs'], 1.0);
        }
    }

    public function test_xtrans_four_file_bundle_excludes_driver_borongan_and_internal_petty_cash_transfers(): void
    {
        $galonPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $master = $ss->getActiveSheet();
            $master->setTitle('Master Data');
            $master->fromArray(
                ['No', 'Nama Produk', 'No. Pol', 'Driver', 'Srt Jln', 'Tgl', 'NO CO.', 'Tujuan', 'Varian', 'O A', 'Total', 'BORONGAN'],
                null,
                'A5'
            );
            $master->fromArray([1, 'GALLON AQUA', 'G 8940 OA', 'NGADIMAN', '5072', 46328, '220', 'WNSKJN', 1008, 1700, 3000000, 1605000], null, 'A6');
        }, 'OA List Galon.xlsx');

        $briPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'PT. MEKAR JAYA X-TRANS JAYA');
            $nov->setCellValue('A2', 'LAPORAN KAS BRI');
            $nov->fromArray(['Tanggal', 'ARMADA', 'DRIVER', 'RUTE', 'SJ', 'Tanggal', 'Transaksi', 'Transaksi', 'Debet', 0, 'SALDO'], null, 'A5');
            // Saldo masuk & transfer internal kas kecil harus dikecualikan
            $nov->fromArray([46327, "SALDO OKT '26", "SALDO OKT '26", "SALDO OKT '26", '', 46327, 'Saldo Awal', 'Saldo Awal', 60000000, 0, 60000000], null, 'A6');
            $nov->fromArray([46328, 'KAS KECIL', 'KAS KECIL', 'KAS KECIL', '', 46328, 'ORET2ANVIAAGUNG', 'ORET2AN', 0, 1500000, 58500000], null, 'A7');
            // Borongan rute supir harus dikecualikan karena sudah masuk dari OA List
            $nov->fromArray([46328, 'G8940OA', 'NGADIMAN', 'WBKJEN', '', 46328, 'G8940OAWBKJENNGADIMAN', 'IFT_TO_NGADIMAN', 0, 1605000, 56895000], null, 'A8');
            // Biaya armada (COGS) & Biaya Umum (OPEX) & Adm Bank (Other Expense) harus masuk
            $nov->fromArray([46328, 'G8241OA', 'HENDRA', 'BIAYA ARMADA', 'BIAYA ARMADA', 46328, 'BEARING + FILTER SOLAR', '', 0, 400000, 56495000], null, 'A9');
            $nov->fromArray([46329, 'BIAYA UMUM', 'BIAYA UMUM', 'BIAYA UMUM', '', 46329, 'BIAYA UMUMGAJIADMXTRANSVIAHO', '', 0, 2000000, 54495000], null, 'A10');
            $nov->fromArray([46329, 'ADM BI FAST', 'ADM BI FAST', 'ADM BI FAST', '', 46329, 'BFST139000', '', 0, 2500, 54492500], null, 'A11');

            // Sheet duplikat NOV '26 (2) tidak boleh ikut dihitung ganda
            $dup = clone $nov;
            $dup->setTitle("NOV '26 (2)");
            $ss->addSheet($dup);
        }, 'LAP KAS NOV 26 TITIE.xlsx');

        $kasKecilPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'CV. MEKAR JAYA X-TRANS');
            $nov->setCellValue('A2', 'LAPORAN KAS KECIL');
            $nov->fromArray(['TANGGAL ', 'KETERANGAN', 'ARMADA', 'DRIVER', 'D', 'K', 'SALDO'], null, 'A6');
            // Masuk kas dari BRI tidak boleh dihitung
            $nov->fromArray([46328, 'KAS', 'BRI', 'XTRANS', 1500000, 0, 1500000], null, 'A7');
            // Pengeluaran harian Kas Kecil masuk P&L
            $nov->fromArray([46328, 'STORING TEGAL REM MACET', 'G 8291 OA', 'YUNIAR', 0, 450000, 1050000], null, 'A8');
            $nov->fromArray([46329, 'TAG LISTRIK XTRANS SETONO VIA HO', 'BIAYA UMUM', 'HO', 0, 200000, 850000], null, 'A9');
        }, 'LAP KAS KECIL NOV 26NEW.xlsx');

        $previewRes = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'xtrans',
            'period' => '2026-11',
            'filter_period' => '1',
            'files' => [
                new UploadedFile($galonPath, 'OA List Galon.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($briPath, 'LAP KAS NOV 26 TITIE.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($kasKecilPath, 'LAP KAS KECIL NOV 26NEW.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $previewRes->assertOk();
        $preview = $previewRes->json('preview');
        // Revenue: 3.000.000
        $this->assertEquals(3000000.0, (float) $preview['summary']['revenue']);
        // COGS: 1.605.000 (borongan OA saja, bukan 2x!) + 400.000 (onderdil BRI) + 450.000 (storing Kas Kecil) = 2.455.000
        $this->assertEquals(2455000.0, (float) $preview['summary']['cogs']);
        // OPEX: 2.000.000 (gaji BRI) + 200.000 (listrik Kas Kecil) = 2.200.000
        $this->assertEquals(2200000.0, (float) $preview['summary']['opex']);
        // Other Expense: 2.500 (Adm BI Fast)
        $this->assertEquals(2500.0, (float) $preview['summary']['other_expense']);

        @unlink($galonPath);
        @unlink($briPath);
        @unlink($kasKecilPath);

        // Verifikasi juga gabungan keempat berkas asli November Xtrans jika tersedia di disk lokal
        $realFiles = [
            'D:/Excel Global Fa/Satu Pintu & Xtrans/2026 11 NOVEMBER MJX OA List Galon.xlsx',
            'D:/Excel Global Fa/Satu Pintu & Xtrans/2026 11 NOVEMBER MJX OA LIST SPS.xlsx',
            "D:/Excel Global Fa/Satu Pintu & Xtrans/LAP KAS NOV  '26 TITIE.xlsx",
            "D:/Excel Global Fa/Satu Pintu & Xtrans/LAP KAS KECIL NOV '26NEW (1).xlsx",
        ];
        if (collect($realFiles)->every(fn (string $p): bool => file_exists($p))) {
            $bundleRes = app(TempImportService::class)->previewTempImport(
                'xtrans',
                array_map(fn (string $p): array => ['path' => $p, 'name' => basename($p)], $realFiles),
                ['period' => '2026-11', 'filter_period' => true]
            );

            $this->assertEqualsWithDelta(3792182674.12, (float) $bundleRes['summary']['revenue'], 1.0);
            $this->assertGreaterThan(1876197967.0, (float) $bundleRes['summary']['cogs']);
            $this->assertGreaterThan(400000000.0, (float) $bundleRes['summary']['opex']);
            $this->assertGreaterThan(0.0, (float) $bundleRes['summary']['other_expense']);
        }
    }

    public function test_consolidated_pnl_merges_temp_and_final_accounts_ignoring_spacing_differences(): void
    {
        GlobalFinancialRecord::create([
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'category' => 'revenue',
            'account_code' => '4000-01',
            'account_name' => 'Pendapatan Ekspedisi -  SPS Aqua',
            'amount' => 990000000,
            'status' => 'final',
            'source_type' => 'excel_upload',
        ]);
        GlobalFinancialRecord::create([
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-10-01',
            'report_type' => 'pnl',
            'category' => 'cogs',
            'account_code' => '5000-005',
            'account_name' => 'COGS - Biaya Borongan- Galon Aqua Botol Kosong',
            'amount' => 150000000,
            'status' => 'final',
            'source_type' => 'excel_upload',
        ]);

        GlobalFinancialRecord::create([
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-11-01',
            'report_type' => 'pnl',
            'category' => 'revenue',
            'account_code' => '4000-01',
            'account_name' => 'Pendapatan Ekspedisi - SPS Aqua',
            'amount' => 818000000,
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);
        GlobalFinancialRecord::create([
            'business_unit_code' => 'xtrans',
            'entity_code' => 'XTRANS',
            'period' => '2026-11-01',
            'report_type' => 'pnl',
            'category' => 'cogs',
            'account_code' => '5000-005',
            'account_name' => 'COGS - Biaya Borongan - Galon Aqua Botol Kosong',
            'amount' => 120000000,
            'status' => 'running',
            'source_type' => 'excel_temp',
        ]);

        $pnl = app(ConsolidationReportService::class)->getConsolidatedPnl('2026-11-01', 'xtrans');

        $revItems = $pnl['sections']['revenue']['items'];
        $cogsItems = $pnl['sections']['cogs']['items'];

        $this->assertCount(1, $revItems);
        $this->assertEquals(818000000.0, $revItems[0]['current_amount']);
        $this->assertEquals(990000000.0, $revItems[0]['previous_amount']);
        $this->assertSame('Pendapatan Ekspedisi - SPS Aqua', $revItems[0]['account_name']);

        $this->assertCount(1, $cogsItems);
        $this->assertEquals(120000000.0, $cogsItems[0]['current_amount']);
        $this->assertEquals(150000000.0, $cogsItems[0]['previous_amount']);
    }

    public function test_xtrans_four_file_bundle_generates_raw_temp_balance_sheet_without_forcing_plug_account(): void
    {
        // Seed Oktober 2026 Neraca Xtrans termasuk kode/nama rumus lawas '=[3]BS Det.'!A7..A97
        $prevRows = [
            ['asset', "='[3]BS Det.'!A7", "='[3]BS Det.'!B7", 366177.0],
            ['asset', "='[3]BS Det.'!A14", "='[3]BS Det.'!B14", 753398183.10],
            ['asset', "='[3]BS Det.'!A22", "='[3]BS Det.'!B22", 5476614885.70],
            ['asset', "='[3]BS Det.'!A97", "='[3]BS Det.'!B97", 62605748635.52],
            ['liability', 'H', 'Hutang Dagang', 4395188765.07],
            ['liability', 'K', 'Hutang Jangka Panjang', 11350572397.71],
            ['equity', 'M', 'Retained earning & Adj', 54501418400.00],
            ['equity', null, 'Current year income', -1411051681.46],
        ];

        foreach ($prevRows as [$cat, $code, $name, $amount]) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'xtrans',
                'entity_code' => 'XTRANS',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => $cat,
                'account_code' => $code,
                'account_name' => $name,
                'amount' => $amount,
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]);
        }

        $oaPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $master = $ss->getActiveSheet();
            $master->setTitle('Master Data');
            $master->fromArray(
                ['No', 'Nama Produk', 'No. Pol', 'Driver', 'Srt Jln', 'Tgl', 'NO CO.', 'Tujuan', 'Varian', 'O A', 'Total', 'BORONGAN'],
                null,
                'A5'
            );
            $master->fromArray([1, 'GALLON AQUA', 'G 8940 OA', 'NGADIMAN', '5072', 46328, '220', 'WNSKJN', 1008, 1700, 10000000, 4000000], null, 'A6');
        }, 'OA List Galon BS.xlsx');

        $briPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'PT. MEKAR JAYA X-TRANS JAYA');
            $nov->setCellValue('A2', 'LAPORAN KAS BRI');
            $nov->fromArray(['Tanggal', 'ARMADA', 'DRIVER', 'RUTE', 'SJ', 'Tanggal', 'Transaksi', 'Transaksi', 'Debet', 0, 'SALDO'], null, 'A5');
            $nov->fromArray([46327, "SALDO OKT '26", "SALDO OKT '26", "SALDO OKT '26", '', 46327, 'Saldo Awal', 'Saldo Awal', 60000000, 0, 60000000], null, 'A6');
            $nov->fromArray([46328, 'BRI KAS', 'BRI KAS', 'BRI KAS', '', 46328, 'DROPPING PUSAT', '', 50000000, 0, 110000000], null, 'A7');
            $nov->fromArray([46328, 'PENDAPATAN LAIN2', 'PENDAPATAN LAIN2', 'PENDAPATAN LAIN2', '', 46328, 'PELUNASAN CUSTOMER', '', 3000000, 0, 113000000], null, 'A8');
            $nov->fromArray([46329, 'BIAYA UMUM', 'BIAYA UMUM', 'BIAYA UMUM', '', 46329, 'BIAYA UMUMGAJIADMXTRANSVIAHO', '', 0, 1000000, 112000000], null, 'A9');
        }, 'LAP KAS NOV 26 TITIE BS.xlsx');

        $kasKecilPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'CV. MEKAR JAYA X-TRANS');
            $nov->setCellValue('A2', 'LAPORAN KAS KECIL');
            $nov->fromArray(['TANGGAL ', 'KETERANGAN', 'ARMADA', 'DRIVER', 'D', 'K', 'SALDO'], null, 'A6');
            $nov->fromArray([46327, "SALDO KAS KECIL BULAN OKT '26", 'BRI', 'XTRANS', 366177, 0, 366177], null, 'A7');
            $nov->fromArray([46328, 'TAMBAL BAN', 'G 8291 OA', 'YUNIAR', 0, 100000, 266177], null, 'A8');
        }, 'LAP KAS KECIL NOV 26 BS.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('xtrans', [
            ['path' => $oaPath, 'name' => basename($oaPath)],
            ['path' => $briPath, 'name' => basename($briPath)],
            ['path' => $kasKecilPath, 'name' => basename($kasKecilPath)],
        ], ['period' => '2026-11', 'filter_period' => true]);

        $bsRecords = collect($preview['records'])->where('report_type', 'balance_sheet')->values();
        $this->assertTrue($bsRecords->isNotEmpty());

        // Tidak boleh ada akun penyeimbang/plug buatan; selisih asli akibat dropping Rp 50 jt + 4 jt borongan belum cair tetap terlihat
        $this->assertNull($bsRecords->firstWhere('account_code', 'A.2-TEMP'));

        $kasKecil = $bsRecords->firstWhere('account_code', 'A.1');
        $bank = $bsRecords->firstWhere('account_code', 'A.2');
        $piutang = $bsRecords->firstWhere('account_code', 'B');
        $income = $bsRecords->firstWhere('account_name', 'Current year income');

        $this->assertNotNull($kasKecil);
        $this->assertEqualsWithDelta(266177.0, (float) $kasKecil['amount'], 0.01);
        $this->assertEqualsWithDelta(753398183.10 + 52000000.0, (float) $bank['amount'], 0.01);
        $this->assertEqualsWithDelta(5476614885.70 + 10000000.0 - 3000000.0, (float) $piutang['amount'], 0.01);
        // Net profit = 10.000.000 - 4.000.000 - 1.000.000 - 100.000 = 4.900.000
        $this->assertEqualsWithDelta(-1411051681.46 + 4900000.0, (float) $income['amount'], 0.01);

        // Selisih asli = Aktiva (+58.900.000) - Ekuitas (+4.900.000) = +54.000.000
        $naturalDiff = (float) $preview['summary']['asset'] - ((float) $preview['summary']['liability'] + (float) $preview['summary']['equity']);
        $this->assertEqualsWithDelta(54000000.0, $naturalDiff, 0.01);

        // Simpan ke DB dan pastikan ConsolidationReportService menampilkan is_balanced = false (ADA SELISIH) tanpa skeleton rumus '='
        app(TempImportService::class)->commitTempRecords('xtrans', $preview['records'], 'Xtrans Nov Temp');
        $bsReport = app(ConsolidationReportService::class)->getConsolidatedBalanceSheet('2026-11-01', 'xtrans');
        $this->assertFalse($bsReport['is_balanced']);
        $this->assertTrue($bsReport['has_temp_data']);
        $this->assertFalse($bsReport['assets']['items']->contains(fn ($item): bool => str_starts_with((string) $item->account_name, '=')));

        @unlink($oaPath);
        @unlink($briPath);
        @unlink($kasKecilPath);
    }

    public function test_xtrans_cash_classification_captures_laka_interest_meal_and_parts_accurately(): void
    {
        $briPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'PT. MEKAR JAYA X-TRANS JAYA');
            $nov->setCellValue('A2', 'LAPORAN KAS BRI');
            $nov->fromArray(['Tanggal', 'ARMADA', 'DRIVER', 'RUTE', 'SJ', 'Tanggal', 'Transaksi', 'Transaksi', 'Debet', 0, 'SALDO'], null, 'A5');
            $nov->fromArray([46327, "SALDO OKT '26", "SALDO OKT '26", "SALDO OKT '26", '', 46327, 'Saldo Awal', 'Saldo Awal', 50000000, 0, 50000000], null, 'A6');
            // Bunga bank Debet -> 9000-001
            $nov->fromArray([46335, 'INTEREST ON ACCOUNT', 'INTEREST ON ACCOUNT', 'INTEREST ON ACCOUNT', 'INTEREST ON ACCOUNT', 46335, 'Interest on Account', 'Interest on Account', 68268, 0, 50068268], null, 'A7');
            // LAKA pada RUTE=LAKA/SJ=LAKA tidak boleh ter-skip -> 6000-02-038
            $nov->fromArray([46336, 'G8203OA', 'ABU SHOLEH', 'LAKA', 'LAKA', 46336, 'AKOMODASI LAKA', '', 0, 1500000, 48568268], null, 'A8');
            // TKBM pada deskripsi tanpa BIAYA di RUTE -> 5000-013
            $nov->fromArray([46336, 'G9477OA', 'ZAENAL', 'MGLGSLTG', 'MGLGSLTG', 46336, 'G9477OATKBMMGLGSLTG9NOVZAENAL', '', 0, 370000, 48198268], null, 'A9');
            // Uang makan montir -> 6000-01-004
            $nov->fromArray([46337, 'BIAYA UMUM', 'BIAYA UMUM', 'BIAYA UMUM', '', 46337, 'BIAYA UMUMUMMNTRWB22OKTSD3NOVVRM', '', 0, 330000, 47868268], null, 'A10');
            // SLF & PBG Garasi tidak boleh masuk 6000-02-019 Biaya Pajak
            $nov->fromArray([46337, 'BIAYA UMUM', 'BIAYA UMUM', 'BIAYA UMUM', '', 46337, 'BIAYA UMUMBI SLF N PBGGARASISETONOVIAHO', '', 0, 49522000, -1653732], null, 'A11');
            // RINGSOLAR -> 5000-700 (bukan BBM 5000-011), DAFTAR BARCODE BBM -> 5000-016 (bukan BBM 5000-011), 3LTROLI HDRLS -> 5000-700
            $nov->fromArray([46338, 'G8283OA', 'RATNOM', 'BIAYA ARMADA', 'BIAYA ARMADA', 46338, 'G8283OARINGSOLAR30NOVVIARATNOM', '', 0, 40000, -1693732], null, 'A12');
            $nov->fromArray([46338, 'G9064OA', 'HAMDI', 'BIAYA ARMADA', 'BIAYA ARMADA', 46338, 'BI DAFTAR BARCODE BBM SOLAR', '', 0, 200000, -1893732], null, 'A13');
            $nov->fromArray([46338, 'G9477OA', 'ZAENAL', 'BIAYA ARMADA', 'BIAYA ARMADA', 46338, 'G9477OA3LTROLI HDRLS13NOVZAENAL', '', 0, 126000, -2019732], null, 'A14');
        }, 'LAP KAS BRI XTRANS EDGE.xlsx');

        $kasKecilPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'CV. MEKAR JAYA X-TRANS');
            $nov->setCellValue('A2', 'LAPORAN KAS KECIL');
            $nov->fromArray(['TANGGAL ', 'KETERANGAN', 'ARMADA', 'DRIVER', 'D', 'K', 'SALDO'], null, 'A6');
            // FILTER SOLAR -> 5000-700, LAS KARBIT TANGKI SOLAR -> 5000-016, CEK FISIK -> 5000-017, MATERAI -> 6000-02-015
            $nov->fromArray([46335, 'FILTER SOLAR ATAS + BP FILTER SOLAR', 'G 8194 OA', 'SUPIR', 0, 185000, 815000], null, 'A7');
            $nov->fromArray([46336, 'LAS KARBIT TANGKI SOLAR', 'G 9021 OA', 'SUPIR', 0, 50000, 765000], null, 'A8');
            $nov->fromArray([46337, 'BI CEK FISIK ARMADA VIA HO', 'G 9028 OA', 'HO', 0, 150000, 615000], null, 'A9');
            $nov->fromArray([46338, '50LBR MATERAI @10RB + PARKR 2RB', 'BIAYA UMUM', 'HO', 0, 502000, 113000], null, 'A10');
        }, 'LAP KAS KECIL XTRANS EDGE.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('xtrans', [
            ['path' => $briPath, 'name' => basename($briPath)],
            ['path' => $kasKecilPath, 'name' => basename($kasKecilPath)],
        ], ['period' => '2026-11', 'filter_period' => true]);

        $pnl = collect($preview['records'])->where('report_type', 'pnl')->keyBy('account_code');

        $this->assertEquals(68268.0, (float) ($pnl->get('9000-001')['amount'] ?? 0));
        $this->assertEquals(1500000.0, (float) ($pnl->get('6000-02-038')['amount'] ?? 0));
        $this->assertEquals(370000.0, (float) ($pnl->get('5000-013')['amount'] ?? 0));
        $this->assertEquals(330000.0, (float) ($pnl->get('6000-01-004')['amount'] ?? 0));
        $this->assertEquals(49522000.0, (float) ($pnl->get('6000-02-034')['amount'] ?? 0));
        $this->assertNull($pnl->get('6000-02-019'));
        $this->assertNull($pnl->get('5000-011'));
        $this->assertEquals(351000.0, (float) ($pnl->get('5000-700')['amount'] ?? 0));
        $this->assertEquals(250000.0, (float) ($pnl->get('5000-016')['amount'] ?? 0));
        $this->assertEquals(150000.0, (float) ($pnl->get('5000-017')['amount'] ?? 0));
        $this->assertEquals(502000.0, (float) ($pnl->get('6000-02-015')['amount'] ?? 0));

        @unlink($briPath);
        @unlink($kasKecilPath);
    }

    public function test_xtrans_temp_import_merges_extra_bank_mutation_workbook_without_double_counting(): void
    {
        $prevRows = [
            ['asset', 'A.1', 'Kas Kecil dan Kas Besar', 366177.0],
            ['asset', 'A.2', 'Kas Di Bank', 753398183.10],
            ['asset', 'B', 'Piutang Dagang', 5476614885.70],
            ['asset', 'E', 'Harta lancar lainnya', 3287825124.39],
            ['asset', 'G', 'Aktiva Tetap & Akumulasi Penyusutannya', 62605748635.52],
            ['liability', 'H', 'Hutang Dagang', 4395188765.07],
            ['liability', 'K', 'Hutang Jangka Panjang', 11350572397.71],
            ['equity', 'M', 'Retained earning & Adj', 57789243524.39],
            ['equity', null, 'Current year income', -1411051681.46],
        ];

        foreach ($prevRows as [$cat, $code, $name, $amount]) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'xtrans',
                'entity_code' => 'XTRANS',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => $cat,
                'account_code' => $code,
                'account_name' => $name,
                'amount' => $amount,
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]);
        }

        $oaPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $master = $ss->getActiveSheet();
            $master->setTitle('Master Data');
            $master->fromArray(
                ['No', 'Nama Produk', 'No. Pol', 'Driver', 'Srt Jln', 'Tgl', 'NO CO.', 'Tujuan', 'Varian', 'O A', 'Total', 'BORONGAN'],
                null,
                'A5'
            );
            $master->fromArray([1, 'GALLON AQUA', 'G 8940 OA', 'NGADIMAN', '5072', 46328, '220', 'WNSKJN', 1008, 1700, 10000000, 4000000], null, 'A6');
        }, 'OA List ExtraBank.xlsx');

        $briPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'PT. MEKAR JAYA X-TRANS JAYA');
            $nov->setCellValue('A2', 'LAPORAN KAS BRI');
            $nov->fromArray(['Tanggal', 'ARMADA', 'DRIVER', 'RUTE', 'SJ', 'Tanggal', 'Transaksi', 'Transaksi', 'Debet', 0, 'SALDO'], null, 'A5');
            $nov->fromArray([46327, "SALDO OKT '26", "SALDO OKT '26", "SALDO OKT '26", '', 46327, 'Saldo Awal', 'Saldo Awal', 60000000, 0, 60000000], null, 'A6');
            // Dropping masuk 50 jt + pelunasan customer 2 jt - biaya 1 jt -> delta BRI 9560 = +51 jt
            $nov->fromArray([46328, 'BRI KAS', 'BRI KAS', 'BRI KAS', '', 46328, 'DROPPING PUSAT', '', 50000000, 0, 110000000], null, 'A7');
            $nov->fromArray([46328, 'PENDAPATAN LAIN2', 'PENDAPATAN LAIN2', 'PENDAPATAN LAIN2', '', 46328, 'PELUNASAN CUSTOMER', '', 2000000, 0, 112000000], null, 'A8');
            $nov->fromArray([46329, 'BIAYA UMUM', 'BIAYA UMUM', 'BIAYA UMUM', '', 46329, 'BIAYA UMUMGAJIADMXTRANSVIAHO', '', 0, 1000000, 111000000], null, 'A9');
        }, 'LAP KAS BRI ExtraBank.xlsx');

        $kasKecilPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $nov = $ss->getActiveSheet();
            $nov->setTitle("NOV '26");
            $nov->setCellValue('A1', 'CV. MEKAR JAYA X-TRANS');
            $nov->setCellValue('A2', 'LAPORAN KAS KECIL');
            $nov->fromArray(['TANGGAL ', 'KETERANGAN', 'ARMADA', 'DRIVER', 'D', 'K', 'SALDO'], null, 'A6');
            $nov->fromArray([46327, "SALDO KAS KECIL BULAN OKT '26", 'BRI', 'XTRANS', 366177, 0, 366177], null, 'A7');
            $nov->fromArray([46328, 'TAMBAL BAN', 'G 8291 OA', 'YUNIAR', 0, 100000, 266177], null, 'A8');
        }, 'LAP KAS KECIL ExtraBank.xlsx');

        $extraBankPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $mb = $ss->getActiveSheet();
            $mb->setTitle('MUTASI BANK');
            $mb->fromArray([
                'Tanggal', 'Rekening', 'Kode Akun Bank', 'Uraian Rekening Koran (Asli Bank)',
                'Uang Masuk (Kredit)', 'Uang Keluar (Debet)', 'Porsi Dropping ke BRI 9560', 'Saldo Berjalan',
                'Status', 'Tipe Dampak', 'Kategori Akun', 'Kode Akun Lawan', 'Nama Akun Lawan', 'Catatan',
            ], null, 'A5');
            $mb->fromArray(['01/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'SALDO AWAL', 0, 0, 0, 100000000, 'Saldo Awal', 'opening_balance', 'asset', '1100-02-003', 'BRI 3309 (PT)', ''], null, 'A6');
            $mb->fromArray(['02/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'ESB:INDS DROPPING + SISA', 0, 55000000, 50000000, 45000000, 'Menunggu Konfirmasi', 'pending_asset', 'asset', '1100-01-004', 'Cash in transit (Mutasi Bank Belum Terklasifikasi)', '50jt dropping, 5jt transit'], null, 'A7');
            $mb->fromArray(['05/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'SPBU SAWIT', 0, 5000000, 0, 40000000, 'Sudah Jelas', 'balance_sheet_delta', 'liability', '2100-01-006', 'Hutang SPBU', ''], null, 'A8');
            $mb->fromArray(['09/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'GEMILANG ADI', 10000000, 0, 0, 50000000, 'Sudah Jelas', 'balance_sheet_delta', 'asset', 'B', 'Piutang Dagang', ''], null, 'A9');
            $mb->fromArray(['10/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'RTGS MJS', 20000000, 0, 0, 70000000, 'Menunggu Konfirmasi', 'pending_liability', 'liability', '2100-09-998', 'Penerimaan Belum Terklasifikasi (MJS Sementara)', ''], null, 'A10');
            $mb->fromArray(['25/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'Interest on Account', 100000, 0, 0, 70100000, 'Sudah Jelas', 'pnl', 'other_income', '9000-001', 'Pendapatan Atas Bunga Bank', ''], null, 'A11');
            $mb->fromArray(['25/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'Tax', 0, 20000, 0, 70080000, 'Sudah Jelas', 'pnl', 'other_expense', '8000-001', 'Biaya Pajak Final Atas Bunga Bank', ''], null, 'A12');
            $mb->fromArray(['25/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'Admin Fee', 0, 15000, 0, 70065000, 'Sudah Jelas', 'pnl', 'other_expense', '8000-002', 'Biaya Administrasi Bank & Buku Cek/Giro', ''], null, 'A13');
            $mb->fromArray(['13/11/2026', 'BNI 8659 (Linggawati)', '1100-02-004', 'TITIPAN GAP', 8000000, 0, 0, 8000000, 'Menunggu Konfirmasi', 'balance_sheet_delta', 'liability', '2100-09-999', 'Hutang Titipan GAP (Sementara)', ''], null, 'A14');
            $mb->fromArray(['15/11/2026', 'BRI 8504 (Emergency)', '1100-02-002', 'REIMBURSE NET', 200000, 0, 0, 200000, 'Sudah Jelas', 'balance_sheet_delta', 'asset', '1400-03-002', 'Piutang Klaim Heri', ''], null, 'A15');
            $mb->fromArray(['30/11/2026', 'BRI 3309 (PT)', '1100-02-003', 'SALDO AKHIR', 38300000, 60035000, 50000000, 70065000, 'Saldo Akhir', 'closing_balance', 'asset', '1100-02-003', 'BRI 3309 (PT)', ''], null, 'A16');
        }, 'MUTASI BANK TAMBAHAN TEST.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('xtrans', [
            ['path' => $oaPath, 'name' => basename($oaPath)],
            ['path' => $briPath, 'name' => basename($briPath)],
            ['path' => $kasKecilPath, 'name' => basename($kasKecilPath)],
            ['path' => $extraBankPath, 'name' => basename($extraBankPath)],
        ], ['period' => '2026-11', 'filter_period' => true]);

        $pnl = collect($preview['records'])->where('report_type', 'pnl')->keyBy('account_code');
        $this->assertEqualsWithDelta(100000.0, (float) ($pnl->get('9000-001')['amount'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(20000.0, (float) ($pnl->get('8000-001')['amount'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(15000.0, (float) ($pnl->get('8000-002')['amount'] ?? 0), 0.01);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet');
        // Extra bank net delta: (38.300.000 - 60.035.000) = -21.735.000; plus BRI 9560 +51.000.000 = +29.265.000
        $bank = $bs->firstWhere('account_code', 'A.2');
        $this->assertEqualsWithDelta(753398183.10 + 51000000.0 - 21735000.0, (float) $bank['amount'], 0.01);

        // Piutang = 5.476.614.885,70 + 10jt OA - 2jt BRI 9560 - 10jt BRI 3309 = -2jt net
        $piutang = $bs->firstWhere('account_code', 'B');
        $this->assertEqualsWithDelta(5476614885.70 - 2000000.0, (float) $piutang['amount'], 0.01);

        // Harta lancar lainnya E berkurang 200rb reimburse Heri; Hutang Dagang H berkurang 5jt bayar SPBU
        $this->assertEqualsWithDelta(3287825124.39 - 200000.0, (float) $bs->firstWhere('account_code', 'E')['amount'], 0.01);
        $this->assertEqualsWithDelta(4395188765.07 - 5000000.0, (float) $bs->firstWhere('account_code', 'H')['amount'], 0.01);

        // Pos sementara terlihat eksplisit di Neraca
        $this->assertEqualsWithDelta(5000000.0, (float) $bs->firstWhere('account_code', '1100-01-004')['amount'], 0.01);
        $this->assertEqualsWithDelta(20000000.0, (float) $bs->firstWhere('account_code', '2100-09-998')['amount'], 0.01);
        $this->assertEqualsWithDelta(8000000.0, (float) $bs->firstWhere('account_code', '2100-09-999')['amount'], 0.01);

        // Satu-satunya selisih BS tersisa adalah +4.000.000 borongan OA yang belum dibayar kas (0 selisih dari mutasi bank!)
        $naturalDiff = (float) $preview['summary']['asset'] - ((float) $preview['summary']['liability'] + (float) $preview['summary']['equity']);
        $this->assertEqualsWithDelta(4000000.0, $naturalDiff, 0.01);

        @unlink($oaPath);
        @unlink($briPath);
        @unlink($kasKecilPath);
        @unlink($extraBankPath);
    }

    public function test_dkk_builds_temp_balance_sheet_from_carry_forward_audit_and_bank(): void
    {
        foreach ([
            ['category' => 'asset', 'account_code' => '1001', 'account_name' => 'Kas Kasir', 'amount' => 1000000],
            ['category' => 'asset', 'account_code' => '1004', 'account_name' => 'Bank BCA an Ivan Devianto', 'amount' => 50000000],
            ['category' => 'asset', 'account_code' => '1014', 'account_name' => 'Stok Gudang', 'amount' => 4000000],
            ['category' => 'asset', 'account_code' => '1015', 'account_name' => 'Stok Bar & Dapur & Gelato', 'amount' => 6000000],
            ['category' => 'liability', 'account_code' => '2001', 'account_name' => 'Hutang Gaji', 'amount' => 5000000],
            ['category' => 'equity', 'account_code' => '3001', 'account_name' => 'Laba ditahan', 'amount' => 56000000],
        ] as $row) {
            GlobalFinancialRecord::create(array_merge($row, [
                'business_unit_code' => 'dkk',
                'entity_code' => 'DKK',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]));
        }

        $kasirPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('kas kasir');
            $ws->fromArray([46327, 'pemasukan', 8000000, 0], null, 'A2');
        }, 'Kas Kasir DKK.xlsx');

        $auditPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $gudang = $ss->getActiveSheet();
            $gudang->setTitle('STOK GUDANG DKK');
            $gudang->fromArray(['Gula', 1, 2, 3, 20000, 20000, 150, 150], null, 'B7'); // 3,000,000

            $kitchen = $ss->createSheet();
            $kitchen->setTitle('STOK KITCHEN');
            $kitchen->fromArray(['Daging', 1, 2, 3, 4, 8000000], null, 'B6'); // 8,000,000

            $kasKasir = $ss->createSheet();
            $kasKasir->setTitle('KAS KASIR');
            $kasKasir->setCellValue('D40', 'Total Phisik Uang');
            $kasKasir->setCellValue('K40', 1500000);
        }, 'Laporan Hasil Audit DKK Cafe 1 Desember 2026.xlsx');

        $bankPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Ivan D. BCA (581)');
            $ws->fromArray(['Tgl.', 'Keterangan', 'Kategori', 'Debit', 'Kredit', 'Saldo'], null, 'A4');
            $ws->fromArray([46330, 'Gaji Oktober', 'Gaji Oktober', 0, 5000000, 52500000], null, 'A5');
            $ws->fromArray([46335, 'Listrik Nov', 'Biaya', 0, 2000000, 50500000], null, 'A6');
        }, 'Mutasi Bank DKK.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('dkk', [
            ['path' => $kasirPath, 'name' => 'Kas Kasir DKK.xlsx'],
            ['path' => $auditPath, 'name' => 'Laporan Hasil Audit DKK Cafe 1 Desember 2026.xlsx'],
            ['path' => $bankPath, 'name' => 'Mutasi Bank DKK.xlsx'],
        ], ['period' => '2026-11']);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet')->keyBy('account_code');
        $this->assertEquals(1500000.0, (float) $bs['1001']['amount']);
        $this->assertEquals(50500000.0, (float) $bs['1004']['amount']);
        $this->assertEquals(3000000.0, (float) $bs['1014']['amount']);
        $this->assertEquals(8000000.0, (float) $bs['1015']['amount']);
        $this->assertEquals(0.0, (float) ($bs->get('2001')['amount'] ?? 0.0));
        // P&L: 8M rev - (-1M stock adj = +1M cogs adj) -> 8M + 1M - 2M = 7M net profit
        $this->assertEquals(7000000.0, (float) $bs['3099']['amount']);

        @unlink($kasirPath);
        @unlink($auditPath);
        @unlink($bankPath);
    }

    public function test_mba_vio_builds_temp_balance_sheet_with_cash_bank_payables_and_prior_ar(): void
    {
        foreach ([
            ['category' => 'asset', 'account_code' => '1002', 'account_name' => 'Kas Setoran HO', 'amount' => 3000000],
            ['category' => 'asset', 'account_code' => '1003', 'account_name' => 'Bank Sinarmas an Albertus Adrian D', 'amount' => 34000000],
            ['category' => 'asset', 'account_code' => '1004', 'account_name' => 'Bank BCA an PT MJAB', 'amount' => 48000000],
            ['category' => 'asset', 'account_code' => '1010', 'account_name' => 'Pendapatan Lain-lain belum masuk Bank', 'amount' => 1250000],
            ['category' => 'liability', 'account_code' => '2005', 'account_name' => 'Hutang Gaji', 'amount' => 12500000],
            ['category' => 'liability', 'account_code' => '2007', 'account_name' => 'Hutang Belanja Gudang Sangria', 'amount' => 9500000],
            ['category' => 'liability', 'account_code' => '2008', 'account_name' => 'Hutang Omset Penjualan to Sangria', 'amount' => 5800000],
            ['category' => 'equity', 'account_code' => '3005', 'account_name' => 'Laba 2025', 'amount' => 58450000],
        ] as $row) {
            GlobalFinancialRecord::create(array_merge($row, [
                'business_unit_code' => 'mohala',
                'entity_code' => 'MOHALA',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]));
        }

        $kbPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $pend = $ss->getActiveSheet();
            $pend->setTitle('PENDAPATAN');
            $pend->fromArray(['TGL SETOR', 'SETORAN TGL', 'CASH', 'JUMLAH'], null, 'A1');
            $pend->setCellValue('B2', 46328);
            $pend->setCellValue('Q2', 10000000);

            $kas = $ss->createSheet();
            $kas->setTitle('KAS BESAR');
            $kas->fromArray(['TANGGAL', 'KETERANGAN', 'KATEGORI', 'DEBET', 'KREDIT', 'SALDO'], null, 'A1');
            $kas->fromArray([46330, 'Biaya Gas', 'Biaya', 0, 500000, 4200000], null, 'A2');
        }, 'KAS BESAR HO MOHALA BAKERY.xlsx');

        $bankPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $simas = $ss->getActiveSheet();
            $simas->setTitle('SIMAS M');
            $simas->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Type', 'Selisih', 'Debit', 'Kredit', 'Saldo', 'Bulan'], null, 'A3');
            $simas->fromArray([46329, 'Setoran Harian', 'Roti RS QIM', 'Lain-lain', 400000, 0, 400000, 34400000, 'Okt'], null, 'A4');
            $simas->fromArray([46346, 'Bambang', 'Gaji', 'Bayar Hutang', -12500000, 12500000, 0, 21900000, ''], null, 'A5');
            $simas->fromArray([46346, 'Adrian', 'Pembayaran Ke Sangria', 'Bayar Hutang', -15300000, 15300000, 0, 6600000, ''], null, 'A6');

            $bcaPt = $ss->createSheet();
            $bcaPt->setTitle('BCA PT');
            $bcaPt->fromArray(['Tanggal', 'Keterangan', 'Setoran Tanggal', 'Type', 'Selisih', 'Debit', 'Kredit'], null, 'A3');
            $bcaPt->fromArray([46335, 'Widya', 'Roti RS Hermina', 'LAIN - LAIN', 2000000, 0, 2000000], null, 'A4');
        }, 'MUTASI REKENING SANGRIA RESTO, MOHALA BAKERY & IQOS.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('mohala', [
            ['path' => $kbPath, 'name' => 'KAS BESAR HO MOHALA BAKERY.xlsx'],
            ['path' => $bankPath, 'name' => 'MUTASI REKENING SANGRIA RESTO, MOHALA BAKERY & IQOS.xlsx'],
        ], ['period' => '2026-11']);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet')->keyBy('account_code');
        $this->assertEquals(4200000.0, (float) $bs['1002']['amount']);
        $this->assertEquals(6600000.0, (float) $bs['1003']['amount']);
        $this->assertEquals(50000000.0, (float) $bs['1004']['amount']);
        $this->assertEquals(850000.0, (float) $bs['1010']['amount']); // 1,250,000 - 400,000 Okt
        $this->assertEquals(0.0, (float) ($bs->get('2005')['amount'] ?? 0.0));
        $this->assertEquals(0.0, (float) ($bs->get('2007')['amount'] ?? 0.0));
        $this->assertEquals(0.0, (float) ($bs->get('2008')['amount'] ?? 0.0));
        // P&L: 10M + 2M - 500k = 11.5M
        $this->assertEquals(11500000.0, (float) $bs['3099']['amount']);

        @unlink($kbPath);
        @unlink($bankPath);
    }

    public function test_aqua_builds_balanced_temp_balance_sheet_from_dbe_and_bku(): void
    {
        foreach ([
            ['category' => 'asset', 'account_code' => 'A.2', 'account_name' => 'Kas Di Bank', 'amount' => 100000000],
            ['category' => 'asset', 'account_code' => 'B.1', 'account_name' => 'Piutang Dagang Outlet', 'amount' => 200000000],
            ['category' => 'asset', 'account_code' => 'G.1', 'account_name' => 'Fixed Asset dan Penyusutannya', 'amount' => 500000000],
            ['category' => 'liability', 'account_code' => 'I', 'account_name' => 'Hutang Pajak', 'amount' => 50000000],
            ['category' => 'equity', 'account_code' => null, 'account_name' => 'Retained Earning', 'amount' => 700000000],
            ['category' => 'equity', 'account_code' => null, 'account_name' => 'Current Year income/(losses)', 'amount' => 50000000],
        ] as $row) {
            GlobalFinancialRecord::create(array_merge($row, [
                'business_unit_code' => 'aqua',
                'entity_code' => 'MJS',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]));
        }

        $dbePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Id_Do', 'Tanggal_DO', 'szSTATUS', 'DPP', 'Pajak', 'Tipe_ItemOrder'], null, 'A1');
            $ws->fromArray(['DO-1', '05/11/2026', 'Applied', 100000000, 11000000, 'JUAL'], null, 'A2');
            $ws->fromArray(['DO-2', '06/11/2026', 'Applied', 10000000, 1100000, 'RETUR'], null, 'A3');
        }, 'DBE NOV 2026.xlsx');

        $bkuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Sheet');
            $ws->fromArray(['szDocStatus', 'dtmDoc', 'BKU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $ws->fromArray(['Applied', 46331, 'IN', '130112', -95000000, 'PIUTANG DAGANG DIRECT TUNAI'], null, 'A2');
            $ws->fromArray(['Applied', 46332, 'OUT', '821001', 25000000, 'GAJI DAN TUNJANGAN'], null, 'A3');
            $ws->fromArray(['Applied', 46333, 'OUT', '310801', 8000000, 'PPN TERUTANG'], null, 'A4');
            $ws->fromArray(['Applied', 46334, 'OUT', '822006', 4000000, 'PEMBELIAN INVENTARIS'], null, 'A5');
        }, '11. BKU - BTU MJS NOV 2026.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('aqua', [
            ['path' => $dbePath, 'name' => 'DBE NOV 2026.xlsx'],
            ['path' => $bkuPath, 'name' => '11. BKU - BTU MJS NOV 2026.xlsx'],
        ], ['period' => '2026-11', 'filter_period' => true]);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet');
        $byCode = $bs->keyBy('account_code');
        $curIncome = $bs->firstWhere('account_name', 'Current Year income/(losses)');

        // A.2 = 100M + 95M - (25M + 8M + 4M) = 158M
        $this->assertEquals(158000000.0, (float) $byCode['A.2']['amount']);
        // B.1 = 200M + (90M DPP + 9.9M PPN) - 95M = 204.9M
        $this->assertEquals(204900000.0, (float) $byCode['B.1']['amount']);
        // G.1 = 500M + 4M = 504M
        $this->assertEquals(504000000.0, (float) $byCode['G.1']['amount']);
        // I = 50M + 9.9M - 8M = 51.9M
        $this->assertEquals(51900000.0, (float) $byCode['I']['amount']);
        // Equity Current Year Income = 50M + (90M - 25M = 65M) = 115M
        $this->assertEquals(115000000.0, (float) $curIncome['amount']);

        // Harus balance tepat 0 selisih antara Aktiva vs (Kewajiban + Ekuitas)
        $diff = (float) $preview['summary']['asset'] - ((float) $preview['summary']['liability'] + (float) $preview['summary']['equity']);
        $this->assertEqualsWithDelta(0.0, $diff, 0.01);

        @unlink($dbePath);
        @unlink($bkuPath);
    }

    public function test_fmcg_parses_biaya_mjp_detail_bank_book_kas_kecil_and_builds_partial_balance_sheet(): void
    {
        $octSeed = [
            ['asset', 'A.1', 'Kas Kecil di Depo', 5000000.0],
            ['asset', 'A.3', 'Kas Di Bank', 100000000.0],
            ['asset', 'B.1', 'Piutang Dagang Outlet', 200000000.0],
            ['asset', 'B.4', 'Piutang Klaim', 1000000.0],
            ['asset', 'D', 'Harta Lancar Lainnya', 10000000.0],
            ['asset', 'D', 'Harta Tetap & Penyusutannya', 500000000.0],
            ['liability', 'E', 'Hutang Dagang', 300000000.0],
            ['liability', 'F', 'Hutang Pajak', 50000000.0],
            ['liability', 'G', 'Hutang Lanccar Lainnya', 166000000.0],
            ['equity', null, 'Current year income (nett)', 100000000.0],
            ['equity', null, 'Less: Prive', -20000000.0],
            ['equity', null, 'Retained Earning', 220000000.0],
        ];
        foreach ($octSeed as [$cat, $code, $name, $amt]) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'fmcg',
                'entity_code' => 'MJP',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => $cat,
                'account_code' => $code,
                'account_name' => $name,
                'amount' => $amt,
                'status' => 'final',
                'source_type' => 'excel_closing',
            ]);
        }

        $uidPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['DISTID;INVNUMBER;BILLING TYPE;INVDATE;GSV;DISCOUNT;TAX'], null, 'A1');
            $ws->fromArray(['15342449;INV01;SALES INVOICE;2026-11-10;100000000;0;11000000'], null, 'A2');
        }, 'UID Extract NOV BANYUMAS.xlsx');

        $biayaDetailPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $pmg = $ss->getActiveSheet();
            $pmg->setTitle('PMG');
            $pmg->fromArray(['Description', '2026-10-01', '2026-11-01'], null, 'A1');
            $pmg->fromArray(['Biaya gaji & tunjangan tetap', 10000000, 15000000], null, 'A2');
            $pmg->fromArray(['Biaya depresiasi Kendaraan oprasional', 5000000, 5000000], null, 'A3');
            $pmg->fromArray(['TOTAL', 15000000, 20000000], null, 'A4');

            $kbm = $ss->createSheet();
            $kbm->setTitle('KEBUMEN');
            $kbm->fromArray(['Description', '2026-10-01', '2026-11-01'], null, 'A1');
            $kbm->fromArray(['Biaya THR', 0, 3000000], null, 'A2');
        }, 'BIAYA MJP JAN-NOV 2026.xlsx');

        $legacyCostPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Nov 2026');
            $ws->fromArray(['LAPORAN BIAYA HARIAN NOVEMBER 2026'], null, 'A1');
            $ws->fromArray(['KEBUMEN', null], null, 'A2');
            $ws->fromArray(['Gaji Staff', 99999999], null, 'A3');
        }, 'LAPORAN BIAYA NOV MJP.xlsx');

        $kasKecilPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Sheet1');
            $ws->fromArray(['TANGGAL', 'TRANSAKSI', 'NOPOL', 'SALES', 'DROPING', 'KET', 'KREDIT', 'DEBIT', 'SALDO KAS'], null, 'A2');
            $ws->setCellValue('I3', 5000000);
            $ws->fromArray([46329, 'KAS MASUK', null, null, null, null, 2000000, 0, '=I3+G4-H4'], null, 'A4');
            $ws->fromArray([46330, 'PARKIR', null, null, null, null, 0, 3500000, '=I4+G5-H5'], null, 'A5');
        }, 'KAS KECIL KBM NOVEMBER 2026.xlsx');

        $bankBookPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $hint = $ss->getActiveSheet();
            $hint->setTitle('Jurnal Hint');
            $hint->fromArray(['Hint'], null, 'A1');

            $bca = $ss->createSheet();
            $bca->setTitle('BCA118');
            $bca->fromArray(['Date', 'Desc. 1', 'Desc. 2', 'Dr.', 'Cr.', 'Balance', 'Categories', 'Depo', 'Account No.'], null, 'A5');
            $bca->fromArray([null, 'Beg Balance', null, null, null, 100000000], null, 'A6');
            $bca->fromArray([46330, 'setor penjualan', 'sales', 80000000, 0, null, 'Sales Cash Book', 'BMG'], null, 'A7');
            $bca->fromArray([46331, 'transfer antar bank', 'cit', 10000000, 0, null, 'Cash in Transit', 'HO'], null, 'A8');
            $bca->fromArray([46331, 'transfer antar bank', 'cit', 0, 10000000, null, 'Cash in Transit', 'HO'], null, 'A9');
            $bca->fromArray([46332, 'bms bayar uli', 'hutang dagang uli bms', 0, 60000000, null, 'Ops Cost', 'BMG'], null, 'A10');
            $bca->fromArray([46333, 'ppn mjp', 'pajak mjp', 0, 10000000, null, 'Ops Cost', 'HO'], null, 'A11');
            $bca->fromArray([46333, 'pph 25', 'pajak mjp', 0, 2000000, null, 'Ops Cost', 'HO'], null, 'A12');
            $bca->fromArray([46333, 'stp denda ppn', 'pajak mjp', 0, 500000, null, 'Ops Cost', 'HO'], null, 'A13');
            $bca->fromArray([46334, 'gaji staff okt', 'hutang biaya pml', 0, 5000000, null, 'Ops Cost', 'PMG'], null, 'A14');
            $bca->fromArray([46335, 'cicilan hutang mjs', 'hutang kpd mjs', 0, 4000000, null, 'Ops Cost', 'KBM'], null, 'A15');
            $bca->fromArray([46336, 'pinjaman hut owner', 'danamon flexi', 20000000, 0, null, 'Ops Cost', 'HO'], null, 'A16');
            $bca->fromArray([46337, 'cicilan armada', 'advance fixed asset', 0, 8000000, null, 'Ops Cost', 'HO'], null, 'A17');
            $bca->fromArray([46338, 'prive pak adri', 'prive pak adri', 0, 3000000, null, 'Ops Cost', 'HO'], null, 'A18');
            $bca->fromArray([46339, 'bunga hut owner', 'biaya bunga kepada owner', 0, 1000000, null, 'Ops Cost', 'HO'], null, 'A19');
            $bca->fromArray([46340, 'jasa konsul', 'jasa biaya profesional', 0, 500000, null, 'Ops Cost', 'HO'], null, 'A20');
            $bca->fromArray([46341, 'klaim pop', 'piutang klaim', 200000, 0, null, 'Other', 'KBM'], null, 'A21');
            $bca->fromArray([46342, 'bunga bank', 'pendapatan lain2', 400000, 0, null, 'Bank activities', 'HO'], null, 'A22');
            $bca->fromArray([46342, 'pajak bank', 'pendapatan lain2', 0, 80000, null, 'Bank activities', 'HO'], null, 'A23');
            $bca->fromArray([46343, 'pemindahan gaji pml', 'gaji ops mjp pml', 0, 15000000, null, 'Ops Cost', 'PMG'], null, 'A24');
        }, '2026 11 MJP Bank Book.xlsx');

        $service = app(TempImportService::class);
        $preview = $service->previewTempImport('fmcg', [
            ['path' => $uidPath, 'name' => 'UID Extract NOV BANYUMAS.xlsx'],
            ['path' => $biayaDetailPath, 'name' => 'BIAYA MJP JAN-NOV 2026.xlsx'],
            ['path' => $legacyCostPath, 'name' => 'LAPORAN BIAYA NOV MJP.xlsx'],
            ['path' => $kasKecilPath, 'name' => 'KAS KECIL KBM NOVEMBER 2026.xlsx'],
            ['path' => $bankBookPath, 'name' => '2026 11 MJP Bank Book.xlsx'],
        ], ['period' => '2026-11', 'filter_period' => true]);

        // P&L: Revenue = 100M; OPEX = 20M(PMG) + 3M(KBM) + 500k(STP HO) + 500k(Prof HO) = 24M (99.999M legacy skipped!)
        // Other Income = 400k; Other Expense = 80k + 1M = 1.08M; Net Profit = 100M - 24M + 0.4M - 1.08M = 75.32M
        $this->assertEquals(100000000.0, (float) $preview['summary']['revenue']);
        $this->assertEquals(24000000.0, (float) $preview['summary']['opex']);
        $this->assertEquals(400000.0, (float) $preview['summary']['other_income']);
        $this->assertEquals(1080000.0, (float) $preview['summary']['other_expense']);
        $this->assertEqualsWithDelta(75320000.0, (float) $preview['summary']['net_profit'], 0.01);

        $pmlGaji = collect($preview['records'])->first(fn (array $r): bool => $r['entity_code'] === 'PML_GT' && $r['account_code'] === '6000-01-001');
        $this->assertNotNull($pmlGaji);
        $this->assertEquals(15000000.0, (float) $pmlGaji['amount']);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet');
        $byName = $bs->keyBy('account_name');

        // A.1 = 3.5M, A.3 = 91.52M, B.1 = 200M + (111M - 80M) = 231M, B.4 = 1M - 0.2M = 0.8M
        // D Harta Lancar Lainnya = 10M + 2M = 12M, D Harta Tetap = 500M + 8M - 5M = 503M
        $this->assertEquals(3500000.0, (float) $byName['Kas Kecil di Depo']['amount']);
        $this->assertEquals(91520000.0, (float) $byName['Kas Di Bank']['amount']);
        $this->assertEquals(231000000.0, (float) $byName['Piutang Dagang Outlet']['amount']);
        $this->assertEquals(800000.0, (float) $byName['Piutang Klaim']['amount']);
        $this->assertEquals(12000000.0, (float) $byName['Harta Lancar Lainnya']['amount']);
        $this->assertEquals(503000000.0, (float) $byName['Harta Tetap & Penyusutannya']['amount']);

        // E = 300M - 60M = 240M, F = 50M + 11M - 10M = 51M, G = 166M + 20M - 5M - 4M = 177M
        // Less: Prive = -20M - 3M = -23M, Current year income (nett) = 100M + 75.32M = 175.32M
        $this->assertEquals(240000000.0, (float) $byName['Hutang Dagang']['amount']);
        $this->assertEquals(51000000.0, (float) $byName['Hutang Pajak']['amount']);
        $this->assertEquals(177000000.0, (float) $byName['Hutang Lanccar Lainnya']['amount']);
        $this->assertEquals(-23000000.0, (float) $byName['Less: Prive']['amount']);
        $this->assertEquals(175320000.0, (float) $byName['Current year income (nett)']['amount']);

        $commit = $service->commitTempRecords('fmcg', $preview['records'], 'Bundle Unilever NOV 2026');
        $this->assertGreaterThan(0, $commit['records_inserted']);
        $this->assertEquals(91520000.0, (float) GlobalFinancialRecord::where('business_unit_code', 'fmcg')->where('entity_code', 'MJP')->where('period', '2026-11-01')->where('account_code', 'A.3')->value('amount'));

        @unlink($uidPath);
        @unlink($biayaDetailPath);
        @unlink($legacyCostPath);
        @unlink($kasKecilPath);
        @unlink($bankBookPath);
    }

    public function test_fmcg_parses_tahap1_zip_bundle_with_purchases_returns_stock_and_cogs(): void
    {
        $octSeed = [
            ['asset', 'A.3', 'Kas Di Bank', 100000000.0],
            ['asset', 'B.1', 'Piutang Dagang Outlet', 100000000.0],
            ['asset', 'C.1', 'Persediaan Barang Baik', 200000000.0],
            ['liability', 'E', 'Hutang Dagang', 50000000.0],
            ['liability', 'F', 'Hutang Pajak', 10000000.0],
            ['equity', null, 'Current year income (nett)', 40000000.0],
            ['equity', null, 'Retained Earning', 300000000.0],
        ];
        foreach ($octSeed as [$cat, $code, $name, $amt]) {
            GlobalFinancialRecord::create([
                'business_unit_code' => 'fmcg',
                'entity_code' => 'MJP',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'category' => $cat,
                'account_code' => $code,
                'account_name' => $name,
                'amount' => $amt,
                'status' => 'final',
                'source_type' => 'excel_closing',
            ]);
        }

        $uidPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['DISTID;INVNUMBER;BILLING TYPE;INVDATE;GSV;DISCOUNT;TAX'], null, 'A1');
            $ws->fromArray(['15342449;INV01;SALES INVOICE;2026-11-10;100000000;0;11000000'], null, 'A2');
        }, 'UID Extract NOV BANYUMAS.xlsx');

        $bankBookPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('BCA118');
            $ws->fromArray(['Date', 'Desc. 1', 'Desc. 2', 'Dr.', 'Cr.', 'Balance', 'Categories', 'Depo', 'Account No.'], null, 'A5');
            $ws->fromArray([null, 'Beg Balance', null, null, null, 100000000], null, 'A6');
            $ws->fromArray([46330, 'setor penjualan', 'sales', 80000000, 0, null, 'Sales Cash Book', 'BMG'], null, 'A7');
            $ws->fromArray([46332, 'bms bayar uli', 'hutang dagang uli bms', 0, 60000000, null, 'Ops Cost', 'BMS'], null, 'A8');
            $ws->fromArray([46333, 'ppn mjp', 'pajak mjp', 0, 5000000, null, 'Ops Cost', 'HO'], null, 'A9');
        }, '2026 11 MJP Bank Book.xlsx');

        // Tahap 1 BMS: Purchase detail 50M + Filtered summary row (must use detail sum 50M!), Retur 5M, Stock DPP 100M (incl PPN 111M) with LIFEBUOY BW TOTAL 10
        $tahap1Bms = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $pur = $ss->getActiveSheet();
            $pur->setTitle('PURCHASE DETAIL');
            $pur->setCellValue('C1', 'No Faktur Pajak');
            $pur->setCellValue('T1', 'Jumlah . Rupiah');
            $pur->setCellValue('C2', 'FP1')->setCellValue('T2', 30000000);
            $pur->setCellValue('C3', 'FP2')->setCellValue('T3', 20000000);
            $pur->setCellValue('C4', 'Sub Total')->setCellValue('T4', 10000000); // simulasi filter Excel terpotong
            $pur->setCellValue('C5', 'PPN')->setCellValue('T5', 1100000);

            $ret = $ss->createSheet();
            $ret->setTitle('RETUR KE ULI');
            $ret->setCellValue('A1', 'Nodokumen')->setCellValue('AE1', 'Total Rupiah');
            $ret->setCellValue('A3', '201')->setCellValue('AE3', 5000000);

            $stk = $ss->createSheet();
            $stk->setTitle('STOCK AKHIR GUDANG UTAMA');
            $stk->setCellValue('A2', 'PCODE')->setCellValue('B2', 'Nama Barang')->setCellValue('H2', 'RPP')->setCellValue('K2', 'Nilai.RP.Beli');
            $stk->setCellValue('A4', '65620604')->setCellValue('B4', 'LIFEBUOY BW TOTAL 10 12X180G')->setCellValue('K4', 40000000);
            $stk->setCellValue('A5', '64873190')->setCellValue('B5', 'ROYCO BEEF')->setCellValue('K5', 60000000);
            $stk->setCellValue('H6', 'Sub Total')->setCellValue('K6', 100000000);
            $stk->setCellValue('H7', 'PPN')->setCellValue('K7', 11000000);
            $stk->setCellValue('H8', 'Total')->setCellValue('K8', 111000000);
        }, '2026 11 MJP Accounting Data Request Depo Banyumas GT Tahap 1.xlsx');

        // Tahap 1 PML menggunakan nama sheet PRIMARY & SG (40M Purchase DPP, 80M Stock DPP = 88.8M incl PPN)
        $tahap1Pml = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $pur = $ss->getActiveSheet();
            $pur->setTitle('PRIMARY');
            $pur->setCellValue('C1', 'No Faktur Pajak');
            $pur->setCellValue('T1', 'Jumlah . Rupiah');
            $pur->setCellValue('C2', 'FP3')->setCellValue('T2', 40000000);
            $pur->setCellValue('C3', 'PPN')->setCellValue('T3', 4400000);

            $stk = $ss->createSheet();
            $stk->setTitle('SG');
            $stk->setCellValue('A2', 'PCODE')->setCellValue('B2', 'Nama Barang')->setCellValue('H2', 'RPP')->setCellValue('K2', 'Nilai.RP.Beli');
            $stk->setCellValue('A4', '64378615')->setCellValue('B4', 'ROYCO MUSHROOM')->setCellValue('K4', 80000000);
            $stk->setCellValue('H5', 'Total')->setCellValue('K5', 88800000);
        }, 'TAHAP 1 NOVEMBER 2026 MJP Accounting Data Request Depo MJP PML.xlsx');

        // Tahap 2 workbook inside ZIP must be gracefully skipped without throwing
        $tahap2Promo = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Monitoring Claim');
            $ws->fromArray(['Claim ISR', 1000000], null, 'A1');
        }, '2026 11 MJP Banyumas GT Closing Data Request Tahap 2.xlsx');

        $zipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('t1_bundle_').'_tahap1.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFile($tahap1Bms, 'BMS/2026 11 MJP Accounting Data Request Depo Banyumas GT Tahap 1.xlsx');
        $zip->addFile($tahap1Pml, 'PML/TAHAP 1 NOVEMBER 2026 MJP Accounting Data Request Depo MJP PML.xlsx');
        $zip->addFile($tahap2Promo, 'BMS/2026 11 MJP Banyumas GT Closing Data Request Tahap 2.xlsx');
        $zip->close();

        $preview = app(TempImportService::class)->previewTempImport('fmcg', [
            ['path' => $uidPath, 'name' => 'UID Extract NOV BANYUMAS.xlsx'],
            ['path' => $bankBookPath, 'name' => '2026 11 MJP Bank Book.xlsx'],
            ['path' => $zipPath, 'name' => '2026 11 MJP Tahap 1 Bundle.zip'],
        ], ['period' => '2026-11', 'filter_period' => true]);

        // COGS = Oct C.1 (200M) + Net Purch DPP (50M + 40M - 5M = 85M) - Stock Akhir Incl PPN (111M + 88.8M = 199.8M) = 85.2M
        $this->assertEqualsWithDelta(85200000.0, (float) $preview['summary']['cogs'], 0.01);
        $this->assertEqualsWithDelta(14800000.0, (float) $preview['summary']['net_profit'], 0.01);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet')->keyBy('account_name');
        // C.1 = 199.8M, E = 50M + (85M * 1.11 = 94.35M) - 60M = 84.35M, F = 10M + 11M - 9.35M - 5M = 6.65M
        $this->assertEqualsWithDelta(199800000.0, (float) $bs['Persediaan Barang Baik']['amount'], 0.01);
        $this->assertEqualsWithDelta(84350000.0, (float) $bs['Hutang Dagang']['amount'], 0.01);
        $this->assertEqualsWithDelta(6650000.0, (float) $bs['Hutang Pajak']['amount'], 0.01);

        $diff = (float) $preview['summary']['asset'] - ((float) $preview['summary']['liability'] + (float) $preview['summary']['equity']);
        $this->assertEqualsWithDelta(0.0, $diff, 0.01);

        @unlink($uidPath);
        @unlink($bankBookPath);
        @unlink($tahap1Bms);
        @unlink($tahap1Pml);
        @unlink($tahap2Promo);
        @unlink($zipPath);
    }

    public function test_aqua_estimates_cogs_and_inventory_usage_from_price_list_with_dbe_and_bku(): void
    {
        foreach ([
            ['category' => 'asset', 'account_code' => 'A.2', 'account_name' => 'Kas Di Bank', 'amount' => 100000000],
            ['category' => 'asset', 'account_code' => 'B.1', 'account_name' => 'Piutang Dagang Outlet', 'amount' => 200000000],
            ['category' => 'asset', 'account_code' => 'D.1', 'account_name' => 'Persediaan Barang Dagang', 'amount' => 500000000],
            ['category' => 'liability', 'account_code' => 'I', 'account_name' => 'Hutang Pajak', 'amount' => 50000000],
            ['category' => 'equity', 'account_code' => null, 'account_name' => 'Retained Earning', 'amount' => 700000000],
            ['category' => 'equity', 'account_code' => null, 'account_name' => 'Current Year income/(losses)', 'amount' => 50000000],
        ] as $row) {
            GlobalFinancialRecord::create(array_merge($row, [
                'business_unit_code' => 'aqua',
                'entity_code' => 'MJS',
                'period' => '2026-10-01',
                'report_type' => 'balance_sheet',
                'status' => 'final',
                'source_type' => 'excel_upload',
            ]));
        }

        // Price list with blank Row 1 and formula in EXC PPN column (=D/1.11)
        $pricePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setCellValue('C2', 'EXC PPN')->setCellValue('D2', 'INC PPN');
            $ws->setCellValue('B3', '1500ML AQUA LOCAL 1X12')->setCellValue('C3', 40000)->setCellValue('D3', 44400);
            $ws->setCellValue('B4', '5 GALLON AQUA LOCAL')->setCellValue('C4', 10000)->setCellValue('D4', 11100);
            $ws->setCellValue('B5', 'JUG AQUA 19L PC 55 MM')->setCellValue('C5', '=D5/1.11')->setCellValue('D5', 44400);
            $ws->setCellValue('B6', 'JUG VIT 19L PC 55 MM')->setCellValue('C6', 40000)->setCellValue('D6', 44400);
        }, 'HARGA BARU PER NOV 2026.xlsx');

        $dbePath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->fromArray(['Id Do', 'Tanggal DO', 'Prod_Name', 'Qty', 'DPP', 'Pajak', 'STATUS', 'Tipe_ItemOrder'], null, 'A1');
            // 1000 * 40,000 = 40,000,000
            $ws->fromArray(['DO-1', '05/11/2026', 'AQUA 1500ML 1X12', 1000, 60000000, 6600000, 'Applied', 'JUAL'], null, 'A2');
            // Retail eceran 1X1: 24 pcs = 2 karton * 40,000 = 80,000
            $ws->fromArray(['DO-2', '06/11/2026', 'AQUA 1500ML 1X1', 24, 120000, 13200, 'Applied', 'JUAL'], null, 'A3');
            // 2000 * 10,000 = 20,000,000; Retur -100 * 10,000 = -1,000,000
            $ws->fromArray(['DO-3', '07/11/2026', 'AQUA 5GLN ISI', 2000, 35000000, 3850000, 'Applied', 'JUAL'], null, 'A4');
            $ws->fromArray(['DO-4', '08/11/2026', 'AQUA 5GLN ISI', -100, -1750000, -192500, 'Applied', 'RETUR'], null, 'A5');
            // Empty bottles: 100 Aqua @40,000 = 4,000,000; 50 VIT @40,000 = 2,000,000
            $ws->fromArray(['DO-5', '09/11/2026', 'EMPTY BOTTLE AQUA 5 GALLON', 100, 4200000, 462000, 'Applied', 'JUAL'], null, 'A6');
            $ws->fromArray(['DO-6', '10/11/2026', 'VIT 5GLN BTL', 50, 2100000, 231000, 'Applied', 'JUAL'], null, 'A7');
            // PRODSUPP bonus and unlisted SGM must not crash or double-count
            $ws->fromArray(['DO-7', '11/11/2026', 'AQUA TISSUE 1X1', 500, 0, 0, 'Applied', 'PRODSUPP'], null, 'A8');
            $ws->fromArray(['DO-8', '12/11/2026', 'SGM VITAGROW CHOCO 35G', 10, 300000, 33000, 'Applied', 'JUAL'], null, 'A9');
        }, 'DBE NOV 2026.xlsx');

        $bkuPath = $this->createTempXlsx(function (Spreadsheet $ss): void {
            $ws = $ss->getActiveSheet();
            $ws->setTitle('Sheet');
            $ws->fromArray(['szDocStatus', 'dtmDoc', 'BKU', 'szAccountId', 'decAmount', 'NAMA_TRANSAKSI'], null, 'A1');
            $ws->fromArray(['Applied', 46331, 'IN', '130112', -80000000, 'PIUTANG DAGANG DIRECT TUNAI'], null, 'A2');
            $ws->fromArray(['Applied', 46332, 'OUT', '821001', 10000000, 'GAJI DAN TUNJANGAN'], null, 'A3');
        }, '11. BKU - BTU MJS NOV 2026.xlsx');

        $preview = app(TempImportService::class)->previewTempImport('aqua', [
            ['path' => $dbePath, 'name' => 'DBE NOV 2026.xlsx'],
            ['path' => $pricePath, 'name' => 'HARGA BARU PER NOV 2026.xlsx'],
            ['path' => $bkuPath, 'name' => '11. BKU - BTU MJS NOV 2026.xlsx'],
        ], ['period' => '2026-11', 'filter_period' => true]);

        // Main HPP = 40M + 80k + 20M - 1M = 59.08M; Jug Aqua = 4M; Jug VIT = 2M => Total COGS = 65.08M
        $cogsRows = collect($preview['records'])->where('report_type', 'pnl')->where('category', 'cogs')->keyBy('account_code');
        $this->assertEqualsWithDelta(59080000.0, (float) $cogsRows['5000-01-001']['amount'], 0.01);
        $this->assertEqualsWithDelta(4000000.0, (float) $cogsRows['5000-02-001']['amount'], 0.01);
        $this->assertEqualsWithDelta(2000000.0, (float) $cogsRows['5000-02-002']['amount'], 0.01);
        $this->assertEqualsWithDelta(65080000.0, (float) $preview['summary']['cogs'], 0.01);

        // Revenue = 60M + 0.12M + 35M - 1.75M + 4.2M + 2.1M + 0.3M = 99.97M; Opex = 10M => Net Profit = 24.89M
        $this->assertEqualsWithDelta(99970000.0, (float) $preview['summary']['revenue'], 0.01);
        $this->assertEqualsWithDelta(24890000.0, (float) $preview['summary']['net_profit'], 0.01);

        $bs = collect($preview['records'])->where('report_type', 'balance_sheet');
        $byCode = $bs->keyBy('account_code');
        $curIncome = $bs->firstWhere('account_name', 'Current Year income/(losses)');

        // Inventory D.1 = 500M - 65.08M = 434.92M; Equity Current Year Income = 50M + 24.89M = 74.89M
        $this->assertEqualsWithDelta(434920000.0, (float) $byCode['D.1']['amount'], 0.01);
        $this->assertEqualsWithDelta(74890000.0, (float) $curIncome['amount'], 0.01);

        $diff = (float) $preview['summary']['asset'] - ((float) $preview['summary']['liability'] + (float) $preview['summary']['equity']);
        $this->assertEqualsWithDelta(0.0, $diff, 0.01);

        @unlink($pricePath);
        @unlink($dbePath);
        @unlink($bkuPath);
    }

    /**
     * @param  callable(Spreadsheet): void  $builder
     */
    protected function createTempXlsx(callable $builder, string $filename): string
    {
        $ss = new Spreadsheet;
        $builder($ss);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('temp_test_').'_'.$filename;
        (new Xlsx($ss))->save($path);

        return $path;
    }
}
