<?php

namespace App\Services\GlobalFinance;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\GlobalIngestionLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use XMLReader;
use ZipArchive;

class TempImportService
{
    public function __construct(
        protected IntercompanyEliminationService $eliminationService
    ) {}

    /**
     * Daftar sumber file mentah sementara yang didukung per unit bisnis.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSupportedModes(): array
    {
        return [
            'kandang' => [
                'code' => 'kandang',
                'business_unit_code' => 'kandang',
                'title' => 'Kandang (Mba Siska — 5 File)',
                'subtitle' => 'Mutasi kandang ayam.xlsx, Biaya Period 32/33, Pemakaian Gas & Tabel Sekam',
                'accepts_multiple' => true,
                'supports_date_range' => true,
            ],
            'aqua' => [
                'code' => 'aqua',
                'business_unit_code' => 'aqua',
                'title' => 'AQUA / MJS (DBE & BKUBTU)',
                'subtitle' => 'DBE (Penjualan DPP per DO) dan/atau BKUBTU MJS (Biaya Operasional Applied)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'fmcg' => [
                'code' => 'fmcg',
                'business_unit_code' => 'fmcg',
                'title' => 'Unilever / MJP (Data Extract / UID)',
                'subtitle' => '1 atau banyak file Data Extract / UID Extract Secondary Sale per depo (.xlsx)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'dkk' => [
                'code' => 'dkk',
                'business_unit_code' => 'dkk',
                'title' => 'Café DKK (Kas Kasir & Kas Besar)',
                'subtitle' => 'Kas Kasir DKK.xlsx (Omset harian) & opsional Kas Besar DKK.xlsx (Biaya)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'mohala' => [
                'code' => 'mohala',
                'business_unit_code' => 'mohala',
                'title' => 'Mohala Bakery (Kas Besar HO)',
                'subtitle' => 'KAS BESAR HO MOHALA BAKERY.xlsx (+ Mutasi Bank Mba Vio menyusul)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'sangria' => [
                'code' => 'sangria',
                'business_unit_code' => 'sangria',
                'title' => 'Sangria Resto (Kas Besar HO)',
                'subtitle' => 'KAS BESAR HO SANGRIA RESTO.xlsx (+ Mutasi Bank Mba Vio menyusul)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'abc' => [
                'code' => 'abc',
                'business_unit_code' => 'abc',
                'title' => 'ABC / Heinz (Data Master Depo)',
                'subtitle' => 'Upload .zip Data Master All Depo atau CSV Sales Invoice & Return Outlet per depo',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'ccod' => [
                'code' => 'ccod',
                'business_unit_code' => 'ccod',
                'title' => 'CCOD / Coca-Cola (Data Master)',
                'subtitle' => 'Upload .zip Data Master All Depo / per cabang CCOD (.zip, .csv, .xlsx) — anti-duplikat',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'universal' => [
                'code' => 'universal',
                'business_unit_code' => null,
                'title' => 'Template Universal Sementara (Semua Unit Excel)',
                'subtitle' => 'Format baku Template Holding (Entitas, Periode, Tipe, Kategori, Kode, Akun, Nominal)',
                'accepts_multiple' => false,
                'supports_date_range' => false,
            ],
        ];
    }

    /**
     * Proses dan rangkum file mentahan sementara menjadi pratinjau P&L/Neraca tanpa menyimpan ke DB.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function previewTempImport(string $mode, array $files, array $options = []): array
    {
        if (empty($files)) {
            throw new \InvalidArgumentException('Minimal satu berkas Excel harus diunggah.');
        }

        $targetPeriod = $this->normalizePeriod((string) ($options['period'] ?? date('Y-m')));
        $useCustomRange = $mode === 'kandang';
        $dateFrom = $useCustomRange && ! empty($options['date_from'])
            ? Carbon::parse((string) $options['date_from'])->startOfDay()
            : Carbon::parse($targetPeriod)->startOfMonth()->startOfDay();
        $dateTo = $useCustomRange && ! empty($options['date_to'])
            ? Carbon::parse((string) $options['date_to'])->endOfDay()
            : Carbon::parse($targetPeriod)->endOfMonth()->endOfDay();

        $result = match ($mode) {
            'kandang' => $this->previewKandangFiles($files, $targetPeriod, $dateFrom, $dateTo),
            'aqua' => $this->previewAquaFiles($files, $targetPeriod, ! empty($options['filter_period'])),
            'fmcg' => $this->previewFmcgExtractFiles($files, $targetPeriod, ! empty($options['filter_period'])),
            'dkk' => $this->previewDkkFiles($files, $targetPeriod, $dateFrom, $dateTo),
            'mohala' => $this->previewMbaVioUnitFiles('mohala', 'MOHALA', $files, $targetPeriod, $dateFrom, $dateTo),
            'sangria' => $this->previewMbaVioUnitFiles('sangria', 'SANGRIA', $files, $targetPeriod, $dateFrom, $dateTo),
            'abc' => $this->previewAbcMasterFiles($files, $targetPeriod),
            'ccod' => $this->previewCcodMasterFiles($files, $targetPeriod),
            'universal' => $this->previewUniversalTemplate(
                $files[0],
                (string) ($options['business_unit_code'] ?? '')
            ),
            default => throw new \InvalidArgumentException("Mode import sementara '{$mode}' tidak dikenali."),
        };

        $result['summary'] = $this->calculateSummary($result['records']);
        $result['locked_periods'] = $this->findLockedFinalPeriods(
            $result['business_unit_code'],
            $result['records']
        );

        return $result;
    }

    /**
     * Simpan hasil rekap sementara ke global_financial_records dengan status 'running'.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    public function commitTempRecords(
        string $businessUnitCode,
        array $records,
        string $filenameLabel,
        array $meta = []
    ): array {
        if (empty($records)) {
            throw new \InvalidArgumentException('Tidak ada baris data akun sementara yang dapat disimpan.');
        }

        $isMultiUnitBundle = $businessUnitCode === 'mohala_sangria';
        $excelUnits = GlobalBusinessUnit::query()
            ->where('data_source', 'excel')
            ->get()
            ->keyBy('code');

        if (! $isMultiUnitBundle && ! $excelUnits->has($businessUnitCode)) {
            throw new \InvalidArgumentException("Unit bisnis '{$businessUnitCode}' tidak mendukung import sementara Excel.");
        }

        $normalized = [];
        $scopes = [];
        $periods = [];
        $entities = [];
        $unitsByRowCount = [];
        $now = now();

        foreach ($records as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            $accName = trim((string) ($row['account_name'] ?? ''));
            if ($accName === '' || abs($amount) < 0.01) {
                continue;
            }

            $rowBuCode = trim((string) ($row['business_unit_code'] ?? ''));
            if ($rowBuCode === '' || $rowBuCode === 'mohala_sangria') {
                $rowBuCode = $isMultiUnitBundle
                    ? (str_contains(strtoupper((string) ($row['entity_code'] ?? '')), 'SANGRIA') ? 'sangria' : 'mohala')
                    : $businessUnitCode;
            }

            if (! $excelUnits->has($rowBuCode)) {
                throw new \InvalidArgumentException("Unit bisnis '{$rowBuCode}' tidak mendukung import sementara Excel.");
            }

            $period = $this->normalizePeriod((string) ($row['period'] ?? date('Y-m-01')));
            $reportType = in_array($row['report_type'] ?? 'pnl', ['pnl', 'balance_sheet'], true)
                ? (string) $row['report_type']
                : 'pnl';
            $entityCode = strtoupper(trim((string) ($row['entity_code'] ?? strtoupper($rowBuCode))));
            $category = (string) ($row['category'] ?? ($reportType === 'balance_sheet' ? 'asset' : 'opex'));

            $normalized[] = [
                'business_unit_code' => $rowBuCode,
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
                'category' => $category,
                'sub_category' => $row['sub_category'] ?? null,
                'account_code' => ! empty($row['account_code']) ? trim((string) $row['account_code']) : null,
                'account_name' => $accName,
                'amount' => round($amount, 2),
                'status' => 'running',
                'source_type' => 'excel_temp',
                'notes' => ! empty($row['notes']) ? mb_substr(trim((string) $row['notes']), 0, 500) : "Data sementara: {$filenameLabel}",
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $scopeKey = "{$rowBuCode}|{$entityCode}|{$period}|{$reportType}";
            $scopes[$scopeKey] = [
                'business_unit_code' => $rowBuCode,
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
            ];
            $periods[$period] = true;
            $entities[$entityCode] = true;
            $unitsByRowCount[$rowBuCode] = ($unitsByRowCount[$rowBuCode] ?? 0) + 1;
        }

        if (empty($normalized)) {
            throw new \InvalidArgumentException('Semua baris nominal bernilai 0 atau kosong, tidak ada yang disimpan.');
        }

        // Proteksi: jangan izinkan menimpa periode yang sudah punya data Resmi Closing (final)
        $locked = $this->findLockedFinalPeriods($businessUnitCode, $normalized);
        if (! empty($locked)) {
            $labels = collect($locked)
                ->map(fn (array $item): string => "{$item['entity_code']} (".Carbon::parse($item['period'])->translatedFormat('F Y').' '.strtoupper($item['report_type']).')')
                ->unique()
                ->implode(', ');

            throw new \RuntimeException("Import sementara ditolak karena periode sudah berstatus Resmi Closing (Final): {$labels}. Gunakan menu /sync jika ingin memperbarui laporan resmi.");
        }

        DB::transaction(function () use ($excelUnits, $scopes, $normalized, $filenameLabel, $meta, $unitsByRowCount): void {
            $existingEntities = GlobalEntity::query()->pluck('code')->all();
            foreach ($scopes as $scope) {
                $rowBuCode = $scope['business_unit_code'];
                $entityCode = $scope['entity_code'];
                $unit = $excelUnits->get($rowBuCode);
                if ($unit && ! in_array($entityCode, $existingEntities, true)) {
                    GlobalEntity::create([
                        'business_unit_id' => $unit->id,
                        'code' => $entityCode,
                        'name' => $this->resolveEntityLabel($rowBuCode, $entityCode),
                        'location' => 'Unit '.strtoupper($rowBuCode),
                        'is_active' => true,
                    ]);
                    $existingEntities[] = $entityCode;
                }
            }

            // Hapus data sementara (running / excel_temp) sebelumnya pada cakupan unit-entitas-periode-tipe yang sama agar idempoten
            foreach ($scopes as $scope) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', $scope['business_unit_code'])
                    ->where('entity_code', $scope['entity_code'])
                    ->where('period', $scope['period'])
                    ->where('report_type', $scope['report_type'])
                    ->where(function ($q): void {
                        $q->where('source_type', 'excel_temp')
                            ->orWhere('status', 'running');
                    })
                    ->delete();
            }

            foreach (array_chunk($normalized, 500) as $chunk) {
                GlobalFinancialRecord::insert($chunk);
            }

            foreach (array_keys($unitsByRowCount) as $logBuCode) {
                $buRows = array_values(array_filter(
                    $normalized,
                    fn (array $r): bool => $r['business_unit_code'] === $logBuCode
                ));
                GlobalIngestionLog::create([
                    'business_unit_code' => $logBuCode,
                    'source_type' => 'excel_temp',
                    'filename' => mb_substr($filenameLabel, 0, 250),
                    'records_count' => count($buRows),
                    'status' => 'success',
                    'details' => json_encode(array_merge([
                        'type' => 'temp_import_running',
                        'periods' => array_values(array_unique(array_column($buRows, 'period'))),
                        'entities' => array_values(array_unique(array_column($buRows, 'entity_code'))),
                    ], $meta)),
                ]);
            }
        });

        // Sinkronisasi eliminasi jika ada Balance Sheet sementara
        $bsPeriods = array_values(array_unique(array_map(
            fn (array $r): string => $r['period'],
            array_filter($normalized, fn (array $r): bool => $r['report_type'] === 'balance_sheet')
        )));
        foreach ($bsPeriods as $bsPeriod) {
            $this->eliminationService->syncEliminationsForPeriod($bsPeriod);
        }

        return [
            'records_inserted' => count($normalized),
            'periods' => array_keys($periods),
            'entities' => array_keys($entities),
            'summary' => $this->calculateSummary($normalized),
        ];
    }

    /**
     * Cek apakah kombinasi unit/entitas/periode/tipe laporan sudah memiliki data Final Closing.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array{entity_code: string, period: string, report_type: string}>
     */
    public function findLockedFinalPeriods(string $businessUnitCode, array $records): array
    {
        $checked = [];
        $locked = [];

        foreach ($records as $row) {
            $rowBuCode = trim((string) ($row['business_unit_code'] ?? '')) ?: $businessUnitCode;
            $period = $this->normalizePeriod((string) ($row['period'] ?? ''));
            $reportType = (string) ($row['report_type'] ?? 'pnl');
            $entityCode = strtoupper(trim((string) ($row['entity_code'] ?? strtoupper($rowBuCode))));
            $key = "{$rowBuCode}|{$entityCode}|{$period}|{$reportType}";

            if (isset($checked[$key])) {
                continue;
            }
            $checked[$key] = true;

            $exists = GlobalFinancialRecord::query()
                ->where('business_unit_code', $rowBuCode)
                ->where('entity_code', $entityCode)
                ->where('period', $period)
                ->where('report_type', $reportType)
                ->where('status', 'final')
                ->whereIn('source_type', ['excel_upload', 'database_sync', 'api'])
                ->exists();

            if ($exists) {
                $locked[] = [
                    'entity_code' => $entityCode,
                    'period' => $period,
                    'report_type' => $reportType,
                ];
            }
        }

        return $locked;
    }

