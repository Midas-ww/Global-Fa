<?php

namespace Tests\Feature;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalIngestionLog;
use App\Models\User;
use App\Models\UserBusinessUnit;
use App\Services\GlobalFinance\ExcelIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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
            ['code' => 'kandang', 'name' => 'Kandang', 'sort_order' => 6],
            ['code' => 'mohala', 'name' => 'Mohala', 'sort_order' => 11],
            ['code' => 'sangria', 'name' => 'Sangria', 'sort_order' => 12],
            ['code' => 'dkk', 'name' => 'Café DKK', 'sort_order' => 13],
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
            $ws = $ss->getActiveSheet();
            $ws->setTitle('BCA GABUNGAN');
            $ws->fromArray(['Tgl', 'Keterangan', 'Debet', 'Kredit'], null, 'A1');
        }, 'Mutasi Bank Mba Vio.xlsx');

        // 1. Kartu Mohala: file Sangria tertolak halus + Mutasi Bank memunculkan placeholder warning
        $mohalaPreview = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'mohala',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($mohalaPath, 'KAS BESAR HO MOHALA BAKERY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($sangriaPath, 'KAS BESAR HO SANGRIA RESTO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                new UploadedFile($bankPath, 'Mutasi Bank Mba Vio.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $mohalaPreview->assertOk()->assertJsonPath('preview.business_unit_code', 'mohala');
        $this->assertEquals(7500000.0, $mohalaPreview->json('preview.summary.revenue'));
        $this->assertEquals(150000.0, $mohalaPreview->json('preview.summary.opex'));
        $this->assertStringContainsString('SANGRIA', implode(' ', $mohalaPreview->json('preview.warnings')));
        $this->assertStringContainsString('Mutasi Bank Mba Vio', implode(' ', $mohalaPreview->json('preview.warnings')));

        $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.commit'), [
            'business_unit_code' => 'mohala',
            'filename_label' => 'KAS BESAR HO MOHALA BAKERY.xlsx',
            'mode' => 'mohala',
            'records' => $mohalaPreview->json('preview.records'),
        ])->assertOk();

        // 2. Kartu Sangria terpisah
        $sangriaPreview = $this->actingAs($this->superAdmin)->postJson(route('finance.temp-import.preview'), [
            'mode' => 'sangria',
            'period' => '2026-11',
            'files' => [
                new UploadedFile($sangriaPath, 'KAS BESAR HO SANGRIA RESTO.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ],
        ]);

        $sangriaPreview->assertOk()->assertJsonPath('preview.business_unit_code', 'sangria');
        $this->assertEquals(14000000.0, $sangriaPreview->json('preview.summary.revenue'));
        $this->assertEquals(2200000.0, $sangriaPreview->json('preview.summary.cogs'));
        $this->assertEquals(180000.0, $sangriaPreview->json('preview.summary.opex'));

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