    /**
     * Pratinjau gabungan 5 file mentah Kandang (Mba Siska).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewKandangFiles(
        array $files,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo
    ): array {
        $aggregated = [];
        $warnings = [];
        $info = [];
        $filesSummary = [];

        $hasMutasi = false;
        $hasBiayaKas = false;
        $hasGasSupport = false;
        $hasSekamSupport = false;
        $skippedInternalCount = 0;

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $upperName = strtoupper($name);

            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheetNames = $reader->listWorksheetNames($path);
            $upperSheets = array_map(fn (string $s): string => strtoupper(trim($s)), $sheetNames);

            // 1. Deteksi Mutasi kandang ayam.xlsx
            if (str_contains($upperName, 'MUTASI') || collect($upperSheets)->contains(fn (string $s): bool => str_contains($s, 'BCA(') || str_contains($s, 'MANDIRI('))) {
                $hasMutasi = true;
                $ss = $reader->load($path);
                $matchedRows = 0;

                foreach ($ss->getAllSheets() as $ws) {
                    if ($ws->getSheetState() !== 'visible') {
                        continue;
                    }
                    $sheetUpper = strtoupper(trim($ws->getTitle()));
                    if (! str_contains($sheetUpper, 'BCA') && ! str_contains($sheetUpper, 'MANDIRI')) {
                        continue;
                    }

                    $maxRow = $ws->getHighestDataRow();
                    for ($r = 7; $r <= $maxRow; $r++) {
                        $rawDate = $ws->getCell('A'.$r)->getValue();
                        $parsedDate = $this->parseFlexibleDate($rawDate);
                        if (! $parsedDate || $parsedDate->lt($dateFrom) || $parsedDate->gt($dateTo)) {
                            continue;
                        }

                        $ket = trim((string) $ws->getCell('B'.$r)->getValue());
                        $kat = strtolower(trim((string) $ws->getCell('C'.$r)->getValue()));
                        $deb = $this->readSheetNumeric($ws, 'D'.$r);
                        $kre = $this->readSheetNumeric($ws, 'E'.$r);
                        $ketLower = strtolower($ket);

                        if ($ket === '' || ($deb == 0.0 && $kre == 0.0)) {
                            continue;
                        }

                        // Abaikan mutasi internal / non-P&L / potensi double-counting dengan kasbon kas kecil
                        if (
                            in_array($kat, ['pemindahan', 'kas', '-/+', '- / +', '+/-'], true)
                            || str_contains($ketLower, 'pemindahan')
                            || str_contains($ketLower, 'setor awal')
                            || str_contains($ketLower, 'ganti kasbon')
                            || str_contains($ketLower, 'ganti kas bon')
                            || str_contains($ketLower, 'salah transfer')
                            || str_contains($ketLower, 'lebih setor')
                            || str_contains($ketLower, 'lebih bayar')
                            || str_contains($ketLower, 'kurang bayar')
                        ) {
                            $skippedInternalCount++;

                            continue;
                        }

                        $matchedRows++;
                        $entities = $this->resolveKandangEntitiesFromText($ketLower);
                        $shareCount = count($entities);

                        if ($deb > 0) {
                            [$cat, $code, $accName] = $this->classifyKandangIncome($ketLower);
                            foreach ($entities as $ent) {
                                $this->addAggregated($aggregated, 'kandang', $ent, $targetPeriod, 'pnl', $cat, $code, $accName, $deb / $shareCount, "Mutasi Bank ({$ws->getTitle()})");
                            }
                        }

                        if ($kre > 0) {
                            [$cat, $code, $accName] = $this->classifyKandangExpense($ketLower, $kat);
                            foreach ($entities as $ent) {
                                $this->addAggregated($aggregated, 'kandang', $ent, $targetPeriod, 'pnl', $cat, $code, $accName, $kre / $shareCount, "Mutasi Bank ({$ws->getTitle()})");
                            }
                        }
                    }
                }

                $filesSummary[] = "{$name}: Mutasi Rekening Bank ({$matchedRows} transaksi pada rentang tanggal)";
            }
            // 2. Deteksi Biaya Period Kandang (Sheet1: NO | TANGGAL | KETERANGAN | TYPE | MASUK | KELUAR)
            elseif (str_contains($upperName, 'BIAYA') || in_array('RICIAN DO PANEN', $upperSheets, true) || in_array('RINCIAN DO PANEN', $upperSheets, true)) {
                $hasBiayaKas = true;
                $reader->setLoadSheetsOnly([$sheetNames[0]]);
                $ws = $reader->load($path)->getSheet(0);
                $matchedRows = 0;

                $targetEntity = 'KD_PML_1';
                if (str_contains($upperName, 'KANDANG 2') || str_contains($upperName, 'PERIOD 32')) {
                    $targetEntity = 'KD_PML_2';
                } elseif (str_contains($upperName, 'KEBUMEN')) {
                    $targetEntity = 'KD_KBM';
                }

                $maxRow = $ws->getHighestDataRow();
                for ($r = 5; $r <= $maxRow; $r++) {
                    $rawDate = $ws->getCell('B'.$r)->getValue();
                    $parsedDate = $this->parseFlexibleDate($rawDate);
                    if (! $parsedDate || $parsedDate->lt($dateFrom) || $parsedDate->gt($dateTo)) {
                        continue;
                    }

                    $typeCol = strtoupper(trim((string) $ws->getCell('D'.$r)->getValue()));
                    $keluarRaw = $ws->getCell('F'.$r)->getValue();
                    if (is_string($keluarRaw) && str_contains(strtoupper($keluarRaw), 'SUM(')) {
                        continue;
                    }

                    $keluar = $this->readSheetNumeric($ws, 'F'.$r);
                    if ($keluar <= 0 || $typeCol === 'BON MJKB' || $typeCol === '') {
                        continue;
                    }

                    $matchedRows++;
                    [$code, $accName] = match (true) {
                        str_contains($typeCol, 'PAKAN') => ['6000-08', 'Biaya BM Pakan'],
                        str_contains($typeCol, 'DOC') => ['6000-09', 'Biaya BM DOC'],
                        str_contains($typeCol, 'PANEN') => ['6000-10', 'Biaya BM Panen'],
                        default => ['6000-07', 'Biaya Ops Kandang'],
                    };

                    $this->addAggregated($aggregated, 'kandang', $targetEntity, $targetPeriod, 'pnl', 'opex', $code, $accName, $keluar, "Kas Kecil {$name}");
                }

                $filesSummary[] = "{$name}: Biaya Kas Kecil {$targetEntity} ({$matchedRows} transaksi keluar)";
            }
            // 3. File pendukung fisik (Gas / Sekam)
            elseif (str_contains($upperName, 'GAS') || str_contains($upperName, 'SEKAM')) {
                if (str_contains($upperName, 'GAS')) {
                    $hasGasSupport = true;
                    $filesSummary[] = "{$name}: Log fisik tabung LPG (referensi penyesuaian stok Gas)";
                } else {
                    $hasSekamSupport = true;
                    $filesSummary[] = "{$name}: Log fisik stok karung Sekam (referensi penyesuaian stok Sekam)";
                }
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai salah satu dari 5 pola file Kandang (Mutasi / Biaya Period / Gas / Sekam) dan dilewati.";
            }
        }

        if ($skippedInternalCount > 0) {
            $info[] = "{$skippedInternalCount} baris transfer internal / pemindahan / ganti kasbon / koreksi diabaikan otomatis agar tidak terhitung ganda.";
        }
        if ($hasMutasi) {
            $info[] = 'Catatan: Pengeluaran di Mutasi Bank yang mencakup Pemalang umum dibagi 50:50 antara KD_PML_1 & KD_PML_2; khusus Kebumen diarahkan ke KD_KBM.';
        }
        if (! $hasMutasi) {
            $warnings[] = 'Mutasi kandang ayam.xlsx belum diunggah — Pendapatan Panen (Cemerlang Unggas) & Biaya Bank/Gaji/Listrik tidak masuk.';
        }
        if (! $hasBiayaKas) {
            $warnings[] = 'File Biaya Period Kandang (kas kecil & BM) belum diunggah — Biaya Ops Kandang & BM Panen/Pakan/DOC tidak masuk.';
        }
        if ($hasGasSupport || $hasSekamSupport) {
            $info[] = 'File fisik Gas/Sekam hanya memuat qty tabung/karung; biaya Gas & Sekam saat ini menggunakan nilai pembelian kas/bank di Mutasi (sesuaikan nominal pemakaian stok bila perlu).';
        }
        $warnings[] = 'P&L sementara ini belum mencakup Insentif Tim, Anggaran THR, Penyusutan Aset, serta tagihan akhir bulan yang dibayar di bulan berikutnya.';

        return [
            'mode' => 'kandang',
            'business_unit_code' => 'kandang',
            'period' => $targetPeriod,
            'date_range' => ['from' => $dateFrom->format('Y-m-d'), 'to' => $dateTo->format('Y-m-d')],
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Pratinjau file mentah AQUA (DBE penjualan & BKUBTU biaya operasional).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewAquaFiles(array $files, string $targetPeriod, bool $filterTargetPeriod): array
    {
        $aggregated = [];
        $warnings = [];
        $info = [];
        $filesSummary = [];

        $hasDbe = false;
        $hasBku = false;
        $periodsFound = [];

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $headers = $this->readFirstRowHeaders($path);
            $upperHeaders = array_map(fn (string $h): string => strtoupper(trim($h)), $headers);
            $headerJoined = implode('|', $upperHeaders);

            if (str_contains($headerJoined, 'ID DO') && str_contains($headerJoined, 'DPP')) {
                $hasDbe = true;
                $colIdx = array_flip($upperHeaders);
                $cDate = $colIdx['TANGGAL DO'] ?? $colIdx['TANGGAL'] ?? null;
                $cTipe = $colIdx['TIPE_ITEMORDER'] ?? null;
                $cStatus = $colIdx['STATUS'] ?? null;
                $cDpp = $colIdx['DPP'] ?? null;
                $cTax = $colIdx['PAJAK'] ?? null;

                $stats = ['jual' => 0, 'retur' => 0, 'prodsupp' => 0, 'skipped_status' => 0, 'total_tax' => 0.0];

                $this->iterateFileRows($path, function (array $row) use (
                    &$aggregated,
                    &$stats,
                    &$periodsFound,
                    $cDate,
                    $cTipe,
                    $cStatus,
                    $cDpp,
                    $cTax,
                    $targetPeriod,
                    $filterTargetPeriod,
                    $name
                ): void {
                    if ($cStatus !== null) {
                        $status = strtoupper(trim((string) ($row[$cStatus] ?? '')));
                        if ($status !== '' && $status !== 'APPLIED') {
                            $stats['skipped_status']++;

                            return;
                        }
                    }

                    $rowPeriod = $targetPeriod;
                    if ($cDate !== null && isset($row[$cDate]) && $row[$cDate] !== '') {
                        $dt = $this->parseFlexibleDate($row[$cDate]);
                        if ($dt) {
                            $rowPeriod = $dt->format('Y-m-01');
                        }
                    }
                    if ($filterTargetPeriod && $rowPeriod !== $targetPeriod) {
                        return;
                    }

                    $periodsFound[$rowPeriod] = true;
                    $tipe = strtoupper(trim((string) ($row[$cTipe] ?? 'JUAL')));
                    $dpp = $this->cleanNumeric($row[$cDpp] ?? 0);
                    $tax = $cTax !== null ? $this->cleanNumeric($row[$cTax] ?? 0) : 0.0;

                    if ($tipe === 'PRODSUPP' || abs($dpp) < 0.0001) {
                        if ($tipe === 'PRODSUPP') {
                            $stats['prodsupp']++;
                        }

                        return;
                    }

                    if ($tipe === 'RETUR') {
                        $stats['retur']++;
                        $val = -abs($dpp);
                        $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'revenue', '4000-01-002', 'Retur Penjualan AQUA (DPP Sementara)', $val, "DBE: {$name}");
                    } else {
                        $stats['jual']++;
                        $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'revenue', '4000-01-001', 'Penjualan AQUA (DPP Sementara)', $dpp, "DBE: {$name}");
                    }
                    $stats['total_tax'] += $tax;
                });

                $filesSummary[] = "{$name}: DBE Penjualan ({$stats['jual']} baris JUAL, {$stats['retur']} RETUR, {$stats['prodsupp']} PRODSUPP bonus diabaikan)";
                $info[] = 'Nilai diambil dari kolom DPP (sebelum PPN); total Pajak/PPN keluaran pada DBE sebesar Rp '.number_format($stats['total_tax'], 0, ',', '.').' tidak dimasukkan ke omset P&L.';
            } elseif (str_contains($headerJoined, 'SZDOCSTATUS') || str_contains($headerJoined, 'NAMA_TRANSAKSI')) {
                $hasBkuCol = in_array('BKU', $upperHeaders, true);
                $hasBtuCol = in_array('BTU', $upperHeaders, true);
                if ($hasBtuCol && ! $hasBkuCol) {
                    $warnings[] = "File '{$name}' terdeteksi sebagai BTU (Bukti Terima Uang / kas masuk pelunasan piutang) dan dilewati otomatis agar tidak masuk menjadi biaya operasional.";
                    $filesSummary[] = "{$name}: BTU Kas Masuk (dilewati otomatis — bukan biaya/omset P&L)";

                    continue;
                }

                $hasBku = true;
                $colIdx = array_flip($upperHeaders);
                $cStatus = $colIdx['SZDOCSTATUS'] ?? null;
                $cDate = $colIdx['DTMDOC'] ?? null;
                $cBku = $colIdx['BKU'] ?? null;
                $cAccId = $colIdx['SZACCOUNTID'] ?? null;
                $cAmount = $colIdx['DECAMOUNT'] ?? null;
                $cNama = $colIdx['NAMA_TRANSAKSI'] ?? null;

                $stats = ['applied' => 0, 'draft_skipped' => 0, 'asset_skipped' => 0, 'asset_amount' => 0.0];

                $this->iterateFileRows($path, function (array $row) use (
                    &$aggregated,
                    &$stats,
                    &$periodsFound,
                    $cStatus,
                    $cDate,
                    $cBku,
                    $cAccId,
                    $cAmount,
                    $cNama,
                    $targetPeriod,
                    $filterTargetPeriod,
                    $name
                ): void {
                    $status = strtoupper(trim((string) ($row[$cStatus] ?? '')));
                    if ($status !== '' && $status !== 'APPLIED') {
                        $stats['draft_skipped']++;

                        return;
                    }

                    $bkuType = $cBku !== null ? strtoupper(trim((string) ($row[$cBku] ?? ''))) : 'OUT';
                    if ($bkuType !== 'OUT') {
                        return;
                    }

                    $rowPeriod = $targetPeriod;
                    if ($cDate !== null && isset($row[$cDate]) && $row[$cDate] !== '') {
                        $dt = $this->parseFlexibleDate($row[$cDate]);
                        if ($dt) {
                            $rowPeriod = $dt->format('Y-m-01');
                        }
                    }
                    if ($filterTargetPeriod && $rowPeriod !== $targetPeriod) {
                        return;
                    }

                    $accId = trim((string) ($row[$cAccId] ?? ''));
                    $accName = trim((string) ($row[$cNama] ?? 'Biaya Operasional BKU'));
                    $amount = $this->cleanNumeric($row[$cAmount] ?? 0);
                    if (abs($amount) < 0.01) {
                        return;
                    }

                    // Sisihkan pembelian inventaris kantor (aset tetap, bukan biaya OPEX)
                    if ($accId === '822006' || str_contains(strtoupper($accName), 'PEMBELIAN INVENTARIS')) {
                        $stats['asset_skipped']++;
                        $stats['asset_amount'] += $amount;

                        return;
                    }

                    $stats['applied']++;
                    $periodsFound[$rowPeriod] = true;
                    $displayName = $accId !== '' ? "{$accId} - {$accName}" : $accName;
                    $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'opex', $accId ?: null, $displayName, $amount, "BKUBTU: {$name}");
                });

                $filesSummary[] = "{$name}: BKUBTU Biaya ({$stats['applied']} baris Applied, {$stats['draft_skipped']} Draft dilewati)";
                if ($stats['asset_skipped'] > 0) {
                    $warnings[] = "{$stats['asset_skipped']} baris akun 822006 Pembelian Inventaris (Rp ".number_format($stats['asset_amount'], 0, ',', '.').') dikecualikan dari OPEX karena bersifat aset.';
                }
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai DBE maupun BKUBTU MJS dan dilewati.";
            }
        }

        if (! $hasBku) {
            $warnings[] = 'File BKUBTU MJS tidak ikut diunggah — hanya Omset (DBE) yang masuk, Biaya Operasional belum terisi.';
        }
        if (! $hasDbe) {
            $warnings[] = 'File DBE tidak ikut diunggah — hanya Biaya Operasional (BKUBTU) yang masuk, Omset belum terisi.';
        }
        $warnings[] = 'HPP (5000-01-001) & Gaji/Penyusutan HO tidak tersedia di DBE/BKUBTU, sehingga Laba Kotor sementara masih sebelum HPP.';

        return [
            'mode' => 'aqua',
            'business_unit_code' => 'aqua',
            'period' => ! empty($periodsFound) ? array_key_first($periodsFound) : $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Pratinjau satu atau banyak file Data Extract / UID Extract Unilever (MJP), termasuk format bertitik-koma (;).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewFmcgExtractFiles(array $files, string $targetPeriod, bool $filterTargetPeriod): array
    {
        $aggregated = [];
        $periodsFound = [];
        $filesSummary = [];
        $totalTaxAll = 0.0;
        $datePeriodCache = [];

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $periodTotals = [];
            $stats = ['sales_rows' => 0, 'return_rows' => 0, 'total_tax' => 0.0];
            $colMap = null;

            $processExtractRow = function (array $row, bool $isSemicolon) use (
                &$colMap,
                &$periodTotals,
                &$periodsFound,
                &$stats,
                &$datePeriodCache,
                $targetPeriod,
                $filterTargetPeriod
            ): void {
                if ($colMap === null) {
                    return;
                }

                if ($isSemicolon && strtoupper(trim((string) ($row[0] ?? ''))) === 'DISTID') {
                    return;
                }

                $cGsv = $colMap['gsv'];
                if ($cGsv === null || ! array_key_exists($cGsv, $row)) {
                    return;
                }

                $cDate = $colMap['date'];
                $rowPeriod = $targetPeriod;
                if ($cDate !== null && isset($row[$cDate]) && $row[$cDate] !== '') {
                    $rawDt = is_scalar($row[$cDate]) ? trim((string) $row[$cDate]) : $row[$cDate];
                    if (is_string($rawDt)) {
                        if (! array_key_exists($rawDt, $datePeriodCache)) {
                            $dt = $this->parseFlexibleDate($rawDt);
                            $datePeriodCache[$rawDt] = $dt ? $dt->format('Y-m-01') : null;
                        }
                        if ($datePeriodCache[$rawDt] !== null) {
                            $rowPeriod = $datePeriodCache[$rawDt];
                        }
                    } else {
                        $dt = $this->parseFlexibleDate($rawDt);
                        if ($dt) {
                            $rowPeriod = $dt->format('Y-m-01');
                        }
                    }
                }
                if ($filterTargetPeriod && $rowPeriod !== $targetPeriod) {
                    return;
                }

                $cBilling = $colMap['billing'];
                $cDisc = $colMap['disc'];
                $cTax = $colMap['tax'];

                $billing = strtoupper(trim((string) ($row[$cBilling] ?? '')));
                $gsv = $this->cleanNumeric($row[$cGsv] ?? 0);
                $disc = $cDisc !== null ? $this->cleanNumeric($row[$cDisc] ?? 0) : 0.0;
                $tax = $cTax !== null ? $this->cleanNumeric($row[$cTax] ?? 0) : 0.0;

                $periodsFound[$rowPeriod] = true;
                if (! isset($periodTotals[$rowPeriod])) {
                    $periodTotals[$rowPeriod] = ['sales' => 0.0, 'return' => 0.0, 'disc' => 0.0];
                }

                $isReturn = str_contains($billing, 'RETURN');
                if ($isReturn) {
                    $stats['return_rows']++;
                    $periodTotals[$rowPeriod]['return'] += ($gsv < 0 ? $gsv : -$gsv);
                } else {
                    $stats['sales_rows']++;
                    $periodTotals[$rowPeriod]['sales'] += $gsv;
                }

                if (abs($disc) >= 0.01) {
                    $periodTotals[$rowPeriod]['disc'] += ($isReturn ? abs($disc) : -abs($disc));
                }

                $stats['total_tax'] += $tax;
            };

            $resolveColMap = function (array $headers) use ($name): array {
                $upperHeaders = array_map(fn (string $h): string => strtoupper(trim($h)), $headers);
                $headerJoined = implode('|', $upperHeaders);

                if (! str_contains($headerJoined, 'INVNUMBER') || ! str_contains($headerJoined, 'GSV')) {
                    throw new \InvalidArgumentException("File '{$name}' bukan format Data Extract / UID Extract Unilever (kolom INVNumber / GSV tidak ditemukan).");
                }

                $colIdx = array_flip($upperHeaders);

                return [
                    'billing' => $colIdx['BILLING TYPE'] ?? null,
                    'date' => $colIdx['INVDATE'] ?? null,
                    'gsv' => $colIdx['GSV'] ?? null,
                    'disc' => $colIdx['DISCOUNT'] ?? null,
                    'tax' => $colIdx['TAX'] ?? null,
                ];
            };

            // Jalur cepat tanpa menulis file XML sementara ke disk untuk UID Extract inlineStr bertitik-koma
            $usedFastInline = $this->tryStreamSemicolonInlineXlsx(
                $path,
                function (array $headerCols) use (&$colMap, $resolveColMap): void {
                    $colMap = $resolveColMap($headerCols);
                },
                function (array $dataCols) use ($processExtractRow): void {
                    $processExtractRow($dataCols, true);
                }
            );

            if (! $usedFastInline) {
                $headers = $this->readFirstRowHeaders($path);
                $isSemicolon = count($headers) === 1 && str_contains($headers[0], ';');
                if ($isSemicolon) {
                    $headers = array_map('trim', explode(';', $headers[0]));
                }
                $colMap = $resolveColMap($headers);

                $this->iterateFileRows($path, function (array $row) use ($isSemicolon, $processExtractRow): void {
                    if ($isSemicolon) {
                        $line = trim((string) ($row[0] ?? ''));
                        if ($line === '') {
                            return;
                        }
                        $row = explode(';', $line);
                    }
                    $processExtractRow($row, $isSemicolon);
                });
            }

            foreach ($periodTotals as $rowPeriod => $totals) {
                if (abs($totals['sales']) >= 0.01) {
                    $this->addAggregated($aggregated, 'fmcg', 'MJP', $rowPeriod, 'pnl', 'revenue', '4000-01-001', 'Penjualan Unilever (GSV Sementara)', $totals['sales'], "Data Extract: {$name}");
                }
                if (abs($totals['return']) >= 0.01) {
                    $this->addAggregated($aggregated, 'fmcg', 'MJP', $rowPeriod, 'pnl', 'revenue', '4000-01-002', 'Retur Penjualan Unilever (Sementara)', $totals['return'], "Data Extract: {$name}");
                }
                if (abs($totals['disc']) >= 0.01) {
                    $this->addAggregated($aggregated, 'fmcg', 'MJP', $rowPeriod, 'pnl', 'revenue', '4000-01-003', 'Potongan Penjualan Unilever (Sementara)', $totals['disc'], "Data Extract: {$name}");
                }
            }

            $totalTaxAll += $stats['total_tax'];
            $filesSummary[] = "{$name}: {$stats['sales_rows']} baris penjualan normal, {$stats['return_rows']} baris retur (Entitas MJP).";
        }

        return [
            'mode' => 'fmcg',
            'business_unit_code' => 'fmcg',
            'period' => ! empty($periodsFound) ? array_key_first($periodsFound) : $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => [
                'Omset dihitung dari GSV & Discount (sebelum Tax). Total PPN pada gabungan file ini sebesar Rp '.number_format($totalTaxAll, 0, ',', '.').' tidak masuk ke P&L.',
            ],
            'warnings' => [
                'Data Extract / UID Extract hanya berisi Omset (Pendapatan Usaha). HPP/Pembelian (5000-001) dan Biaya Operasional (6000-...) belum tersedia pada file ini.',
            ],
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Pratinjau data master mentahan ABC / Heinz (Sales Invoice DPP & Return Outlet per depo).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewAbcMasterFiles(array $files, string $targetPeriod): array
    {
        $targetYm = substr($targetPeriod, 0, 7);
        $entityTotals = [];
        $seenHashes = [];
        $processedFiles = 0;

        $this->collectRawStreamsFromInputs($files, function (string $virtualPath, string $localPath, string $ext) use (
            $targetYm,
            &$entityTotals,
            &$seenHashes,
            &$processedFiles
        ): void {
            if ($ext !== 'csv' || str_contains(strtoupper($virtualPath), 'CCOD')) {
                return;
            }

            $hash = hash_file('sha256', $localPath);
            if ($hash !== false) {
                if (isset($seenHashes[$hash])) {
                    return;
                }
                $seenHashes[$hash] = true;
            }

            $fp = fopen($localPath, 'rb');
            if ($fp === false) {
                return;
            }

            try {
                $delimiter = $this->detectCsvDelimiter($fp);
                $rawHeader = fgetcsv($fp, 0, $delimiter, '"', '\\');
                if (! is_array($rawHeader) || empty($rawHeader)) {
                    return;
                }
                $hdrMap = $this->normalizeCsvHeaderMap($rawHeader);

                $isSales = isset($hdrMap['invoice_number'], $hdrMap['earnings_before_tax'], $hdrMap['invoice_date']);
                $isReturn = isset($hdrMap['grn_date'], $hdrMap['credit_note_number'], $hdrMap['gross_amount']);
                if (! $isSales && ! $isReturn) {
                    return;
                }

                $entityCode = $this->resolveAbcEntityFromPath($virtualPath);
                $processedFiles++;

                if (! isset($entityTotals[$entityCode])) {
                    $entityTotals[$entityCode] = ['sales_ebt' => 0.0, 'ret_gross' => 0.0, 'sales_rows' => 0, 'ret_rows' => 0];
                }

                while (($row = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
                    if ($isSales) {
                        if ($this->extractYearMonthFast((string) ($row[$hdrMap['invoice_date']] ?? '')) !== $targetYm) {
                            continue;
                        }
                        $status = strtolower(trim((string) ($row[$hdrMap['invoice_status'] ?? -1] ?? '')));
                        if (in_array($status, ['cancelled', 'canceled', 'void'], true)) {
                            continue;
                        }
                        $entityTotals[$entityCode]['sales_ebt'] += $this->cleanNumeric($row[$hdrMap['earnings_before_tax']] ?? 0);
                        $entityTotals[$entityCode]['sales_rows']++;
                    } else {
                        if ($this->extractYearMonthFast((string) ($row[$hdrMap['grn_date']] ?? '')) !== $targetYm) {
                            continue;
                        }
                        $entityTotals[$entityCode]['ret_gross'] += abs($this->cleanNumeric($row[$hdrMap['gross_amount']] ?? 0));
                        $entityTotals[$entityCode]['ret_rows']++;
                    }
                }
            } finally {
                fclose($fp);
            }
        });

        ksort($entityTotals);
        $aggregated = [];
        $filesSummary = [];
        foreach ($entityTotals as $entityCode => $totals) {
            if (abs($totals['sales_ebt']) >= 0.01) {
                $this->addAggregated($aggregated, 'abc', $entityCode, $targetPeriod, 'pnl', 'revenue', '4000-01-01', 'Penjualan ABC (DPP Sementara)', $totals['sales_ebt'], "Data Master ABC ({$targetYm})");
            }
            if (abs($totals['ret_gross']) >= 0.01) {
                $this->addAggregated($aggregated, 'abc', $entityCode, $targetPeriod, 'pnl', 'revenue', '4000-04-01', 'Retur Outlet ABC (Sementara)', -$totals['ret_gross'], "Data Master ABC ({$targetYm})");
            }
            if ($totals['sales_rows'] > 0 || $totals['ret_rows'] > 0) {
                $filesSummary[] = "{$entityCode}: {$totals['sales_rows']} baris penjualan, {$totals['ret_rows']} baris retur ({$targetYm}).";
            }
        }

        if (empty($aggregated)) {
            $fallback = $this->fallbackUniversalPreviewIfMatched($files, 'abc', 'abc');
            if ($fallback !== null) {
                return $fallback;
            }

            throw new \InvalidArgumentException("Tidak ditemukan transaksi Penjualan/Retur ABC pada periode {$targetYm} dari {$processedFiles} berkas yang diperiksa.");
        }

        return [
            'mode' => 'abc',
            'business_unit_code' => 'abc',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => [
                "Otomatis tersaring ke periode {$targetYm}, mengecualikan nota berstatus Cancelled/Void, dan menggabungkan channel GT/MT/F per depo resmi ABC.",
            ],
            'warnings' => [
                'Data Master hanya berisi Penjualan & Retur Outlet (Pendapatan Usaha DPP). HPP akuntansi final & Biaya Operasional (BKU) belum tersedia pada arsip ini.',
            ],
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Pratinjau data master mentahan CCOD / Coca-Cola (.zip gabungan, .zip cabang, .csv, atau .xlsx) dengan deduplikasi invoice.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewCcodMasterFiles(array $files, string $targetPeriod): array
    {
        $targetYm = substr($targetPeriod, 0, 7);
        $entityTotals = [];
        $seenLines = [];
        $dedupSkipped = 0;

        $consumeSalesRow = function (string $entityCode, array $hdrMap, array $row) use (
            $targetYm,
            &$entityTotals,
            &$seenLines,
            &$dedupSkipped
        ): void {
            $cancel = strtolower(trim((string) ($row[$hdrMap['invoice cancel reason'] ?? -1] ?? ($row[$hdrMap['invoice cancellation reason'] ?? -1] ?? ''))));
            if ($cancel !== '' && ! in_array($cancel, ['not cancelled', 'not canceled'], true)) {
                return;
            }
            $txType = strtolower(trim((string) ($row[$hdrMap['transaction type'] ?? -1] ?? '')));
            if ($txType !== '' && str_contains($txType, 'cancel')) {
                return;
            }

            if ($this->extractYearMonthFast((string) ($row[$hdrMap['invoice date']] ?? '')) !== $targetYm) {
                return;
            }

            $invNo = trim((string) ($row[$hdrMap['invoice number']] ?? ''));
            $artCode = trim((string) ($row[$hdrMap['article code'] ?? -1] ?? ''));
            $amt = $this->cleanNumeric($row[$hdrMap['article total amount']] ?? 0);
            $dedupKey = "{$targetYm}|{$entityCode}|{$invNo}|{$artCode}|{$txType}|".round($amt, 2);

            if (isset($seenLines[$dedupKey])) {
                $dedupSkipped++;

                return;
            }
            $seenLines[$dedupKey] = true;

            if (! isset($entityTotals[$entityCode])) {
                $entityTotals[$entityCode] = ['raw_amt' => 0.0, 'rows' => 0];
            }
            $entityTotals[$entityCode]['raw_amt'] += $amt;
            $entityTotals[$entityCode]['rows']++;
        };

        $this->collectRawStreamsFromInputs($files, function (string $virtualPath, string $localPath, string $ext) use (
            $consumeSalesRow
        ): void {
            if (! in_array($ext, ['csv', 'xlsx'], true)) {
                return;
            }

            if ($ext === 'csv') {
                $fp = fopen($localPath, 'rb');
                if ($fp === false) {
                    return;
                }
                try {
                    $delimiter = $this->detectCsvDelimiter($fp);
                    $rawHeader = fgetcsv($fp, 0, $delimiter, '"', '\\');
                    if (! is_array($rawHeader) || empty($rawHeader)) {
                        return;
                    }
                    $hdrMap = $this->normalizeCsvHeaderMap($rawHeader);
                    if (! $this->isCcodOutletSalesHeader($hdrMap)) {
                        return;
                    }

                    $entityCode = $this->resolveCcodEntityFromPath($virtualPath);
                    while (($row = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
                        $consumeSalesRow($entityCode, $hdrMap, $row);
                    }
                } finally {
                    fclose($fp);
                }
            } elseif (stripos(basename($virtualPath), 'sales') !== false || stripos(basename($virtualPath), 'penjualan') !== false) {
                $hdrMap = null;
                $isValidSchema = false;
                $entityCode = $this->resolveCcodEntityFromPath($virtualPath);

                $this->streamXlsxSheet($localPath, function (array $row, int $rowNum) use (
                    &$hdrMap,
                    &$isValidSchema,
                    $entityCode,
                    $consumeSalesRow
                ): bool {
                    if ($rowNum === 1) {
                        $hdrMap = $this->normalizeCsvHeaderMap($row);
                        $isValidSchema = $this->isCcodOutletSalesHeader($hdrMap);

                        return $isValidSchema;
                    }
                    if ($isValidSchema && $hdrMap !== null) {
                        $consumeSalesRow($entityCode, $hdrMap, $row);
                    }

                    return true;
                });
            }
        });

        ksort($entityTotals);
        $aggregated = [];
        $filesSummary = [];
        foreach ($entityTotals as $entityCode => $totals) {
            if (abs($totals['raw_amt']) >= 0.01) {
                $dpp = round($totals['raw_amt'] / 1.11, 2);
                $note = 'DPP (= Total Nota Rp '.number_format($totals['raw_amt'], 0, ',', '.')." / 1,11), dedup {$targetYm}";
                $this->addAggregated($aggregated, 'ccod', $entityCode, $targetPeriod, 'pnl', 'revenue', '4000-01-01', 'Penjualan CCOD (DPP Sementara)', $dpp, $note);
            }
            $filesSummary[] = "{$entityCode}: {$totals['rows']} baris nota unik ({$targetYm}).";
        }

        if (empty($aggregated)) {
            $fallback = $this->fallbackUniversalPreviewIfMatched($files, 'ccod', 'ccod');
            if ($fallback !== null) {
                return $fallback;
            }

            throw new \InvalidArgumentException("Tidak ditemukan faktur penjualan outlet CCOD pada periode {$targetYm}.");
        }

        return [
            'mode' => 'ccod',
            'business_unit_code' => 'ccod',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => [
                "Otomatis menyaring skema Sales Outlet (mengabaikan GRN beli pabrik), membagi DPP ÷ 1,11 (non-PPN), memfilter periode {$targetYm}, dan membuang {$dedupSkipped} baris duplikat.",
            ],
            'warnings' => [
                'Data Master CCOD hanya berisi Penjualan (Pendapatan Usaha DPP). HPP & Biaya Operasional belum tersedia pada arsip ini.',
            ],
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Jika berkas yang diunggah pada kartu unit adalah Template Universal (.xlsx), alihkan otomatis ke parser Universal.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>|null
     */
    protected function fallbackUniversalPreviewIfMatched(array $files, string $mode, string $businessUnitCode): ?array
    {
        foreach ($files as $file) {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (! in_array($ext, ['xlsx', 'xls', 'xlsm'], true)) {
                continue;
            }

            $matched = false;
            if (in_array($ext, ['xlsx', 'xlsm'], true) && $this->isZipXlsx($file['path'])) {
                $this->streamXlsxSheet($file['path'], function (array $row, int $rowNum) use (&$matched): bool {
                    $rowText = strtoupper(implode(' ', array_filter(array_map('strval', $row))));
                    if (str_contains($rowText, 'KODE') && (str_contains($rowText, 'PERIODE') || str_contains($rowText, 'NOMINAL') || str_contains($rowText, 'AKUN'))) {
                        $matched = true;

                        return false;
                    }

                    return $rowNum < 6;
                });
            }

            if ($matched) {
                $res = $this->previewUniversalTemplate($file, $businessUnitCode);
                $res['mode'] = $mode;

                return $res;
            }
        }

        return null;
    }

    /**
     * Telusuri berkas unggahan (termasuk .zip bertingkat) secara seragam dan bersihkan file sementara.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     */
    protected function collectRawStreamsFromInputs(array $files, callable $onFile, int $depth = 0): void
    {
        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($ext === 'zip' && $depth < 3) {
                $zip = new ZipArchive;
                if ($zip->open($path) !== true) {
                    continue;
                }

                try {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entryName = $zip->getNameIndex($i);
                        if ($entryName === false || str_ends_with($entryName, '/')) {
                            continue;
                        }
                        $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                        if (! in_array($entryExt, ['csv', 'xlsx', 'xls', 'zip'], true)) {
                            continue;
                        }

                        $stream = $zip->getStream($entryName);
                        if ($stream === false) {
                            continue;
                        }

                        $tmpBase = tempnam(sys_get_temp_dir(), 'mjsm_');
                        if ($tmpBase === false) {
                            fclose($stream);

                            continue;
                        }
                        $tmpPath = $tmpBase.'.'.$entryExt;
                        @unlink($tmpBase);

                        $out = fopen($tmpPath, 'wb');
                        if ($out === false) {
                            fclose($stream);

                            continue;
                        }
                        stream_copy_to_stream($stream, $out);
                        fclose($out);
                        fclose($stream);

                        $virtualPath = "{$name}/{$entryName}";
                        try {
                            if ($entryExt === 'zip') {
                                $this->collectRawStreamsFromInputs([['path' => $tmpPath, 'name' => $virtualPath]], $onFile, $depth + 1);
                            } else {
                                $onFile($virtualPath, $tmpPath, $entryExt);
                            }
                        } finally {
                            @unlink($tmpPath);
                        }
                    }
                } finally {
                    $zip->close();
                }
            } else {
                $onFile($name, $path, $ext);
            }
        }
    }

    /**
     * @param  resource  $fp
     */
    protected function detectCsvDelimiter($fp): string
    {
        $firstLine = fgets($fp);
        rewind($fp);
        if ($firstLine === false) {
            return ',';
        }

        return substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
    }

    /**
     * @param  array<int, mixed>  $rawHeader
     * @return array<string, int>
     */
    protected function normalizeCsvHeaderMap(array $rawHeader): array
    {
        $map = [];
        foreach ($rawHeader as $colIdx => $label) {
            $clean = strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $label)));
            if ($clean !== '' && ! isset($map[$clean])) {
                $map[$clean] = (int) $colIdx;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, int>  $hdrMap
     */
    protected function isCcodOutletSalesHeader(array $hdrMap): bool
    {
        return isset($hdrMap['invoice number'], $hdrMap['invoice date'], $hdrMap['outlet code'], $hdrMap['article total amount']);
    }

    protected function resolveAbcEntityFromPath(string $virtualPath): string
    {
        $upper = strtoupper($virtualPath);
        $mapping = [
            'BJR' => 'ABC_BJR', 'BANJARNEGARA' => 'ABC_BJR',
            'CLP' => 'ABC_CLP', 'CILACAP' => 'ABC_CLP',
            'CRB' => 'ABC_CRB', 'CIREBON' => 'ABC_CRB',
            'MJG' => 'ABC_MJG', 'MAJENANG' => 'ABC_MJG',
            'PKL' => 'ABC_PKL', 'PKLF' => 'ABC_PKL', 'PEKALONGAN' => 'ABC_PKL',
            'PWD' => 'ABC_PWD', 'PURWODADI' => 'ABC_PWD',
            'PWT' => 'ABC_PWT', 'PURWOKERTO' => 'ABC_PWT',
            'SKA' => 'ABC_SKA', 'SURAKARTA' => 'ABC_SKA', 'SOLO' => 'ABC_SKA',
            'SKH' => 'ABC_SKH', 'SUKOHARJO' => 'ABC_SKH',
            'SMG' => 'ABC_SMG', 'SEMARANG' => 'ABC_SMG',
            'STG' => 'ABC_STG', 'SALATIGA' => 'ABC_STG',
            'TGL' => 'ABC_TGL', 'TGLF' => 'ABC_TGL', 'TEGAL' => 'ABC_TGL',
            'WSB' => 'ABC_WSB', 'WONOSOBO' => 'ABC_WSB',
            'YOG' => 'ABC_YOG', 'YOGYAKARTA' => 'ABC_YOG', 'JOGJA' => 'ABC_YOG',
        ];

        $segments = array_reverse(preg_split('/[\/\\\\]+/', $upper) ?: [$upper]);
        foreach ($segments as $seg) {
            $normalized = (string) preg_replace('/[^A-Z0-9]+/', ' ', $seg);
            if (preg_match('/\b(BJR|CLP|CRB|MJG|PKLF?|PWD|PWT|SKA|SKH|SMG|STG|TGLF?|WSB|YOG)\b/', $normalized, $m)) {
                return $mapping[$m[1]];
            }
            foreach ($mapping as $kw => $code) {
                if (str_contains($seg, $kw)) {
                    return $code;
                }
            }
        }

        return 'ABC_HO';
    }

    protected function resolveCcodEntityFromPath(string $virtualPath): string
    {
        $upper = strtoupper($virtualPath);
        $mapping = [
            'LOSARANG' => 'CCOD_LSR', 'LSG' => 'CCOD_LSR',
            'CIREBON' => 'CCOD_CRB', 'CRB' => 'CCOD_CRB',
            'CIBIRU' => 'CCOD_BDG', 'BANDUNG' => 'CCOD_BDG', 'BDG' => 'CCOD_BDG',
            'PATI' => 'CCOD_PATI', 'JATIRONGGO' => 'CCOD_PATI', 'JATIROGO' => 'CCOD_PATI',
            'KENDAL' => 'CCOD_SMG', 'KENDA;' => 'CCOD_SMG', 'SEMARANG' => 'CCOD_SMG', 'SMG' => 'CCOD_SMG',
            'MAGELANG' => 'CCOD_MGL', 'MGL' => 'CCOD_MGL',
            'PEKALONGAN' => 'CCOD_PKL', 'PKL' => 'CCOD_PKL',
            'SALATIGA' => 'CCOD_SLT', 'SLT' => 'CCOD_SLT',
            'SUMEDANG' => 'CCOD_SMD', 'SMD' => 'CCOD_SMD',
            'TEGAL' => 'CCOD_TGL', 'TGL' => 'CCOD_TGL',
            'JATIWANGI' => 'CCOD_JTW', 'JTW' => 'CCOD_JTW',
            'KUNINGAN' => 'CCOD_KNG', 'KNG' => 'CCOD_KNG',
        ];

        $segments = array_reverse(preg_split('/[\/\\\\]+/', $upper) ?: [$upper]);
        foreach ($segments as $seg) {
            foreach ($mapping as $kw => $code) {
                if (str_contains($seg, $kw)) {
                    return $code;
                }
            }
        }

        return 'CCOD_HO';
    }

    protected function extractYearMonthFast(string $raw): ?string
    {
        $s = trim($raw);
        if ($s === '') {
            return null;
        }
        if (is_numeric($s) && (float) $s > 30000 && (float) $s < 70000) {
            $unix = ((int) floor((float) $s) - 25569) * 86400;

            return gmdate('Y-m', $unix);
        }
        if (preg_match('/^(\d{4})-(\d{2})-\d{2}/', $s, $m)) {
            return $m[1].'-'.$m[2];
        }
        if (preg_match('/^(\d{1,2})[-\/]([A-Za-z]{3})[-\/](\d{2,4})/', $s, $m)) {
            static $monthMap = [
                'jan' => '01', 'feb' => '02', 'mar' => '03', 'apr' => '04',
                'may' => '05', 'jun' => '06', 'jul' => '07', 'aug' => '08',
                'sep' => '09', 'oct' => '10', 'nov' => '11', 'dec' => '12',
            ];
            $mo = $monthMap[strtolower($m[2])] ?? null;
            if ($mo === null) {
                return null;
            }
            $yr = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];

            return $yr.'-'.$mo;
        }
        if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{2,4})/', $s, $m)) {
            $yr = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];

            return $yr.'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
        }

        return $this->parseFlexibleDate($s)?->format('Y-m');
    }

    /**
     * Pratinjau file kas harian Café DKK (Kas Kasir DKK & opsional Kas Besar DKK).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewDkkFiles(
        array $files,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo
    ): array {
        $aggregated = [];
        $warnings = [];
        $info = [];
        $filesSummary = [];

        $hasKasir = false;
        $channelTotals = ['edc' => 0.0, 'link' => 0.0, 'gopay' => 0.0, 'shoppefood' => 0.0, 'setor' => 0.0];

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheetNames = $reader->listWorksheetNames($path);
            $upperSheets = array_map(fn (string $s): string => strtoupper(trim($s)), $sheetNames);

            if (in_array('KAS KASIR', $upperSheets, true)) {
                $hasKasir = true;
                $targetSheet = $sheetNames[array_search('KAS KASIR', $upperSheets, true)];
                $reader->setLoadSheetsOnly([$targetSheet]);
                $ws = $reader->load($path)->getSheet(0);
                $matched = 0;

                $maxRow = $ws->getHighestDataRow();
                for ($r = 2; $r <= $maxRow; $r++) {
                    $dt = $this->parseFlexibleDate($ws->getCell('A'.$r)->getValue());
                    if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                        continue;
                    }

                    $jenis = strtolower(trim((string) $ws->getCell('B'.$r)->getValue()));
                    $masuk = $this->readSheetNumeric($ws, 'C'.$r);
                    $keluar = $this->readSheetNumeric($ws, 'D'.$r);

                    if ($jenis === 'pemasukan' && $masuk > 0) {
                        $matched++;
                        $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'revenue', '4000-01', 'Omset Kasir Café DKK (Sementara)', $masuk, "Kas Kasir: {$name}");
                    } elseif (isset($channelTotals[$jenis]) && $keluar > 0) {
                        $channelTotals[$jenis] += $keluar;
                    }
                }

                $filesSummary[] = "{$name} [{$targetSheet}]: {$matched} transaksi pemasukan kasir ({$dateFrom->format('d M')} – {$dateTo->format('d M Y')})";
            } elseif (in_array('KAS BESAR', $upperSheets, true)) {
                $targetSheet = $sheetNames[array_search('KAS BESAR', $upperSheets, true)];
                $reader->setLoadSheetsOnly([$targetSheet]);
                $ws = $reader->load($path)->getSheet(0);
                $matchedExp = 0;

                $maxRow = $ws->getHighestDataRow();
                for ($r = 7; $r <= $maxRow; $r++) {
                    $dt = $this->parseFlexibleDate($ws->getCell('A'.$r)->getValue());
                    if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                        continue;
                    }

                    $ket = trim((string) $ws->getCell('B'.$r)->getValue());
                    $type = strtolower(trim((string) $ws->getCell('D'.$r)->getValue()));
                    $kredit = $this->readSheetNumeric($ws, 'F'.$r);

                    // Abaikan omset/setoran di Kas Besar agar tidak dobel dengan Kas Kasir, dan abaikan transfer internal ke kas belanja/bank
                    if ($kredit <= 0 || str_contains($type, 'setor') || str_contains($type, 'kas ') || str_contains(strtolower($ket), 'setor') || str_contains(strtolower($ket), 'kas belanja')) {
                        continue;
                    }

                    $matchedExp++;
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6000-09', 'Biaya Kas Besar Café DKK (Sementara)', $kredit, "Kas Besar: {$name}");
                }

                $filesSummary[] = "{$name} [{$targetSheet}]: {$matchedExp} transaksi pengeluaran operasional non-setoran";
            } else {
                $warnings[] = "File '{$name}' tidak memiliki sheet 'kas kasir' maupun 'KAS BESAR' dan dilewati.";
            }
        }

        if ($hasKasir) {
            $info[] = 'Rincian penyelesaian kasir pada rentang ini — Setor Tunai: Rp '.number_format($channelTotals['setor'], 0, ',', '.')
                .', EDC: Rp '.number_format($channelTotals['edc'], 0, ',', '.')
                .', QR/Link: Rp '.number_format($channelTotals['link'], 0, ',', '.')
                .', GoPay: Rp '.number_format($channelTotals['gopay'], 0, ',', '.')
                .', ShopeeFood: Rp '.number_format($channelTotals['shoppefood'], 0, ',', '.');
        } else {
            $warnings[] = 'Kas Kasir DKK.xlsx tidak diunggah — omset kasir tidak dimasukkan (omset Shift Pagi/Siang di Kas Besar sengaja diabaikan untuk mencegah dobel).';
        }

        $warnings[] = 'Rincian Belanja Bahan (HPP) & Rincian Biaya bulanan di PNL 2026.xlsx belum masuk jika periode belum closing.';

        return [
            'mode' => 'dkk',
            'business_unit_code' => 'dkk',
            'period' => $targetPeriod,
            'date_range' => ['from' => $dateFrom->format('Y-m-d'), 'to' => $dateTo->format('Y-m-d')],
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Pratinjau file mentah unit Mba Vio (Mohala Bakery atau Sangria Resto + hook Mutasi Bank).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewMbaVioUnitFiles(
        string $expectedUnitCode,
        string $expectedEntityCode,
        array $files,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo
    ): array {
        $aggregated = [];
        $warnings = [];
        $info = [];
        $filesSummary = [];
        $hasBankMutation = false;

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $upperName = strtoupper($name);

            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheetNames = $reader->listWorksheetNames($path);
            $upperSheets = array_map(fn (string $s): string => strtoupper(trim($s)), $sheetNames);

            if (in_array('KAS BESAR', $upperSheets, true) && in_array('PENDAPATAN', $upperSheets, true)) {
                $detectedUnit = str_contains($upperName, 'SANGRIA') ? 'sangria' : 'mohala';
                if ($detectedUnit !== $expectedUnitCode) {
                    $detectedLabel = strtoupper($detectedUnit);
                    $warnings[] = "File '{$name}' terdeteksi untuk unit {$detectedLabel}, bukan {$expectedEntityCode}, dan dilewati. Silakan unggah pada kartu {$detectedLabel}.";

                    continue;
                }

                $reader->setLoadSheetsOnly([
                    $sheetNames[array_search('PENDAPATAN', $upperSheets, true)],
                    $sheetNames[array_search('KAS BESAR', $upperSheets, true)],
                ]);
                $ss = $reader->load($path);

                $this->parseMbaVioKasBesarWorkbook($ss, $expectedUnitCode, $expectedEntityCode, $name, $targetPeriod, $dateFrom, $dateTo, $aggregated, $filesSummary, $info);
            } elseif (
                str_contains($upperName, 'MUTASI')
                || str_contains($upperName, 'REKENING')
                || str_contains($upperName, 'BANK')
                || collect($upperSheets)->contains(fn (string $s): bool => str_contains($s, 'BCA') || str_contains($s, 'MANDIRI') || str_contains($s, 'SINARMAS'))
            ) {
                $hasBankMutation = true;
                $this->handleMbaVioBankMutationPlaceholder($name, $expectedEntityCode, $filesSummary, $warnings);
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai KAS BESAR HO {$expectedEntityCode} maupun Mutasi Bank Mba Vio dan dilewati.";
            }
        }

        if (! $hasBankMutation) {
            $warnings[] = "Mutasi Bank Mba Vio belum diunggah — biaya transfer rekening {$expectedEntityCode} (Gaji, Listrik, Sewa Tempat, dan HPP utama) belum masuk ke P&L sementara ini.";
        }

        return [
            'mode' => $expectedUnitCode,
            'business_unit_code' => $expectedUnitCode,
            'period' => $targetPeriod,
            'date_range' => ['from' => $dateFrom->format('Y-m-d'), 'to' => $dateTo->format('Y-m-d')],
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Ekstrak sheet PENDAPATAN (Omset harian) & KAS BESAR (Biaya operasional) milik Mohala/Sangria.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $info
     */
    protected function parseMbaVioKasBesarWorkbook(
        Spreadsheet $ss,
        string $unitCode,
        string $entityCode,
        string $filename,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated,
        array &$filesSummary,
        array &$info
    ): void {
        $wsPendapatan = null;
        $wsKasBesar = null;
        foreach ($ss->getAllSheets() as $ws) {
            $title = strtoupper(trim($ws->getTitle()));
            if ($title === 'PENDAPATAN') {
                $wsPendapatan = $ws;
            } elseif ($title === 'KAS BESAR') {
                $wsKasBesar = $ws;
            }
        }

        $revDays = 0;
        $revSum = 0.0;
        if ($wsPendapatan) {
            $maxRow = $wsPendapatan->getHighestDataRow();
            $totalCol = $unitCode === 'sangria' ? 'T' : 'Q';
            $otherCols = $unitCode === 'sangria' ? ['U'] : ['R', 'S'];

            for ($r = 2; $r <= $maxRow; $r++) {
                $dt = $this->parseFlexibleDate($wsPendapatan->getCell('B'.$r)->getValue())
                    ?? $this->parseFlexibleDate($wsPendapatan->getCell('A'.$r)->getValue());
                if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                    continue;
                }

                $mainOmset = $this->readSheetNumeric($wsPendapatan, $totalCol.$r);
                if ($mainOmset > 0) {
                    $revDays++;
                    $revSum += $mainOmset;
                    $label = $unitCode === 'sangria' ? 'Omset Harian Sangria (Kas Besar HO)' : 'Omset Harian Mohala (Kas Besar HO)';
                    $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'revenue', '4001', $label, $mainOmset, "PENDAPATAN: {$filename}");
                }

                foreach ($otherCols as $oc) {
                    $otherVal = $this->readSheetNumeric($wsPendapatan, $oc.$r);
                    if ($otherVal > 0) {
                        $otherLabel = $unitCode === 'sangria' ? 'Omset Lain-lain Sangria (Kas Besar HO)' : 'Omset Lain-lain Mohala (Kas Besar HO)';
                        $otherCode = $unitCode === 'sangria' ? '4002' : '4003';
                        $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'revenue', $otherCode, $otherLabel, $otherVal, "PENDAPATAN Lain: {$filename}");
                    }
                }
            }
        }

        $expRows = 0;
        $skippedTransfers = 0;
        if ($wsKasBesar) {
            $maxRow = $wsKasBesar->getHighestDataRow();
            for ($r = 2; $r <= $maxRow; $r++) {
                $dt = $this->parseFlexibleDate($wsKasBesar->getCell('A'.$r)->getValue());
                if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                    continue;
                }

                $ket = trim((string) $wsKasBesar->getCell('B'.$r)->getValue());
                $cat = trim((string) $wsKasBesar->getCell('C'.$r)->getValue());
                $catLower = strtolower($cat);
                $ketLower = strtolower($ket);
                $kredit = $this->readSheetNumeric($wsKasBesar, 'E'.$r);

                if ($kredit <= 0) {
                    continue;
                }

                // Abaikan setoran bank / transfer ke owner / pemindahan modal kasir agar tidak menjadi biaya P&L
                if (
                    in_array($catLower, ['setoran', 'sinarmas', 'bca', 'mandiri', 'bni', 'bri', 'kas kasir', 'pemindahan'], true)
                    || str_contains($ketLower, 'albertus adrian')
                    || str_contains($ketLower, 'setor ke')
                    || str_contains($ketLower, 'pemindahan')
                ) {
                    $skippedTransfers++;

                    continue;
                }

                $expRows++;
                if ($unitCode === 'sangria' && (str_contains($catLower, 'ulil') || str_contains($ketLower, 'belanja'))) {
                    $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'cogs', '5001', 'Belanja Bahan / Kas Mba Ulil (Kas Besar HO)', $kredit, "KAS BESAR: {$filename}");
                } else {
                    $opexCode = $unitCode === 'sangria' ? '6006' : '6003';
                    $opexName = $unitCode === 'sangria'
                        ? 'Biaya Operasional Kas Besar Sangria (Sementara)'
                        : 'Biaya Operasional Kas Besar Mohala (Sementara)';
                    $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'opex', $opexCode, $opexName, $kredit, "KAS BESAR: {$filename}");
                }
            }
        }

        $unitTitle = $unitCode === 'sangria' ? 'SANGRIA' : 'MOHALA';
        $filesSummary[] = "{$filename} [{$unitTitle}]: {$revDays} hari omset (Rp ".number_format($revSum, 0, ',', '.')."), {$expRows} transaksi biaya/belanja kas besar";
        if ($skippedTransfers > 0) {
            $info[] = "{$filename}: {$skippedTransfers} baris transfer/setoran bank otomatis dikecualikan dari biaya P&L.";
        }
    }

    /**
     * Hook khusus Mutasi Bank gabungan Mba Vio (filter khusus unit target & skip IQOS) — siap diisi saat contoh file tersedia.
     *
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $warnings
     */
    protected function handleMbaVioBankMutationPlaceholder(
        string $filename,
        string $expectedEntityCode,
        array &$filesSummary,
        array &$warnings
    ): void {
        $filesSummary[] = "{$filename}: Mutasi Bank {$expectedEntityCode} (wadah siap — menunggu aturan kolom/pemisah unit Mba Vio)";
        $warnings[] = "File '{$filename}' terdeteksi sebagai Mutasi Bank Mba Vio. Parser otomatis filter transaksi {$expectedEntityCode} (dan skip IQOS) belum aktif hingga format kolom file final dikonfirmasi.";
    }

    /**
     * Pratinjau Template Universal Holding sebagai data sementara ('running').
     *
     * @param  array{path: string, name: string}  $file
     * @return array<string, mixed>
     */
    protected function previewUniversalTemplate(array $file, string $businessUnitCode): array
    {
        if ($businessUnitCode === '') {
            throw new \InvalidArgumentException('Pilih unit bisnis tujuan terlebih dahulu untuk Template Universal.');
        }

        $spreadsheet = IOFactory::load($file['path']);
        $sheet = $spreadsheet->getSheetByName('Laporan Keuangan') ?? $spreadsheet->getSheet(0);
        $rows = $sheet->toArray(null, true, false, true);

        if (empty($rows)) {
            throw new \InvalidArgumentException('Sheet Template Universal kosong.');
        }

        $headerRowIndex = null;
        $colMap = [];
        foreach ($rows as $rowIndex => $row) {
            $rowText = strtoupper(implode(' ', array_filter($row)));
            if (str_contains($rowText, 'KODE') && (str_contains($rowText, 'PERIODE') || str_contains($rowText, 'NOMINAL') || str_contains($rowText, 'AKUN'))) {
                $headerRowIndex = $rowIndex;
                foreach ($row as $colKey => $cellVal) {
                    $val = strtoupper(trim((string) $cellVal));
                    if (str_contains($val, 'CABANG') || str_contains($val, 'ENTITAS')) {
                        $colMap['entity'] = $colKey;
                    } elseif (str_contains($val, 'PERIODE') || str_contains($val, 'TANGGAL') || str_contains($val, 'BULAN')) {
                        $colMap['period'] = $colKey;
                    } elseif (str_contains($val, 'TIPE') || str_contains($val, 'JENIS')) {
                        $colMap['report_type'] = $colKey;
                    } elseif (str_contains($val, 'KATEGORI')) {
                        $colMap['category'] = $colKey;
                    } elseif (str_contains($val, 'KODE AKUN')) {
                        $colMap['account_code'] = $colKey;
                    } elseif (str_contains($val, 'NAMA AKUN') || str_contains($val, 'POS')) {
                        $colMap['account_name'] = $colKey;
                    } elseif (str_contains($val, 'NOMINAL') || str_contains($val, 'JUMLAH') || str_contains($val, 'AMOUNT')) {
                        $colMap['amount'] = $colKey;
                    } elseif (str_contains($val, 'CATATAN') || str_contains($val, 'NOTE')) {
                        $colMap['notes'] = $colKey;
                    }
                }
                break;
            }
        }

        $colMap = array_merge([
            'entity' => 'A',
            'period' => 'B',
            'report_type' => 'C',
            'category' => 'D',
            'account_code' => 'E',
            'account_name' => 'F',
            'amount' => 'G',
            'notes' => 'H',
        ], $colMap);

        $startRow = ($headerRowIndex ?? 4) + 1;
        $records = [];
        $periodsFound = [];

        for ($r = $startRow; $r <= count($rows); $r++) {
            $row = $rows[$r] ?? [];
            $entityCode = strtoupper(trim((string) ($row[$colMap['entity']] ?? '')));
            $rawPeriod = trim((string) ($row[$colMap['period']] ?? ''));
            $rawReportType = strtolower(trim((string) ($row[$colMap['report_type']] ?? 'pnl')));
            $rawCategory = strtolower(trim((string) ($row[$colMap['category']] ?? 'revenue')));
            $accCode = trim((string) ($row[$colMap['account_code']] ?? ''));
            $accName = trim((string) ($row[$colMap['account_name']] ?? ''));
            $rawAmount = $row[$colMap['amount']] ?? 0;
            $note = trim((string) ($row[$colMap['notes']] ?? ''));

            if ($accName === '' && $entityCode === '' && empty($rawAmount)) {
                continue;
            }

            if ($entityCode === '') {
                $entityCode = strtoupper($businessUnitCode);
            }

            $periodDate = $this->parseFlexibleDate($rawPeriod)?->format('Y-m-01') ?? $this->normalizePeriod($rawPeriod);
            $reportType = str_contains($rawReportType, 'balance') || str_contains($rawReportType, 'neraca') || in_array($rawCategory, ['asset', 'liability', 'equity', 'aktiva', 'pasiva'], true)
                ? 'balance_sheet'
                : 'pnl';

            $category = match ($rawCategory) {
                'revenue', 'pendapatan', 'penjualan' => 'revenue',
                'cogs', 'hpp', 'harga pokok' => 'cogs',
                'opex', 'operasional', 'beban', 'biaya' => 'opex',
                'other_income', 'pendapatan lain', 'pendapatan di luar usaha' => 'other_income',
                'other_expense', 'beban lain', 'beban di luar usaha' => 'other_expense',
                'asset', 'aktiva', 'harta' => 'asset',
                'liability', 'kewajiban', 'hutang' => 'liability',
                'equity', 'ekuitas', 'modal' => 'equity',
                default => ($reportType === 'balance_sheet' ? 'asset' : 'opex'),
            };

            $amount = $this->cleanNumeric($rawAmount);
            if ($accName === '' || abs($amount) < 0.01) {
                continue;
            }

            $periodsFound[$periodDate] = true;
            $records[] = [
                'business_unit_code' => $businessUnitCode,
                'entity_code' => $entityCode,
                'period' => $periodDate,
                'report_type' => $reportType,
                'category' => $category,
                'account_code' => $accCode ?: null,
                'account_name' => $accName,
                'amount' => round($amount, 2),
                'notes' => $note ?: "Template Universal: {$file['name']}",
            ];
        }

        return [
            'mode' => 'universal',
            'business_unit_code' => $businessUnitCode,
            'period' => ! empty($periodsFound) ? array_key_first($periodsFound) : date('Y-m-01'),
            'date_range' => null,
            'files_summary' => [
                "{$file['name']}: ".count($records).' baris akun terbaca dari Template Universal.',
            ],
            'info' => [
                'Seluruh baris dari Template Universal ini akan ditandai sebagai Data Sementara (status: running) sampai laporan resmi di-upload di /sync.',
            ],
            'warnings' => [],
            'records' => $records,
        ];
    }

    /**
     * Baca baris header pertama dari file XLSX secara ringan (streaming) atau XLS via PhpSpreadsheet.
     *
     * @return array<int, string>
     */
    protected function readFirstRowHeaders(string $filePath): array
    {
        $headers = [];
        if ($this->isZipXlsx($filePath)) {
            $this->streamXlsxSheet($filePath, function (array $row, int $rowNumber) use (&$headers): bool {
                if ($rowNumber === 1) {
                    foreach ($row as $idx => $val) {
                        $headers[(int) $idx] = trim((string) $val);
                    }

                    return false;
                }

                return true;
            });

            return $headers;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetNames($filePath);
        if (! empty($sheets)) {
            $reader->setLoadSheetsOnly([$sheets[0]]);
        }
        $ws = $reader->load($filePath)->getSheet(0);
        $maxCol = Coordinate::columnIndexFromString($ws->getHighestDataColumn(1));
        for ($c = 1; $c <= $maxCol; $c++) {
            $headers[$c - 1] = trim((string) $ws->getCell(Coordinate::stringFromColumnIndex($c).'1')->getValue());
        }

        return $headers;
    }

    /**
     * Iterasi setiap baris data (mulai baris 2) dengan memori rendah untuk file XLSX besar.
     *
     * @param  callable(array<int, mixed>): void  $callback
     */
    protected function iterateFileRows(string $filePath, callable $callback): void
    {
        if ($this->isZipXlsx($filePath)) {
            $this->streamXlsxSheet($filePath, function (array $row, int $rowNumber) use ($callback): bool {
                if ($rowNumber >= 2) {
                    $callback($row);
                }

                return true;
            });

            return;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetNames($filePath);
        if (! empty($sheets)) {
            $reader->setLoadSheetsOnly([$sheets[0]]);
        }
        $ws = $reader->load($filePath)->getSheet(0);
        $maxRow = $ws->getHighestDataRow();
        $maxCol = Coordinate::columnIndexFromString($ws->getHighestDataColumn());

        for ($r = 2; $r <= $maxRow; $r++) {
            $row = [];
            for ($c = 1; $c <= $maxCol; $c++) {
                $row[$c - 1] = $ws->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue();
            }
            $callback($row);
        }
    }

    /**
     * Streaming cepat khusus XLSX inlineStr bertitik-koma (seperti UID Extract Unilever 600+ MB XML)
     * tanpa menulis file XML sementara ke disk dan tanpa membongkar tag styling &lt;rPr&gt; satu per satu.
     *
     * @param  callable(array<int, string>): void  $onHeader
     * @param  callable(array<int, string>): void  $onDataRow
     */
    protected function tryStreamSemicolonInlineXlsx(string $filePath, callable $onHeader, callable $onDataRow): bool
    {
        if (! $this->isZipXlsx($filePath)) {
            return false;
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            return false;
        }

        try {
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                return false;
            }

            $sheetEntry = $this->resolveFirstWorksheetEntry($zip);
            $stream = $zip->getStream($sheetEntry);
            if ($stream === false) {
                return false;
            }

            try {
                $buf = '';
                $headerHandled = false;

                while (! feof($stream)) {
                    $buf .= fread($stream, 2097152);
                    $parts = explode('</row>', $buf);
                    $buf = array_pop($parts);

                    foreach ($parts as $chunk) {
                        if (! $headerHandled) {
                            if (substr_count($chunk, '<c ') !== 1 || ! str_contains($chunk, 'inlineStr') || ! str_contains($chunk, ';')) {
                                return false;
                            }
                        }

                        if (! preg_match_all('/<t[^>]*>([^<]*)<\/t>/', $chunk, $matches)) {
                            continue;
                        }

                        $line = implode('', $matches[1]);
                        if (str_contains($line, '&')) {
                            $line = html_entity_decode($line, ENT_QUOTES | ENT_XML1, 'UTF-8');
                        }
                        $trimmed = trim($line);
                        if ($trimmed === '') {
                            continue;
                        }

                        $cols = explode(';', $trimmed);
                        if (! $headerHandled) {
                            $headerHandled = true;
                            $onHeader(array_map('trim', $cols));

                            continue;
                        }

                        $onDataRow($cols);
                    }
                }

                if ($buf !== '' && $headerHandled && preg_match_all('/<t[^>]*>([^<]*)<\/t>/', $buf, $matches)) {
                    $line = implode('', $matches[1]);
                    if (str_contains($line, '&')) {
                        $line = html_entity_decode($line, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                    $trimmed = trim($line);
                    if ($trimmed !== '') {
                        $onDataRow(explode(';', $trimmed));
                    }
                }

                return $headerHandled;
            } finally {
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Streaming reader XLSX berbasis ZipArchive + XMLReader agar file 90+ MB (seperti DBE) hemat RAM.
     *
     * @param  callable(array<int, mixed>, int): bool  $onRow  Return false untuk berhenti lebih awal.
     */
    protected function streamXlsxSheet(string $filePath, callable $onRow): void
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException("Gagal membuka arsip XLSX: {$filePath}");
        }

        try {
            $sharedStrings = $this->readXlsxSharedStrings($zip);
            $sheetEntry = $this->resolveFirstWorksheetEntry($zip);

            $stream = $zip->getStream($sheetEntry);
            if ($stream === false) {
                throw new \RuntimeException("Worksheet '{$sheetEntry}' tidak ditemukan dalam XLSX.");
            }

            $tempXml = tempnam(sys_get_temp_dir(), 'xsheet_');
            $out = fopen($tempXml, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            try {
                $reader = new XMLReader;
                $reader->open($tempXml);

                $currentRowNum = 0;
                $currentRow = [];
                $inRow = false;
                $cellColIdx = 0;
                $cellType = '';
                $inValue = false;
                $inInline = false;
                $cellText = '';
                $colCache = [];

                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::ELEMENT) {
                        $name = $reader->localName;
                        if ($name === 'rPr') {
                            $reader->next();

                            continue;
                        }
                        if ($name === 'row') {
                            $inRow = true;
                            $currentRowNum = (int) ($reader->getAttribute('r') ?: ($currentRowNum + 1));
                            $currentRow = [];
                        } elseif ($inRow && $name === 'c') {
                            $ref = $reader->getAttribute('r') ?: '';
                            $cellColIdx = $ref !== ''
                                ? $this->cellRefToColIndex($ref, $colCache)
                                : count($currentRow);
                            $cellType = $reader->getAttribute('t') ?: '';
                            $cellText = '';
                            $inValue = false;
                            $inInline = false;

                            if ($reader->isEmptyElement) {
                                $currentRow[$cellColIdx] = '';
                            }
                        } elseif ($inRow && $name === 'v') {
                            $inValue = true;
                        } elseif ($inRow && $name === 'is') {
                            $inInline = true;
                        }
                    } elseif ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                        if ($inValue || $inInline) {
                            $cellText .= $reader->value;
                        }
                    } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                        $name = $reader->localName;
                        if ($name === 'v') {
                            $inValue = false;
                        } elseif ($name === 'is') {
                            $inInline = false;
                        } elseif ($name === 'c' && $inRow) {
                            if ($cellType === 's') {
                                $ssIdx = (int) $cellText;
                                $currentRow[$cellColIdx] = $sharedStrings[$ssIdx] ?? '';
                            } else {
                                $currentRow[$cellColIdx] = $cellText;
                            }
                        } elseif ($name === 'row' && $inRow) {
                            $inRow = false;
                            $shouldContinue = $onRow($currentRow, $currentRowNum);
                            if ($shouldContinue === false) {
                                break;
                            }
                        }
                    }
                }

                $reader->close();
            } finally {
                @unlink($tempXml);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Ekstrak daftar sharedStrings dari arsip XLSX menggunakan XMLReader.
     *
     * @return array<int, string>
     */
    protected function readXlsxSharedStrings(ZipArchive $zip): array
    {
        $stream = $zip->getStream('xl/sharedStrings.xml');
        if ($stream === false) {
            return [];
        }

        $tempXml = tempnam(sys_get_temp_dir(), 'xss_');
        $out = fopen($tempXml, 'wb');
        stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);

        $strings = [];

        try {
            $reader = new XMLReader;
            $reader->open($tempXml);
            $inSi = false;
            $inText = false;
            $buf = '';

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    if ($reader->localName === 'si') {
                        $inSi = true;
                        $buf = '';
                    } elseif ($inSi && $reader->localName === 't') {
                        $inText = true;
                    }
                } elseif ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                    if ($inSi && $inText) {
                        $buf .= $reader->value;
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->localName === 't') {
                        $inText = false;
                    } elseif ($reader->localName === 'si' && $inSi) {
                        $inSi = false;
                        $strings[] = $buf;
                    }
                }
            }

            $reader->close();
        } finally {
            @unlink($tempXml);
        }

        return $strings;
    }

    /**
     * Konversi referensi sel XLSX (mis. "AA123") ke indeks kolom berbasis 0 secara cepat.
     *
     * @param  array<string, int>  $cache
     */
    protected function cellRefToColIndex(string $ref, array &$cache): int
    {
        $letters = '';
        $len = strlen($ref);
        for ($i = 0; $i < $len; $i++) {
            $ch = ord($ref[$i]);
            if ($ch >= 65 && $ch <= 90) {
                $letters .= $ref[$i];
            } else {
                break;
            }
        }

        if ($letters === '') {
            return 0;
        }

        if (isset($cache[$letters])) {
            return $cache[$letters];
        }

        $idx = 0;
        $llen = strlen($letters);
        for ($i = 0; $i < $llen; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }

        return $cache[$letters] = $idx - 1;
    }

    /**
     * Cari path XML worksheet pertama di dalam file XLSX.
     */
    protected function resolveFirstWorksheetEntry(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (is_string($entry) && str_starts_with($entry, 'xl/worksheets/') && str_ends_with($entry, '.xml')) {
                return $entry;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    protected function isZipXlsx(string $filePath): bool
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext !== 'xlsx' && $ext !== 'xlsm') {
            return false;
        }

        $fh = @fopen($filePath, 'rb');
        if (! $fh) {
            return false;
        }
        $magic = fread($fh, 2);
        fclose($fh);

        return $magic === 'PK';
    }

    /**
     * Tambahkan nilai ke bucket agregasi akun sementara.
     *
     * @param  array<string, array<string, mixed>>  $bucket
     */
    protected function addAggregated(
        array &$bucket,
        string $buCode,
        string $entityCode,
        string $period,
        string $reportType,
        string $category,
        ?string $accountCode,
        string $accountName,
        float $amount,
        string $notes
    ): void {
        if (abs($amount) < 0.001) {
            return;
        }

        $key = implode('|', [$buCode, $entityCode, $period, $reportType, $category, strtolower(trim($accountName))]);

        if (! isset($bucket[$key])) {
            $bucket[$key] = [
                'business_unit_code' => $buCode,
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
                'category' => $category,
                'account_code' => $accountCode,
                'account_name' => $accountName,
                'amount' => 0.0,
                'notes' => $notes,
            ];
        }

        $bucket[$key]['amount'] += $amount;
    }

    /**
     * Tentukan entitas Kandang (`KD_KBM`, `KD_PML_1`, `KD_PML_2`) dari deskripsi mutasi bank.
     *
     * @return array<int, string>
     */
    protected function resolveKandangEntitiesFromText(string $textLower): array
    {
        if (str_contains($textLower, 'kebumen') || str_contains($textLower, 'kbm')) {
            return ['KD_KBM'];
        }
        if (str_contains($textLower, 'kd 2') || str_contains($textLower, 'kd2') || str_contains($textLower, 'kandang 2') || str_contains($textLower, 'l (2)') || str_contains($textLower, '(2)')) {
            return ['KD_PML_2'];
        }
        if (str_contains($textLower, 'kd 1') || str_contains($textLower, 'kd1') || str_contains($textLower, 'kandang 1') || str_contains($textLower, 'l (1)') || str_contains($textLower, '(1)')) {
            return ['KD_PML_1'];
        }

        // Pengeluaran umum Pemalang / bersama dibagi rata antara Kandang 1 & Kandang 2 Pemalang
        return ['KD_PML_1', 'KD_PML_2'];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    protected function classifyKandangIncome(string $textLower): array
    {
        if (str_contains($textLower, 'cemerlang') || str_contains($textLower, 'panen')) {
            return ['revenue', '4000-01', 'Pendapatan Panen Utama (Cemerlang Unggas)'];
        }
        if (str_contains($textLower, 'afkir')) {
            return ['other_income', '7000-01', 'Pendapatan Ayam Afkir'];
        }
        if (str_contains($textLower, 'bunga')) {
            return ['other_income', '7000-02', 'Pendapatan Bunga Bank'];
        }

        return ['other_income', '7000-99', 'Pendapatan Lain-lain Bank'];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    protected function classifyKandangExpense(string $textLower, string $kat): array
    {
        if (str_contains($textLower, 'gaji')) {
            return ['opex', '6000-01', 'Biaya Gaji'];
        }
        if (str_contains($textLower, 'catering') || str_contains($textLower, 'beras')) {
            return ['opex', '6000-02', 'Biaya Catering'];
        }
        if (str_contains($textLower, 'elpiji') || str_contains($textLower, 'lpg') || str_contains($textLower, 'gas')) {
            return ['opex', '6000-03', 'Biaya Gas (Pembelian)'];
        }
        if (str_contains($textLower, 'sekam')) {
            return ['opex', '6000-04', 'Biaya Sekam (Pembelian)'];
        }
        if (str_contains($textLower, 'listrik')) {
            return ['opex', '6000-05', 'Biaya Listrik'];
        }
        if (str_contains($textLower, 'wifi') || str_contains($textLower, 'telkom') || str_contains($textLower, 'internet') || str_contains($textLower, 'pdam')) {
            return ['opex', '6000-06', 'Biaya Internet & Air'];
        }
        if ($kat === 'bank' || str_contains($textLower, 'admin') || str_contains($textLower, 'adm') || str_contains($textLower, 'transfer') || str_contains($textLower, 'pajak bunga')) {
            return ['opex', '6000-11', 'Biaya Admin & Transfer Bank'];
        }

        return ['opex', '6000-12', 'Biaya Lain-lain Transfer Bank & Ops'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array<string, float>
     */
    protected function calculateSummary(array $records): array
    {
        $sum = fn (string $cat): float => round((float) array_reduce(
            $records,
            fn (float $carry, array $r): float => $carry + (($r['category'] ?? '') === $cat ? (float) ($r['amount'] ?? 0) : 0.0),
            0.0
        ), 2);

        $rev = $sum('revenue');
        $cogs = $sum('cogs');
        $opex = $sum('opex');
        $otherInc = $sum('other_income');
        $otherExp = $sum('other_expense');

        return [
            'revenue' => $rev,
            'cogs' => $cogs,
            'gross_profit' => round($rev - $cogs, 2),
            'opex' => $opex,
            'other_income' => $otherInc,
            'other_expense' => $otherExp,
            'net_profit' => round(($rev - $cogs) - $opex + $otherInc - $otherExp, 2),
            'asset' => $sum('asset'),
            'liability' => $sum('liability'),
            'equity' => $sum('equity'),
        ];
    }

    protected function normalizePeriod(string $input): string
    {
        $trimmed = trim($input);
        if (preg_match('/^\d{4}-\d{2}$/', $trimmed)) {
            return $trimmed.'-01';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return substr($trimmed, 0, 7).'-01';
        }

        return Carbon::parse($trimmed ?: date('Y-m-01'))->format('Y-m-01');
    }

    protected function parseFlexibleDate(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $num = (float) $raw;
            if ($num > 30000 && $num < 70000) {
                try {
                    return Carbon::instance(ExcelDate::excelToDateTimeObject($num));
                } catch (\Throwable) {
                    return null;
                }
            }

            return null;
        }

        $str = trim((string) $raw);
        if ($str === '' || str_starts_with($str, '=')) {
            return null;
        }

        // Tangani tanggal ketik manual d/m/yy atau d/m/yyyy (termasuk typo hari > max hari bulan seperti 31/11/26)
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/', $str, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
            if ($year < 100) {
                $year += 2000;
            }
            if ($month >= 1 && $month <= 12) {
                $lastDay = Carbon::createFromDate($year, $month, 1)->daysInMonth;
                $day = min(max(1, $day), $lastDay);

                return Carbon::createFromDate($year, $month, $day);
            }
        }

        try {
            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function readSheetNumeric(Worksheet $ws, string $coord): float
    {
        $cell = $ws->getCell($coord);
        $raw = $cell->getValue();
        if (is_string($raw) && str_starts_with(trim($raw), '=')) {
            $cached = $cell->getOldCalculatedValue();
            if (is_numeric($cached)) {
                return (float) $cached;
            }
            try {
                $calc = $cell->getCalculatedValue();
                if (is_numeric($calc)) {
                    return (float) $calc;
                }
            } catch (\Throwable) {
                return 0.0;
            }

            return 0.0;
        }

        return $this->cleanNumeric($raw);
    }

    protected function cleanNumeric(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if ($raw === null || $raw === '') {
            return 0.0;
        }

        $str = trim((string) $raw);
        if ($str === '' || str_starts_with($str, '=') || str_contains($str, '#REF!') || str_contains($str, '#VALUE!')) {
            return 0.0;
        }

        $cleaned = str_replace(['Rp', 'rp', ' ', ','], '', $str);
        if (! is_numeric($cleaned)) {
            return 0.0;
        }

        return (float) $cleaned;
    }

    protected function resolveEntityLabel(string $buCode, string $entityCode): string
    {
        return match ($entityCode) {
            'MJP' => 'CV Mekar Jaya Perkasa (IC / Gabungan)',
            'MJS' => 'CV Mekar Jaya Sentosa (AQUA)',
            'DKK' => 'Café DKK (PT Mekar Jetayu Auto Boga)',
            'KD_PML_1' => 'Kandang 1 Pemalang',
            'KD_PML_2' => 'Kandang 2 Pemalang',
            'KD_KBM' => 'Kandang Kebumen',
            default => ucwords(strtolower(str_replace('_', ' ', $entityCode))).' ('.strtoupper($buCode).')',
        };
    }
}
