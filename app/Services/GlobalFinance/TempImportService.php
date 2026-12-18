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
use PhpOffice\PhpSpreadsheet\Shared\Date;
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
                'title' => 'AQUA / MJS (DBE, BKUBTU & Harga HPP)',
                'subtitle' => 'DBE (Omset), BKUBTU MJS (Biaya), & opsional Daftar Harga Beli (HARGA BARU) untuk HPP',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'fmcg' => [
                'code' => 'fmcg',
                'business_unit_code' => 'fmcg',
                'title' => 'Unilever / MJP (UID Extract & Laporan Biaya)',
                'subtitle' => '1 atau banyak file UID Extract Secondary Sale dan/atau LAPORAN BIAYA MJP (.xlsx)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'dkk' => [
                'code' => 'dkk',
                'business_unit_code' => 'dkk',
                'title' => 'Café DKK (Multi-File Lengkap)',
                'subtitle' => 'Kas Kasir, Kas Besar, Belanja Daily, Gudang Besar, Mutasi Bank, & Audit Stok',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'mohala' => [
                'code' => 'mohala',
                'business_unit_code' => 'mohala',
                'title' => 'Mohala Bakery (Kas Besar + Bank)',
                'subtitle' => 'KAS BESAR HO MOHALA BAKERY.xlsx + MUTASI REKENING gabungan Mba Vio (filter otomatis Mohala)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'sangria' => [
                'code' => 'sangria',
                'business_unit_code' => 'sangria',
                'title' => 'Sangria Resto (Kas Besar + Bank)',
                'subtitle' => 'KAS BESAR HO SANGRIA RESTO.xlsx + MUTASI REKENING gabungan Mba Vio (otomatis skip IQOS)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'mjsm' => [
                'code' => 'mjsm',
                'business_unit_code' => 'abc',
                'badge' => 'CCOD × ABC',
                'title' => 'CCOD x ABC (PT MJSM — Satu Tempat)',
                'subtitle' => 'Upload PL ABC, PL Accurate CCOD, dan/atau Bank + .zip Data Master + Klaim (bisa update salah satu saja atau semua sekaligus)',
                'accepts_multiple' => true,
                'supports_date_range' => false,
            ],
            'xtrans' => [
                'code' => 'xtrans',
                'business_unit_code' => 'xtrans',
                'title' => 'Xtrans / MJX (4 File + Opsional Mutasi Bank)',
                'subtitle' => 'Gabung OA List Galon, OA List SPS, LAP KAS BRI (Titie), LAP KAS KECIL, & opsional Mutasi Bank Tambahan',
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
            'mjsm' => $this->previewAbcMasterFiles($files, $targetPeriod, true),
            'xtrans' => $this->previewXtransFiles($files, $targetPeriod, ! empty($options['filter_period'])),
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

            $scopeKey = "{$rowBuCode}|{$entityCode}|{$period}|{$reportType}|{$category}";
            $scopes[$scopeKey] = [
                'business_unit_code' => $rowBuCode,
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
                'category' => $category,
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

            // Hapus data sementara (running / excel_temp) sebelumnya pada cakupan unit-entitas-periode-tipe-kategori yang sama agar upload parsial (mis. BKU tanpa DBE) tidak menghapus kategori lain
            $fmcgDepoRevenuePeriods = [];
            foreach ($scopes as $scope) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', $scope['business_unit_code'])
                    ->where('entity_code', $scope['entity_code'])
                    ->whereDate('period', $scope['period'])
                    ->where('report_type', $scope['report_type'])
                    ->where('category', $scope['category'])
                    ->where(function ($q): void {
                        $q->where('source_type', 'excel_temp')
                            ->orWhere('status', 'running');
                    })
                    ->delete();

                if ($scope['business_unit_code'] === 'fmcg' && $scope['report_type'] === 'pnl' && $scope['category'] === 'revenue' && $scope['entity_code'] !== 'MJP') {
                    $fmcgDepoRevenuePeriods[$scope['period']] = true;
                }
            }

            // Bersihkan placeholder omset gabungan 'MJP' (Sementara) ketika omset Unilever sudah masuk terpecah per depo agar Semua Cabang tidak ganda
            foreach (array_keys($fmcgDepoRevenuePeriods) as $cleanupPeriod) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', 'fmcg')
                    ->where('entity_code', 'MJP')
                    ->whereDate('period', $cleanupPeriod)
                    ->where('report_type', 'pnl')
                    ->where('category', 'revenue')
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
                        'categories' => array_values(array_unique(array_column($buRows, 'category'))),
                        'report_types' => array_values(array_unique(array_column($buRows, 'report_type'))),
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
                ->whereDate('period', $period)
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
        $hasPriceList = false;
        $periodsFound = [];
        $aquaBsByPeriod = [];
        $priceMap = [];
        $priceFileNames = [];
        $totalEstimatedCogs = 0.0;

        $resolvedFiles = [];
        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $resolvedSheet = $this->resolveAquaSheetAndHeaders($path);
            $upperHeaders = array_map(fn (string $h): string => strtoupper(trim($h)), $resolvedSheet['headers']);
            $headerJoined = implode('|', $upperHeaders);

            if ($this->isAquaPriceListHeader($upperHeaders) && ! ((str_contains($headerJoined, 'ID DO') || str_contains($headerJoined, 'ID_DO')) && str_contains($headerJoined, 'DPP'))) {
                $parsedPrices = $this->parseAquaPriceListWorkbook($path, $resolvedSheet['sheetName']);
                if (! empty($parsedPrices)) {
                    $hasPriceList = true;
                    $priceMap = array_replace($priceMap, $parsedPrices);
                    $priceFileNames[] = $name;
                    $filesSummary[] = "{$name}: Daftar Harga Pokok HPP (".count($parsedPrices).' SKU)';
                } else {
                    $warnings[] = "File daftar harga '{$name}' tidak memiliki baris harga EXC/INC PPN yang terbaca.";
                }

                continue;
            }

            $resolvedFiles[] = [
                'path' => $path,
                'name' => $name,
                'sheetName' => $resolvedSheet['sheetName'],
                'upperHeaders' => $upperHeaders,
                'headerJoined' => $headerJoined,
            ];
        }

        $skuPriceCache = [];

        foreach ($resolvedFiles as $meta) {
            $path = $meta['path'];
            $name = $meta['name'];
            $targetSheetName = $meta['sheetName'];
            $upperHeaders = $meta['upperHeaders'];
            $headerJoined = $meta['headerJoined'];

            if ((str_contains($headerJoined, 'ID DO') || str_contains($headerJoined, 'ID_DO')) && str_contains($headerJoined, 'DPP')) {
                $hasDbe = true;
                $colIdx = array_flip($upperHeaders);
                $cDate = $colIdx['TANGGAL DO'] ?? $colIdx['TANGGAL_DO'] ?? $colIdx['TANGGAL'] ?? null;
                $cTipe = $colIdx['TIPE_ITEMORDER'] ?? null;
                $cStatus = $colIdx['STATUS'] ?? $colIdx['SZSTATUS'] ?? null;
                $cDpp = $colIdx['DPP'] ?? null;
                $cTax = $colIdx['PAJAK'] ?? null;
                $cProdName = $colIdx['PROD_NAME'] ?? $colIdx['NAMA_PRODUK'] ?? $colIdx['PRODUCT_NAME'] ?? null;
                $cQty = $colIdx['QTY'] ?? null;

                $stats = [
                    'jual' => 0,
                    'retur' => 0,
                    'prodsupp' => 0,
                    'skipped_status' => 0,
                    'total_tax' => 0.0,
                    'cogs_matched_dpp' => 0.0,
                    'cogs_unmatched_dpp' => 0.0,
                ];
                $cogsByPeriod = [];
                $unmatchedSkuNames = [];
                $datePeriodCache = [];
                $wantedCols = array_values(array_filter(
                    [$cDate, $cTipe, $cStatus, $cDpp, $cTax, $cProdName, $cQty],
                    fn (mixed $idx): bool => $idx !== null
                ));

                $this->iterateFileRows($path, function (array $row) use (
                    &$aggregated,
                    &$stats,
                    &$periodsFound,
                    &$aquaBsByPeriod,
                    &$cogsByPeriod,
                    &$unmatchedSkuNames,
                    &$skuPriceCache,
                    &$datePeriodCache,
                    $cDate,
                    $cTipe,
                    $cStatus,
                    $cDpp,
                    $cTax,
                    $cProdName,
                    $cQty,
                    $priceMap,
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
                        $rawDateKey = (string) $row[$cDate];
                        if (! array_key_exists($rawDateKey, $datePeriodCache)) {
                            $dt = $this->parseFlexibleDate($row[$cDate]);
                            $datePeriodCache[$rawDateKey] = $dt ? $dt->format('Y-m-01') : $targetPeriod;
                        }
                        $rowPeriod = $datePeriodCache[$rawDateKey];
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

                    $signedDpp = $tipe === 'RETUR' ? -abs($dpp) : $dpp;
                    if ($tipe === 'RETUR') {
                        $stats['retur']++;
                        $val = -abs($dpp);
                        $taxVal = -abs($tax);
                        $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'revenue', '4000-01-002', 'Retur Penjualan AQUA (DPP Sementara)', $val, "DBE: {$name}");
                        $aquaBsByPeriod[$rowPeriod]['dbe_dpp'] = ($aquaBsByPeriod[$rowPeriod]['dbe_dpp'] ?? 0.0) + $val;
                        $aquaBsByPeriod[$rowPeriod]['dbe_tax'] = ($aquaBsByPeriod[$rowPeriod]['dbe_tax'] ?? 0.0) + $taxVal;
                    } else {
                        $stats['jual']++;
                        $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'revenue', '4000-01-001', 'Penjualan AQUA (DPP Sementara)', $dpp, "DBE: {$name}");
                        $aquaBsByPeriod[$rowPeriod]['dbe_dpp'] = ($aquaBsByPeriod[$rowPeriod]['dbe_dpp'] ?? 0.0) + $dpp;
                        $aquaBsByPeriod[$rowPeriod]['dbe_tax'] = ($aquaBsByPeriod[$rowPeriod]['dbe_tax'] ?? 0.0) + $tax;
                    }
                    $stats['total_tax'] += $tax;

                    if (! empty($priceMap) && $cProdName !== null && $cQty !== null && in_array($tipe, ['JUAL', 'RETUR', ''], true)) {
                        $prodName = strtoupper(trim((string) ($row[$cProdName] ?? '')));
                        $qty = $this->cleanNumeric($row[$cQty] ?? 0);
                        if ($prodName !== '' && abs($qty) > 0.0001) {
                            if (! isset($skuPriceCache[$prodName])) {
                                $skuPriceCache[$prodName] = $this->matchAquaPriceEntry($prodName, $priceMap);
                            }
                            $matchedPrice = $skuPriceCache[$prodName];
                            if ($matchedPrice['price'] > 0.0) {
                                $sign = $tipe === 'RETUR' ? -1.0 : 1.0;
                                $cost = $sign * abs($qty) * $matchedPrice['factor'] * $matchedPrice['price'];
                                $bucket = $matchedPrice['bucket'];
                                $cogsByPeriod[$rowPeriod][$bucket] = ($cogsByPeriod[$rowPeriod][$bucket] ?? 0.0) + $cost;
                                $stats['cogs_matched_dpp'] += $signedDpp;
                            } else {
                                $stats['cogs_unmatched_dpp'] += $signedDpp;
                                $unmatchedSkuNames[$prodName] = true;
                            }
                        }
                    }
                }, $targetSheetName, ! empty($wantedCols) ? $wantedCols : null);

                $sheetTag = $targetSheetName !== null ? " [sheet: {$targetSheetName}]" : '';
                $filesSummary[] = "{$name}{$sheetTag}: DBE Penjualan ({$stats['jual']} baris JUAL, {$stats['retur']} RETUR, {$stats['prodsupp']} PRODSUPP bonus diabaikan)";
                $info[] = 'Nilai diambil dari kolom DPP (sebelum PPN); total Pajak/PPN keluaran pada DBE sebesar Rp '.number_format($stats['total_tax'], 0, ',', '.').' tidak dimasukkan ke omset P&L.';

                if (! empty($cogsByPeriod)) {
                    $priceSourceNote = 'Estimasi HPP DBE × '.implode(', ', $priceFileNames);
                    $mainCogsSum = 0.0;
                    $jugCogsSum = 0.0;

                    foreach ($cogsByPeriod as $cogsPeriod => $buckets) {
                        $mainCost = round((float) ($buckets['main'] ?? 0.0), 2);
                        $jugAquaCost = round((float) ($buckets['jug_aqua'] ?? 0.0), 2);
                        $jugVitCost = round((float) ($buckets['jug_vit'] ?? 0.0), 2);

                        if (abs($mainCost) >= 0.01) {
                            $this->addAggregated($aggregated, 'aqua', 'MJS', $cogsPeriod, 'pnl', 'cogs', '5000-01-001', 'Harga Pokok Penjualan (Estimasi HPP)', $mainCost, $priceSourceNote);
                            $mainCogsSum += $mainCost;
                        }
                        if (abs($jugAquaCost) >= 0.01) {
                            $this->addAggregated($aggregated, 'aqua', 'MJS', $cogsPeriod, 'pnl', 'cogs', '5000-02-001', 'HPP Galon Kosong Aqua (Estimasi)', $jugAquaCost, $priceSourceNote);
                            $jugCogsSum += $jugAquaCost;
                        }
                        if (abs($jugVitCost) >= 0.01) {
                            $this->addAggregated($aggregated, 'aqua', 'MJS', $cogsPeriod, 'pnl', 'cogs', '5000-02-002', 'HPP Galon Kosong VIT (Estimasi)', $jugVitCost, $priceSourceNote);
                            $jugCogsSum += $jugVitCost;
                        }

                        $periodCogsTotal = round($mainCost + $jugAquaCost + $jugVitCost, 2);
                        $totalEstimatedCogs += $periodCogsTotal;
                        $aquaBsByPeriod[$cogsPeriod]['estimated_cogs'] = ($aquaBsByPeriod[$cogsPeriod]['estimated_cogs'] ?? 0.0) + $periodCogsTotal;
                    }

                    $netDppTotal = $stats['cogs_matched_dpp'] + $stats['cogs_unmatched_dpp'];
                    $covPct = $netDppTotal > 0 ? round(($stats['cogs_matched_dpp'] / $netDppTotal) * 100, 1) : 100.0;
                    $info[] = 'Estimasi HPP dari Daftar Harga: Produk Utama Rp '.number_format($mainCogsSum, 0, ',', '.')
                        .', Galon Kosong Rp '.number_format($jugCogsSum, 0, ',', '.')
                        ." (cakupan {$covPct}% omset"
                        .($stats['cogs_unmatched_dpp'] > 0 ? '; SKU non-daftar seperti '.implode(', ', array_slice(array_keys($unmatchedSkuNames), 0, 2)).' Rp '.number_format($stats['cogs_unmatched_dpp'], 0, ',', '.').' belum punya harga beli' : '')
                        .').';
                }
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

                $stats = ['applied' => 0, 'draft_skipped' => 0, 'asset_skipped' => 0, 'asset_amount' => 0.0, 'tax_skipped' => 0, 'tax_amount' => 0.0];

                $this->iterateFileRows($path, function (array $row) use (
                    &$aggregated,
                    &$stats,
                    &$periodsFound,
                    &$aquaBsByPeriod,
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
                    $upperAccName = strtoupper($accName);
                    $amount = $this->cleanNumeric($row[$cAmount] ?? 0);

                    if ($bkuType === 'IN') {
                        if (str_starts_with($accId, '1301') || str_contains($upperAccName, 'PIUTANG DAGANG')) {
                            $collected = abs($amount);
                            if ($collected >= 0.01) {
                                $aquaBsByPeriod[$rowPeriod]['bku_ar_collected'] = ($aquaBsByPeriod[$rowPeriod]['bku_ar_collected'] ?? 0.0) + $collected;
                            }
                        }

                        return;
                    }

                    if ($bkuType !== 'OUT') {
                        return;
                    }

                    if (abs($amount) < 0.01) {
                        return;
                    }

                    // Sisihkan pembelian inventaris kantor (aset tetap, bukan biaya OPEX)
                    if ($accId === '822006' || str_contains($upperAccName, 'PEMBELIAN INVENTARIS')) {
                        $stats['asset_skipped']++;
                        $stats['asset_amount'] += $amount;
                        $aquaBsByPeriod[$rowPeriod]['bku_asset_paid'] = ($aquaBsByPeriod[$rowPeriod]['bku_asset_paid'] ?? 0.0) + $amount;

                        return;
                    }

                    // Sisihkan setoran pajak terutang (3108xx PPN/PPh terutang adalah akun neraca, bukan biaya OPEX)
                    if (str_starts_with($accId, '3108') || str_contains($upperAccName, 'PPN TERUTANG') || str_contains($upperAccName, 'PPH PSL')) {
                        $stats['tax_skipped']++;
                        $stats['tax_amount'] += $amount;
                        $aquaBsByPeriod[$rowPeriod]['bku_tax_paid'] = ($aquaBsByPeriod[$rowPeriod]['bku_tax_paid'] ?? 0.0) + $amount;

                        return;
                    }

                    $stats['applied']++;
                    $periodsFound[$rowPeriod] = true;
                    $displayName = $accId !== '' ? "{$accId} - {$accName}" : $accName;
                    $this->addAggregated($aggregated, 'aqua', 'MJS', $rowPeriod, 'pnl', 'opex', $accId ?: null, $displayName, $amount, "BKUBTU: {$name}");
                    $aquaBsByPeriod[$rowPeriod]['bku_opex_out'] = ($aquaBsByPeriod[$rowPeriod]['bku_opex_out'] ?? 0.0) + $amount;
                }, $targetSheetName);

                $sheetTag = $targetSheetName !== null ? " [sheet: {$targetSheetName}]" : '';
                $filesSummary[] = "{$name}{$sheetTag}: BKUBTU Biaya ({$stats['applied']} baris Applied, {$stats['draft_skipped']} Draft dilewati)";
                if ($stats['asset_skipped'] > 0) {
                    $warnings[] = "{$stats['asset_skipped']} baris akun 822006 Pembelian Inventaris (Rp ".number_format($stats['asset_amount'], 0, ',', '.').') dikecualikan dari OPEX karena bersifat aset.';
                }
                if ($stats['tax_skipped'] > 0) {
                    $warnings[] = "{$stats['tax_skipped']} baris setoran pajak 3108xx PPN/PPh Terutang (Rp ".number_format($stats['tax_amount'], 0, ',', '.').') dikecualikan dari OPEX karena akun neraca.';
                }
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai DBE maupun BKUBTU MJS dan dilewati.";
            }
        }

        if ($hasPriceList && ! $hasDbe) {
            $warnings[] = 'Daftar Harga HPP ('.implode(', ', $priceFileNames).') diunggah tanpa file DBE — sertakan file DBE agar estimasi HPP (COGS) dapat dihitung.';
        }
        if (! $hasBku) {
            $warnings[] = 'File BKUBTU MJS tidak ikut diunggah pada batch ini — hanya Omset (DBE) yang diperbarui (Biaya Operasional yang sudah tersimpan tetap aman).';
        }
        if (! $hasDbe) {
            $warnings[] = 'File DBE tidak ikut diunggah pada batch ini — hanya Biaya Operasional (BKUBTU) yang diperbarui (Omset DBE yang sudah tersimpan tetap aman).';
        }
        if ($totalEstimatedCogs > 0.01) {
            $warnings[] = 'HPP (5000-01-001/02-001/02-002) menggunakan estimasi Qty DBE × Daftar Harga Beli; penyesuaian selisih stock opname & Gaji/Penyusutan HO tetap menunggu Closing resmi.';
        } else {
            $warnings[] = 'HPP (5000-01-001) & Gaji/Penyusutan HO tidak tersedia di DBE/BKUBTU, sehingga Laba Kotor sementara masih sebelum HPP (tambahkan file HARGA BARU untuk estimasi HPP).';
        }

        if ($hasDbe && $hasBku && ! empty($aggregated)) {
            $this->appendAquaTempBalanceSheet($aggregated, $aquaBsByPeriod, $warnings);
        } elseif (! empty($aggregated)) {
            $info[] = 'Unggah DBE + BKU-BTU bersamaan bila ingin sistem menyusun Neraca Sementara AQUA (MJS) otomatis.';
        }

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
        $hasExtractFiles = false;
        $hasCostFiles = false;
        $hasBiayaDetail = false;
        $hasBankBook = false;
        $hasKasKecil = false;
        $hasTahap1 = false;
        $depreciationTotal = 0.0;
        $kasKecilClosing = 0.0;
        $extractBrutoByPeriod = [];
        $deferredCostReports = [];
        $tahap1Meta = [
            'depos' => [],
            'purchase_dpp' => 0.0,
            'purchase_ppn' => 0.0,
            'retur_dpp' => 0.0,
            'retur_ppn' => 0.0,
            'stock_dpp' => 0.0,
            'stock_incl_ppn' => 0.0,
        ];
        $bankMeta = [
            'active_sheets' => 0,
            'beginning_bank_total' => 0.0,
            'ending_bank_total' => 0.0,
            'sales_cash_book' => 0.0,
            'ap_uli_paid' => 0.0,
            'tax_liability_paid' => 0.0,
            'prepaid_tax_pph25' => 0.0,
            'accrued_expense_paid' => 0.0,
            'mjs_debt_paid' => 0.0,
            'cicilan_mjs_net' => 0.0,
            'owner_loan_delta' => 0.0,
            'prive_paid' => 0.0,
            'advance_fa_paid' => 0.0,
            'piutang_klaim_received' => 0.0,
            'bg_prepaid_paid' => 0.0,
        ];
        $costWarnings = [];
        $tempZipDirs = [];

        [$expandedFiles, $tempZipDirs] = $this->expandFmcgZipBundles($files);

        try {
            foreach ($expandedFiles as $file) {
                $path = $file['path'];
                $name = $file['name'];
                $periodTotals = [];
                $entitiesFound = [];
                $entityCache = [];
                $stats = ['sales_rows' => 0, 'return_rows' => 0, 'total_tax' => 0.0];
                $colMap = null;

                $processExtractRow = function (array $row, bool $isSemicolon) use (
                    &$colMap,
                    &$periodTotals,
                    &$periodsFound,
                    &$entitiesFound,
                    &$entityCache,
                    &$stats,
                    &$datePeriodCache,
                    $targetPeriod,
                    $filterTargetPeriod,
                    $name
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

                    $cDistId = $colMap['dist_id'];
                    $cDistName = $colMap['dist_name'];
                    $rawDistId = $cDistId !== null ? trim((string) ($row[$cDistId] ?? '')) : '';
                    $rawDistName = $cDistName !== null ? trim((string) ($row[$cDistName] ?? '')) : '';
                    $cacheKey = "{$rawDistId}|{$rawDistName}";
                    if (! isset($entityCache[$cacheKey])) {
                        $entityCache[$cacheKey] = $this->resolveFmcgExtractEntityCode($rawDistId, $rawDistName, $name);
                    }
                    $rowEntity = $entityCache[$cacheKey];

                    $cBilling = $colMap['billing'];
                    $cDisc = $colMap['disc'];
                    $cTax = $colMap['tax'];

                    $billing = strtoupper(trim((string) ($row[$cBilling] ?? '')));
                    $gsv = $this->cleanNumeric($row[$cGsv] ?? 0);
                    $disc = $cDisc !== null ? $this->cleanNumeric($row[$cDisc] ?? 0) : 0.0;
                    $tax = $cTax !== null ? $this->cleanNumeric($row[$cTax] ?? 0) : 0.0;

                    $periodsFound[$rowPeriod] = true;
                    $entitiesFound[$rowEntity] = true;
                    if (! isset($periodTotals[$rowEntity][$rowPeriod])) {
                        $periodTotals[$rowEntity][$rowPeriod] = ['sales' => 0.0, 'return' => 0.0, 'disc' => 0.0, 'tax' => 0.0];
                    }

                    $isReturn = str_contains($billing, 'RETURN');
                    if ($isReturn) {
                        $stats['return_rows']++;
                        $periodTotals[$rowEntity][$rowPeriod]['return'] += ($gsv < 0 ? $gsv : -$gsv);
                    } else {
                        $stats['sales_rows']++;
                        $periodTotals[$rowEntity][$rowPeriod]['sales'] += $gsv;
                    }

                    if (abs($disc) >= 0.01) {
                        $periodTotals[$rowEntity][$rowPeriod]['disc'] += ($isReturn ? abs($disc) : -abs($disc));
                    }

                    $periodTotals[$rowEntity][$rowPeriod]['tax'] += $tax;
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
                        'dist_id' => $colIdx['DISTID'] ?? null,
                        'dist_name' => $colIdx['DISTNAME'] ?? null,
                        'billing' => $colIdx['BILLING TYPE'] ?? null,
                        'date' => $colIdx['INVDATE'] ?? null,
                        'gsv' => $colIdx['GSV'] ?? null,
                        'disc' => $colIdx['DISCOUNT'] ?? null,
                        'tax' => $colIdx['TAX'] ?? null,
                    ];
                };

                if ($this->isZipXlsx($path)) {
                    $sheetNames = $this->listXlsxSheetNames($path);
                    if ($this->isFmcgTahap1SheetSet($sheetNames)) {
                        $this->parseFmcgTahap1Workbook($path, $name, $targetPeriod, $periodsFound, $filesSummary, $tahap1Meta);
                        $hasTahap1 = true;

                        continue;
                    }
                    if ($this->isFmcgTahap2OrPromoSheetSet($sheetNames, $name)) {
                        $filesSummary[] = "{$name}: dilewati otomatis (dokumen klaim/promosi Tahap 2).";

                        continue;
                    }
                }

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
                    $firstHeader = strtoupper(trim((string) ($headers[0] ?? '')));
                    $upperHeaders = array_map(fn (string $h): string => strtoupper(trim($h)), $headers);
                    $headerJoined = implode('|', $upperHeaders);
                    $upperFilename = strtoupper($name);

                    if (str_contains($firstHeader, 'LAPORAN BIAYA')) {
                        $deferredCostReports[] = ['path' => $path, 'name' => $name];

                        continue;
                    }

                    if (
                        str_contains($upperFilename, 'KAS KECIL')
                        || (! str_contains($headerJoined, 'INVNUMBER') && $this->looksLikeFmcgKasKecilFile($path))
                    ) {
                        $kkBalance = $this->parseFmcgKasKecilWorkbook($path, $name, $filesSummary);
                        $kasKecilClosing += $kkBalance;
                        $hasKasKecil = true;
                        $periodsFound[$targetPeriod] = true;

                        continue;
                    }

                    if (
                        str_contains($upperFilename, 'BANK BOOK')
                        || (! str_contains($headerJoined, 'INVNUMBER') && $this->looksLikeFmcgBankBookFile($path))
                    ) {
                        $this->parseFmcgBankBookWorkbook($path, $name, $targetPeriod, $aggregated, $periodsFound, $filesSummary, $bankMeta);
                        $hasBankBook = true;

                        continue;
                    }

                    if (
                        str_contains($upperFilename, 'BIAYA MJP')
                        || ($firstHeader === 'DESCRIPTION' && ! str_contains($headerJoined, 'INVNUMBER'))
                    ) {
                        $detailResult = $this->parseFmcgBiayaDetailWorkbook(
                            $path,
                            $name,
                            $targetPeriod,
                            $filterTargetPeriod,
                            $aggregated,
                            $periodsFound,
                            $filesSummary,
                            $depreciationTotal
                        );
                        if ($detailResult['parsed']) {
                            $hasBiayaDetail = true;
                            $hasCostFiles = true;
                        }
                        if ($detailResult['warning'] !== null) {
                            $costWarnings[] = $detailResult['warning'];
                        }

                        continue;
                    }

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

                $hasExtractFiles = true;

                foreach ($periodTotals as $rowEntity => $entityPeriods) {
                    foreach ($entityPeriods as $rowPeriod => $totals) {
                        if (abs($totals['sales']) >= 0.01) {
                            $this->addAggregated($aggregated, 'fmcg', $rowEntity, $rowPeriod, 'pnl', 'revenue', '4000-01-001', 'Penjualan Unilever (GSV Sementara)', $totals['sales'], "Data Extract: {$name}");
                        }
                        if (abs($totals['return']) >= 0.01) {
                            $this->addAggregated($aggregated, 'fmcg', $rowEntity, $rowPeriod, 'pnl', 'revenue', '4000-01-002', 'Retur Penjualan Unilever (Sementara)', $totals['return'], "Data Extract: {$name}");
                        }
                        if (abs($totals['disc']) >= 0.01) {
                            $this->addAggregated($aggregated, 'fmcg', $rowEntity, $rowPeriod, 'pnl', 'revenue', '4000-01-003', 'Potongan Penjualan Unilever (Sementara)', $totals['disc'], "Data Extract: {$name}");
                        }
                        if (! isset($extractBrutoByPeriod[$rowPeriod])) {
                            $extractBrutoByPeriod[$rowPeriod] = ['net_sales' => 0.0, 'tax' => 0.0];
                        }
                        $extractBrutoByPeriod[$rowPeriod]['net_sales'] += ($totals['sales'] + $totals['return'] + $totals['disc']);
                        $extractBrutoByPeriod[$rowPeriod]['tax'] += $totals['tax'];
                    }
                }

                $entityListLabel = ! empty($entitiesFound) ? implode(', ', array_keys($entitiesFound)) : 'MJP';
                $totalTaxAll += $stats['total_tax'];
                $filesSummary[] = "{$name}: {$stats['sales_rows']} baris penjualan normal, {$stats['return_rows']} baris retur (Entitas {$entityListLabel}).";
            }
        } finally {
            foreach ($tempZipDirs as $tmpDir) {
                $this->deleteDirectory($tmpDir);
            }
        }

        if (! empty($deferredCostReports)) {
            if ($hasBiayaDetail) {
                $skippedNames = implode(', ', array_column($deferredCostReports, 'name'));
                $costWarnings[] = "File {$skippedNames} dilewati otomatis karena rincian biaya per COA dari BIAYA MJP JAN-NOV sudah diproses (mencegah dobel OPEX).";
            } else {
                foreach ($deferredCostReports as $costFile) {
                    $costResult = $this->parseFmcgCostReportFile(
                        $costFile['path'],
                        $costFile['name'],
                        $targetPeriod,
                        $filterTargetPeriod,
                        $aggregated,
                        $periodsFound,
                        $filesSummary
                    );
                    if ($costResult['parsed']) {
                        $hasCostFiles = true;
                    }
                    if ($costResult['warning'] !== null) {
                        $costWarnings[] = $costResult['warning'];
                    }
                }
            }
        }

        $info = [];
        $warnings = $costWarnings;
        $bsPeriod = ! empty($periodsFound) ? array_key_first($periodsFound) : $targetPeriod;

        if ($hasTahap1) {
            $cfCheck = $this->loadCarryForwardBalanceSheetRows('fmcg', $bsPeriod, 'Cek Saldo Persediaan Awal');
            $octStockAwal = 0.0;
            if ($cfCheck['used_carry_forward']) {
                foreach ($cfCheck['rows'] as $cfRow) {
                    if (strtoupper(trim((string) ($cfRow['account_code'] ?? ''))) === 'C.1') {
                        $octStockAwal = (float) ($cfRow['amount'] ?? 0.0);

                        break;
                    }
                }
            }

            $netPurchaseDpp = round($tahap1Meta['purchase_dpp'] - $tahap1Meta['retur_dpp'], 2);
            if ($cfCheck['used_carry_forward'] && $octStockAwal > 0.01 && $tahap1Meta['stock_incl_ppn'] > 0.01) {
                $cogsAmount = round($octStockAwal + $netPurchaseDpp - $tahap1Meta['stock_incl_ppn'], 2);
                $cogsNote = 'Persediaan Awal Okt (C.1) + Pembelian Netto Tahap 1 - Persediaan Akhir Tahap 1';
            } else {
                $cogsAmount = round($netPurchaseDpp, 2);
                $cogsNote = 'Pembelian Netto Tahap 1 (Saldo Persediaan Awal Okt belum tersedia di DB)';
                $warnings[] = 'Saldo Persediaan Awal Oktober belum tersedia di DB, sehingga HPP dihitung dari Pembelian Netto Tahap 1.';
            }

            if (abs($cogsAmount) >= 0.01) {
                $depoCnt = count($tahap1Meta['depos']);
                $this->addAggregated(
                    $aggregated,
                    'fmcg',
                    'MJP',
                    $bsPeriod,
                    'pnl',
                    'cogs',
                    '5000-001',
                    'Harga Pokok Penjualan Unilever (Sementara)',
                    $cogsAmount,
                    "{$cogsNote} ({$depoCnt} depo)"
                );
            }
        }

        if ($hasBankBook || $hasKasKecil || $hasBiayaDetail || $hasTahap1) {
            $this->appendFmcgTempBalanceSheet(
                $aggregated,
                $bsPeriod,
                [
                    'has_extract' => $hasExtractFiles,
                    'has_bank_book' => $hasBankBook,
                    'has_kas_kecil' => $hasKasKecil,
                    'has_biaya_detail' => $hasBiayaDetail,
                    'has_tahap1' => $hasTahap1,
                    'depreciation_total' => $depreciationTotal,
                    'kas_kecil_closing' => $kasKecilClosing,
                    'extract_bruto' => $extractBrutoByPeriod[$bsPeriod] ?? ['net_sales' => 0.0, 'tax' => 0.0],
                    'bank' => $bankMeta,
                    'tahap1' => $tahap1Meta,
                ],
                $warnings
            );
        }

        if (empty($aggregated) && ! empty($warnings)) {
            throw new \InvalidArgumentException(implode(' ', $warnings));
        }

        if ($hasExtractFiles) {
            $info[] = 'Omset dihitung dari GSV & Discount (sebelum Tax) dan otomatis dipetakan ke masing-masing kode depo (BMG, RDK, PKL, PML_GT, PWT, PWJ, WLR, KBM). Total PPN pada gabungan file ini sebesar Rp '.number_format($totalTaxAll, 0, ',', '.').' tidak masuk ke P&L.';
        }
        if ($hasTahap1) {
            $depoLabel = implode(', ', array_keys($tahap1Meta['depos']));
            $info[] = 'Data Master Tahap 1 ('.$depoLabel.'): Pembelian Netto Rp '.number_format($tahap1Meta['purchase_dpp'] - $tahap1Meta['retur_dpp'], 0, ',', '.').' (+PPN Masukan Rp '.number_format($tahap1Meta['purchase_ppn'] - $tahap1Meta['retur_ppn'], 0, ',', '.').') & Stok Akhir Rp '.number_format($tahap1Meta['stock_incl_ppn'], 0, ',', '.').' dipakai untuk HPP, Persediaan C.1, & Hutang Dagang E.';
        }
        if ($hasBiayaDetail) {
            $info[] = 'Biaya Operasional & Depresiasi per COA dibaca dari workbook BIAYA MJP per depo (termasuk penyusutan aset Rp '.number_format($depreciationTotal, 0, ',', '.').').';
        } elseif ($hasCostFiles) {
            $info[] = 'Laporan Biaya MJP dibaca per depo (PML_GT, RDK, BMG, PWT, WLR, PWJ, PKL, KBM). Blok Rekap dilewati agar tidak ganda dan omset tiap depo tetap aman.';
        }
        if ($hasBankBook) {
            $info[] = 'Buku Bank MJP ('.$bankMeta['active_sheets'].' rekening aktif) digunakan untuk saldo akhir Bank Rp '.number_format($bankMeta['ending_bank_total'], 0, ',', '.').', aktivitas bunga/pajak/owner HO, serta mutasi pelunasan hutang/pajak/MJS di Neraca.';
        }
        if ($hasKasKecil) {
            $info[] = 'Kas Kecil Depo memperbarui saldo akhir kas kecil sebesar Rp '.number_format($kasKecilClosing, 0, ',', '.').' tanpa mendobelkan biaya operasional yang sudah ada di Biaya MJP.';
        }

        if ($hasExtractFiles && ! $hasCostFiles) {
            $warnings[] = 'Data Extract / UID Extract hanya berisi Omset (Pendapatan Usaha). Biaya Operasional (6000-...) belum tersedia pada file ini.';
        } elseif ($hasExtractFiles && $hasCostFiles && ! $hasTahap1) {
            $warnings[] = 'HPP/Pembelian (5000-001) & Persediaan Akhir Unilever belum tersedia (tambahkan file Tahap 1 Master Data atau tunggu Closing Accurate).';
        } elseif ($hasCostFiles && ! $hasBankBook && ! $hasTahap1) {
            $warnings[] = 'File yang diunggah hanya berisi Biaya Operasional per depo (tanpa mengubah atau menghapus Omset UID Extract MJP yang sudah tersimpan).';
        }

        return [
            'mode' => 'fmcg',
            'business_unit_code' => 'fmcg',
            'period' => ! empty($periodsFound) ? array_key_first($periodsFound) : $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Parsing laporan biaya bulanan Unilever per depo (LAPORAN BIAYA ... MJP.xlsx).
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, bool>  $periodsFound
     * @param  array<int, string>  $filesSummary
     * @return array{parsed: bool, warning: ?string}
     */
    protected function parseFmcgCostReportFile(
        string $path,
        string $name,
        string $targetPeriod,
        bool $filterTargetPeriod,
        array &$aggregated,
        array &$periodsFound,
        array &$filesSummary
    ): array {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $totalAmount = 0.0;
        $skippedByPeriod = [];

        foreach ($spreadsheet->getAllSheets() as $ws) {
            $sheetPeriod = $this->resolveFmcgCostSheetPeriod($ws, $targetPeriod);

            if ($filterTargetPeriod && $sheetPeriod !== $targetPeriod) {
                $skippedByPeriod[] = "{$ws->getTitle()} ({$sheetPeriod})";

                continue;
            }

            $rows = $ws->toArray(null, true, false, false);
            $currentEntity = null;
            $inRekapBlock = false;
            $sheetDepos = [];
            $sheetTotal = 0.0;

            foreach ($rows as $row) {
                $colA = trim((string) ($row[0] ?? ''));
                $colB = $row[1] ?? null;
                $hasColBValue = $colB !== null && trim((string) $colB) !== '';

                if ($colA === '' && ! $hasColBValue) {
                    continue;
                }

                $upperA = strtoupper($colA);

                // Blok REKAP LAPORAN BIAYA mengulang subtotal 7 depo sebelum blok Kebumen Walls.
                if (str_contains($upperA, 'REKAP LAPORAN BIAYA')) {
                    $inRekapBlock = true;
                    $currentEntity = null;

                    continue;
                }

                if ($upperA === 'NAMA DEPO' || $upperA === 'TOTAL' || str_starts_with($upperA, 'TOTAL ') || str_contains($upperA, 'JUMLAH')) {
                    if ($inRekapBlock && ($upperA === 'TOTAL' || str_starts_with($upperA, 'TOTAL '))) {
                        $inRekapBlock = false;
                        $currentEntity = null;
                    }

                    continue;
                }

                if (! $hasColBValue) {
                    $detectedEntity = $this->resolveFmcgCostEntityCode($upperA);
                    if ($detectedEntity !== null) {
                        $inRekapBlock = false;
                        $currentEntity = $detectedEntity;

                        continue;
                    }
                }

                if ($inRekapBlock || $currentEntity === null) {
                    continue;
                }

                $amount = $this->cleanNumeric($colB ?? 0);
                if (abs($amount) < 0.01) {
                    continue;
                }

                [$accCode, $accName] = $this->resolveFmcgCostAccount($upperA);

                $this->addAggregated(
                    $aggregated,
                    'fmcg',
                    $currentEntity,
                    $sheetPeriod,
                    'pnl',
                    'opex',
                    $accCode,
                    $accName,
                    $amount,
                    "Laporan Biaya Unilever ({$name} / {$ws->getTitle()})"
                );

                $periodsFound[$sheetPeriod] = true;
                $sheetDepos[$currentEntity] = true;
                $sheetTotal += $amount;
                $totalAmount += $amount;
            }

            if ($sheetTotal > 0) {
                $filesSummary[] = "{$name} [{$ws->getTitle()}]: ".count($sheetDepos).' depo biaya ('.implode(', ', array_keys($sheetDepos)).'), total OPEX Rp '.number_format($sheetTotal, 0, ',', '.').'.';
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if ($totalAmount <= 0 && ! empty($skippedByPeriod)) {
            return [
                'parsed' => false,
                'warning' => "File '{$name}' hanya berisi periode ".implode(', ', $skippedByPeriod)." (bukan {$targetPeriod}) sehingga dilewati.",
            ];
        }

        if ($totalAmount <= 0) {
            throw new \InvalidArgumentException("File '{$name}' terdeteksi sebagai Laporan Biaya Unilever, tetapi tidak ada rincian biaya depo yang terbaca.");
        }

        return [
            'parsed' => true,
            'warning' => null,
        ];
    }

    /**
     * Resolusi periode laporan biaya Unilever dari sel tanggal (A2..A4) atau judul sheet.
     */
    protected function resolveFmcgCostSheetPeriod(Worksheet $ws, string $fallbackPeriod): string
    {
        foreach (['A2', 'A3', 'A4'] as $coord) {
            $raw = $ws->getCell($coord)->getValue();
            if ($raw === null || $raw === '') {
                continue;
            }
            $dt = $this->parseFlexibleDate($raw);
            if ($dt !== null) {
                return $dt->format('Y-m-01');
            }
        }

        $title = strtolower(trim($ws->getTitle()));
        if (preg_match('/(januari|jan|februari|feb|maret|mar|april|apr|mei|may|juni|jun|juli|jul|agustus|agt|aug|september|sep|oktober|okt|oct|november|nov|desember|des|dec)\s+(\d{4})/', $title, $m)) {
            $monthMap = [
                'januari' => '01', 'jan' => '01',
                'februari' => '02', 'feb' => '02',
                'maret' => '03', 'mar' => '03',
                'april' => '04', 'apr' => '04',
                'mei' => '05', 'may' => '05',
                'juni' => '06', 'jun' => '06',
                'juli' => '07', 'jul' => '07',
                'agustus' => '08', 'agt' => '08', 'aug' => '08',
                'september' => '09', 'sep' => '09',
                'oktober' => '10', 'okt' => '10', 'oct' => '10',
                'november' => '11', 'nov' => '11',
                'desember' => '12', 'des' => '12', 'dec' => '12',
            ];
            $mo = $monthMap[$m[1]] ?? null;
            if ($mo !== null) {
                return $m[2].'-'.$mo.'-01';
            }
        }

        return $fallbackPeriod;
    }

    /**
     * Pemetaan nama depo laporan biaya Unilever ke kode entitas Global FA.
     */
    protected function resolveFmcgCostEntityCode(string $upperText): ?string
    {
        if (str_contains($upperText, 'PEMALANG') || str_contains($upperText, 'PML') || $upperText === 'PMG' || preg_match('/\bPMG\b/', $upperText)) {
            return (str_contains($upperText, 'MT') && ! str_contains($upperText, 'GT')) ? 'PML_MT' : 'PML_GT';
        }
        if (str_contains($upperText, 'RANDUDONGKAL') || str_contains($upperText, 'RDK')) {
            return 'RDK';
        }
        if (str_contains($upperText, 'BANYUMAS') || str_contains($upperText, 'BMG') || str_contains($upperText, 'BMS')) {
            return 'BMG';
        }
        if (str_contains($upperText, 'PURWOKERTO') || str_contains($upperText, 'PWT')) {
            return 'PWT';
        }
        if (str_contains($upperText, 'WELERI') || str_contains($upperText, 'WLR')) {
            return 'WLR';
        }
        if (str_contains($upperText, 'PURWOREJO') || str_contains($upperText, 'PWJ')) {
            return 'PWJ';
        }
        if (str_contains($upperText, 'PEKALONGAN') || str_contains($upperText, 'PKL')) {
            return 'PKL';
        }
        if (str_contains($upperText, 'KEBUMEN') || str_contains($upperText, 'KBM')) {
            return 'KBM';
        }
        if (str_contains($upperText, 'HEAD OFFICE') || str_contains($upperText, 'MJP_HO') || str_contains($upperText, 'MJP HO') || preg_match('/\bHO\b/', $upperText)) {
            return 'MJP_HO';
        }

        return null;
    }

    /**
     * Pemetaan baris UID / Data Extract Unilever ke kode depo Global FA.
     */
    protected function resolveFmcgExtractEntityCode(string $distId, string $distName, string $filename): string
    {
        static $distIdMap = [
            '15342449' => 'BMG',
            '15238859' => 'RDK',
            '18053740' => 'PKL',
            '15094890' => 'PML_GT',
            '15334658' => 'PWT',
            '18025552' => 'PWJ',
            '15567582' => 'WLR',
            '18046674' => 'KBM',
        ];

        $cleanDistId = trim($distId);
        if ($cleanDistId !== '' && isset($distIdMap[$cleanDistId])) {
            return $distIdMap[$cleanDistId];
        }

        $upperName = strtoupper($distName);
        if (str_contains($upperName, 'RANDUDONGK')) {
            return 'RDK';
        }
        if (str_contains($upperName, 'PERKASA IC') || str_contains($upperName, 'WALL')) {
            return 'KBM';
        }

        $fromDistName = $this->resolveFmcgCostEntityCode($upperName);
        if ($fromDistName !== null) {
            return $fromDistName;
        }

        $upperFile = strtoupper($filename);
        if (str_contains($upperFile, 'WALL') || str_contains($upperFile, 'ICE CREAM')) {
            return 'KBM';
        }

        return $this->resolveFmcgCostEntityCode($upperFile) ?? 'MJP';
    }

    /**
     * Pemetaan baris rincian biaya Unilever ke kode dan nama akun OPEX sementara.
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveFmcgCostAccount(string $upperText): array
    {
        if (str_contains($upperText, 'GAJI')) {
            return ['6000-01-001', 'Gaji Staff Unilever (Sementara)'];
        }
        if (str_contains($upperText, 'BANK')) {
            return ['6000-02-001', 'Biaya Bank Unilever (Sementara)'];
        }
        if (str_contains($upperText, 'KAS KECIL') || str_contains($upperText, 'KAS')) {
            return ['6000-02-002', 'Biaya Kas Kecil Unilever (Sementara)'];
        }

        return ['6000-99-001', 'Biaya Operasional Lain Unilever (Sementara)'];
    }

    /**
     * Cek cepat apakah file XLSX adalah Kas Kecil depo Unilever (memiliki kolom SALDO di baris 1..4).
     */
    protected function looksLikeFmcgKasKecilFile(string $path): bool
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $ss = $reader->load($path);
        $ws = $ss->getSheet(0);
        for ($r = 1; $r <= 5; $r++) {
            for ($c = 1; $c <= 10; $c++) {
                $val = strtoupper(trim((string) $ws->getCell([$c, $r])->getValue()));
                if ($val === 'SALDO' || $val === 'SALDO KAS') {
                    $ss->disconnectWorksheets();
                    unset($ss);

                    return true;
                }
            }
        }
        $ss->disconnectWorksheets();
        unset($ss);

        return false;
    }

    /**
     * Cek cepat apakah file XLSX adalah Buku Bank MJP (memiliki Beg Balance & Categories di baris 4..7).
     */
    protected function looksLikeFmcgBankBookFile(string $path): bool
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $ss = $reader->load($path);
        foreach ($ss->getWorksheetIterator() as $ws) {
            $title = strtolower(trim($ws->getTitle()));
            if (in_array($title, ['jurnal hint', 'source data', 'rekap', 'summary'], true)) {
                continue;
            }
            for ($r = 1; $r <= 7; $r++) {
                $rowVals = [];
                for ($c = 1; $c <= 9; $c++) {
                    $rowVals[] = strtoupper(trim((string) $ws->getCell([$c, $r])->getValue()));
                }
                $joined = implode('|', $rowVals);
                if (str_contains($joined, 'CATEGORIES') && (str_contains($joined, 'DR.') || str_contains($joined, 'DEPO'))) {
                    $ss->disconnectWorksheets();
                    unset($ss);

                    return true;
                }
            }

            break;
        }
        $ss->disconnectWorksheets();
        unset($ss);

        return false;
    }

    /**
     * Parsing workbook rincian biaya COA bulanan per depo (BIAYA MJP JAN-NOV ...xlsx).
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, bool>  $periodsFound
     * @param  array<int, string>  $filesSummary
     * @return array{parsed: bool, warning: ?string}
     */
    protected function parseFmcgBiayaDetailWorkbook(
        string $path,
        string $name,
        string $targetPeriod,
        bool $filterTargetPeriod,
        array &$aggregated,
        array &$periodsFound,
        array &$filesSummary,
        float &$depreciationTotal
    ): array {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $totalAmount = 0.0;
        $sheetCount = 0;
        $deposFound = [];
        $matchedPeriod = null;

        foreach ($spreadsheet->getAllSheets() as $ws) {
            $entityCode = $this->resolveFmcgCostEntityCode(strtoupper(trim($ws->getTitle())));
            if ($entityCode === null) {
                continue;
            }

            $rows = $ws->toArray(null, true, false, false);
            if (count($rows) < 2) {
                continue;
            }

            $headerRow = $rows[0] ?? [];
            $selectedCol = null;
            $selectedPeriod = null;
            $availablePeriodCols = [];

            foreach ($headerRow as $colIdx => $cellVal) {
                if ($colIdx < 1 || $cellVal === null || $cellVal === '') {
                    continue;
                }
                $dt = $this->parseFlexibleDate($cellVal);
                if ($dt !== null) {
                    $colPeriod = $dt->format('Y-m-01');
                    $availablePeriodCols[$colPeriod] = (int) $colIdx;
                    if ($colPeriod === $targetPeriod) {
                        $selectedCol = (int) $colIdx;
                        $selectedPeriod = $colPeriod;
                    }
                }
            }

            if ($selectedCol === null && ! $filterTargetPeriod && ! empty($availablePeriodCols)) {
                ksort($availablePeriodCols);
                $selectedPeriod = (string) array_key_last($availablePeriodCols);
                $selectedCol = $availablePeriodCols[$selectedPeriod];
            }

            if ($selectedCol === null || $selectedPeriod === null) {
                continue;
            }

            $sheetCount++;
            $deposFound[$entityCode] = true;
            $matchedPeriod ??= $selectedPeriod;
            $periodsFound[$selectedPeriod] = true;

            foreach ($rows as $rowIdx => $row) {
                if ($rowIdx < 1) {
                    continue;
                }
                $desc = trim((string) ($row[0] ?? ''));
                if ($desc === '') {
                    continue;
                }
                $lowerDesc = strtolower($desc);
                if ($lowerDesc === 'description' || str_starts_with($lowerDesc, 'total') || str_starts_with($lowerDesc, 'grand total') || str_starts_with($lowerDesc, 'sub total')) {
                    continue;
                }

                $amount = round($this->cleanNumeric($row[$selectedCol] ?? 0), 2);
                if (abs($amount) < 0.01) {
                    continue;
                }

                [$coaCode, $coaName] = $this->resolveFmcgDetailCostCoaAccount($desc);
                $this->addAggregated(
                    $aggregated,
                    'fmcg',
                    $entityCode,
                    $selectedPeriod,
                    'pnl',
                    'opex',
                    $coaCode,
                    $coaName,
                    $amount,
                    "Biaya MJP COA ({$ws->getTitle()}): {$name}"
                );
                $totalAmount += $amount;

                if (str_starts_with($coaCode, '6000-04-')) {
                    $depreciationTotal += $amount;
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if ($sheetCount === 0) {
            return [
                'parsed' => false,
                'warning' => "Kolom bulan '{$targetPeriod}' atau sheet depo pada {$name} tidak ditemukan.",
            ];
        }

        $depoList = implode(', ', array_keys($deposFound));
        $filesSummary[] = "{$name} [Biaya MJP COA — {$depoList}]: Total OPEX + Depresiasi Rp ".number_format($totalAmount, 0, ',', '.').'.';

        return ['parsed' => true, 'warning' => null];
    }

    /**
     * Pemetaan deskripsi baris pada BIAYA MJP JAN-NOV ke kode dan nama akun COA Global FA.
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveFmcgDetailCostCoaAccount(string $description): array
    {
        static $map = [
            'biaya gaji & tunjangan tetap' => ['6000-01-001', 'Biaya gaji & tunjangan tetap'],
            'biaya thr' => ['6000-01-002', 'Biaya THR'],
            'biaya tali asih' => ['6000-01-003', 'Biaya tali asih'],
            'biaya bpjs ditanggun perusahaan' => ['6000-01-004', 'Biaya BPJS ditanggun perusahaan'],
            'biaya bpjs ditanggung perusahaan' => ['6000-01-004', 'Biaya BPJS ditanggun perusahaan'],
            'biaya tunjangan kehadiran dan ttt lainnya' => ['6000-01-005', 'Biaya tunjangan kehadiran dan ttt lainnya'],
            'biaya komisi' => ['6000-01-006', 'Biaya Komisi'],
            'biaya bahan bakar armada' => ['6000-02-002', 'Biaya bahan bakar armada'],
            'biaya bahan bakar sales & staff operasional' => ['6000-02-003', 'Biaya bahan bakar sales & staff operasional'],
            'biaya parkir & tol' => ['6000-02-004', 'Biaya parkir & tol'],
            'biaya sewa mobil' => ['6000-02-005', 'Biaya sewa mobil'],
            'biaya sewa motor sales' => ['6000-02-006', 'Biaya sewa motor sales'],
            'biaya bongkar' => ['6000-02-007', 'Biaya bongkar'],
            'biaya entertain' => ['6000-02-008', 'Biaya entertain'],
            'biaya perawatan armada' => ['6000-02-009', 'Biaya perawatan armada'],
            'biaya kepengurusan administrasi kendaraan' => ['6000-02-010', 'Biaya kepengurusan administrasi kendaraan'],
            'biaya perawatan peralatan kantor dan mesin' => ['6000-02-011', 'Biaya perawatan peralatan kantor dan mesin'],
            'biaya perjalanan dinas' => ['6000-02-012', 'Biaya perjalanan dinas'],
            'biaya seragam' => ['6000-02-013', 'Biaya seragam'],
            'biaya um, lembur' => ['6000-02-014', 'Biaya UM, lembur'],
            'biaya sewa gudang dan kantor' => ['6000-02-015', 'Biaya sewa gudang dan kantor'],
            'biaya sewa kos' => ['6000-02-016', 'Biaya sewa kos'],
            'biaya administrasi bank' => ['6000-02-017', 'Biaya administrasi bank'],
            'biaya air dan listrik' => ['6000-02-018', 'Biaya air dan listrik'],
            'biaya asuransi' => ['6000-02-019', 'Biaya asuransi'],
            'biaya audit' => ['6000-02-020', 'Biaya audit'],
            'biaya jasa profesional' => ['6000-02-021', 'Biaya jasa profesional'],
            'biaya keamanan' => ['6000-02-022', 'Biaya keamanan'],
            'biaya kurir dan jasa pengiriman lokal' => ['6000-02-023', 'Biaya kurir dan jasa pengiriman lokal'],
            'biaya lisensi' => ['6000-02-024', 'Biaya lisensi'],
            'biaya mobilisasi dan demobilisasi' => ['6000-02-025', 'Biaya mobilisasi dan demobilisasi'],
            'biaya pajak' => ['6000-02-026', 'Biaya pajak'],
            'biaya perlengkapan dan alat tulis' => ['6000-02-027', 'Biaya perlengkapan dan alat tulis'],
            'biaya promosi' => ['6000-02-028', 'Biaya promosi'],
            'biaya server principal' => ['6000-02-029', 'Biaya server principal'],
            'biaya sumbangan' => ['6000-02-030', 'Biaya sumbangan'],
            'biaya telepon, data seluler & internet' => ['6000-02-031', 'Biaya telepon, data seluler & internet'],
            'biaya keperluan dapur dan rumah tangga' => ['6000-02-032', 'Biaya keperluan dapur dan rumah tangga'],
            'biaya adjustment persediaan (audit)' => ['6000-02-033', 'Biaya adjustment persediaan (Audit)'],
            'biaya lain-lain' => ['6000-02-034', 'Biaya Lain-Lain'],
            'biaya klaim' => ['6000-02-035', 'Biaya Klaim'],
            'biaya perlengkapan gudang' => ['6000-02-036', 'Biaya perlengkapan gudang'],
            'biaya depresiasi kendaraan oprasional' => ['6000-04-001', 'Biaya depresiasi Kendaraan oprasional'],
            'biaya depresiasi kendaraan operasional' => ['6000-04-001', 'Biaya depresiasi Kendaraan oprasional'],
            'biaya depresiasi komputer dan aksesorisnya' => ['6000-04-002', 'Biaya depresiasi Komputer dan aksesorisnya'],
            'biaya depresiasi peralatan kantor lainnya' => ['6000-04-003', 'Biaya depresiasi Peralatan kantor lainnya'],
            'biaya depresiasi perawatan dan pendirian bangunan' => ['6000-04-004', 'Biaya depresiasi Perawatan dan pendirian bangunan'],
            'biaya depresiasi perawatan, perbaikan, dan izin kendaraan' => ['6000-04-005', 'Biaya depresiasi Perawatan, perbaikan, dan izin kendaraan'],
            'biaya depresiasi hendheld' => ['6000-04-006', 'Biaya depresiasi Hendheld'],
            'biaya depresiasi handheld' => ['6000-04-006', 'Biaya depresiasi Hendheld'],
            'biaya depresiasi peralatan gudang' => ['6000-04-007', 'Biaya depresiasi Peralatan gudang'],
            'biaya depresiasi gedung' => ['6000-04-008', 'Biaya depresiasi Gedung'],
        ];

        $norm = strtolower(trim(preg_replace('/\s+/', ' ', $description) ?? $description));
        if (isset($map[$norm])) {
            return $map[$norm];
        }

        return ['6000-02-034', trim($description)];
    }

    /**
     * Parsing Buku Bank MJP (multi-rekening: BCA118, Mandiri, BRI, Permata, dll.) untuk saldo akhir Bank, aktivitas HO, & mutasi Neraca.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, bool>  $periodsFound
     * @param  array<int, string>  $filesSummary
     * @param  array<string, mixed>  $bankMeta
     */
    protected function parseFmcgBankBookWorkbook(
        string $path,
        string $name,
        string $targetPeriod,
        array &$aggregated,
        array &$periodsFound,
        array &$filesSummary,
        array &$bankMeta
    ): void {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $hoBankInterestIncome = 0.0;
        $hoOtherBankIncome = 0.0;
        $hoBankTaxExpense = 0.0;
        $hoOwnerInterestExpense = 0.0;
        $hoProfFeeExpense = 0.0;
        $hoTaxPenaltyExpense = 0.0;
        $hoAdmFeeExpense = 0.0;
        $hoVehicleAdminExpense = 0.0;
        $txCount = 0;

        foreach ($spreadsheet->getWorksheetIterator() as $ws) {
            $title = trim($ws->getTitle());
            if (in_array(strtolower($title), ['jurnal hint', 'source data', 'rekap', 'summary'], true)) {
                continue;
            }

            $rows = $ws->toArray(null, false, false, false);
            $headerIdx = null;
            $d1Col = 1;
            $d2Col = 2;
            $drCol = 3;
            $crCol = 4;
            $balCol = 5;
            $catCol = 6;
            $depoCol = 7;

            foreach ($rows as $ri => $row) {
                if ($ri > 10) {
                    break;
                }
                $upperCols = array_map(fn ($v): string => strtoupper(trim((string) $v)), $row);
                $joined = implode('|', $upperCols);
                if (str_contains($joined, 'CATEGORIES') && (str_contains($joined, 'DR.') || str_contains($joined, 'DR'))) {
                    $headerIdx = $ri;
                    foreach ($upperCols as $ci => $colLabel) {
                        if ($colLabel === 'DESC. 1' || $colLabel === 'DESC 1') {
                            $d1Col = $ci;
                        } elseif ($colLabel === 'DESC. 2' || $colLabel === 'DESC 2') {
                            $d2Col = $ci;
                        } elseif ($colLabel === 'DR.' || $colLabel === 'DR') {
                            $drCol = $ci;
                        } elseif ($colLabel === 'CR.' || $colLabel === 'CR') {
                            $crCol = $ci;
                        } elseif ($colLabel === 'BALANCE') {
                            $balCol = $ci;
                        } elseif ($colLabel === 'CATEGORIES') {
                            $catCol = $ci;
                        } elseif ($colLabel === 'DEPO') {
                            $depoCol = $ci;
                        }
                    }

                    break;
                }
            }

            if ($headerIdx === null) {
                continue;
            }

            $begRowIdx = $headerIdx + 1;
            $begBal = $this->cleanNumeric($rows[$begRowIdx][$balCol] ?? 0);
            $runningBal = $begBal;
            $bankMeta['active_sheets']++;
            $bankMeta['beginning_bank_total'] += $begBal;
            $periodsFound[$targetPeriod] = true;

            $rowTotal = count($rows);
            for ($ri = $begRowIdx + 1; $ri < $rowTotal; $ri++) {
                $row = $rows[$ri];
                $dr = $this->cleanNumeric($row[$drCol] ?? 0);
                $cr = $this->cleanNumeric($row[$crCol] ?? 0);
                if (abs($dr) < 0.01 && abs($cr) < 0.01) {
                    continue;
                }

                $runningBal += ($dr - $cr);
                $txCount++;

                $cat = strtolower(trim((string) ($row[$catCol] ?? '')));
                $d1 = strtolower(trim((string) ($row[$d1Col] ?? '')));
                $d2 = strtolower(trim((string) ($row[$d2Col] ?? '')));
                $depo = strtoupper(trim((string) ($row[$depoCol] ?? '')));
                $outflow = $cr - $dr;

                if ($cat === 'sales cash book') {
                    $bankMeta['sales_cash_book'] += ($dr - $cr);

                    continue;
                }

                if ($cat === 'cash in transit') {
                    continue;
                }

                if ($cat === 'bank activities') {
                    if ($dr > 0.0) {
                        if (str_contains($d1, 'bunga')) {
                            $hoBankInterestIncome += $dr;
                        } else {
                            $hoOtherBankIncome += $dr;
                        }
                    }
                    if ($cr > 0.0) {
                        $hoBankTaxExpense += $cr;
                    }

                    continue;
                }

                if ($cat === 'other') {
                    if (str_contains($d2, 'piutang klaim')) {
                        $bankMeta['piutang_klaim_received'] += ($dr - $cr);
                    } elseif (str_contains($d2, 'cicilan mobil mjs')) {
                        $bankMeta['cicilan_mjs_net'] += $outflow;
                    }

                    continue;
                }

                // Ops Cost & uncategorized Bank Book items
                if (str_contains($d2, 'hutang dagang uli')) {
                    $bankMeta['ap_uli_paid'] += $outflow;
                } elseif (str_contains($d2, 'pajak mjp')) {
                    if (str_contains($d1, 'stp')) {
                        $hoTaxPenaltyExpense += $outflow;
                    } elseif (str_contains($d1, 'pph 25') || str_contains($d1, 'pph25')) {
                        $bankMeta['prepaid_tax_pph25'] += $outflow;
                    } else {
                        $bankMeta['tax_liability_paid'] += $outflow;
                    }
                } elseif (str_contains($d2, 'hutang biaya')) {
                    $bankMeta['accrued_expense_paid'] += $outflow;
                } elseif (str_contains($d2, 'hutang kpd mjs') || str_contains($d2, 'hutang lancar lainnya kepada mjs')) {
                    $bankMeta['mjs_debt_paid'] += $outflow;
                } elseif (str_contains($d2, 'cicilan mobil mjs')) {
                    $bankMeta['cicilan_mjs_net'] += $outflow;
                } elseif (str_contains($d2, 'danamon flexi') || str_contains($d2, 'danamon tabungan')) {
                    $bankMeta['owner_loan_delta'] += ($dr - $cr);
                } elseif (str_contains($d2, 'prive')) {
                    $bankMeta['prive_paid'] += $outflow;
                } elseif (str_contains($d2, 'advance fixed asset')) {
                    $bankMeta['advance_fa_paid'] += $outflow;
                } elseif (str_contains($d2, 'biaya bunga kepada owner')) {
                    $hoOwnerInterestExpense += $outflow;
                } elseif (str_contains($d2, 'jasa biaya profesional')) {
                    $hoProfFeeExpense += $outflow;
                } elseif (str_contains($d2, 'adm bank')) {
                    if (str_contains($d1, 'bg') || str_contains($d1, 'bank garansi') || str_contains($d1, 'appraisal')) {
                        $bankMeta['bg_prepaid_paid'] += $outflow;
                    } elseif ($depo === 'HO' || $depo === '') {
                        $hoAdmFeeExpense += $outflow;
                    }
                } elseif (str_contains($d2, 'biaya administrasi kendaraan') && ($depo === 'HO' || $depo === '')) {
                    $hoVehicleAdminExpense += $outflow;
                }
            }

            $bankMeta['ending_bank_total'] += $runningBal;
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if (abs($hoBankInterestIncome) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'other_income', '9000-001', 'Pendapatan atas bunga bank', $hoBankInterestIncome, "Bank Book: {$name}");
        }
        if (abs($hoOtherBankIncome) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'other_income', '9000-002', 'Pendapatan lain-lain diluar perusahaan', $hoOtherBankIncome, "Bank Book: {$name}");
        }
        if (abs($hoBankTaxExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'other_expense', '8000-002', 'Biaya pajak final atas pendaptan bunga bank', $hoBankTaxExpense, "Bank Book: {$name}");
        }
        if (abs($hoOwnerInterestExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'other_expense', '8000-004', 'Biaya Bunga Kpd Owner', $hoOwnerInterestExpense, "Bank Book: {$name}");
        }
        if (abs($hoProfFeeExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'opex', '6000-02-021', 'Biaya jasa profesional', $hoProfFeeExpense, "Bank Book HO: {$name}");
        }
        if (abs($hoTaxPenaltyExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'opex', '6000-02-026', 'Biaya pajak', $hoTaxPenaltyExpense, "Bank Book HO (STP): {$name}");
        }
        if (abs($hoAdmFeeExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'opex', '6000-02-017', 'Biaya administrasi bank', $hoAdmFeeExpense, "Bank Book HO: {$name}");
        }
        if (abs($hoVehicleAdminExpense) >= 0.01) {
            $this->addAggregated($aggregated, 'fmcg', 'MJP_HO', $targetPeriod, 'pnl', 'opex', '6000-02-010', 'Biaya kepengurusan administrasi kendaraan', $hoVehicleAdminExpense, "Bank Book HO: {$name}");
        }

        $filesSummary[] = "{$name} [Bank Book — {$bankMeta['active_sheets']} rekening, {$txCount} transaksi]: Saldo Akhir Rp ".number_format($bankMeta['ending_bank_total'], 0, ',', '.').'.';
    }

    /**
     * Parsing Kas Kecil Depo Unilever hanya untuk mengambil Saldo Akhir Kas Kecil (A.1) tanpa mendobelkan biaya P&L.
     *
     * @param  array<int, string>  $filesSummary
     */
    protected function parseFmcgKasKecilWorkbook(string $path, string $name, array &$filesSummary): float
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $ws = $spreadsheet->getSheet(0);
        $maxRow = $ws->getHighestRow();

        $headerRow = null;
        $saldoCol = null;
        for ($r = 1; $r <= min(6, $maxRow); $r++) {
            for ($c = 1; $c <= 12; $c++) {
                $val = strtoupper(trim((string) $ws->getCell([$c, $r])->getValue()));
                if ($val === 'SALDO' || $val === 'SALDO KAS') {
                    $headerRow = $r;
                    $saldoCol = $c;

                    break 2;
                }
            }
        }

        if ($headerRow === null || $saldoCol === null) {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);

            return 0.0;
        }

        $closingBalance = 0.0;
        for ($r = $maxRow; $r > $headerRow; $r--) {
            $cell = $ws->getCell([$saldoCol, $r]);
            $raw = $cell->getValue();
            if ($raw === null || $raw === '') {
                continue;
            }
            if (is_numeric($raw)) {
                $closingBalance = (float) $raw;

                break;
            }
            $old = $cell->getOldCalculatedValue();
            if ($old !== null && $old !== '' && is_numeric($old)) {
                $closingBalance = (float) $old;

                break;
            }
            $calc = $cell->getCalculatedValue();
            if ($calc !== null && $calc !== '' && is_numeric($calc)) {
                $closingBalance = (float) $calc;

                break;
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $filesSummary[] = "{$name} [Kas Kecil Depo]: Saldo Akhir Rp ".number_format($closingBalance, 0, ',', '.').'.';

        return round($closingBalance, 2);
    }

    /**
     * Ekstrak berkas .zip unggahan Unilever agar isi .xlsx/.csv dapat diproses dalam satu batch.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array{0: array<int, array{path: string, name: string}>, 1: array<int, string>}
     */
    protected function expandFmcgZipBundles(array $files): array
    {
        $expanded = [];
        $tempDirs = [];

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            if (! str_ends_with(strtolower($name), '.zip')) {
                $expanded[] = $file;

                continue;
            }

            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                $expanded[] = $file;

                continue;
            }

            $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('fmcg_zip_', true);
            @mkdir($tmpDir, 0777, true);
            $tempDirs[] = $tmpDir;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                if (str_ends_with($entryName, '/') || str_contains($entryName, '__MACOSX')) {
                    continue;
                }
                $base = basename($entryName);
                $lowerBase = strtolower($base);
                if (! (str_ends_with($lowerBase, '.xlsx') || str_ends_with($lowerBase, '.xls') || str_ends_with($lowerBase, '.csv'))) {
                    continue;
                }
                $stream = $zip->getStream($entryName);
                if ($stream === false) {
                    continue;
                }
                $dest = $tmpDir.DIRECTORY_SEPARATOR.uniqid('e_').'_'.preg_replace('/[^A-Za-z0-9._\-\' ]/', '_', $base);
                $out = fopen($dest, 'wb');
                if ($out !== false) {
                    stream_copy_to_stream($stream, $out);
                    fclose($out);
                    $expanded[] = ['path' => $dest, 'name' => $base];
                }
                fclose($stream);
            }
            $zip->close();
        }

        return [$expanded, $tempDirs];
    }

    /**
     * Hapus direktori sementara hasil ekstraksi ZIP beserta seluruh isinya.
     */
    protected function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $full = $dir.DIRECTORY_SEPARATOR.$item;
                if (is_dir($full)) {
                    $this->deleteDirectory($full);
                } else {
                    @unlink($full);
                }
            }
        }
        @rmdir($dir);
    }

    /**
     * Baca daftar nama worksheet pada file XLSX secara super-ringan tanpa membongkar sharedStrings.
     *
     * @return array<int, string>
     */
    protected function listXlsxSheetNames(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        if ($wbXml === false) {
            return [];
        }
        $wb = @simplexml_load_string($wbXml);
        if ($wb === false || ! isset($wb->sheets->sheet)) {
            return [];
        }

        $names = [];
        foreach ($wb->sheets->sheet as $sheetNode) {
            $names[] = (string) $sheetNode['name'];
        }

        return $names;
    }

    /**
     * Cek apakah daftar sheet cocok dengan workbook Master Data Depo Tahap 1 Unilever.
     *
     * @param  array<int, string>  $sheetNames
     */
    protected function isFmcgTahap1SheetSet(array $sheetNames): bool
    {
        $hasPurchase = false;
        $hasStock = false;
        foreach ($sheetNames as $name) {
            if (preg_match('/^(PURCHASE\s*DETAIL|PRIMARY)$/i', trim($name))) {
                $hasPurchase = true;
            }
            if (preg_match('/^(STOCK\s*AKHIR.*|STOK\s*AKHIR.*|STOK\s*AHIR.*|STOCK\s*GUDANG|DISTRIBUTOR\s*STOCK\s*REPORT|SG)$/i', trim($name))) {
                $hasStock = true;
            }
        }

        return $hasPurchase && $hasStock;
    }

    /**
     * Cek apakah file adalah workbook Klaim/Promosi Tahap 2 Unilever yang bukan sumber P&L sementara.
     *
     * @param  array<int, string>  $sheetNames
     */
    protected function isFmcgTahap2OrPromoSheetSet(array $sheetNames, string $filename): bool
    {
        $upperFile = strtoupper($filename);
        if (str_contains($upperFile, 'TAHAP 2') || str_contains($upperFile, 'PROMOTION') || str_contains($upperFile, 'MONITORING CLAIM') || str_contains($upperFile, 'CLOSSING ACCOUNTING')) {
            return true;
        }
        foreach ($sheetNames as $name) {
            $u = strtoupper(trim($name));
            if (str_contains($u, 'EVOUCHER') || str_contains($u, 'EMERCHANDIS') || str_contains($u, 'PROMOTION REPORT') || str_contains($u, 'UTILIZATION REPORT')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Baca sheet terpilih dari file XLSX besar via XMLReader & hanya resolve sharedStrings yang dipakai
     * sehingga workbook raksasa seperti Weleri (>200 MB sharedStrings.xml) tetap ringan di RAM.
     *
     * @param  callable(string): bool  $sheetPredicate
     * @return array<string, array<int, array<int, string>>>
     */
    protected function readXlsxSheetsSelectedViaXml(string $path, callable $sheetPredicate): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbXml === false || $relsXml === false) {
            $zip->close();

            return [];
        }

        $relMap = [];
        $rels = @simplexml_load_string($relsXml);
        if ($rels !== false) {
            foreach ($rels->Relationship as $rel) {
                $relMap[(string) $rel['Id']] = ltrim((string) $rel['Target'], '/');
            }
        }

        $targets = [];
        $wb = @simplexml_load_string($wbXml);
        if ($wb !== false && isset($wb->sheets->sheet)) {
            $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            foreach ($wb->sheets->sheet as $sheetNode) {
                $sheetName = (string) $sheetNode['name'];
                if (! $sheetPredicate($sheetName)) {
                    continue;
                }
                $rId = (string) $sheetNode->attributes($rNs)['id'];
                $target = $relMap[$rId] ?? '';
                if ($target !== '' && ! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.$target;
                }
                if ($target !== '') {
                    $targets[$sheetName] = $target;
                }
            }
        }

        if (empty($targets)) {
            $zip->close();

            return [];
        }

        $usedIds = [];
        $rawSheets = [];
        $colCache = [];

        foreach ($targets as $sheetName => $entry) {
            $stream = $zip->getStream($entry);
            if ($stream === false) {
                continue;
            }
            $tmpXml = tempnam(sys_get_temp_dir(), 'xws_');
            $out = fopen($tmpXml, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            $rows = [];
            try {
                $reader = new XMLReader;
                $reader->open($tmpXml);
                $rowIdx = 0;
                $curRow = [];
                $colIdx = 0;
                $cellType = '';
                $inVal = false;
                $buf = '';

                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::ELEMENT) {
                        $ln = $reader->localName;
                        if ($ln === 'row') {
                            $rowIdx = (int) $reader->getAttribute('r');
                            $curRow = [];
                        } elseif ($ln === 'c') {
                            $ref = (string) $reader->getAttribute('r');
                            $cellType = (string) $reader->getAttribute('t');
                            $colIdx = $this->cellRefToColIndex($ref, $colCache);
                            $buf = '';
                        } elseif ($ln === 'v' || ($cellType === 'inlineStr' && $ln === 't')) {
                            $inVal = true;
                            $buf = '';
                        }
                    } elseif (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) && $inVal) {
                        $buf .= $reader->value;
                    } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                        $ln = $reader->localName;
                        if ($ln === 'v' || ($cellType === 'inlineStr' && $ln === 't')) {
                            $inVal = false;
                            if ($cellType === 's') {
                                $sid = (int) $buf;
                                $usedIds[$sid] = true;
                                $curRow[$colIdx] = "__SID:{$sid}";
                            } else {
                                $curRow[$colIdx] = $buf;
                            }
                        } elseif ($ln === 'row' && ! empty($curRow)) {
                            $rows[$rowIdx] = $curRow;
                        }
                    }
                }
                $reader->close();
            } finally {
                @unlink($tmpXml);
            }

            $rawSheets[$sheetName] = $rows;
        }

        $sst = [];
        if (! empty($usedIds)) {
            $stream = $zip->getStream('xl/sharedStrings.xml');
            if ($stream !== false) {
                $tmpSst = tempnam(sys_get_temp_dir(), 'xsst_');
                $out = fopen($tmpSst, 'wb');
                stream_copy_to_stream($stream, $out);
                fclose($out);
                fclose($stream);

                try {
                    $reader = new XMLReader;
                    $reader->open($tmpSst);
                    $sid = -1;
                    $inSi = false;
                    $inT = false;
                    $buf = '';

                    while ($reader->read()) {
                        if ($reader->nodeType === XMLReader::ELEMENT) {
                            if ($reader->localName === 'si') {
                                $sid++;
                                $inSi = true;
                                $buf = '';
                            } elseif ($inSi && $reader->localName === 't' && isset($usedIds[$sid])) {
                                $inT = true;
                            }
                        } elseif (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) && $inSi && $inT) {
                            $buf .= $reader->value;
                        } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                            if ($reader->localName === 't') {
                                $inT = false;
                            } elseif ($reader->localName === 'si' && $inSi) {
                                $inSi = false;
                                if (isset($usedIds[$sid])) {
                                    $sst[$sid] = $buf;
                                }
                            }
                        }
                    }
                    $reader->close();
                } finally {
                    @unlink($tmpSst);
                }
            }
        }

        $zip->close();

        foreach ($rawSheets as $sheetName => $rows) {
            foreach ($rows as $rn => $row) {
                foreach ($row as $ci => $val) {
                    if (is_string($val) && str_starts_with($val, '__SID:')) {
                        $sid = (int) substr($val, 6);
                        $rawSheets[$sheetName][$rn][$ci] = $sst[$sid] ?? '';
                    }
                }
            }
        }

        return $rawSheets;
    }

    /**
     * Parsing file Accounting Data Request Tahap 1 Unilever per depo:
     * mengambil Pembelian DPP + PPN Masukan (PURCHASE DETAIL/PRIMARY), Retur ULI, & Stok Akhir (Nilai.RP.Beli).
     *
     * @param  array<string, bool>  $periodsFound
     * @param  array<int, string>  $filesSummary
     * @param  array<string, mixed>  $tahap1Meta
     */
    protected function parseFmcgTahap1Workbook(
        string $path,
        string $name,
        string $targetPeriod,
        array &$periodsFound,
        array &$filesSummary,
        array &$tahap1Meta
    ): void {
        $sheets = $this->readXlsxSheetsSelectedViaXml($path, function (string $sheetName): bool {
            $t = trim($sheetName);

            return (bool) (
                preg_match('/^(PURCHASE\s*DETAIL|PRIMARY)$/i', $t)
                || preg_match('/^RETUR\s*(KE|TO)?\s*ULI$/i', $t)
                || preg_match('/^(STOCK\s*AKHIR.*|STOK\s*AKHIR.*|STOK\s*AHIR.*|STOCK\s*GUDANG|DISTRIBUTOR\s*STOCK\s*REPORT|SG)$/i', $t)
            );
        });

        $entityCode = $this->resolveFmcgCostEntityCode(strtoupper($name)) ?? 'MJP';
        $tahap1Meta['depos'][$entityCode] = true;
        $periodsFound[$targetPeriod] = true;

        $depoPurchaseDpp = 0.0;
        $depoPurchasePpnRow = 0.0;
        $depoReturDpp = 0.0;
        $depoStockDpp = 0.0;
        $depoStockTotalRow = 0.0;

        foreach ($sheets as $sheetName => $rows) {
            $t = trim($sheetName);

            if (preg_match('/^(PURCHASE\s*DETAIL|PRIMARY)$/i', $t)) {
                $header = $rows[1] ?? [];
                $amtCol = 19;
                $labelCol = 2;
                foreach ($header as $ci => $colName) {
                    $u = strtoupper(trim((string) $colName));
                    if (str_contains($u, 'JUMLAH') && str_contains($u, 'RUPIAH')) {
                        $amtCol = (int) $ci;
                    } elseif (str_contains($u, 'NO') && str_contains($u, 'FAKTUR PAJAK')) {
                        $labelCol = (int) $ci;
                    }
                }

                foreach ($rows as $rn => $row) {
                    if ($rn <= 1) {
                        continue;
                    }
                    $matchedSummaryLabel = null;
                    foreach (array_unique([$labelCol, 0, 1, 2]) as $checkCol) {
                        $candidate = strtolower(trim((string) ($row[$checkCol] ?? '')));
                        if (in_array($candidate, ['total qty', 'sub total', 'subtotal', 'ppn', 'ppnbm', 'total'], true)) {
                            $matchedSummaryLabel = $candidate;

                            break;
                        }
                    }
                    $val = $this->cleanNumeric($row[$amtCol] ?? 0);
                    if ($matchedSummaryLabel !== null) {
                        if ($matchedSummaryLabel === 'ppn') {
                            $depoPurchasePpnRow = $val;
                        }

                        continue;
                    }
                    if (abs($val) >= 0.01) {
                        $depoPurchaseDpp += $val;
                    }
                }
            } elseif (preg_match('/^RETUR\s*(KE|TO)?\s*ULI$/i', $t)) {
                $hdrRowNum = 1;
                $totalCol = 30;
                $labelCol = 29;
                foreach ($rows as $rn => $row) {
                    if ($rn > 5) {
                        break;
                    }
                    foreach ($row as $ci => $colName) {
                        $u = strtoupper(trim((string) $colName));
                        if (str_contains($u, 'TOTAL RUPIAH') || ($ci >= 25 && $u === 'TOTAL')) {
                            $hdrRowNum = (int) $rn;
                            $totalCol = (int) $ci;
                            $labelCol = max(0, $totalCol - 1);

                            break 2;
                        }
                    }
                }

                foreach ($rows as $rn => $row) {
                    if ($rn <= $hdrRowNum) {
                        continue;
                    }
                    $labelLeft = strtolower(trim((string) ($row[2] ?? ($row[0] ?? ''))));
                    if (str_starts_with($labelLeft, 'print datetime') || str_starts_with($labelLeft, 'dari tanggal')) {
                        continue;
                    }
                    $label = strtolower(trim((string) ($row[$labelCol] ?? '')));
                    if (in_array($label, ['total', 'sub total', 'subtotal', 'ppn', 'ppnbm', 'supplier', 'harga.beli'], true)) {
                        continue;
                    }
                    $val = $this->cleanNumeric($row[$totalCol] ?? 0);
                    if ($val > 0.01) {
                        $depoReturDpp += $val;
                    }
                }
            } elseif (preg_match('/^(STOCK\s*AKHIR.*|STOK\s*AKHIR.*|STOK\s*AHIR.*|STOCK\s*GUDANG|DISTRIBUTOR\s*STOCK\s*REPORT|SG)$/i', $t)) {
                $hdrRowNum = 2;
                $pcodeCol = 0;
                $beliCol = 10;
                $sumLabelCol = 7;

                foreach ($rows as $rn => $row) {
                    if ($rn > 6) {
                        break;
                    }
                    foreach ($row as $ci => $colName) {
                        $u = strtoupper(trim((string) $colName));
                        if ($u === 'PCODE') {
                            $pcodeCol = (int) $ci;
                            $hdrRowNum = (int) $rn;
                        } elseif (str_contains($u, 'NILAI.RP.BELI') || str_contains($u, 'NILAI RP BELI')) {
                            $beliCol = (int) $ci;
                            $hdrRowNum = (int) $rn;
                        } elseif (str_starts_with($u, 'RPP')) {
                            $sumLabelCol = (int) $ci;
                        }
                    }
                }

                foreach ($rows as $rn => $row) {
                    if ($rn <= $hdrRowNum) {
                        continue;
                    }
                    $summaryLbl = strtolower(trim((string) ($row[$sumLabelCol] ?? ($row[$beliCol - 3] ?? ''))));
                    if (in_array($summaryLbl, ['sub total', 'subtotal', 'ppn', 'ppnbm', 'total'], true)) {
                        if ($summaryLbl === 'total') {
                            $depoStockTotalRow = $this->cleanNumeric($row[$beliCol] ?? 0);
                        }

                        continue;
                    }
                    $pcode = trim((string) ($row[$pcodeCol] ?? ''));
                    if ($pcode === '' || strcasecmp($pcode, 'Karton') === 0 || strcasecmp($pcode, 'PCODE') === 0) {
                        continue;
                    }
                    $val = $this->cleanNumeric($row[$beliCol] ?? 0);
                    if (abs($val) >= 0.01) {
                        $depoStockDpp += $val;
                    }
                }
            }
        }

        $depoPurchasePpn = ($depoPurchasePpnRow > 0.0 && abs($depoPurchasePpnRow - ($depoPurchaseDpp * 0.11)) <= max(5000.0, $depoPurchaseDpp * 0.002))
            ? round($depoPurchasePpnRow, 2)
            : round($depoPurchaseDpp * 0.11, 2);
        $depoReturPpn = round($depoReturDpp * 0.11, 2);
        $depoStockInclPpn = ($depoStockTotalRow > 0.0 && abs($depoStockTotalRow - ($depoStockDpp * 1.11)) <= max(5000.0, $depoStockDpp * 0.002))
            ? round($depoStockTotalRow, 2)
            : round($depoStockDpp * 1.11, 2);

        $tahap1Meta['purchase_dpp'] += $depoPurchaseDpp;
        $tahap1Meta['purchase_ppn'] += $depoPurchasePpn;
        $tahap1Meta['retur_dpp'] += $depoReturDpp;
        $tahap1Meta['retur_ppn'] += $depoReturPpn;
        $tahap1Meta['stock_dpp'] += $depoStockDpp;
        $tahap1Meta['stock_incl_ppn'] += $depoStockInclPpn;

        $filesSummary[] = "{$name} [Tahap 1 — {$entityCode}]: Beli DPP Rp ".number_format($depoPurchaseDpp, 0, ',', '.').', Retur ULI Rp '.number_format($depoReturDpp, 0, ',', '.').', Stok Akhir Rp '.number_format($depoStockInclPpn, 0, ',', '.').'.';
    }

    /**
     * Susun Neraca Sementara Unilever (MJP) berbasis carry-forward + Kas Kecil + Bank Book + Mutasi Hutang/Pajak/Aset & Laba Berjalan.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array{
     *   has_extract: bool,
     *   has_bank_book: bool,
     *   has_kas_kecil: bool,
     *   has_biaya_detail: bool,
     *   has_tahap1?: bool,
     *   depreciation_total: float,
     *   kas_kecil_closing: float,
     *   extract_bruto: array{net_sales: float, tax: float},
     *   bank: array<string, float|int>,
     *   tahap1?: array<string, mixed>
     * }  $meta
     * @param  array<int, string>  $warnings
     */
    protected function appendFmcgTempBalanceSheet(array &$aggregated, string $targetPeriod, array $meta, array &$warnings): void
    {
        $cf = $this->loadCarryForwardBalanceSheetRows('fmcg', $targetPeriod, 'Neraca Sementara Unilever (carry-forward + Kas Kecil, Bank Book, & Biaya MJP)');
        if (! $cf['used_carry_forward']) {
            return;
        }

        $bsRows = $cf['rows'];
        $pnlSummary = $this->calculateSummary(array_values(array_filter(
            $aggregated,
            fn (array $r): bool => $r['period'] === $targetPeriod && ($r['report_type'] ?? 'pnl') === 'pnl'
        )));
        $netProfit = (float) ($pnlSummary['net_profit'] ?? 0.0);
        $bank = $meta['bank'];

        if ($meta['has_kas_kecil']) {
            $this->mutateTempBsRow($bsRows, 'asset', 'A.1', 'Kas Kecil di Depo', (float) $meta['kas_kecil_closing'], false, 'Saldo akhir Kas Kecil 7 depo');
        }

        if (! empty($meta['has_tahap1']) && ! empty($meta['tahap1'])) {
            $t1 = $meta['tahap1'];
            $stockIncl = (float) ($t1['stock_incl_ppn'] ?? 0.0);
            if ($stockIncl > 0.01) {
                $this->mutateTempBsRow($bsRows, 'asset', 'C.1', 'Persediaan Barang Baik', $stockIncl, false, 'Stock Akhir Tahap 1 per 8 depo (Nilai Beli + PPN)');
            }

            $netPurchGross = ((float) ($t1['purchase_dpp'] ?? 0.0) + (float) ($t1['purchase_ppn'] ?? 0.0))
                - ((float) ($t1['retur_dpp'] ?? 0.0) + (float) ($t1['retur_ppn'] ?? 0.0));
            if (abs($netPurchGross) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'E', 'Hutang Dagang', $netPurchGross, true, 'Penambahan Pembelian DO dikurangi Retur ULI Tahap 1 (incl. PPN)');
            }

            $netInputVat = (float) ($t1['purchase_ppn'] ?? 0.0) - (float) ($t1['retur_ppn'] ?? 0.0);
            if (abs($netInputVat) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'F', 'Hutang Pajak', -$netInputVat, true, 'PPN Masukan Pembelian dikurangi Retur ULI Tahap 1');
            }
        }

        if ($meta['has_bank_book']) {
            $this->mutateTempBsRow($bsRows, 'asset', 'A.3', 'Kas Di Bank', (float) ($bank['ending_bank_total'] ?? 0.0), false, 'Saldo akhir 10 rekening Bank Book MJP');

            if ($meta['has_extract']) {
                $extractNetSales = (float) ($meta['extract_bruto']['net_sales'] ?? 0.0);
                $extractTax = (float) ($meta['extract_bruto']['tax'] ?? 0.0);
                $salesCashBook = (float) ($bank['sales_cash_book'] ?? 0.0);
                $arDelta = round(($extractNetSales + $extractTax) - $salesCashBook, 2);
                $this->mutateTempBsRow($bsRows, 'asset', 'B.1', 'Piutang Dagang Outlet', $arDelta, true, 'Penjualan bruto Extract dikurangi setoran Sales Cash Book');
            }

            if (abs((float) ($bank['piutang_klaim_received'] ?? 0.0)) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'asset', 'B.4', 'Piutang Klaim', -(float) $bank['piutang_klaim_received'], true, 'Penerimaan klaim pada Bank Book');
            }

            $prepaidDelta = (float) ($bank['prepaid_tax_pph25'] ?? 0.0) + (float) ($bank['bg_prepaid_paid'] ?? 0.0);
            if (abs($prepaidDelta) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'asset', 'D', 'Harta Lancar Lainnya', $prepaidDelta, true, 'PPh 25 dibayar dimuka & biaya/provisi Bank Garansi (Bank Book)', true);
            }

            if (abs((float) ($bank['ap_uli_paid'] ?? 0.0)) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'E', 'Hutang Dagang', -(float) $bank['ap_uli_paid'], true, 'Pembayaran hutang dagang Unilever (Bank Book)');
            }

            $taxLiabilityDelta = ($meta['has_extract'] ? (float) ($meta['extract_bruto']['tax'] ?? 0.0) : 0.0) - (float) ($bank['tax_liability_paid'] ?? 0.0);
            if (abs($taxLiabilityDelta) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'F', 'Hutang Pajak', $taxLiabilityDelta, true, 'PPN Keluaran Extract dikurangi pembayaran pajak MJP (Bank Book)');
            }

            $gLiabilityDelta = (float) ($bank['owner_loan_delta'] ?? 0.0)
                - (float) ($bank['accrued_expense_paid'] ?? 0.0)
                - (float) ($bank['mjs_debt_paid'] ?? 0.0)
                - (float) ($bank['cicilan_mjs_net'] ?? 0.0);
            if (abs($gLiabilityDelta) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'G', 'Hutang Lanccar Lainnya', $gLiabilityDelta, true, 'Mutasi pinjaman owner/Danamon, gaji Okt, & hutang MJS (Bank Book)');
            }

            if (abs((float) ($bank['prive_paid'] ?? 0.0)) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'equity', '', 'Less: Prive', -(float) $bank['prive_paid'], true, 'Pengambilan Prive pada Bank Book');
            }
        } elseif ($meta['has_extract']) {
            $extractTax = (float) ($meta['extract_bruto']['tax'] ?? 0.0);
            if (abs($extractTax) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'liability', 'F', 'Hutang Pajak', $extractTax, true, 'PPN Keluaran UID/Data Extract');
            }
        }

        $fixedAssetDelta = (float) ($bank['advance_fa_paid'] ?? 0.0) - (float) ($meta['depreciation_total'] ?? 0.0);
        if (abs($fixedAssetDelta) >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'asset', 'D', 'Harta Tetap & Penyusutannya', $fixedAssetDelta, true, 'Advance aset tetap (Bank Book) dikurangi penyusutan bulanan Biaya MJP', true);
        }

        if (abs($netProfit) >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'equity', '', 'Current year income (nett)', $netProfit, true, 'Tambahan Laba (Rugi) Sementara P&L Unilever');
        }

        foreach ($bsRows as $bsRow) {
            $this->addAggregated(
                $aggregated,
                'fmcg',
                'MJP',
                $targetPeriod,
                'balance_sheet',
                $bsRow['category'],
                $bsRow['account_code'],
                $bsRow['account_name'],
                (float) $bsRow['amount'],
                $bsRow['notes']
            );
        }

        if (! empty($meta['has_tahap1'])) {
            $warnings[] = 'Neraca Sementara Unilever (MJP) sudah memasukkan Persediaan Akhir (C.1), Pembelian DO + Hutang Dagang (E), PPN Masukan (F), HPP/COGS, Kas Kecil (A.1), Bank Book (A.3), & Laba Berjalan. Selisih Aktiva vs Pasiva yang masih muncul berasal dari beda waktu akrual biaya depo vs kas keluar Bank Book, Cash in Transit, Kas Besar Depo (A.2), & Klaim ISR Tahap 2 yang baru final saat Closing.';
        } else {
            $warnings[] = 'Neraca Sementara Unilever (MJP) disusun dari saldo akhir bulan lalu + Kas Kecil Depo (A.1), Bank Book (A.3), Pelunasan ULI/Pajak/MJS/Danamon, Depresiasi & Laba Berjalan. Karena Pembelian DO, Stock Opname (Persediaan C.1), & HPP (COGS) belum masuk sebelum Closing Accurate, posisi Aktiva vs Pasiva masih menunjukkan selisih sementara.';
        }
    }

    /**
     * Pratinjau data master mentahan ABC / Heinz (Sales Invoice DPP & Return Outlet per depo).
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewAbcMasterFiles(array $files, string $targetPeriod, bool $includeCcodInOutput = false): array
    {
        $targetYm = substr($targetPeriod, 0, 7);
        $entityTotals = [];
        $hppTotals = [];
        $hppFilenames = [];
        $exportedPnl = null;
        $ccodExportedPnl = null;
        $hasCcodHppOrRawBranch = false;
        $seenHashes = [];
        $processedFiles = 0;
        $bsMeta = [
            'has_bank' => false,
            'has_purchase' => false,
            'has_claims' => false,
            'bank_accounts' => [],
            'bank_oct_end' => 0.0,
            'bank_nov_end' => 0.0,
            'bank_delta' => 0.0,
            'bank_sales_in' => 0.0,
            'bank_claim_abc_in' => 0.0,
            'bank_claim_ccod_in' => 0.0,
            'bank_other_in' => 0.0,
            'bank_principal_paid' => 0.0,
            'bank_tax_paid' => 0.0,
            'bank_opex_ho_paid' => 0.0,
            'bank_other_out' => 0.0,
            'claim_ccod_rekap_paid' => 0.0,
            'abc_purch_dpp' => 0.0,
            'abc_purch_ppn' => 0.0,
            'ccod_purch_dpp' => 0.0,
            'ccod_purch_ppn' => 0.0,
            'ccod_purch_tot' => 0.0,
            'seen_purch_keys' => [],
            'ccod_pnl_from_file' => null,
            'bs_files_summary' => [],
        ];

        $this->collectRawStreamsFromInputs($files, function (string $virtualPath, string $localPath, string $ext) use (
            $targetPeriod,
            $targetYm,
            &$entityTotals,
            &$hppTotals,
            &$hppFilenames,
            &$exportedPnl,
            &$ccodExportedPnl,
            &$hasCcodHppOrRawBranch,
            &$seenHashes,
            &$processedFiles,
            &$bsMeta
        ): void {
            if (in_array($ext, ['xlsx', 'xls', 'xlsm'], true)) {
                if ($this->tryConsumeMjsmBankSpreadsheet($localPath, $virtualPath, $targetYm, $bsMeta)) {
                    $processedFiles++;

                    return;
                }

                if ($this->tryConsumeMjsmClaimSpreadsheet($localPath, $virtualPath, $targetYm, $bsMeta)) {
                    $processedFiles++;

                    return;
                }

                if ($bsMeta['ccod_pnl_from_file'] === null && str_contains(strtoupper($virtualPath), 'CCOD')) {
                    $parsedCcodPnl = $this->tryParseCcodExportedPnlSpreadsheet($localPath, $virtualPath, $targetPeriod);
                    if ($parsedCcodPnl !== null) {
                        $ccodExportedPnl = $parsedCcodPnl;
                        $bsMeta['ccod_pnl_from_file'] = $parsedCcodPnl['records'];
                        $bsMeta['bs_files_summary'][] = basename($virtualPath).': P&L CCOD ikut dihitung ke Laba Berjalan & Piutang Neraca CCOD x ABC.';
                        $processedFiles++;

                        return;
                    }
                }

                if ($this->tryConsumeMjsmPurchaseSpreadsheet($localPath, $virtualPath, $targetYm, $bsMeta)) {
                    $processedFiles++;

                    return;
                }

                if (str_contains(strtoupper($virtualPath), 'CCOD')) {
                    $upperBase = strtoupper(basename($virtualPath));
                    if (str_contains($upperBase, 'HPP') || str_contains($upperBase, 'SALES')) {
                        $hasCcodHppOrRawBranch = true;
                    }

                    return;
                }

                if ($exportedPnl === null) {
                    $parsedPnl = $this->tryParseAbcExportedPnlSpreadsheet($localPath, $virtualPath, $targetPeriod);
                    if ($parsedPnl !== null) {
                        $exportedPnl = $parsedPnl;
                        $processedFiles++;

                        return;
                    }
                }

                if ($this->consumeMjsmHppStream($localPath, $virtualPath, 'abc', $seenHashes, $hppTotals, $hppFilenames)) {
                    $processedFiles++;
                }

                return;
            }

            if ($ext !== 'csv') {
                return;
            }

            $hash = hash_file('sha256', $localPath);
            if ($hash !== false) {
                if (isset($seenHashes[$hash])) {
                    return;
                }
                $seenHashes[$hash] = true;
            }

            if ($this->tryConsumeMjsmPurchaseCsv($localPath, $virtualPath, $targetYm, $bsMeta)) {
                $processedFiles++;

                return;
            }

            if (str_contains(strtoupper($virtualPath), 'CCOD')) {
                return;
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

        $aggregated = [];
        $filesSummary = [];
        $info = [];
        $warnings = [];

        if ($exportedPnl !== null) {
            foreach ($exportedPnl['records'] as $rec) {
                $k = implode('|', [
                    $rec['business_unit_code'],
                    $rec['entity_code'],
                    $rec['period'],
                    $rec['report_type'],
                    $rec['category'],
                    $rec['account_code'],
                    $rec['account_name'],
                ]);
                $aggregated[$k] = $rec;
            }
            $filesSummary = $exportedPnl['files_summary'];
            $info = $exportedPnl['info'];
            $warnings = $exportedPnl['warnings'];
        } else {
            ksort($entityTotals);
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

            $info = [
                "Otomatis tersaring ke periode {$targetYm}, mengecualikan nota berstatus Cancelled/Void, dan menggabungkan channel GT/MT/F per depo resmi ABC.",
            ];
            $this->appendMjsmHppToPreview($aggregated, $filesSummary, $info, $warnings, 'abc', $targetPeriod, $targetYm, array_keys($entityTotals), $hppTotals, $hppFilenames);
        }

        if ($includeCcodInOutput && $ccodExportedPnl !== null) {
            foreach ($ccodExportedPnl['records'] as $rec) {
                $k = implode('|', [
                    $rec['business_unit_code'],
                    $rec['entity_code'],
                    $rec['period'],
                    $rec['report_type'],
                    $rec['category'],
                    $rec['account_code'],
                    $rec['account_name'],
                ]);
                $aggregated[$k] = $rec;
            }
            $filesSummary = array_merge($filesSummary, $ccodExportedPnl['files_summary']);
            $info = array_merge($info, $ccodExportedPnl['info']);
            $warnings = array_merge($warnings, $ccodExportedPnl['warnings']);
        } elseif ($includeCcodInOutput && $hasCcodHppOrRawBranch && $ccodExportedPnl === null) {
            try {
                $rawCcod = $this->previewCcodMasterFiles($files, $targetPeriod);
                foreach ($rawCcod['records'] as $rec) {
                    $k = implode('|', [
                        $rec['business_unit_code'],
                        $rec['entity_code'],
                        $rec['period'],
                        $rec['report_type'],
                        $rec['category'],
                        $rec['account_code'],
                        $rec['account_name'],
                    ]);
                    $aggregated[$k] = $rec;
                }
                $bsMeta['ccod_pnl_from_file'] = $rawCcod['records'];
                $filesSummary = array_merge($filesSummary, $rawCcod['files_summary']);
                $info = array_merge($info, $rawCcod['info']);
                $warnings = array_merge($warnings, $rawCcod['warnings']);
            } catch (\Throwable) {
                // Abaikan jika berkas CCOD pada bundle tidak membentuk P&L
            }
        }

        if ($bsMeta['has_bank']) {
            $this->appendMjsmTempBalanceSheet($aggregated, $targetPeriod, $bsMeta, $filesSummary, $info, $warnings);
        }

        if (empty($aggregated) && $includeCcodInOutput) {
            try {
                return $this->previewCcodMasterFiles($files, $targetPeriod);
            } catch (\Throwable) {
                // Lanjut ke fallback universal
            }
        }

        if (empty($aggregated)) {
            $fallback = $this->fallbackUniversalPreviewIfMatched($files, 'abc', 'abc');
            if ($fallback !== null) {
                return $fallback;
            }

            throw new \InvalidArgumentException("Tidak ditemukan transaksi ABC, CCOD, Bank, maupun PL Export MJSM pada periode {$targetYm} dari {$processedFiles} berkas yang diperiksa.");
        }

        $hasAbcOrBs = false;
        foreach ($aggregated as $row) {
            if (($row['business_unit_code'] ?? '') === 'abc') {
                $hasAbcOrBs = true;
                break;
            }
        }

        $filesSummary = array_values(array_unique($filesSummary));
        $info = array_values(array_unique($info));
        $warnings = array_values(array_unique($warnings));

        return [
            'mode' => $includeCcodInOutput ? 'mjsm' : 'abc',
            'business_unit_code' => $hasAbcOrBs ? 'abc' : 'ccod',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Parse tanggal format campuran CSV/Excel MJSM (YYYY-MM-DD, DD-MM-YYYY, DD-MMM-YY, atau serial Excel) ke YYYY-MM.
     */
    protected function parseMjsmYearMonth(mixed $raw): string
    {
        if (is_numeric($raw) && (float) $raw > 40000 && (float) $raw < 60000) {
            return Date::excelToDateTimeObject((float) $raw)->format('Y-m');
        }

        $s = trim((string) $raw);
        if ($s === '') {
            return '';
        }

        if (preg_match('/^(20\d{2})[-\/](\d{1,2})/', $s, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](20\d{2})/', $s, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[3], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})[-\/]([A-Za-z]{3})[-\/](\d{2,4})/', $s, $m) === 1) {
            $monthMap = [
                'jan' => '01', 'feb' => '02', 'mar' => '03', 'apr' => '04', 'may' => '05', 'mei' => '05',
                'jun' => '06', 'jul' => '07', 'aug' => '08', 'agu' => '08', 'ags' => '08', 'sep' => '09',
                'oct' => '10', 'okt' => '10', 'nov' => '11', 'dec' => '12', 'des' => '12',
            ];
            $mo = $monthMap[strtolower($m[2])] ?? '';
            $yr = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];
            if ($mo !== '') {
                return "{$yr}-{$mo}";
            }
        }

        return '';
    }

    /**
     * Baca workbook Rekening Bank MJSM (ALL BANK MJSM ABC, BANK BCA 7788 COCA COLA, SINARMAS 2203) dengan deduplikasi per rekening.
     *
     * @param  array<string, mixed>  $bsMeta
     */
    protected function tryConsumeMjsmBankSpreadsheet(string $localPath, string $virtualPath, string $targetYm, array &$bsMeta): bool
    {
        $upper = strtoupper(basename($virtualPath));
        if (! str_contains($upper, 'BANK') && ! str_contains($upper, 'SINARMAS') && ! str_contains($upper, 'SIMAS') && ! str_contains($upper, 'MANDIRI') && ! str_contains($upper, 'BCA')) {
            return false;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            if (method_exists($reader, 'setReadDataOnly')) {
                $reader->setReadDataOnly(true);
            }
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return false;
        }

        $consumedAny = false;

        try {
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $highestRow = $sheet->getHighestDataRow();
                if ($highestRow < 3) {
                    continue;
                }

                $debCol = 'D';
                $kreCol = 'E';
                $balCol = 'F';
                $catCol = 'G';
                $descCol = 'B';
                $headerRow = null;

                for ($r = 1; $r <= min($highestRow, 12); $r++) {
                    $hasBalHdr = false;
                    $hasDebKreHdr = false;
                    foreach (range('A', 'H') as $c) {
                        $val = strtoupper(trim((string) ($sheet->getCell("{$c}{$r}")->getValue() ?? '')));
                        if ($val === '' || str_starts_with($val, '=')) {
                            continue;
                        }
                        if ($val === 'SALDO' || $val === 'BALANCE') {
                            $balCol = $c;
                            $hasBalHdr = true;
                        } elseif ($val === 'DEBIT' || $val === 'DEBET' || str_starts_with($val, 'DEBET') || $val === 'DR.' || $val === 'DR') {
                            $debCol = $c;
                            $hasDebKreHdr = true;
                        } elseif ($val === 'KREDIT' || $val === 'CREDIT' || str_starts_with($val, 'KREDIT') || $val === 'CR.' || $val === 'CR') {
                            $kreCol = $c;
                            $hasDebKreHdr = true;
                        } elseif ($val === 'DESCRIPTION' || $val === 'KETERANGAN' || $val === 'RINCIAN TRANSAKSI' || $val === 'TRANSACTION DESCRIPTION') {
                            $descCol = $c;
                        }
                    }
                    if ($hasBalHdr && $hasDebKreHdr) {
                        $headerRow = $r;
                        break;
                    }
                }

                if ($headerRow === null) {
                    continue;
                }

                $sheetTitleUpper = strtoupper(trim($sheet->getTitle()));
                if (str_contains($sheetTitleUpper, 'SINARMAS') || str_contains($sheetTitleUpper, 'SIMAS')) {
                    $catCol = 'E';
                }

                $acctNo = preg_replace('/\D+/', '', $sheetTitleUpper) ?: '';
                if (strlen($acctNo) < 6) {
                    $acctNo = '';
                    for ($r = 1; $r < $headerRow; $r++) {
                        $bVal = trim((string) ($sheet->getCell("B{$r}")->getValue() ?? ''));
                        if ($bVal !== '' && ! str_starts_with($bVal, '=') && preg_match('/(\d[\d\-\s]{5,}\d)/', $bVal, $m) === 1) {
                            $acctNo = preg_replace('/\D+/', '', $m[1]);
                            break;
                        }
                    }
                }

                $acctKey = $acctNo !== '' ? $acctNo : $sheetTitleUpper;
                if (isset($bsMeta['bank_accounts'][$acctKey])) {
                    $consumedAny = true;

                    continue;
                }

                // Deteksi arah saldo: pada Mandiri REK KORAN (+Debet -Kredit), sedang BCA/Maybank/Sinarmas (-Debet +Kredit)
                $prevCalBal = null;
                $debIsInflow = false;
                for ($r = $headerRow + 1; $r <= min($highestRow, $headerRow + 80); $r++) {
                    $rawBal = $sheet->getCell("{$balCol}{$r}")->getCalculatedValue();
                    if (! is_numeric($rawBal)) {
                        continue;
                    }
                    $balVal = (float) $rawBal;
                    $v1 = (float) ($sheet->getCell("{$debCol}{$r}")->getValue() ?? 0);
                    $v2 = (float) ($sheet->getCell("{$kreCol}{$r}")->getValue() ?? 0);
                    if ($prevCalBal !== null && ($v1 > 0 || $v2 > 0) && abs($v1 - $v2) > 0.01) {
                        $errBank = abs(($prevCalBal - $v1 + $v2) - $balVal);
                        $errMandiri = abs(($prevCalBal + $v1 - $v2) - $balVal);
                        if ($errMandiri < 5 && $errMandiri < $errBank) {
                            $debIsInflow = true;
                            break;
                        }
                        if ($errBank < 5 && $errBank < $errMandiri) {
                            $debIsInflow = false;
                            break;
                        }
                    }
                    $prevCalBal = $balVal;
                }

                $prePeriodRow = null;
                $targetEndRow = null;
                for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
                    $ym = $this->parseMjsmYearMonth($sheet->getCell("A{$r}")->getValue());
                    if ($ym === '') {
                        continue;
                    }
                    if ($ym < $targetYm) {
                        $prePeriodRow = $r;
                    }
                    if ($ym <= $targetYm) {
                        $targetEndRow = $r;
                    }
                    if ($ym !== $targetYm) {
                        continue;
                    }

                    $v1 = $this->cleanNumeric($sheet->getCell("{$debCol}{$r}")->getValue() ?? 0);
                    $v2 = $this->cleanNumeric($sheet->getCell("{$kreCol}{$r}")->getValue() ?? 0);
                    $inAmt = $debIsInflow ? $v1 : $v2;
                    $outAmt = $debIsInflow ? $v2 : $v1;

                    $desc = strtoupper((string) ($sheet->getCell("{$descCol}{$r}")->getValue() ?? ''));
                    $cat = strtoupper((string) ($sheet->getCell("{$catCol}{$r}")->getValue() ?? ''));
                    $combo = $cat.' '.$desc;

                    if ($outAmt > 0.01) {
                        if (preg_match('/PEMINDAHAN|PINDAH|OVERBOOK|DROPPING/i', $combo) === 1
                            && preg_match('/PRINCIPLE|PRINCIPAL|HEINZ|CCOD|PAJAK/i', $combo) !== 1) {
                            // Transfer antarbank internal
                        } elseif (preg_match('/PRINCIPLE|PRINCIPAL|HEINZ|HAI\b|CCOD|COCA[\s\-]*COLA|EUROPASIA|BAYAR UTANG/i', $combo) === 1
                            && preg_match('/ADMIN\/RTGS|BIAYA ADMIN/i', $combo) !== 1) {
                            $bsMeta['bank_principal_paid'] += $outAmt;
                        } elseif (preg_match('/PAJAK|PPN|PPH|BILLING|MPN/i', $combo) === 1) {
                            $bsMeta['bank_tax_paid'] += $outAmt;
                        } elseif (preg_match('/GAJI|SEWA|ADMIN|KLIRING|BUNGA|HO\b|TARIK TUNAI|WITHDRAW|RTGS|TAGIHAN HO/i', $combo) === 1) {
                            $bsMeta['bank_opex_ho_paid'] += $outAmt;
                        } else {
                            $bsMeta['bank_other_out'] += $outAmt;
                        }
                    }

                    if ($inAmt > 0.01) {
                        if (preg_match('/PEMINDAHAN|PINDAH|DROPPING|PENCAIRAN|TOPUP/i', $combo) === 1) {
                            // Transfer antarbank internal
                        } elseif (preg_match('/KLAIM|CLAIM/i', $combo) === 1) {
                            if (str_contains($combo, 'COCA') || str_contains($combo, 'CCOD')) {
                                $bsMeta['bank_claim_ccod_in'] += $inAmt;
                            } else {
                                $bsMeta['bank_claim_abc_in'] += $inAmt;
                            }
                        } elseif (preg_match('/LAP\.?KAS|SB\.?LAP|SETORAN|TAGIHAN|CASH DEPOSIT|INCOMING|BI-FAST|TRSF|SWITCHING|TRANSFER|INWARD|SURYA|SMG|TGL|PWD/i', $combo) === 1) {
                            $bsMeta['bank_sales_in'] += $inAmt;
                        } else {
                            $bsMeta['bank_other_in'] += $inAmt;
                        }
                    }
                }

                $preBal = $prePeriodRow !== null ? $this->cleanNumeric($sheet->getCell("{$balCol}{$prePeriodRow}")->getCalculatedValue() ?? 0) : 0.0;
                $endBal = $targetEndRow !== null ? $this->cleanNumeric($sheet->getCell("{$balCol}{$targetEndRow}")->getCalculatedValue() ?? 0) : $preBal;

                $bsMeta['bank_accounts'][$acctKey] = ['name' => $sheet->getTitle(), 'pre' => $preBal, 'end' => $endBal];
                $bsMeta['bank_oct_end'] += $preBal;
                $bsMeta['bank_nov_end'] += $endBal;
                $bsMeta['bank_delta'] = $bsMeta['bank_nov_end'] - $bsMeta['bank_oct_end'];
                $bsMeta['has_bank'] = true;
                $consumedAny = true;
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        if ($consumedAny) {
            $cnt = count($bsMeta['bank_accounts']);
            $bsMeta['bs_files_summary'][] = basename($virtualPath).": Mutasi bank ({$cnt} rekening unik, delta bersih Rp ".number_format($bsMeta['bank_delta'], 0, ',', '.').').';
        }

        return $consumedAny;
    }

    /**
     * Baca file REKAP KLAIM COCA COLA.xlsx untuk mencatat pencairan klaim pada periode target.
     *
     * @param  array<string, mixed>  $bsMeta
     */
    protected function tryConsumeMjsmClaimSpreadsheet(string $localPath, string $virtualPath, string $targetYm, array &$bsMeta): bool
    {
        $upper = strtoupper(basename($virtualPath));
        if (! str_contains($upper, 'KLAIM') && ! str_contains($upper, 'CLAIM')) {
            return false;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            if (method_exists($reader, 'setReadDataOnly')) {
                $reader->setReadDataOnly(true);
            }
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return false;
        }

        $matched = false;
        $paidTotal = 0.0;

        try {
            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = $sheet->getHighestDataRow();
            $amtCol = null;
            $payCol = null;
            $hdrRow = null;

            for ($r = 1; $r <= min($highestRow, 10); $r++) {
                foreach (range('A', 'J') as $c) {
                    $v = strtoupper(trim((string) ($sheet->getCell("{$c}{$r}")->getValue() ?? '')));
                    if (str_contains($v, 'NOMINAL KWITANSI') || $v === 'NOMINAL') {
                        $amtCol = $c;
                    } elseif (str_contains($v, 'PAYMENT DATE') || str_contains($v, 'TGL CAIR')) {
                        $payCol = $c;
                    }
                }
                if ($amtCol !== null && $payCol !== null) {
                    $hdrRow = $r;
                    break;
                }
            }

            if ($hdrRow !== null) {
                $matched = true;
                for ($r = $hdrRow + 1; $r <= $highestRow; $r++) {
                    if ($this->parseMjsmYearMonth($sheet->getCell("{$payCol}{$r}")->getValue()) !== $targetYm) {
                        continue;
                    }
                    $paidTotal += abs($this->cleanNumeric($sheet->getCell("{$amtCol}{$r}")->getCalculatedValue() ?? 0));
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        if ($matched) {
            $bsMeta['has_claims'] = true;
            $bsMeta['claim_ccod_rekap_paid'] += $paidTotal;
            $bsMeta['bs_files_summary'][] = basename($virtualPath).': Pencairan klaim CCOD Rp '.number_format($paidTotal, 0, ',', '.')." ({$targetYm}).";
        }

        return $matched;
    }

    /**
     * Baca CSV Pembelian DO ABC (advance_shipping_notices.csv) maupun CCOD (Purchase Invoice No + Total Amount).
     *
     * @param  array<string, mixed>  $bsMeta
     */
    protected function tryConsumeMjsmPurchaseCsv(string $localPath, string $virtualPath, string $targetYm, array &$bsMeta): bool
    {
        $low = strtolower($virtualPath);
        if (str_contains($low, 'notice_item') || str_contains($low, 'tax') || str_contains($low, 'sales') || str_contains($low, 'retur') || str_contains($low, 'reject') || str_contains($low, 'redject')) {
            return false;
        }

        $fp = @fopen($localPath, 'rb');
        if ($fp === false) {
            return false;
        }

        $matched = false;

        try {
            $delimiter = $this->detectCsvDelimiter($fp);
            $rawHdr = fgetcsv($fp, 0, $delimiter, '"', '\\');
            if (! is_array($rawHdr) || empty($rawHdr)) {
                return false;
            }
            $hdrMap = $this->normalizeCsvHeaderMap($rawHdr);

            // 1. ABC ASN CSV (Barang datang dari HAI)
            if (isset($hdrMap['net_value'], $hdrMap['type'], $hdrMap['advance_shipping_notice_number'])) {
                $matched = true;
                while (($row = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
                    if (strtoupper(trim((string) ($row[$hdrMap['type']] ?? ''))) !== 'PRINCIPAL') {
                        continue;
                    }
                    $rd = trim((string) ($row[$hdrMap['receive_date'] ?? -1] ?? ''));
                    $dd = trim((string) ($row[$hdrMap['date'] ?? -1] ?? ''));
                    if ($this->parseMjsmYearMonth($rd !== '' ? $rd : $dd) !== $targetYm) {
                        continue;
                    }
                    $comp = trim((string) ($row[$hdrMap['company_code'] ?? -1] ?? 'ABC'));
                    $asn = trim((string) ($row[$hdrMap['advance_shipping_notice_number']] ?? ''));
                    $grn = trim((string) ($row[$hdrMap['principal_goods_receive_note_number'] ?? -1] ?? ''));
                    $val = $this->cleanNumeric($row[$hdrMap['net_value']] ?? 0);
                    $k = "ABC|{$comp}|{$asn}|{$grn}|".round($val, 2);
                    if (isset($bsMeta['seen_purch_keys'][$k])) {
                        continue;
                    }
                    $bsMeta['seen_purch_keys'][$k] = true;
                    $bsMeta['abc_purch_dpp'] += $val;
                    $bsMeta['abc_purch_ppn'] += round($val * 0.11, 2);
                    $bsMeta['has_purchase'] = true;
                }
            } elseif (($cPi = $hdrMap['purchase invoice no'] ?? ($hdrMap['purchase_invoice_no'] ?? null)) !== null
                && ($cTot = $hdrMap['total amount'] ?? ($hdrMap['total_amount'] ?? null)) !== null) {
                // 2. CCOD Purchase Invoice CSV
                $matched = true;
                $cDt = $hdrMap['grn date'] ?? ($hdrMap['grn_date'] ?? ($hdrMap['document date'] ?? ($hdrMap['document_date'] ?? -1)));
                $cSt = $hdrMap['pi status'] ?? ($hdrMap['pi_status'] ?? -1);
                $cDist = $hdrMap['distributor name'] ?? ($hdrMap['distributor_name'] ?? ($hdrMap['distributor code'] ?? ($hdrMap['distributor_code'] ?? -1)));
                $cIc = $hdrMap['item code'] ?? ($hdrMap['item_code'] ?? -1);
                $cDpp = $hdrMap['dpp'] ?? -1;
                $cPpn = $hdrMap['ppn'] ?? -1;

                while (($row = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
                    if ($cDt >= 0 && $this->parseMjsmYearMonth($row[$cDt] ?? '') !== $targetYm) {
                        continue;
                    }
                    if ($cSt >= 0 && str_contains(strtolower((string) ($row[$cSt] ?? '')), 'cancel')) {
                        continue;
                    }
                    $dist = trim((string) ($row[$cDist] ?? basename(dirname($virtualPath))));
                    $pi = trim((string) ($row[$cPi] ?? ''));
                    $ic = $cIc >= 0 ? trim((string) ($row[$cIc] ?? '')) : '';
                    $tot = $this->cleanNumeric($row[$cTot] ?? 0);
                    $dpp = ($cDpp >= 0 && $this->cleanNumeric($row[$cDpp] ?? 0) > 0)
                        ? $this->cleanNumeric($row[$cDpp])
                        : round($tot / 1.11, 2);
                    $ppn = ($cPpn >= 0 && $this->cleanNumeric($row[$cPpn] ?? 0) > 0)
                        ? $this->cleanNumeric($row[$cPpn])
                        : round($tot - $dpp, 2);

                    $k = "CCOD|{$dist}|{$pi}|{$ic}|".round($tot, 2);
                    if (isset($bsMeta['seen_purch_keys'][$k])) {
                        continue;
                    }
                    $bsMeta['seen_purch_keys'][$k] = true;
                    $bsMeta['ccod_purch_tot'] += $tot;
                    $bsMeta['ccod_purch_dpp'] += $dpp;
                    $bsMeta['ccod_purch_ppn'] += $ppn;
                    $bsMeta['has_purchase'] = true;
                }
            }
        } finally {
            fclose($fp);
        }

        return $matched;
    }

    /**
     * Baca Spreadsheet Pembelian CCOD (.xlsx/.xls) dengan kolom Purchase Invoice No + Total Amount.
     *
     * @param  array<string, mixed>  $bsMeta
     */
    protected function tryConsumeMjsmPurchaseSpreadsheet(string $localPath, string $virtualPath, string $targetYm, array &$bsMeta): bool
    {
        $low = strtolower(basename($virtualPath));
        if (! str_contains($low, 'purch')) {
            return false;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            if (method_exists($reader, 'setReadDataOnly')) {
                $reader->setReadDataOnly(true);
            }
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return false;
        }

        $matched = false;

        try {
            $sheet = $spreadsheet->getActiveSheet();
            $hdr = [];
            for ($c = 1; $c <= 20; $c++) {
                $cl = Coordinate::stringFromColumnIndex($c);
                $hdr[strtolower(trim((string) ($sheet->getCell("{$cl}1")->getValue() ?? '')))] = $cl;
            }
            if (isset($hdr['purchase invoice no'], $hdr['total amount'])) {
                $matched = true;
                $cDt = $hdr['grn date'] ?? ($hdr['document date'] ?? null);
                $cPi = $hdr['purchase invoice no'];
                $cIc = $hdr['item code'] ?? null;
                $cTot = $hdr['total amount'];
                $cSt = $hdr['pi status'] ?? null;
                $cDist = $hdr['distributor name'] ?? null;

                for ($rr = 2; $rr <= $sheet->getHighestDataRow(); $rr++) {
                    if ($cDt !== null && $this->parseMjsmYearMonth($sheet->getCell("{$cDt}{$rr}")->getValue()) !== $targetYm) {
                        continue;
                    }
                    if ($cSt !== null && str_contains(strtolower((string) ($sheet->getCell("{$cSt}{$rr}")->getValue() ?? '')), 'cancel')) {
                        continue;
                    }
                    $dist = $cDist !== null ? trim((string) ($sheet->getCell("{$cDist}{$rr}")->getValue() ?? '')) : basename(dirname($virtualPath));
                    $pi = trim((string) ($sheet->getCell("{$cPi}{$rr}")->getValue() ?? ''));
                    $ic = $cIc !== null ? trim((string) ($sheet->getCell("{$cIc}{$rr}")->getValue() ?? '')) : (string) $rr;
                    $tot = $this->cleanNumeric($sheet->getCell("{$cTot}{$rr}")->getValue() ?? 0);
                    $dpp = round($tot / 1.11, 2);
                    $ppn = round($tot - $dpp, 2);

                    $k = "CCOD|{$dist}|{$pi}|{$ic}|".round($tot, 2);
                    if (isset($bsMeta['seen_purch_keys'][$k])) {
                        continue;
                    }
                    $bsMeta['seen_purch_keys'][$k] = true;
                    $bsMeta['ccod_purch_tot'] += $tot;
                    $bsMeta['ccod_purch_dpp'] += $dpp;
                    $bsMeta['ccod_purch_ppn'] += $ppn;
                    $bsMeta['has_purchase'] = true;
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        return $matched;
    }

    /**
     * Susun Neraca Sementara Gabungan CCOD x ABC (entitas MJSM, unit abc) berbasis carry-forward Neraca bulan lalu + P&L ABC & CCOD + Bank + Purchase + Klaim.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, mixed>  $bsMeta
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $info
     * @param  array<int, string>  $warnings
     */
    protected function appendMjsmTempBalanceSheet(
        array &$aggregated,
        string $targetPeriod,
        array $bsMeta,
        array &$filesSummary,
        array &$info,
        array &$warnings
    ): void {
        $cf = $this->loadCarryForwardBalanceSheetRows('abc', $targetPeriod, 'Neraca Sementara Gabungan CCOD x ABC (MJSM)');
        if (! $cf['used_carry_forward']) {
            $warnings[] = 'Neraca Sementara CCOD x ABC belum dapat dibentuk karena saldo Neraca bulan sebelumnya (misal Oktober PL & BS Detail MJSM) belum ada di database. Upload Neraca bulan lalu via menu /import terlebih dahulu.';

            return;
        }

        $bsRows = $cf['rows'];
        $abcPnlRecords = array_values(array_filter(
            $aggregated,
            fn (array $r): bool => ($r['business_unit_code'] ?? 'abc') === 'abc'
                && $r['period'] === $targetPeriod
                && ($r['report_type'] ?? 'pnl') === 'pnl'
        ));
        if (empty($abcPnlRecords)) {
            $abcPnlRecords = GlobalFinancialRecord::query()
                ->where('business_unit_code', 'abc')
                ->where('report_type', 'pnl')
                ->whereDate('period', $targetPeriod)
                ->get(['category', 'account_code', 'account_name', 'amount'])
                ->map(fn ($r): array => [
                    'category' => (string) $r->category,
                    'account_code' => (string) ($r->account_code ?? ''),
                    'account_name' => (string) $r->account_name,
                    'amount' => (float) $r->amount,
                ])
                ->all();
        }

        // Ambil kontribusi P&L CCOD dari file yang ikut diupload, atau otomatis dari DB periode target jika sudah diupload di mode CCOD
        $ccodPnlSource = 'uploaded';
        $ccodPnlRows = $bsMeta['ccod_pnl_from_file'];
        if ($ccodPnlRows === null) {
            $ccodPnlSource = 'db';
            $ccodPnlRows = GlobalFinancialRecord::query()
                ->where('business_unit_code', 'ccod')
                ->where('report_type', 'pnl')
                ->whereDate('period', $targetPeriod)
                ->get(['category', 'account_code', 'account_name', 'amount'])
                ->map(fn ($r): array => [
                    'category' => (string) $r->category,
                    'account_code' => (string) ($r->account_code ?? ''),
                    'account_name' => (string) $r->account_name,
                    'amount' => (float) $r->amount,
                ])
                ->all();
        }

        $splitMetrics = static function (array $rows): array {
            $outletRev = 0.0;
            $discRev = 0.0;
            $cogs = 0.0;
            $opex = 0.0;
            $otherNet = 0.0;
            foreach ($rows as $row) {
                $cat = (string) ($row['category'] ?? '');
                $code = (string) ($row['account_code'] ?? '');
                $amt = (float) ($row['amount'] ?? 0);
                if ($cat === 'revenue') {
                    if (str_starts_with($code, '4000-02') || str_starts_with($code, '4000-03')) {
                        $discRev += $amt;
                    } else {
                        $outletRev += $amt;
                    }
                } elseif ($cat === 'cogs') {
                    $cogs += $amt;
                } elseif ($cat === 'opex') {
                    $opex += $amt;
                } elseif ($cat === 'other_income') {
                    $otherNet += $amt;
                } elseif ($cat === 'other_expense') {
                    $otherNet -= $amt;
                }
            }

            return [
                'outlet_rev' => $outletRev,
                'disc_rev' => $discRev,
                'cogs' => $cogs,
                'opex' => $opex,
                'net' => $outletRev + $discRev - $cogs - $opex + $otherNet,
            ];
        };

        $abcM = $splitMetrics($abcPnlRecords);
        $ccodM = $splitMetrics($ccodPnlRows);

        $outletRevDpp = $abcM['outlet_rev'] + $ccodM['outlet_rev'];
        $ppnKeluaran = round($outletRevDpp * 0.11, 2);
        $discRev = $abcM['disc_rev'] + $ccodM['disc_rev'];
        $totCogs = $abcM['cogs'] + $ccodM['cogs'];
        $totNet = $abcM['net'] + $ccodM['net'];

        $this->mutateTempBsRow($bsRows, 'asset', '1102', 'Kas di Bank', (float) $bsMeta['bank_delta'], true, 'Delta bersih mutasi '.count($bsMeta['bank_accounts']).' rekening bank MJSM/CCOD');

        $arDelta = round(($outletRevDpp + $ppnKeluaran) - (float) $bsMeta['bank_sales_in'], 2);
        $this->mutateTempBsRow($bsRows, 'asset', '1103', 'Piutang Outlet', $arDelta, true, 'Penjualan outlet bruto (+PPN 11%) dikurangi setoran bank');

        if ((float) $bsMeta['bank_claim_abc_in'] >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'asset', '1104', 'Piutang Claim kpd HAI', -(float) $bsMeta['bank_claim_abc_in'], true, 'Pencairan klaim ABC masuk rekening Bank');
        }

        $ccodBankClaim = (float) $bsMeta['bank_claim_ccod_in'];
        $ccodRekapClaim = (float) $bsMeta['claim_ccod_rekap_paid'];
        $ccodRebateCnOffset = max(0.0, $ccodRekapClaim - $ccodBankClaim);
        $accruedClaimDelta = round($discRev - max($ccodBankClaim, $ccodRekapClaim), 2);
        if (abs($accruedClaimDelta) >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'asset', '1109', 'Pendapatan yang masih harus diterima', $accruedClaimDelta, true, 'Akrual diskon principal & CCOD Cola P&L dikurangi pencairan klaim CCOD');
        }

        $totPurchDpp = (float) $bsMeta['abc_purch_dpp'] + (float) $bsMeta['ccod_purch_dpp'];
        $totPurchPpn = (float) $bsMeta['abc_purch_ppn'] + (float) $bsMeta['ccod_purch_ppn'];
        $totPurchGross = (float) $bsMeta['abc_purch_dpp'] + (float) $bsMeta['abc_purch_ppn'] + (float) $bsMeta['ccod_purch_tot'];

        $invDelta = $bsMeta['has_purchase'] ? round($totPurchDpp - $totCogs, 2) : round(-$totCogs, 2);
        $this->mutateTempBsRow($bsRows, 'asset', '1106', 'Persediaan Barang Dagang Good', $invDelta, true, $bsMeta['has_purchase'] ? 'Pembelian DO (DPP) dikurangi HPP/COGS P&L' : 'Pemakaian persediaan (HPP/COGS P&L)');

        $apDelta = ($bsMeta['has_purchase'] ? $totPurchGross : 0.0) - (float) $bsMeta['bank_principal_paid'] - $ccodRebateCnOffset;
        $this->mutateTempBsRow($bsRows, 'liability', '2101', 'Hutang Dagang', round($apDelta, 2), true, 'Pembelian DO (incl. PPN) dikurangi pembayaran Bank & potongan CN klaim CCOD');

        $taxDelta = $ppnKeluaran - ($bsMeta['has_purchase'] ? $totPurchPpn : 0.0) - (float) $bsMeta['bank_tax_paid'];
        $this->mutateTempBsRow($bsRows, 'liability', '2102', 'Hutang Pajak', round($taxDelta, 2), true, 'PPN Keluaran dikurangi PPN Masukan Pembelian & setoran pajak Bank');

        $otherLiabDelta = (float) $bsMeta['bank_other_in'] - (float) $bsMeta['bank_other_out'] - (float) $bsMeta['bank_opex_ho_paid'];
        if (abs($otherLiabDelta) >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'liability', '2103', 'Hutang Lancar Lainnya', round($otherLiabDelta, 2), true, 'Pembayaran gaji/HO & mutasi non-dagang pada rekening Bank');
        }

        if (abs($totNet) >= 0.01) {
            $this->mutateTempBsRow($bsRows, 'equity', '3202', 'Laba tahun berjalan', round($totNet, 2), true, 'Laba (Rugi) gabungan P&L ABC + CCOD periode berjalan');
        }

        foreach ($bsRows as $bsRow) {
            $this->addAggregated(
                $aggregated,
                'abc',
                'MJSM',
                $targetPeriod,
                'balance_sheet',
                $bsRow['category'],
                $bsRow['account_code'],
                $bsRow['account_name'],
                (float) $bsRow['amount'],
                $bsRow['notes']
            );
        }

        foreach ($bsMeta['bs_files_summary'] as $summaryLine) {
            $filesSummary[] = $summaryLine;
        }
        if ($bsMeta['has_purchase']) {
            $filesSummary[] = 'Data Master Pembelian DO: ABC DPP Rp '.number_format($bsMeta['abc_purch_dpp'], 0, ',', '.').', CCOD DPP Rp '.number_format($bsMeta['ccod_purch_dpp'], 0, ',', '.').' (PPN Masukan Rp '.number_format($totPurchPpn, 0, ',', '.').').';
        }

        $ccodStatusMsg = empty($ccodPnlRows)
            ? 'Data P&L CCOD belum ditemukan di DB maupun berkas upload — disarankan upload PL ACCURATE CCOD di kartu CCOD terlebih dahulu sebelum membentuk Neraca Gabungan.'
            : ($ccodPnlSource === 'db'
                ? 'Laba/Omset/HPP CCOD (Rp '.number_format($ccodM['net'], 0, ',', '.').') otomatis digabungkan dari data P&L CCOD periode ini di database.'
                : 'Laba/Omset/HPP CCOD (Rp '.number_format($ccodM['net'], 0, ',', '.').') ikut digabungkan langsung dari file PL ACCURATE CCOD.');
        $info[] = $ccodStatusMsg;

        $warnings[] = 'Neraca Sementara Gabungan CCOD x ABC disusun dari saldo akhir bulan lalu + delta Bank ('
            .count($bsMeta['bank_accounts'])
            .' rekening), Omset/COGS/Laba gabungan ABC + CCOD, '
            .($bsMeta['has_purchase'] ? 'Pembelian DO & PPN Masukan Data Master .zip, ' : 'pemakaian stok HPP (tanpa .zip DO), ')
            .'& pencairan Klaim. Selisih Aktiva vs Pasiva yang masih muncul wajar karena Kas Kecil depo, beda waktu akrual OPEX vs kas bank, transfer antarbank dalam perjalanan, & penyusutan closing belum final.';
    }

    /**
     * Ekstrak laporan P&L export 2 halaman (Page 1 & Page 2) milik 14 Depo ABC (contoh: PL NOVEMBER 2026.xlsx).
     *
     * @return array<string, mixed>|null
     */
    protected function tryParseAbcExportedPnlSpreadsheet(string $localPath, string $virtualPath, string $targetPeriod): ?array
    {
        $base = basename($virtualPath);
        $upperBase = strtoupper($base);
        if (str_contains($upperBase, 'CCOD') || str_contains($upperBase, 'BANK') || str_contains($upperBase, 'HPP') || @filesize($localPath) > 5 * 1024 * 1024) {
            return null;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return null;
        }

        $coaMap = $this->getAbcExportedPnlCoaMap();
        $skipLabels = $this->getAbcExportedPnlSkipLabels();
        $aggregated = [];
        $filesSummary = [];
        $matchedDepos = [];
        $hasOpexOrCogsSummary = false;

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetTitle = $sheet->getTitle();
            $maxRow = min($sheet->getHighestDataRow(), 150);
            $maxColIdx = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 60);

            $depoCols = [];
            for ($r = 1; $r <= min($maxRow, 8); $r++) {
                $found = [];
                for ($c = 1; $c <= $maxColIdx; $c++) {
                    $col = Coordinate::stringFromColumnIndex($c);
                    $val = $this->normalizeMjsmLabel((string) $sheet->getCell("{$col}{$r}")->getCalculatedValue());
                    $upperVal = strtoupper($val);
                    if ($val === '' || in_array($upperVal, ['DESCRIPTION', 'OPERATING REVENUE', 'TOTAL'], true)) {
                        continue;
                    }
                    if (str_contains($upperVal, 'CCOD')) {
                        return null;
                    }
                    $entCode = $this->resolveAbcEntityFromPath($val);
                    if ($entCode !== 'ABC_HO' || $upperVal === 'HO') {
                        $found[$col] = ['entity' => $entCode, 'label' => $val];
                    }
                }
                if (count($found) >= 3) {
                    $depoCols = $found;
                    break;
                }
            }

            if ($depoCols === []) {
                continue;
            }

            $depoRowCount = [];
            foreach ($depoCols as $infoCol) {
                $matchedDepos[$infoCol['entity']] = true;
                $depoRowCount[$infoCol['entity']] = 0;
            }

            for ($r = 1; $r <= $maxRow; $r++) {
                $label = '';
                foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $lblCol) {
                    $candidate = $this->normalizeMjsmLabel((string) $sheet->getCell("{$lblCol}{$r}")->getCalculatedValue());
                    if ($candidate !== '') {
                        $label = $candidate;
                        break;
                    }
                }

                if ($label === '') {
                    continue;
                }

                $lowerLabel = strtolower($label);
                if (in_array($lowerLabel, ['total cost of goods sold', 'total operating expenses'], true)) {
                    $hasOpexOrCogsSummary = true;
                }
                if (isset($skipLabels[$lowerLabel])) {
                    continue;
                }

                $meta = $coaMap[$lowerLabel] ?? null;
                if ($meta === null) {
                    if (str_starts_with($lowerLabel, 'biaya ')) {
                        $meta = ['code' => '6000-01-03-999', 'cat' => 'opex', 'name' => $label];
                    } else {
                        continue;
                    }
                }

                foreach ($depoCols as $col => $infoCol) {
                    $val = $this->cleanIndonesianNumeric($sheet->getCell("{$col}{$r}")->getCalculatedValue());
                    if (abs($val) < 0.01) {
                        continue;
                    }

                    $entCode = $infoCol['entity'];
                    $depoRowCount[$entCode]++;
                    $this->addAggregated(
                        $aggregated,
                        'abc',
                        $entCode,
                        $targetPeriod,
                        'pnl',
                        $meta['cat'],
                        $meta['code'],
                        $meta['name'],
                        $val,
                        "PL ABC Sementara ({$base} - {$sheetTitle})"
                    );
                }
            }

            $depoNames = array_map(fn (array $item): string => $item['entity'], $depoCols);
            $filesSummary[] = "{$base} [{$sheetTitle}]: ".count($depoCols).' depo ('.implode(', ', $depoNames).').';
        }

        if (! $hasOpexOrCogsSummary || empty($aggregated)) {
            return null;
        }

        $targetYm = substr($targetPeriod, 0, 7);
        $info = [
            'P&L lengkap ABC ('.count($matchedDepos)." depo termasuk Semarang, HPP, Diskon Principal, Klaim Gaji, OPEX, & Lain-lain) dimuat langsung dari {$base} untuk periode {$targetYm}.",
        ];
        $warnings = [
            'Biaya Depresiasi Aset, Biaya Retur BS, HO, & Neraca akhir tetap menunggu laporan Closing resmi.',
        ];

        $periodHint = $this->extractPeriodFromFilename($base);
        if ($periodHint !== null && $periodHint !== $targetPeriod) {
            $hintYm = substr($periodHint, 0, 7);
            $warnings[] = "Perhatian: Nama file mengindikasikan periode {$hintYm}, sementara Periode Target saat ini diset ke {$targetYm}. Pastikan periode target sudah benar.";
        }

        return [
            'mode' => 'abc',
            'business_unit_code' => 'abc',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Daftar baris judul/subtotal pada export P&L ABC yang harus dilewati agar tidak double-counting.
     *
     * @return array<string, true>
     */
    protected function getAbcExportedPnlSkipLabels(): array
    {
        $labels = [
            'description',
            'operating revenue',
            'pendapatan',
            'pendapatan dari penjualan',
            'pendapatan atas diskon principal',
            'retur dari penjualan',
            'early bird on invoice revenue',
            'pendapatan lain dari penjualan',
            'total operating revenue',
            'cost of goods sold',
            'total cost of goods sold',
            'gross profit',
            'operating expenses',
            'biaya operasional & administratif',
            'biaya operasional dari kas keluar',
            'biaya gaji & upah',
            'biaya operasional',
            'biaya administrasi kantor & lainny',
            'biaya administrasi kantor & lainnya',
            'biaya operasinal lainny',
            'biaya operasional lainny',
            'biaya operasional lainnya',
            'biaya depresiasi',
            'total operating expenses',
            'income from operation',
            'other income and expenses',
            'other income',
            'pendaptan lain - lain',
            'pendapatan lain - lain',
            'total other income',
            'other expenses',
            'beban di luar usaha',
            'total other expenses',
            'total other income and expenses',
            'net profit/loss (before tax)',
            'net profit/loss (after tax)',
            'final corporate incomet tax',
            'final corporate income tax',
        ];

        return array_fill_keys($labels, true);
    }

    /**
     * Pemetaan nama akun P&L export ABC ke kode COA dan kategori resmi PT MJSM.
     *
     * @return array<string, array{code: string, cat: string, name: string}>
     */
    protected function getAbcExportedPnlCoaMap(): array
    {
        return [
            'penjualan reguler' => ['code' => '4000-01-01', 'cat' => 'revenue', 'name' => 'Penjualan Reguler'],
            'penjualan cordial' => ['code' => '4000-01-02', 'cat' => 'revenue', 'name' => 'Penjualan Cordial'],
            'retur / revisi reguler' => ['code' => '4000-04-01', 'cat' => 'revenue', 'name' => 'Retur / Revisi Reguler'],
            'retur / revisi cordial' => ['code' => '4000-04-02', 'cat' => 'revenue', 'name' => 'Retur / Revisi Cordial'],
            'pendapatan atas diskon principal reguler' => ['code' => '4000-02-01', 'cat' => 'revenue', 'name' => 'Pendapatan atas Diskon Principal Reguler'],
            'pendapatan atas diskon principal cordial' => ['code' => '4000-02-02', 'cat' => 'revenue', 'name' => 'Pendapatan atas Diskon Principal Cordial'],
            'pendapatan atas diskon earlybird' => ['code' => '4000-05-01', 'cat' => 'revenue', 'name' => 'Pendapatan atas diskon earlybird'],
            'grading' => ['code' => '4000-09-01', 'cat' => 'revenue', 'name' => 'Grading'],
            'pendapatan atas claim gaji sales & spv' => ['code' => '4000-09-02', 'cat' => 'revenue', 'name' => 'Pendapatan atas Claim Gaji Sales & SPV'],
            'klaim freegood reguler' => ['code' => '4000-03-01', 'cat' => 'revenue', 'name' => 'Klaim FreeGood Reguler'],
            'klaim freegood cordial' => ['code' => '4000-03-02', 'cat' => 'revenue', 'name' => 'Klaim FreeGood Cordial'],
            'klaim freegood reguler digantikan barang' => ['code' => '4000-03-03', 'cat' => 'revenue', 'name' => 'Klaim FreeGood Reguler digantikan barang'],
            'claim thr' => ['code' => '4000-09-03', 'cat' => 'revenue', 'name' => 'Claim THR'],
            'claim bs allowance 0,5% mt' => ['code' => '4000-09-04', 'cat' => 'revenue', 'name' => 'Claim BS Allowance 0,5% MT'],
            'claim bs allowance 0,5% all channel' => ['code' => '4000-09-05', 'cat' => 'revenue', 'name' => 'Claim BS Allowance 0,5% ALL Channel'],
            'pendapatan atas claim insentif' => ['code' => '4000-09-06', 'cat' => 'revenue', 'name' => 'Pendapatan atas Claim Insentif'],
            'pendapatan atas sppb' => ['code' => '4000-09-07', 'cat' => 'revenue', 'name' => 'Pendapatan Atas SPPB'],
            'pendapatan atas klaim insentif distributor' => ['code' => '4000-09-08', 'cat' => 'revenue', 'name' => 'Pendapatan atas klaim insentif distributor'],
            'distributor buying price (cogs)' => ['code' => '5000', 'cat' => 'cogs', 'name' => 'Distributor Buying Price (COGS)'],
            'selisih to depo' => ['code' => '5001', 'cat' => 'cogs', 'name' => 'Selisih TO depo'],
            'biaya gaji + tunjangan tetap' => ['code' => '6000-01-01-001', 'cat' => 'opex', 'name' => 'Biaya Gaji + Tunjangan Tetap'],
            'biaya bpjs' => ['code' => '6000-01-01-002', 'cat' => 'opex', 'name' => 'Biaya BPJS'],
            'insentif (gaji)' => ['code' => '6000-01-01-003', 'cat' => 'opex', 'name' => 'Insentif (Gaji)'],
            'biaya uang makan/lembur' => ['code' => '6000-01-01-004', 'cat' => 'opex', 'name' => 'Biaya Uang Makan/Lembur'],
            'biaya promosi' => ['code' => '6000-01-01-005', 'cat' => 'opex', 'name' => 'Biaya Promosi'],
            'biaya thr staff & op' => ['code' => '6000-01-01-006', 'cat' => 'opex', 'name' => 'Biaya THR Staff & OP'],
            'biaya bahan bakar' => ['code' => '6000-01-02-001', 'cat' => 'opex', 'name' => 'Biaya Bahan Bakar'],
            'biaya perawatan kendaraan/bengkel' => ['code' => '6000-01-02-002', 'cat' => 'opex', 'name' => 'Biaya Perawatan Kendaraan/bengkel'],
            'biaya parkir' => ['code' => '6000-01-02-003', 'cat' => 'opex', 'name' => 'Biaya Parkir'],
            'biaya stnk/kir kendaraan' => ['code' => '6000-01-02-004', 'cat' => 'opex', 'name' => 'Biaya STNK/KIR Kendaraan'],
            'biaya sewa mobil' => ['code' => '6000-01-02-005', 'cat' => 'opex', 'name' => 'Biaya Sewa Mobil'],
            'biaya perjalanan dinas' => ['code' => '6000-01-02-006', 'cat' => 'opex', 'name' => 'Biaya Perjalanan Dinas'],
            'biaya asuransi kendaraan' => ['code' => '6000-01-02-007', 'cat' => 'opex', 'name' => 'Biaya Asuransi Kendaraan'],
            'biaya pemeliharaan & perlengkapan gudang' => ['code' => '6000-01-02-008', 'cat' => 'opex', 'name' => 'Biaya Pemeliharaan & Perlengkapan Gudang'],
            'biaya perawatan & service mesin & komputer' => ['code' => '6000-01-02-009', 'cat' => 'opex', 'name' => 'Biaya Perawatan & Service Mesin & Komputer'],
            'biaya bongkar muat barang' => ['code' => '6000-01-02-010', 'cat' => 'opex', 'name' => 'Biaya Bongkar Muat Barang'],
            'biaya insentif' => ['code' => '6000-01-02-011', 'cat' => 'opex', 'name' => 'Biaya Insentif'],
            'biaya perlengkapan kantor & alat tulis' => ['code' => '6000-01-03-001', 'cat' => 'opex', 'name' => 'Biaya Perlengkapan Kantor & Alat Tulis'],
            'biaya administrasi bank' => ['code' => '6000-01-03-002', 'cat' => 'opex', 'name' => 'Biaya Administrasi Bank'],
            'biaya keperluan dapur & rumah tangga' => ['code' => '6000-01-03-003', 'cat' => 'opex', 'name' => 'Biaya Keperluan Dapur & Rumah Tangga'],
            'biaya telepon & internet' => ['code' => '6000-01-03-004', 'cat' => 'opex', 'name' => 'Biaya Telepon & Internet'],
            'biaya listrik & air' => ['code' => '6000-01-03-005', 'cat' => 'opex', 'name' => 'Biaya Listrik & Air'],
            'biaya kurir & transportasi lokal' => ['code' => '6000-01-03-006', 'cat' => 'opex', 'name' => 'Biaya kurir & transportasi lokal'],
            'biaya sumbangan' => ['code' => '6000-01-03-007', 'cat' => 'opex', 'name' => 'Biaya Sumbangan'],
            'biaya pajak' => ['code' => '6000-01-03-008', 'cat' => 'opex', 'name' => 'Biaya Pajak'],
            'biaya audit' => ['code' => '6000-01-03-009', 'cat' => 'opex', 'name' => 'Biaya Audit'],
            'biaya jasa profesional' => ['code' => '6000-01-03-010', 'cat' => 'opex', 'name' => 'Biaya Jasa Profesional'],
            'biaya meeting & entertain' => ['code' => '6000-01-03-011', 'cat' => 'opex', 'name' => 'Biaya Meeting & Entertain'],
            'biaya kemananan & kebersihan' => ['code' => '6000-01-03-012', 'cat' => 'opex', 'name' => 'Biaya kemananan & Kebersihan'],
            'biaya sewa gudang' => ['code' => '6000-03-002', 'cat' => 'opex', 'name' => 'Biaya Sewa Gudang'],
            'biaya lisensi program' => ['code' => '6000-01-03-013', 'cat' => 'opex', 'name' => 'Biaya Lisensi Program'],
            'biaya lain-lain' => ['code' => '6000-01-03-999', 'cat' => 'opex', 'name' => 'Biaya Lain-Lain'],
            'biaya bunga bank' => ['code' => '6000-03-003', 'cat' => 'opex', 'name' => 'Biaya Bunga Bank'],
            'biaya gaji op' => ['code' => '6000-02-01-001', 'cat' => 'opex', 'name' => 'Biaya Gaji OP'],
            'biaya gaji staff' => ['code' => '6000-02-01-002', 'cat' => 'opex', 'name' => 'Biaya Gaji Staff'],
            'biaya bersama' => ['code' => '6000-02-02-001', 'cat' => 'opex', 'name' => 'Biaya Bersama'],
            'insentif kadep' => ['code' => '6000-02-02-002', 'cat' => 'opex', 'name' => 'Insentif Kadep'],
            'biaya promosi disb (on&off inv)' => ['code' => '6000-03-001', 'cat' => 'opex', 'name' => 'Biaya Promosi DisB (On&Off Inv)'],
            'biaya retur bs' => ['code' => '6000-03-004', 'cat' => 'opex', 'name' => 'Biaya Retur BS (Laporan Kas/Real)'],
            'biaya retur bs (laporan kas/real)' => ['code' => '6000-03-004', 'cat' => 'opex', 'name' => 'Biaya Retur BS (Laporan Kas/Real)'],
            'biaya apraisal bank' => ['code' => '6000-03-005', 'cat' => 'opex', 'name' => 'Biaya Apraisal Bank,dll.'],
            'biaya apraisal bank,dll.' => ['code' => '6000-03-005', 'cat' => 'opex', 'name' => 'Biaya Apraisal Bank,dll.'],
            'biaya sewa rumah' => ['code' => '6000-03-006', 'cat' => 'opex', 'name' => 'Biaya Sewa Rumah'],
            'ho cost prorate' => ['code' => '6000-03-999', 'cat' => 'opex', 'name' => 'HO Cost Prorate'],
            'biaya depresiasi kendaraan' => ['code' => '7000-01', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Kendaraan'],
            'biaya depresiasi komputer & aksesories' => ['code' => '7000-02', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Komputer & Aksesories'],
            'biaya depresiasi peralatan kantor' => ['code' => '7000-03', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Peralatan Kantor'],
            'biaya depresiasi perawatan & pendirian bangunan' => ['code' => '7000-04', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Perawatan & Pendirian Bangunan'],
            'biaya depresiasi perawatan & perbaikan & izin kendaraan' => ['code' => '7000-05', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Perawatan & Perbaikan & Izin Kendaraan'],
            'biaya depresiasi handheld' => ['code' => '7000-06', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Handheld'],
            'biaya depresiasi peralatan gudang' => ['code' => '7000-07', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Peralatan Gudang'],
            'biaya depresiasi gedung' => ['code' => '7000-08', 'cat' => 'opex', 'name' => 'Biaya Depresiasi Gedung'],
            'pendapatan bunga bank' => ['code' => '9000-01', 'cat' => 'other_income', 'name' => 'Pendapatan Bunga Bank'],
            'pendapatan lain-lain dari heinz abc indonesia' => ['code' => '9000-02', 'cat' => 'other_income', 'name' => 'Pendapatan Lain-Lain dari Heinz ABC Indonesia'],
            'pendapatan atas bpjs' => ['code' => '9000-03', 'cat' => 'other_income', 'name' => 'Pendapatan atas BPJS'],
            'pendapatan dari penjualan fa' => ['code' => '9000-04', 'cat' => 'other_income', 'name' => 'Pendapatan Dari Penjualan FA'],
            'pajak final atas pendapatan bunga bank' => ['code' => '8000-01', 'cat' => 'other_expense', 'name' => 'Pajak Final atas Pendapatan Bunga Bank'],
            'bukti potong pph claim off invoice ditanggung mjsm' => ['code' => '8000-02', 'cat' => 'other_expense', 'name' => 'Bukti potong pph claim off invoice ditanggung MJSM'],
            'biaya pajak tahunan perusahaan' => ['code' => '8000-03', 'cat' => 'other_expense', 'name' => 'Biaya Pajak Tahunan Perusahaan'],
        ];
    }

    protected function normalizeMjsmLabel(string $raw): string
    {
        $replaced = str_replace("\u{00A0}", ' ', $raw);

        return trim((string) preg_replace('/\s+/', ' ', $replaced));
    }

    protected function cleanIndonesianNumeric(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if ($raw === null || $raw === '') {
            return 0.0;
        }

        $str = trim(str_replace(["\u{00A0}", 'Rp', 'rp', ' '], '', (string) $raw));
        if ($str === '' || $str === '-' || str_starts_with($str, '=')) {
            return 0.0;
        }

        $isNeg = false;
        if (str_starts_with($str, '(') && str_ends_with($str, ')')) {
            $isNeg = true;
            $str = substr($str, 1, -1);
        }

        if (str_contains($str, ',') || preg_match('/^-?\d{1,3}(\.\d{3})+$/', $str) === 1) {
            $str = str_replace('.', '', $str);
            $str = str_replace(',', '.', $str);
        }

        if (! is_numeric($str)) {
            return 0.0;
        }

        $val = (float) $str;

        return $isNeg ? -$val : $val;
    }

    protected function extractPeriodFromFilename(string $filename): ?string
    {
        $monthMap = [
            'JANUARI' => '01', 'JAN' => '01', 'JANUARY' => '01',
            'FEBRUARI' => '02', 'FEB' => '02', 'FEBRUARY' => '02',
            'MARET' => '03', 'MAR' => '03', 'MARCH' => '03',
            'APRIL' => '04', 'APR' => '04',
            'MEI' => '05', 'MAY' => '05',
            'JUNI' => '06', 'JUN' => '06', 'JUNE' => '06',
            'JULI' => '07', 'JUL' => '07', 'JULY' => '07',
            'AGUSTUS' => '08', 'AGST' => '08', 'AGT' => '08', 'AGU' => '08', 'AUG' => '08',
            'SEPTEMBER' => '09', 'SEPT' => '09', 'SEP' => '09',
            'OKTOBER' => '10', 'OKT' => '10', 'OCTOBER' => '10', 'OCT' => '10',
            'NOVEMBER' => '11', 'NOV' => '11',
            'DESEMBER' => '12', 'DES' => '12', 'DECEMBER' => '12', 'DEC' => '12',
        ];
        $upper = strtoupper($filename);
        $pattern = '/\b('.implode('|', array_keys($monthMap)).')\s*(\d{2,4})\b/';
        if (preg_match($pattern, $upper, $m) === 1) {
            $mo = $monthMap[$m[1]] ?? null;
            $yr = strlen($m[2]) === 2 ? '20'.$m[2] : $m[2];
            if ($mo) {
                return "{$yr}-{$mo}-01";
            }
        }

        return null;
    }

    /**
     * Pratinjau data master mentahan CCOD / Coca-Cola (.zip gabungan, .zip cabang, .csv, .xlsx) beserta HPP (.xls/.xlsx) dengan deduplikasi invoice.
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewCcodMasterFiles(array $files, string $targetPeriod): array
    {
        $targetYm = substr($targetPeriod, 0, 7);
        $entityTotals = [];
        $hppTotals = [];
        $hppFilenames = [];
        $exportedPnl = null;
        $seenHppHashes = [];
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
            $targetPeriod,
            $consumeSalesRow,
            &$hppTotals,
            &$hppFilenames,
            &$exportedPnl,
            &$seenHppHashes
        ): void {
            if (! in_array($ext, ['csv', 'xlsx', 'xls', 'xlsm'], true)) {
                return;
            }

            if ($ext !== 'csv' && $exportedPnl === null) {
                $parsedPnl = $this->tryParseCcodExportedPnlSpreadsheet($localPath, $virtualPath, $targetPeriod);
                if ($parsedPnl !== null) {
                    $exportedPnl = $parsedPnl;

                    return;
                }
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

                return;
            }

            $base = basename($virtualPath);
            if ($ext !== 'xls' && (stripos($base, 'sales') !== false || stripos($base, 'penjualan') !== false)) {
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

                return;
            }

            $this->consumeMjsmHppStream($localPath, $virtualPath, 'ccod', $seenHppHashes, $hppTotals, $hppFilenames);
        });

        ksort($entityTotals);
        if ($exportedPnl !== null) {
            return $exportedPnl;
        }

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

        $info = [
            "Otomatis menyaring skema Sales Outlet (mengabaikan GRN beli pabrik), membagi DPP ÷ 1,11 (non-PPN), memfilter periode {$targetYm}, dan membuang {$dedupSkipped} baris duplikat.",
        ];
        $warnings = [];
        $this->appendMjsmHppToPreview($aggregated, $filesSummary, $info, $warnings, 'ccod', $targetPeriod, $targetYm, array_keys($entityTotals), $hppTotals, $hppFilenames);

        if (empty($aggregated)) {
            $fallback = $this->fallbackUniversalPreviewIfMatched($files, 'ccod', 'ccod');
            if ($fallback !== null) {
                return $fallback;
            }

            throw new \InvalidArgumentException("Tidak ditemukan faktur penjualan outlet maupun HPP CCOD pada periode {$targetYm}.");
        }

        return [
            'mode' => 'ccod',
            'business_unit_code' => 'ccod',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => $filesSummary,
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Parse P&L export Accurate multi-cabang CCOD (.xls SpreadsheetML XML 2003 / .xlsx) yang memiliki 2 baris header cabang.
     *
     * @return array<string, mixed>|null
     */
    protected function tryParseCcodExportedPnlSpreadsheet(string $localPath, string $virtualPath, string $targetPeriod): ?array
    {
        $size = @filesize($localPath);
        if ($size === false || $size === 0 || $size > 5 * 1024 * 1024) {
            return null;
        }

        $fp = @fopen($localPath, 'rb');
        if ($fp === false) {
            return null;
        }
        $head = (string) @fread($fp, 512);
        fclose($fp);

        $isXmlSpreadsheet = str_contains($head, '<?xml') || str_contains($head, 'urn:schemas-microsoft-com:office:spreadsheet');
        $isBinaryXls = str_starts_with($head, "\xD0\xCF\x11\xE0");
        if (! $this->isZipXlsx($localPath) && ! $isXmlSpreadsheet && ! $isBinaryXls) {
            return null;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            if (method_exists($reader, 'setReadDataOnly')) {
                $reader->setReadDataOnly(true);
            }
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return null;
        }

        $aggregated = [];
        $activeEntities = [];
        $warnings = [];
        $detectedFilePeriod = null;
        $hasDepresiasi = false;
        $hasSewaGudang = false;
        $totalRev = 0.0;
        $totalCogs = 0.0;
        $totalOpex = 0.0;

        try {
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $highestRow = min((int) $sheet->getHighestDataRow(), 500);
                $highestColIdx = min(
                    Coordinate::columnIndexFromString((string) $sheet->getHighestDataColumn()),
                    85
                );
                if ($highestRow < 10 || $highestColIdx < 13) {
                    continue;
                }

                $glHeaderRow = null;
                $maxDeptHeaderRow = 0;
                $deptCols = [];
                $hasPnlTitle = false;

                $headerScanLimit = min($highestRow, 22);
                for ($r = 1; $r <= $headerScanLimit; $r++) {
                    for ($c = 1; $c <= $highestColIdx; $c++) {
                        $colLetter = Coordinate::stringFromColumnIndex($c);
                        $rawVal = $sheet->getCell("{$colLetter}{$r}")->getValue();
                        if (! is_string($rawVal) || trim($rawVal) === '') {
                            continue;
                        }
                        $text = $this->normalizeMjsmLabel($rawVal);
                        $upper = strtoupper($text);

                        if ($c <= 6 && $detectedFilePeriod === null && preg_match('/^From\s+\d{1,2}\s+([A-Za-z]+)\s+(\d{4})\b/i', $text, $m) === 1) {
                            $detectedFilePeriod = $this->extractPeriodFromFilename($m[1].' '.$m[2]);
                        }
                        if (str_contains($upper, 'PROFIT & LOSS')) {
                            $hasPnlTitle = true;
                        }
                        if ($c === 1 && str_starts_with($upper, 'GL ACCOUNT NO')) {
                            $glHeaderRow = $r;
                        }
                        if ($c >= 12 && str_starts_with($upper, 'CCOD ')) {
                            $entityCode = $this->resolveCcodEntityFromPath($text);
                            if ($entityCode !== 'CCOD_HO' && ! isset($deptCols[$c])) {
                                $deptCols[$c] = $entityCode;
                                if ($r > $maxDeptHeaderRow) {
                                    $maxDeptHeaderRow = $r;
                                }
                            }
                        }
                    }
                }

                if (! $hasPnlTitle || $glHeaderRow === null || count($deptCols) < 2) {
                    continue;
                }

                $dataStartRow = max($glHeaderRow, $maxDeptHeaderRow) + 1;
                $allCodes = [];
                for ($r = $dataStartRow; $r <= $highestRow; $r++) {
                    $code = $this->normalizeMjsmLabel((string) ($sheet->getCell("A{$r}")->getValue() ?? ''));
                    if (preg_match('/^\d{4}(?:-\d+)*$/', $code) === 1) {
                        $allCodes[$code] = true;
                    }
                }

                $isParentCode = static function (string $code) use ($allCodes): bool {
                    $prefix = $code.'-';
                    foreach ($allCodes as $other => $_unused) {
                        if (str_starts_with((string) $other, $prefix)) {
                            return true;
                        }
                    }

                    return false;
                };

                $baseName = basename($virtualPath);
                for ($r = $dataStartRow; $r <= $highestRow; $r++) {
                    $accCode = $this->normalizeMjsmLabel((string) ($sheet->getCell("A{$r}")->getValue() ?? ''));

                    $accName = '';
                    foreach (['E', 'F', 'G', 'H', 'I', 'J', 'K', 'B', 'C', 'D'] as $descCol) {
                        $rawDesc = $sheet->getCell("{$descCol}{$r}")->getValue();
                        if (is_string($rawDesc)) {
                            $trimmed = $this->normalizeMjsmLabel($rawDesc);
                            if ($trimmed !== '' && ! is_numeric(str_replace(['.', ',', '-', ' '], '', $trimmed))) {
                                $accName = $trimmed;
                                break;
                            }
                        }
                    }

                    if ($accCode === '' && $accName !== '' && preg_match('/^ho\s*cost\s*prorate/i', $accName) === 1) {
                        $accCode = '6000-03-999';
                    }

                    if (preg_match('/^\d{4}(?:-\d+)*$/', $accCode) !== 1) {
                        continue;
                    }

                    if ($isParentCode($accCode)) {
                        continue;
                    }

                    if ($accName === '') {
                        $accName = "Akun {$accCode}";
                    }

                    $prefix = substr($accCode, 0, 1);
                    $cat = match ($prefix) {
                        '4' => 'revenue',
                        '5' => 'cogs',
                        '8' => 'other_expense',
                        '9' => 'other_income',
                        default => 'opex',
                    };

                    foreach ($deptCols as $colIdx => $entityCode) {
                        $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                        $amt = round($this->cleanIndonesianNumeric($sheet->getCell("{$colLetter}{$r}")->getValue()), 2);
                        if (abs($amt) < 0.01) {
                            continue;
                        }

                        if ($cat === 'revenue') {
                            $totalRev += $amt;
                        } elseif ($cat === 'cogs') {
                            $totalCogs += $amt;
                        } elseif ($cat === 'opex') {
                            $totalOpex += $amt;
                        }

                        if (str_starts_with($accCode, '7000')) {
                            $hasDepresiasi = true;
                        }
                        if ($accCode === '6000-03-002') {
                            $hasSewaGudang = true;
                        }

                        $activeEntities[$entityCode] = true;
                        $this->addAggregated($aggregated, 'ccod', $entityCode, $targetPeriod, 'pnl', $cat, $accCode, $accName, $amt, $baseName);
                    }
                }

                break;
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        if (empty($aggregated)) {
            return null;
        }

        $baseName = basename($virtualPath);
        if ($detectedFilePeriod === null) {
            $detectedFilePeriod = $this->extractPeriodFromFilename($baseName);
        }
        $targetYm = substr($targetPeriod, 0, 7);

        if ($detectedFilePeriod !== null && $detectedFilePeriod !== $targetPeriod) {
            $warnings[] = "Periode pada file {$baseName} terdeteksi {$detectedFilePeriod}, berbeda dari Periode Target {$targetPeriod}. Pastikan dropdown Periode Target sudah sesuai sebelum menyimpan.";
        }

        if (! $hasDepresiasi || ! $hasSewaGudang) {
            $warnings[] = 'Biaya Depresiasi Aset, Biaya Sewa Gudang yang belum final, HO Cost Prorate, & Neraca akhir tetap menunggu laporan Closing resmi.';
        } else {
            $warnings[] = 'Sewa Gudang & Depresiasi cabang sudah termuat; HO Cost Prorate & Neraca akhir tetap menunggu laporan Closing resmi.';
        }

        $entityCount = count($activeEntities);
        $info = [
            "P&L lengkap CCOD ({$entityCount} depo aktif: Omset, Diskon, COGS/HPP, OPEX per COA, & Bunga/Pajak Bank) dimuat langsung dari {$baseName} untuk periode {$targetYm}.",
        ];

        return [
            'mode' => 'ccod',
            'business_unit_code' => 'ccod',
            'period' => $targetPeriod,
            'date_range' => null,
            'files_summary' => [
                "{$baseName}: P&L Accurate CCOD {$entityCount} cabang ({$targetYm}) — Rev Rp ".number_format($totalRev, 0, ',', '.').', COGS Rp '.number_format($totalCogs, 0, ',', '.').', OPEX Rp '.number_format($totalOpex, 0, ',', '.').'.',
            ],
            'info' => $info,
            'warnings' => $warnings,
            'records' => array_values($aggregated),
        ];
    }

    /**
     * Cek hash dan baca berkas HPP horizontal MJSM (ABC/CCOD) bila cocok dengan unit target.
     *
     * @param  array<string, bool>  $seenHashes
     * @param  array<string, float>  $hppTotals
     * @param  array<int, string>  $hppFilenames
     */
    protected function consumeMjsmHppStream(
        string $localPath,
        string $virtualPath,
        string $unitCode,
        array &$seenHashes,
        array &$hppTotals,
        array &$hppFilenames
    ): bool {
        $hash = hash_file('sha256', $localPath);
        if ($hash !== false && isset($seenHashes[$hash])) {
            return false;
        }

        $parsedHpp = $this->tryParseMjsmHppSpreadsheet($localPath, $virtualPath, $unitCode);
        if ($parsedHpp === null) {
            return false;
        }

        if ($hash !== false) {
            $seenHashes[$hash] = true;
        }
        $hppFilenames[] = $parsedHpp['filename'];
        foreach ($parsedHpp['entities'] as $entCode => $amount) {
            $hppTotals[$entCode] = ($hppTotals[$entCode] ?? 0.0) + $amount;
        }

        return true;
    }

    /**
     * Tambahkan baris COGS (kode 5000) dan catatan pratinjau dari berkas HPP ABC/CCOD.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $info
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $salesEntities
     * @param  array<string, float>  $hppTotals
     * @param  array<int, string>  $hppFilenames
     */
    protected function appendMjsmHppToPreview(
        array &$aggregated,
        array &$filesSummary,
        array &$info,
        array &$warnings,
        string $unitCode,
        string $targetPeriod,
        string $targetYm,
        array $salesEntities,
        array $hppTotals,
        array $hppFilenames
    ): void {
        $unitUpper = strtoupper($unitCode);
        ksort($hppTotals);

        if ($hppTotals === []) {
            $warnings[] = $unitCode === 'abc'
                ? 'Data Master ABC hanya berisi Penjualan & Retur Outlet (Pendapatan Usaha DPP). HPP & Biaya Operasional belum tersedia pada arsip ini.'
                : 'Data Master CCOD hanya berisi Penjualan (Pendapatan Usaha DPP). HPP & Biaya Operasional belum tersedia pada arsip ini.';

            return;
        }

        $hppLabel = implode(', ', array_unique($hppFilenames));
        foreach ($hppTotals as $entityCode => $cogsAmt) {
            if (abs($cogsAmt) >= 0.01) {
                $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'cogs', '5000', 'Distributor Buying Price (COGS)', $cogsAmt, "HPP {$unitUpper} ({$targetYm}): {$hppLabel}");
            }
        }

        $hppSum = array_sum($hppTotals);
        $hppDepoCount = count($hppTotals);
        $info[] = "HPP / COGS {$unitUpper} ({$hppDepoCount} depo) dimuat dari {$hppLabel} sebesar Rp ".number_format($hppSum, 0, ',', '.').'.';
        $filesSummary[] = "HPP {$unitUpper} ({$hppLabel}): {$hppDepoCount} depo, total Rp ".number_format($hppSum, 0, ',', '.').'.';

        $missingHppDepos = array_values(array_diff($salesEntities, array_keys($hppTotals)));
        if ($missingHppDepos !== []) {
            $warnings[] = 'Depo dengan omset yang belum tercantum di berkas HPP: '.implode(', ', $missingHppDepos).' (estimasi HPP masih Rp 0).';
        }
        $warnings[] = 'Biaya Operasional (OPEX) & Neraca akhir tetap menunggu laporan Closing resmi.';
    }

    /**
     * Ekstrak HPP/COGS (kode 5000 Distributor Buying Price) per depo dari Excel rekap horizontal MJSM/CCOD.
     *
     * @return array{filename: string, entities: array<string, float>, total: float}|null
     */
    protected function tryParseMjsmHppSpreadsheet(string $localPath, string $virtualPath, string $unitCode): ?array
    {
        $ext = strtolower(pathinfo($virtualPath, PATHINFO_EXTENSION) ?: pathinfo($localPath, PATHINFO_EXTENSION));
        if (! in_array($ext, ['xls', 'xlsx', 'xlsm'], true)) {
            return null;
        }

        // Hindari memuat file Excel besar non-HPP (misal Sales Invoice .xlsx multi-MB)
        if ($ext !== 'xls' && $this->isZipXlsx($localPath)) {
            $firstRow = $this->readFirstRowHeaders($localPath);
            $rowText = strtoupper(implode(' ', array_map('strval', $firstRow)));
            if ($rowText !== '' && ! str_contains($rowText, 'GL ACCOUNT') && ! str_contains($rowText, 'DESCRIPTION')) {
                return null;
            }
        } elseif ($ext === 'xls' && @filesize($localPath) > 5 * 1024 * 1024) {
            return null;
        }

        try {
            $reader = IOFactory::createReaderForFile($localPath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($localPath);
        } catch (\Throwable) {
            return null;
        }

        $sheet = $spreadsheet->getSheet(0);
        $maxRow = min($sheet->getHighestDataRow(), 30);
        $maxColIdx = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 50);

        $headerRowIdx = null;
        $descColIdx = null;
        for ($r = 1; $r <= min($maxRow, 10); $r++) {
            $aUpper = strtoupper(trim((string) $sheet->getCell("A{$r}")->getCalculatedValue()));
            if (! str_contains($aUpper, 'GL ACCOUNT')) {
                continue;
            }
            for ($c = 2; $c <= min($maxColIdx, 5); $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c);
                $labelUpper = strtoupper(trim((string) $sheet->getCell("{$colLetter}{$r}")->getCalculatedValue()));
                if (str_contains($labelUpper, 'DESCRIPTION')) {
                    $headerRowIdx = $r;
                    $descColIdx = $c;
                    break 2;
                }
            }
        }

        if ($headerRowIdx === null || $descColIdx === null) {
            return null;
        }

        $depoCols = [];
        $hasCcodHeader = false;
        for ($c = $descColIdx + 1; $c <= $maxColIdx; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $hdr = trim((string) $sheet->getCell("{$colLetter}{$headerRowIdx}")->getCalculatedValue());
            $hdrUpper = strtoupper($hdr);
            if ($hdr === '' || $hdrUpper === 'TOTAL') {
                continue;
            }
            if (str_contains($hdrUpper, 'CCOD')) {
                $hasCcodHeader = true;
            }
            $depoCols[$colLetter] = $hdr;
        }

        if ($depoCols === []) {
            return null;
        }
        if ($unitCode === 'abc' && $hasCcodHeader) {
            return null;
        }
        if ($unitCode === 'ccod' && ! $hasCcodHeader) {
            return null;
        }

        $descColLetter = Coordinate::stringFromColumnIndex($descColIdx);
        $entities = [];
        $matchedCogsRow = false;

        for ($r = $headerRowIdx + 1; $r <= $maxRow; $r++) {
            $accRaw = $sheet->getCell("A{$r}")->getCalculatedValue();
            $accNorm = is_numeric($accRaw) ? (string) (int) round((float) $accRaw) : preg_replace('/\D+/', '', (string) $accRaw);
            $descUpper = strtoupper(trim((string) $sheet->getCell("{$descColLetter}{$r}")->getCalculatedValue()));

            $isCogsRow = str_starts_with((string) $accNorm, '5000')
                || str_contains($descUpper, 'DISTRIBUTOR BUYING PRICE')
                || str_contains($descUpper, 'COGS');
            if (! $isCogsRow) {
                continue;
            }

            $matchedCogsRow = true;
            foreach ($depoCols as $colLetter => $hdrName) {
                $rawVal = $sheet->getCell("{$colLetter}{$r}")->getCalculatedValue();
                $val = is_numeric($rawVal) ? (float) $rawVal : $this->cleanNumeric($rawVal);
                if (abs($val) < 0.01) {
                    continue;
                }

                $entCode = $unitCode === 'ccod'
                    ? $this->resolveCcodEntityFromPath($hdrName)
                    : $this->resolveAbcEntityFromPath($hdrName);

                $entities[$entCode] = ($entities[$entCode] ?? 0.0) + $val;
            }
        }

        if (! $matchedCogsRow || $entities === []) {
            return null;
        }

        return [
            'filename' => basename($virtualPath),
            'entities' => $entities,
            'total' => array_sum($entities),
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
            'BJR' => 'ABC_BJR', 'BANJARNEGARA' => 'ABC_BJR', 'BANJAR' => 'ABC_BJR',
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
            if (preg_match('/\b(BJR|CLP|CRB|MJG|PKLF?|PWD|PWT|SKA|SKH|SMG|STG|TGLF?|WSB|YOG|BANJAR)\b/', $normalized, $m)) {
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
        $hasRincianDaily = false;
        $hasBankFile = false;
        $auditClosingStock = null;
        $auditStockByCode = [];
        $auditCashTotal = null;
        $auditCashByCode = [];
        $auditFileName = null;
        $bankClosingByCode = [];
        $priorGajiPaid = 0.0;
        $priorGudangPaid = 0.0;
        $channelTotals = ['edc' => 0.0, 'link' => 0.0, 'gopay' => 0.0, 'shoppefood' => 0.0, 'setor' => 0.0];

        $fileMeta = [];
        foreach ($files as $file) {
            $reader = IOFactory::createReaderForFile($file['path']);
            $sheetNames = $reader->listWorksheetNames($file['path']);
            $upperSheets = array_map(fn (string $s): string => strtoupper(trim($s)), $sheetNames);
            if ($this->isDkkRincianDailySheets($upperSheets)) {
                $hasRincianDaily = true;
            }
            if ($this->isDkkBankSheets($upperSheets)) {
                $hasBankFile = true;
            }
            $fileMeta[] = [
                'file' => $file,
                'sheets' => $sheetNames,
                'upper' => $upperSheets,
            ];
        }

        foreach ($fileMeta as $meta) {
            $path = $meta['file']['path'];
            $name = $meta['file']['name'];
            $sheetNames = $meta['sheets'];
            $upperSheets = $meta['upper'];

            if (in_array('KAS KASIR', $upperSheets, true) && ! $this->isDkkAuditSheets($upperSheets)) {
                $hasKasir = true;
                $targetSheet = $sheetNames[array_search('KAS KASIR', $upperSheets, true)];
                $matched = 0;
                $fromSerial = (float) ExcelDate::PHPToExcel($dateFrom->copy()->startOfDay());
                $toSerial = (float) ExcelDate::PHPToExcel($dateTo->copy()->endOfDay());

                $processKasirRow = function (mixed $rawDate, mixed $rawJenis, mixed $rawMasuk, mixed $rawKeluar) use (
                    $fromSerial,
                    $toSerial,
                    $dateFrom,
                    $dateTo,
                    $targetPeriod,
                    $name,
                    &$aggregated,
                    &$channelTotals,
                    &$matched
                ): void {
                    if (is_numeric($rawDate)) {
                        $numDate = (float) $rawDate;
                        if ($numDate < $fromSerial || $numDate > $toSerial) {
                            return;
                        }
                    } else {
                        $dt = $this->parseFlexibleDate($rawDate);
                        if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                            return;
                        }
                    }

                    $jenis = strtolower(trim((string) $rawJenis));
                    $masuk = $this->cleanNumeric($rawMasuk);
                    $keluar = $this->cleanNumeric($rawKeluar);

                    if ($jenis === 'pemasukan' && $masuk > 0) {
                        $matched++;
                        $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'revenue', '4000-01', 'Omset Kasir Café DKK (Sementara)', $masuk, "Kas Kasir: {$name}");
                    } elseif (isset($channelTotals[$jenis]) && $keluar > 0) {
                        $channelTotals[$jenis] += $keluar;
                    }
                };

                if ($this->isZipXlsx($path)) {
                    $this->streamXlsxSheet($path, function (array $row, int $rn) use ($processKasirRow): bool {
                        if ($rn >= 2) {
                            $processKasirRow($row[0] ?? null, $row[1] ?? '', $row[2] ?? 0, $row[3] ?? 0);
                        }

                        return true;
                    }, $targetSheet);
                } else {
                    $ws = $this->loadSingleSheetReadOnly($path, $targetSheet);
                    for ($r = 2; $r <= $ws->getHighestDataRow(); $r++) {
                        $processKasirRow(
                            $ws->getCell('A'.$r)->getValue(),
                            $ws->getCell('B'.$r)->getValue(),
                            $this->readSheetNumeric($ws, 'C'.$r),
                            $this->readSheetNumeric($ws, 'D'.$r)
                        );
                    }
                }

                $filesSummary[] = "{$name} [{$targetSheet}]: {$matched} transaksi pemasukan kasir ({$dateFrom->format('d M')} – {$dateTo->format('d M Y')})";
            } elseif (in_array('KAS BESAR', $upperSheets, true) && ! in_array('PENDAPATAN', $upperSheets, true)) {
                $targetSheet = $sheetNames[array_search('KAS BESAR', $upperSheets, true)];
                $matchedExp = 0;
                $fromSerial = (float) ExcelDate::PHPToExcel($dateFrom->copy()->startOfDay());
                $toSerial = (float) ExcelDate::PHPToExcel($dateTo->copy()->endOfDay());

                $processKbRow = function (mixed $rawDate, mixed $rawKet, mixed $rawType, mixed $rawKredit) use (
                    $fromSerial,
                    $toSerial,
                    $dateFrom,
                    $dateTo,
                    $targetPeriod,
                    $name,
                    &$aggregated,
                    &$matchedExp
                ): void {
                    if (is_numeric($rawDate)) {
                        $numDate = (float) $rawDate;
                        if ($numDate < $fromSerial || $numDate > $toSerial) {
                            return;
                        }
                    } else {
                        $dt = $this->parseFlexibleDate($rawDate);
                        if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                            return;
                        }
                    }

                    $ket = trim((string) $rawKet);
                    $type = strtolower(trim((string) $rawType));
                    $kredit = $this->cleanNumeric($rawKredit);

                    if ($kredit <= 0 || str_contains($type, 'setor') || str_contains($type, 'kas ') || str_contains(strtolower($ket), 'setor') || str_contains(strtolower($ket), 'kas belanja')) {
                        return;
                    }

                    $matchedExp++;
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6000-09', 'Biaya Kas Besar Café DKK (Sementara)', $kredit, "Kas Besar: {$name}");
                };

                if ($this->isZipXlsx($path)) {
                    $this->streamXlsxSheet($path, function (array $row, int $rn) use ($processKbRow): bool {
                        if ($rn >= 7) {
                            $processKbRow($row[0] ?? null, $row[1] ?? '', $row[3] ?? '', $row[5] ?? 0);
                        }

                        return true;
                    }, $targetSheet);
                } else {
                    $ws = $this->loadSingleSheetReadOnly($path, $targetSheet);
                    for ($r = 7; $r <= $ws->getHighestDataRow(); $r++) {
                        $processKbRow(
                            $ws->getCell('A'.$r)->getValue(),
                            $ws->getCell('B'.$r)->getValue(),
                            $ws->getCell('D'.$r)->getValue(),
                            $this->readSheetNumeric($ws, 'F'.$r)
                        );
                    }
                }

                $filesSummary[] = "{$name} [{$targetSheet}]: {$matchedExp} transaksi biaya kas besar non-setoran";
            } elseif ($this->isDkkRincianDailySheets($upperSheets)) {
                $filesSummary[] = $this->parseDkkBelanjaDailySummary($path, $name, $sheetNames, $upperSheets, $targetPeriod, $dateFrom, $dateTo, $aggregated);
            } elseif (in_array('DAILY', $upperSheets, true) && in_array('00', $upperSheets, true)) {
                if ($hasRincianDaily) {
                    $info[] = "{$name} otomatis dilewati karena RINCIAN BULANAN BELANJA DAILY sudah disertakan (mencegah dobel).";
                } else {
                    $filesSummary[] = $this->parseDkkRawDailySheet($path, $name, $sheetNames, $upperSheets, $targetPeriod, $dateFrom, $dateTo, $aggregated);
                }
            } elseif ($this->isDkkGudangBesarSheets($upperSheets)) {
                $filesSummary[] = $this->parseDkkGudangBesarFiles($path, $name, $sheetNames, $upperSheets, $targetPeriod, $dateFrom, $dateTo, $aggregated);
            } elseif ($this->isDkkAuditSheets($upperSheets)) {
                $auditRes = $this->parseDkkAuditStockSheet($path, $sheetNames, $upperSheets);
                $auditClosingStock = $auditRes['stock_total'];
                $auditStockByCode = $auditRes['stock_by_code'];
                $auditCashTotal = $auditRes['cash_total'];
                $auditCashByCode = $auditRes['cash_by_code'];
                $auditFileName = $name;
                $filesSummary[] = "{$name}: Stok akhir teraudit Rp ".number_format($auditClosingStock, 0, ',', '.').', Kas teraudit Rp '.number_format($auditCashTotal, 0, ',', '.');
            } elseif ($this->isDkkBankSheets($upperSheets)) {
                $bankRes = $this->parseDkkBankMutationFile($path, $name, $sheetNames, $targetPeriod, $dateFrom, $dateTo, $aggregated);
                $filesSummary[] = $bankRes['summary'];
                $bankClosingByCode = array_replace($bankClosingByCode, $bankRes['bank_closing_by_code']);
                $priorGajiPaid += $bankRes['prior_gaji_paid'];
                $priorGudangPaid += $bankRes['prior_gudang_paid'];
                if ($bankRes['prior_debt_skipped'] > 0) {
                    $info[] = "{$name}: Pelunasan hutang bulan sebelumnya (Gaji/Gudang Besar) sebesar Rp ".number_format($bankRes['prior_debt_skipped'], 0, ',', '.').' otomatis dikecualikan agar tidak dobel.';
                }
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai berkas Café DKK dan dilewati.";
            }
        }

        if ($auditClosingStock !== null) {
            $prevPeriod = Carbon::parse($targetPeriod)->subMonth()->format('Y-m-d');
            $openingStock = (float) GlobalFinancialRecord::query()
                ->where('business_unit_code', 'dkk')
                ->whereDate('period', $prevPeriod)
                ->where('report_type', 'balance_sheet')
                ->whereIn('account_code', ['1014', '1015'])
                ->sum('amount');

            if ($openingStock > 0) {
                $stockAdj = round($openingStock - $auditClosingStock, 2);
                if (abs($stockAdj) >= 0.01) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'cogs', '5000-03', 'Penyesuaian Persediaan (Stok Awal - Stok Akhir Audit)', $stockAdj, "Audit Stok ({$auditFileName})");
                }
                $info[] = 'Penyesuaian HPP Persediaan: Stok Awal Okt Rp '.number_format($openingStock, 0, ',', '.').' − Stok Akhir Audit Rp '.number_format($auditClosingStock, 0, ',', '.').' = Rp '.number_format($stockAdj, 0, ',', '.');
            } else {
                $info[] = 'Stok Akhir Audit terdeteksi Rp '.number_format($auditClosingStock, 0, ',', '.').' (penyesuaian stok HPP dilewati karena Neraca bulan sebelumnya belum ada di database).';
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

        if ($hasBankFile) {
            $warnings[] = 'Hutang Gaji Staf & Hutang Tagihan Gudang Besar akrual akhir bulan (jika belum dibayar pada bulan berjalan) tetap menunggu closing final di PNL 2026.xlsx.';
        } else {
            $warnings[] = 'Mutasi Bank DKK.xlsx tidak diunggah — biaya listrik/gaji transfer bank belum termasuk.';
        }

        if (! empty($aggregated)) {
            $this->appendDkkTempBalanceSheet($aggregated, $targetPeriod, [
                'audit_stock_by_code' => $auditStockByCode,
                'audit_cash_by_code' => $auditCashByCode,
                'bank_closing_by_code' => $bankClosingByCode,
                'prior_gaji_paid' => $priorGajiPaid,
                'prior_gudang_paid' => $priorGudangPaid,
            ], $warnings);
        }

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

    protected function loadSingleSheetReadOnly(string $path, string $sheetName): Worksheet
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        if (method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly([$sheetName]);
        }

        return $reader->load($path)->getSheetByName($sheetName) ?? $reader->load($path)->getSheet(0);
    }

    /**
     * @param  array<int, string>  $upperSheets
     */
    protected function isDkkRincianDailySheets(array $upperSheets): bool
    {
        return in_array('BAR', $upperSheets, true) && in_array('DAPUR', $upperSheets, true) && in_array('OVERHEAD', $upperSheets, true);
    }

    /**
     * @param  array<int, string>  $upperSheets
     */
    protected function isDkkGudangBesarSheets(array $upperSheets): bool
    {
        return in_array('BAHAN BAKU', $upperSheets, true) && in_array('GELATO', $upperSheets, true) && in_array('OTHER', $upperSheets, true);
    }

    /**
     * @param  array<int, string>  $upperSheets
     */
    protected function isDkkAuditSheets(array $upperSheets): bool
    {
        return in_array('STOK GUDANG DKK', $upperSheets, true) || in_array('STOK KITCHEN', $upperSheets, true);
    }

    /**
     * @param  array<int, string>  $upperSheets
     */
    protected function isDkkBankSheets(array $upperSheets): bool
    {
        foreach ($upperSheets as $s) {
            if (str_contains($s, 'IVAN D. BCA') || str_contains($s, 'EDC BTN')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Baca RINCIAN BULANAN BELANJA DAILY (kolom kas harian B..E agar tidak dobel dengan transfer bank).
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<int, string>  $upperSheets
     * @param  array<string, array<string, mixed>>  $aggregated
     */
    protected function parseDkkBelanjaDailySummary(
        string $path,
        string $name,
        array $sheetNames,
        array $upperSheets,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated
    ): string {
        $ss = IOFactory::load($path);
        $cogsTotal = 0.0;
        $opexTotal = 0.0;
        $rowsCount = 0;

        foreach ($sheetNames as $idx => $sName) {
            $uName = $upperSheets[$idx];
            if (! in_array($uName, ['BAR', 'DAPUR', 'LAIN-LAIN', 'ATK', 'OVERHEAD'], true)) {
                continue;
            }
            $ws = $ss->getSheetByName($sName);
            if (! $ws) {
                continue;
            }

            $isCogs = in_array($uName, ['BAR', 'DAPUR'], true);
            for ($r = 5; $r <= $ws->getHighestDataRow(); $r++) {
                $dt = $this->parseFlexibleDate($ws->getCell('B'.$r)->getValue());
                if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                    continue;
                }
                $item = trim((string) $ws->getCell('C'.$r)->getValue());
                if ($item === '' || stripos($item, 'total') !== false) {
                    continue;
                }
                $amt = $this->readSheetNumeric($ws, 'E'.$r);
                if ($amt <= 0) {
                    continue;
                }
                $rowsCount++;
                if ($isCogs) {
                    $cogsTotal += $amt;
                } else {
                    $opexTotal += $amt;
                }
            }
        }

        if ($cogsTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'cogs', '5000-02', 'Belanja Pasar/Daily Bar & Dapur (Sementara)', $cogsTotal, "Belanja Daily: {$name}");
        }
        if ($opexTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6000-10', 'Biaya Belanja Daily (Lain-lain, ATK, Overhead)', $opexTotal, "Belanja Daily: {$name}");
        }

        return "{$name}: {$rowsCount} item belanja harian (Bahan Rp ".number_format($cogsTotal, 0, ',', '.').', Biaya Rp '.number_format($opexTotal, 0, ',', '.').')';
    }

    /**
     * Fallback pembacaan Daily mentah jika RINCIAN BULANAN BELANJA DAILY tidak diunggah.
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<int, string>  $upperSheets
     * @param  array<string, array<string, mixed>>  $aggregated
     */
    protected function parseDkkRawDailySheet(
        string $path,
        string $name,
        array $sheetNames,
        array $upperSheets,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated
    ): string {
        $ss = IOFactory::load($path);
        $s00 = $ss->getSheetByName($sheetNames[array_search('00', $upperSheets, true)]);
        $sDaily = $ss->getSheetByName($sheetNames[array_search('DAILY', $upperSheets, true)]);

        $groupLookup = [];
        if ($s00) {
            for ($r = 3; $r <= $s00->getHighestDataRow(); $r++) {
                $id = trim((string) $s00->getCell('B'.$r)->getValue());
                $grp = strtoupper(trim((string) $s00->getCell('D'.$r)->getValue()));
                if ($id !== '' && $grp !== '') {
                    $groupLookup[$id] = $grp;
                }
            }
        }

        $cogsTotal = 0.0;
        $opexTotal = 0.0;
        $rowsCount = 0;

        if ($sDaily) {
            for ($r = 5; $r <= $sDaily->getHighestDataRow(); $r++) {
                $dt = $this->parseFlexibleDate($sDaily->getCell('B'.$r)->getValue());
                if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                    continue;
                }
                $id = trim((string) $sDaily->getCell('C'.$r)->getValue());
                $grp = $groupLookup[$id] ?? strtoupper(trim((string) $sDaily->getCell('E'.$r)->getValue()));
                if ($grp === '-' || $grp === 'KAS') {
                    continue;
                }
                $amt = $this->readSheetNumeric($sDaily, 'I'.$r);
                if ($amt <= 0) {
                    $amt = $this->readSheetNumeric($sDaily, 'F'.$r) * $this->readSheetNumeric($sDaily, 'G'.$r);
                }
                if ($amt <= 0) {
                    continue;
                }
                $rowsCount++;
                if (in_array($grp, ['BAR', 'DAPUR'], true)) {
                    $cogsTotal += $amt;
                } else {
                    $opexTotal += $amt;
                }
            }
        }

        if ($cogsTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'cogs', '5000-02', 'Belanja Pasar/Daily Bar & Dapur (Sementara)', $cogsTotal, "Daily: {$name}");
        }
        if ($opexTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6000-10', 'Biaya Belanja Daily (Lain-lain, ATK, Overhead)', $opexTotal, "Daily: {$name}");
        }

        return "{$name} [DAILY]: {$rowsCount} transaksi (Bahan Rp ".number_format($cogsTotal, 0, ',', '.').', Biaya Rp '.number_format($opexTotal, 0, ',', '.').')';
    }

    /**
     * Baca RINCIAN BULANAN GUDANG BESAR (Bahan Baku & Gelato -> HPP; Other -> Biaya Packing Resto).
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<int, string>  $upperSheets
     * @param  array<string, array<string, mixed>>  $aggregated
     */
    protected function parseDkkGudangBesarFiles(
        string $path,
        string $name,
        array $sheetNames,
        array $upperSheets,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated
    ): string {
        $ss = IOFactory::load($path);
        $bahanTotal = 0.0;
        $otherTotal = 0.0;
        $rowsCount = 0;

        foreach ([
            ['sheet' => 'BAHAN BAKU', 'dateCol' => 'C', 'itemCol' => 'D', 'amtCol' => 'G', 'target' => 'cogs'],
            ['sheet' => 'GELATO', 'dateCol' => 'B', 'itemCol' => 'C', 'amtCol' => 'F', 'target' => 'cogs'],
            ['sheet' => 'OTHER', 'dateCol' => 'B', 'itemCol' => 'C', 'amtCol' => 'F', 'target' => 'other'],
        ] as $cfg) {
            $idx = array_search($cfg['sheet'], $upperSheets, true);
            if ($idx === false) {
                continue;
            }
            $ws = $ss->getSheetByName($sheetNames[$idx]);
            if (! $ws) {
                continue;
            }
            for ($r = 5; $r <= $ws->getHighestDataRow(); $r++) {
                $dt = $this->parseFlexibleDate($ws->getCell($cfg['dateCol'].$r)->getValue());
                if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                    continue;
                }
                $item = trim((string) $ws->getCell($cfg['itemCol'].$r)->getValue());
                if ($item === '' || stripos($item, 'total') !== false) {
                    continue;
                }
                $amt = $this->readSheetNumeric($ws, $cfg['amtCol'].$r);
                if ($amt <= 0) {
                    continue;
                }
                $rowsCount++;
                if ($cfg['target'] === 'cogs') {
                    $bahanTotal += $amt;
                } else {
                    $otherTotal += $amt;
                }
            }
        }

        if ($bahanTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'cogs', '5000-01', 'Belanja Gudang Besar (Bahan Baku & Gelato)', $bahanTotal, "Gudang Besar: {$name}");
        }
        if ($otherTotal > 0) {
            $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6090', 'Biaya Packing dan Perlengkapan Resto (Gudang Besar)', $otherTotal, "Gudang Besar: {$name}");
        }

        return "{$name}: {$rowsCount} item Gudang Besar (Bahan Rp ".number_format($bahanTotal, 0, ',', '.').', Packing Rp '.number_format($otherTotal, 0, ',', '.').')';
    }

    /**
     * Baca Laporan Hasil Audit DKK (nilai stok akhir & kas fisik tanpa memuat sheet Foto).
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<int, string>  $upperSheets
     * @return array{stock_total: float, cash_total: float}
     */
    protected function parseDkkAuditStockSheet(string $path, array $sheetNames, array $upperSheets): array
    {
        $wantedUpper = ['STOK GUDANG DKK', 'STOK KITCHEN', 'STOK BAR', 'STOK GELATO', 'KAS KASIR', 'KAS DIREKSI', 'KAS BELANJA', 'KAS ROKOK'];
        $loadOnly = [];
        foreach ($sheetNames as $idx => $sName) {
            if (in_array($upperSheets[$idx], $wantedUpper, true)) {
                $loadOnly[] = $sName;
            }
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        if (! empty($loadOnly) && method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly($loadOnly);
        }
        $ss = $reader->load($path);

        $stockGudang = 0.0;
        $stockTotal = 0.0;
        if (($idx = array_search('STOK GUDANG DKK', $upperSheets, true)) !== false && ($ws = $ss->getSheetByName($sheetNames[$idx]))) {
            for ($r = 7; $r <= $ws->getHighestDataRow(); $r++) {
                $item = trim((string) $ws->getCell('B'.$r)->getValue());
                if ($item === '' || stripos($item, 'mengetahui') !== false) {
                    continue;
                }
                $price = $this->readSheetNumeric($ws, 'F'.$r);
                $qty = $this->readSheetNumeric($ws, 'H'.$r) ?: $this->readSheetNumeric($ws, 'G'.$r);
                if ($price > 0 && $qty > 0) {
                    $lineVal = $price * $qty;
                    $stockGudang += $lineVal;
                    $stockTotal += $lineVal;
                }
            }
        }

        if (($idx = array_search('STOK KITCHEN', $upperSheets, true)) !== false && ($ws = $ss->getSheetByName($sheetNames[$idx]))) {
            for ($r = 6; $r <= $ws->getHighestDataRow(); $r++) {
                $item = trim((string) $ws->getCell('B'.$r)->getValue());
                $amt = $this->readSheetNumeric($ws, 'G'.$r);
                if ($item !== '' && stripos($item, 'total') === false && $amt > 0) {
                    $stockTotal += $amt;
                }
            }
        }

        foreach ([['sheet' => 'STOK BAR', 'col' => 'I', 'itemCol' => 'D'], ['sheet' => 'STOK GELATO', 'col' => 'F', 'itemCol' => 'B']] as $cfg) {
            if (($idx = array_search($cfg['sheet'], $upperSheets, true)) !== false && ($ws = $ss->getSheetByName($sheetNames[$idx]))) {
                $maxR = $ws->getHighestDataRow();
                $totalCell = $this->readSheetNumeric($ws, $cfg['col'].$maxR);
                if ($totalCell > 0 && trim((string) $ws->getCell($cfg['itemCol'].$maxR)->getValue()) === '') {
                    $stockTotal += $totalCell;
                } else {
                    for ($r = 5; $r <= $maxR; $r++) {
                        $item = trim((string) $ws->getCell($cfg['itemCol'].$r)->getValue());
                        $amt = $this->readSheetNumeric($ws, $cfg['col'].$r);
                        if ($item !== '' && stripos($item, 'total') === false && $amt > 0) {
                            $stockTotal += $amt;
                        }
                    }
                }
            }
        }

        $cashTotal = 0.0;
        $cashByCode = ['1001' => 0.0, '1002' => 0.0, '1003' => 0.0];
        $hasAuditCash = false;
        foreach (['KAS KASIR', 'KAS DIREKSI', 'KAS BELANJA', 'KAS ROKOK'] as $kUpper) {
            if (($idx = array_search($kUpper, $upperSheets, true)) !== false && ($ws = $ss->getSheetByName($sheetNames[$idx]))) {
                for ($r = 35; $r <= min(50, $ws->getHighestDataRow()); $r++) {
                    $lbl = strtolower(trim((string) $ws->getCell('D'.$r)->getValue()));
                    if (str_contains($lbl, 'total phisik')) {
                        $val = $this->readSheetNumeric($ws, 'K'.$r);
                        $hasAuditCash = true;
                        $cashTotal += $val;
                        $targetCode = match ($kUpper) {
                            'KAS KASIR' => '1001',
                            'KAS BELANJA' => '1002',
                            default => '1003',
                        };
                        $cashByCode[$targetCode] += $val;
                        break;
                    }
                }
            }
        }

        return [
            'stock_total' => round($stockTotal, 2),
            'stock_by_code' => [
                '1014' => round($stockGudang, 2),
                '1015' => round(max(0.0, $stockTotal - $stockGudang), 2),
            ],
            'cash_total' => round($cashTotal, 2),
            'cash_by_code' => $hasAuditCash ? array_map(fn (float $v): float => round($v, 2), $cashByCode) : [],
        ];
    }

    /**
     * Baca Mutasi Bank DKK.xlsx (hanya sheet aktif, kecualikan transfer internal & pelunasan hutang bulan lalu).
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<string, array<string, mixed>>  $aggregated
     * @return array{summary: string, prior_debt_skipped: float, prior_gaji_paid: float, prior_gudang_paid: float, bank_closing_by_code: array<string, float>}
     */
    protected function parseDkkBankMutationFile(
        string $path,
        string $name,
        array $sheetNames,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated
    ): array {
        $activeTargets = [];
        foreach ($sheetNames as $sName) {
            $u = strtoupper($sName);
            if (str_contains($u, 'IVAN D. BCA') || str_contains($u, 'EDC BCA') || str_contains($u, 'EDC BTN') || $u === 'BRI') {
                $activeTargets[] = $sName;
            }
        }

        $prevMonthId = strtolower(Carbon::parse($targetPeriod)->subMonth()->locale('id')->translatedFormat('F'));
        $fromSerial = (float) ExcelDate::PHPToExcel($dateFrom->copy()->startOfDay());
        $toSerial = (float) ExcelDate::PHPToExcel($dateTo->copy()->endOfDay());
        $priorDebtSkipped = 0.0;
        $priorGajiPaid = 0.0;
        $priorGudangPaid = 0.0;
        $bankClosingByCode = [];
        $txCount = 0;

        $resolveDkkBankCode = static function (string $sName): ?string {
            $u = strtoupper($sName);

            return match (true) {
                str_contains($u, 'IVAN D. BCA') => '1004',
                str_contains($u, 'EDC BCA (888)') => '1005',
                str_contains($u, 'EDC BCA (788)') => '1006',
                str_contains($u, 'EDC BTN') => '1007',
                $u === 'BRI' => '1009',
                default => null,
            };
        };

        $handleSheetRows = function (string $sName, callable $iterateRows) use (
            $name,
            $targetPeriod,
            $dateFrom,
            $dateTo,
            $fromSerial,
            $toSerial,
            $prevMonthId,
            $resolveDkkBankCode,
            &$priorDebtSkipped,
            &$priorGajiPaid,
            &$priorGudangPaid,
            &$bankClosingByCode,
            &$txCount,
            &$aggregated
        ): void {
            $debIdx = 3; // D
            $kreIdx = 4; // E
            $saldoIdx = 5; // F
            $hasCatCol = true;
            $targetBankCode = $resolveDkkBankCode($sName);

            $iterateRows(function (array $row, int $rn) use (
                $sName,
                $name,
                $targetPeriod,
                $dateFrom,
                $dateTo,
                $fromSerial,
                $toSerial,
                $prevMonthId,
                $targetBankCode,
                &$debIdx,
                &$kreIdx,
                &$saldoIdx,
                &$hasCatCol,
                &$priorDebtSkipped,
                &$priorGajiPaid,
                &$priorGudangPaid,
                &$bankClosingByCode,
                &$txCount,
                &$aggregated
            ): void {
                if ($rn <= 4) {
                    foreach ($row as $colIdx => $cellVal) {
                        $label = strtoupper(trim((string) $cellVal));
                        if ($label === 'DEBIT' || $label === 'DEBET') {
                            $debIdx = (int) $colIdx;
                            $hasCatCol = $debIdx >= 3;
                        } elseif ($label === 'KREDIT') {
                            $kreIdx = (int) $colIdx;
                        } elseif ($label === 'SALDO') {
                            $saldoIdx = (int) $colIdx;
                        }
                    }

                    return;
                }

                $rawDate = $row[0] ?? null;
                if ($rawDate === null || $rawDate === '') {
                    return;
                }
                if (is_numeric($rawDate)) {
                    $numDate = (float) $rawDate;
                    if ($numDate < $fromSerial || $numDate > $toSerial) {
                        return;
                    }
                } else {
                    $dt = $this->parseFlexibleDate($rawDate);
                    if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                        return;
                    }
                }

                $ket = trim((string) ($row[1] ?? ''));
                $ketLow = strtolower($ket);
                $cat = $hasCatCol ? strtoupper(trim((string) ($row[2] ?? ''))) : '';
                $catLow = strtolower($cat);

                $deb = $this->cleanNumeric($row[$debIdx] ?? 0);
                $kre = $this->cleanNumeric($row[$kreIdx] ?? 0);
                $rawSaldo = $row[$saldoIdx] ?? null;
                if ($targetBankCode !== null && $rawSaldo !== null && $rawSaldo !== '' && ($deb > 0 || $kre > 0 || is_numeric($rawSaldo))) {
                    $bankClosingByCode[$targetBankCode] = round($this->cleanNumeric($rawSaldo), 2);
                }

                if (in_array($cat, ['SETORAN DARI KAS BESAR', 'PEMINDAHAN', 'KAS', '-/+', 'SHOPEEPAY', 'GRAB', 'GOPAY'], true)
                    || str_contains($ketLow, 'bca finance')
                    || str_starts_with($ketLow, 'setor')) {
                    return;
                }

                if ($kre > 0 && $prevMonthId !== '' && (str_contains($catLow, $prevMonthId) || str_contains($ketLow, $prevMonthId))
                    && (str_contains($catLow, 'gaji') || str_contains($catLow, 'gudang besar'))) {
                    $priorDebtSkipped += $kre;
                    if (str_contains($catLow, 'gaji')) {
                        $priorGajiPaid += $kre;
                    } else {
                        $priorGudangPaid += $kre;
                    }

                    return;
                }

                if ($deb > 0 && ($cat === 'PENDAPATAN' || ($cat === 'BANK' && ! str_contains($ketLow, 'kr otomatis')) || (! $hasCatCol && str_contains($ketLow, 'bunga')))) {
                    $txCount++;
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'other_income', '9001', 'Pendapatan Bunga & Lain-lain Bank (Sementara)', $deb, "Bank ({$sName}): {$name}");
                }

                if ($kre <= 0) {
                    return;
                }

                // Abaikan mutasi tanpa kategori (umumnya settlement/pemindahan antar rekening EDC) kecuali adm/pajak bank eksplisit
                if ($cat === '' && ! str_starts_with($ketLow, 'biaya adm') && ! str_starts_with($ketLow, 'biaya transfer') && ! str_starts_with($ketLow, 'pajak bunga')) {
                    return;
                }

                $txCount++;
                if (str_contains($catLow, 'lpg') || str_contains($catLow, 'telor') || str_contains($ketLow, 'lpg') || str_contains($ketLow, 'telor') || str_contains($ketLow, 'monin')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'cogs', '5000-02', 'Belanja Bahan Bank (LPG, Telor, Monin)', $kre, "Bank ({$sName}): {$name}");
                } elseif (str_contains($catLow, 'gaji')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6001', 'Biaya Gaji Staf Bank (Sementara)', $kre, "Bank ({$sName}): {$name}");
                } elseif (str_contains($catLow, 'thr')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6007', 'Biaya Tabungan THR 2027 (Sementara)', $kre, "Bank ({$sName}): {$name}");
                } elseif (str_contains($ketLow, 'listrik')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6004', 'Biaya Listrik Bank (Sementara)', $kre, "Bank ({$sName}): {$name}");
                } elseif ($cat === 'BANK' || str_starts_with($ketLow, 'biaya adm') || str_starts_with($ketLow, 'pajak bunga')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6005', 'Biaya Administrasi Bank (Sementara)', $kre, "Bank ({$sName}): {$name}");
                } elseif (str_contains($catLow, 'biaya')) {
                    $this->addAggregated($aggregated, 'dkk', 'DKK', $targetPeriod, 'pnl', 'opex', '6005', 'Biaya Operasional Bank (Sementara)', $kre, "Bank ({$sName}): {$name}");
                }
            });
        };

        $isXlsx = $this->isZipXlsx($path);
        $fallbackSs = null;
        if (! $isXlsx) {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            if (! empty($activeTargets) && method_exists($reader, 'setLoadSheetsOnly')) {
                $reader->setLoadSheetsOnly($activeTargets);
            }
            $fallbackSs = $reader->load($path);
        }

        foreach ($activeTargets as $sName) {
            if ($isXlsx) {
                $handleSheetRows($sName, function (callable $rowCb) use ($path, $sName): void {
                    $this->streamXlsxSheet($path, function (array $row, int $rn) use ($rowCb): bool {
                        $rowCb($row, $rn);

                        return true;
                    }, $sName);
                });
            } elseif ($fallbackSs && ($ws = $fallbackSs->getSheetByName($sName))) {
                $handleSheetRows($sName, function (callable $rowCb) use ($ws): void {
                    $maxR = $ws->getHighestDataRow();
                    for ($r = 1; $r <= $maxR; $r++) {
                        $rowArr = [];
                        for ($c = 1; $c <= 8; $c++) {
                            $col = Coordinate::stringFromColumnIndex($c);
                            $rowArr[$c - 1] = $this->readSheetCellFast($ws, $col.$r);
                        }
                        $rowCb($rowArr, $r);
                    }
                });
            }
        }

        return [
            'summary' => "{$name}: {$txCount} transaksi biaya/pendapatan bank terproses",
            'prior_debt_skipped' => $priorDebtSkipped,
            'prior_gaji_paid' => $priorGajiPaid,
            'prior_gudang_paid' => $priorGudangPaid,
            'bank_closing_by_code' => $bankClosingByCode,
        ];
    }

    /**
     * Muat saldo carry-forward Neraca periode sebelumnya dan helper pembaru baris Neraca Sementara.
     *
     * @return array{
     *   used_carry_forward: bool,
     *   rows: array<int, array{category: string, account_code: ?string, account_name: string, amount: float, notes: string}>
     * }
     */
    protected function loadCarryForwardBalanceSheetRows(string $unitCode, string $targetPeriod, string $notes): array
    {
        $prevPeriod = GlobalFinancialRecord::query()
            ->where('business_unit_code', $unitCode)
            ->where('report_type', 'balance_sheet')
            ->whereDate('period', '<', $targetPeriod)
            ->orderByDesc('period')
            ->value('period');

        if (! $prevPeriod) {
            return ['used_carry_forward' => false, 'rows' => []];
        }

        $prevQuery = GlobalFinancialRecord::query()
            ->where('business_unit_code', $unitCode)
            ->where('report_type', 'balance_sheet')
            ->whereDate('period', $prevPeriod)
            ->orderBy('id');

        $prevRows = (clone $prevQuery)
            ->where('status', '!=', 'running')
            ->whereIn('source_type', ['excel_upload', 'database_sync', 'api'])
            ->get();

        if ($prevRows->isEmpty()) {
            $prevRows = $prevQuery->get();
        }

        if ($prevRows->isEmpty()) {
            return ['used_carry_forward' => false, 'rows' => []];
        }

        $rows = [];
        foreach ($prevRows as $row) {
            $rows[] = [
                'category' => (string) $row->category,
                'account_code' => $row->account_code !== null && trim((string) $row->account_code) !== '' ? trim((string) $row->account_code) : null,
                'account_name' => (string) $row->account_name,
                'amount' => (float) $row->amount,
                'notes' => $notes,
            ];
        }

        return ['used_carry_forward' => true, 'rows' => $rows];
    }

    /**
     * Sesuaikan (delta) atau set nilai akun Neraca berdasarkan kode/nama tanpa membuat akun penyeimbang fiktif.
     *
     * @param  array<int, array{category: string, account_code: ?string, account_name: string, amount: float, notes: string}>  $bsRows
     */
    protected function mutateTempBsRow(
        array &$bsRows,
        string $category,
        string $accountCode,
        string $fallbackName,
        float $value,
        bool $isDelta,
        string $notes,
        bool $disambiguateByName = false
    ): void {
        if ($isDelta && abs($value) < 0.001) {
            return;
        }

        $targetCat = strtolower($category);
        $targetCode = strtoupper(trim($accountCode));
        $targetNameNorm = strtolower(trim($fallbackName));
        foreach ($bsRows as $idx => $row) {
            if (strtolower($row['category']) !== $targetCat) {
                continue;
            }
            $rowCode = strtoupper(trim((string) ($row['account_code'] ?? '')));
            $rowNameNorm = strtolower(trim((string) ($row['account_name'] ?? '')));
            if ($disambiguateByName) {
                if (($targetCode === '' || $rowCode === $targetCode) && $rowNameNorm === $targetNameNorm) {
                    $bsRows[$idx]['amount'] = round($isDelta ? ((float) $row['amount'] + $value) : $value, 2);

                    return;
                }

                continue;
            }
            if ($targetCode !== '' && $rowCode === $targetCode) {
                $bsRows[$idx]['amount'] = round($isDelta ? ((float) $row['amount'] + $value) : $value, 2);

                return;
            }
            if ($targetCode === '' && $rowNameNorm === $targetNameNorm) {
                $bsRows[$idx]['amount'] = round($isDelta ? ((float) $row['amount'] + $value) : $value, 2);

                return;
            }
        }

        $bsRows[] = [
            'category' => $targetCat,
            'account_code' => $targetCode !== '' ? $targetCode : null,
            'account_name' => $fallbackName,
            'amount' => round($value, 2),
            'notes' => $notes,
        ];
    }

    /**
     * Susun Neraca Sementara AQUA (MJS) berbasis carry-forward + penjualan bruto DBE + mutasi kas/pajak/piutang BKU.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, array<string, float>>  $aquaBsByPeriod
     * @param  array<int, string>  $warnings
     */
    protected function appendAquaTempBalanceSheet(array &$aggregated, array $aquaBsByPeriod, array &$warnings): void
    {
        $activePeriods = array_values(array_unique(array_map(
            fn (array $r): string => (string) $r['period'],
            $aggregated
        )));
        sort($activePeriods);
        $anyBuilt = false;

        foreach ($activePeriods as $period) {
            $cf = $this->loadCarryForwardBalanceSheetRows('aqua', $period, 'Neraca Sementara AQUA (carry-forward + DBE & BKU-BTU)');
            if (! $cf['used_carry_forward']) {
                continue;
            }

            $anyBuilt = true;
            $bsRows = $cf['rows'];
            $pnlSummary = $this->calculateSummary(array_values(array_filter(
                $aggregated,
                fn (array $r): bool => $r['period'] === $period && ($r['report_type'] ?? 'pnl') === 'pnl'
            )));
            $netProfit = (float) ($pnlSummary['net_profit'] ?? 0.0);

            $m = $aquaBsByPeriod[$period] ?? [];
            $dbeDpp = (float) ($m['dbe_dpp'] ?? 0.0);
            $dbeTax = (float) ($m['dbe_tax'] ?? 0.0);
            $arCollected = (float) ($m['bku_ar_collected'] ?? 0.0);
            $opexOut = (float) ($m['bku_opex_out'] ?? 0.0);
            $taxPaid = (float) ($m['bku_tax_paid'] ?? 0.0);
            $assetPaid = (float) ($m['bku_asset_paid'] ?? 0.0);
            $estimatedCogs = round((float) ($m['estimated_cogs'] ?? 0.0), 2);

            $arDelta = round(($dbeDpp + $dbeTax) - $arCollected, 2);
            $cashDelta = round($arCollected - ($opexOut + $taxPaid + $assetPaid), 2);
            $taxLiabilityDelta = round($dbeTax - $taxPaid, 2);

            $this->mutateTempBsRow($bsRows, 'asset', 'A.2', 'Kas Di Bank', $cashDelta, true, 'Mutasi bersih BKU-BTU');
            $this->mutateTempBsRow($bsRows, 'asset', 'B.1', 'Piutang Dagang Outlet', $arDelta, true, 'Omset bruto DBE dikurangi pelunasan piutang 1301xx BKU');
            if (abs($estimatedCogs) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'asset', 'D.1', 'Persediaan Barang Dagang', -$estimatedCogs, true, 'Estimasi pemakaian persediaan (HPP DBE × Harga Beli)');
            }
            if (abs($assetPaid) >= 0.01) {
                $this->mutateTempBsRow($bsRows, 'asset', 'G.1', 'Fixed Asset dan Penyusutannya', $assetPaid, true, 'Pembelian inventaris 822006 BKU');
            }
            $this->mutateTempBsRow($bsRows, 'liability', 'I', 'Hutang Pajak', $taxLiabilityDelta, true, 'PPN Keluaran DBE dikurangi setoran pajak 3108xx BKU');
            $this->mutateTempBsRow($bsRows, 'equity', '', 'Current Year income/(losses)', $netProfit, true, 'Laba (Rugi) Sementara P&L AQUA');

            foreach ($bsRows as $bsRow) {
                $this->addAggregated(
                    $aggregated,
                    'aqua',
                    'MJS',
                    $period,
                    'balance_sheet',
                    $bsRow['category'],
                    $bsRow['account_code'],
                    $bsRow['account_name'],
                    (float) $bsRow['amount'],
                    $bsRow['notes']
                );
            }
        }

        if ($anyBuilt) {
            $hasEstimatedCogs = collect($aquaBsByPeriod)->sum(fn (array $m): float => (float) ($m['estimated_cogs'] ?? 0.0)) >= 0.01;
            $warnings[] = $hasEstimatedCogs
                ? 'Neraca Sementara AQUA disusun dari saldo bulan lalu + faktur DBE (Piutang & PPN Keluaran) + pemakaian Persediaan D.1 (estimasi HPP) + kas masuk/keluar BKU-BTU (pelunasan piutang 1301xx, pajak 3108xx, inventaris 822006, biaya BKU) + Laba Berjalan. Mutasi Pembelian DO masuk (Hutang Dagang Principal H), Stock Opname akhir, & transfer bank pusat baru lengkap saat Closing resmi.'
                : 'Neraca Sementara AQUA disusun dari saldo bulan lalu + faktur DBE (Piutang & PPN Keluaran) + kas masuk/keluar BKU-BTU (pelunasan piutang 1301xx, pajak 3108xx, inventaris 822006, biaya BKU) + Laba Berjalan. Mutasi pembelian DO/stok akhir ke Pabrik TIV & mutasi transfer kas pusat baru lengkap saat Closing resmi.';
        }
    }

    /**
     * Susun Neraca Sementara Café DKK berbasis carry-forward + Stok/Kas Audit + Saldo Akhir Bank + Pelunasan Hutang.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array{
     *   audit_stock_by_code: array<string, float>,
     *   audit_cash_by_code: array<string, float>,
     *   bank_closing_by_code: array<string, float>,
     *   prior_gaji_paid: float,
     *   prior_gudang_paid: float
     * }  $bsMeta
     * @param  array<int, string>  $warnings
     */
    protected function appendDkkTempBalanceSheet(array &$aggregated, string $targetPeriod, array $bsMeta, array &$warnings): void
    {
        $cf = $this->loadCarryForwardBalanceSheetRows('dkk', $targetPeriod, 'Neraca Sementara Café DKK (carry-forward + audit & mutasi bank)');
        if (! $cf['used_carry_forward']) {
            return;
        }

        $bsRows = $cf['rows'];
        $pnlSummary = $this->calculateSummary(array_values(array_filter(
            $aggregated,
            fn (array $r): bool => $r['period'] === $targetPeriod && ($r['report_type'] ?? 'pnl') === 'pnl'
        )));
        $netProfit = (float) ($pnlSummary['net_profit'] ?? 0.0);

        $stockFallback = ['1014' => 'Stok Gudang', '1015' => 'Stok Bar & Dapur & Gelato'];
        foreach ($bsMeta['audit_stock_by_code'] as $code => $val) {
            $this->mutateTempBsRow($bsRows, 'asset', (string) $code, $stockFallback[(string) $code] ?? "Stok Audit {$code}", (float) $val, false, 'Audit Stok Café DKK');
        }

        $cashFallback = ['1001' => 'Kas Kasir', '1002' => 'Kas Belanja', '1003' => 'Kas Besar'];
        foreach ($bsMeta['audit_cash_by_code'] as $code => $val) {
            $this->mutateTempBsRow($bsRows, 'asset', (string) $code, $cashFallback[(string) $code] ?? "Kas Audit {$code}", (float) $val, false, 'Audit Kas Café DKK');
        }

        $bankFallback = [
            '1004' => 'Bank BCA an Ivan Devianto',
            '1005' => 'Bank BCA an PT Mekar Jetayu Auto Boga',
            '1006' => 'Bank BCA an Ivan Devianto EDC',
            '1007' => 'Bank BTN Ivan Devianto (0003 2015 0038 6446)',
            '1009' => 'BRI Ivan Devianto',
        ];
        foreach ($bsMeta['bank_closing_by_code'] as $code => $val) {
            $this->mutateTempBsRow($bsRows, 'asset', (string) $code, $bankFallback[(string) $code] ?? "Bank {$code}", (float) $val, false, 'Saldo akhir Mutasi Bank DKK');
        }

        if ($bsMeta['prior_gaji_paid'] > 0.001) {
            $this->mutateTempBsRow($bsRows, 'liability', '2001', 'Hutang Gaji', -$bsMeta['prior_gaji_paid'], true, 'Pelunasan Hutang Gaji bulan lalu');
        }
        if ($bsMeta['prior_gudang_paid'] > 0.001) {
            $this->mutateTempBsRow($bsRows, 'liability', '2002', 'Hutang Belanja Gudang Besar', -$bsMeta['prior_gudang_paid'], true, 'Pelunasan Hutang Gudang Besar bulan lalu');
        }

        $periodLabel = Carbon::parse($targetPeriod)->translatedFormat('F Y');
        $this->mutateTempBsRow($bsRows, 'equity', '3099', "Laba {$periodLabel} (Sementara)", $netProfit, false, 'Laba (Rugi) Sementara P&L Café DKK');

        foreach ($bsRows as $bsRow) {
            $this->addAggregated(
                $aggregated,
                'dkk',
                'DKK',
                $targetPeriod,
                'balance_sheet',
                $bsRow['category'],
                $bsRow['account_code'],
                $bsRow['account_name'],
                (float) $bsRow['amount'],
                $bsRow['notes']
            );
        }

        $warnings[] = 'Neraca Sementara Café DKK disusun apa adanya dari saldo bulan lalu + Stok/Kas Audit, saldo akhir 5 rekening aktif Mutasi Bank DKK, pelunasan hutang gaji/gudang lalu, & laba berjalan. Selisih Aktiva vs Pasiva tetap tampil bila masih ada tagihan akrual baru, depresiasi bulanan, atau mutasi rekening campuran.';
    }

    protected function readSheetCellFast(Worksheet $ws, string $coord): mixed
    {
        $cell = $ws->getCell($coord);
        $raw = $cell->getValue();
        if (is_string($raw) && str_starts_with(trim($raw), '=')) {
            $cached = $cell->getOldCalculatedValue();

            return $cached ?? $raw;
        }

        return $raw;
    }

    /**
     * Pratinjau file mentahan Xtrans / MJX:
     * - OA List Galon & SPS (sheet 'Master Data' Omset 4000-* & HPP Borongan 5000-*)
     * - LAP KAS BRI Titie (hanya BIAYA ARMADA, BIAYA UMUM, CLAIM, ADM, TAX — skip duplikat borongan rute & transfer KAS KECIL)
     * - LAP KAS KECIL (hanya kolom Keluar K — skip masuk/reimburse dari BRI)
     *
     * @param  array<int, array{path: string, name: string}>  $files
     * @return array<string, mixed>
     */
    protected function previewXtransFiles(array $files, string $targetPeriod, bool $filterPeriod = false): array
    {
        $bucket = [];
        $filesSummary = [];
        $warnings = [];
        $info = [];
        $seenHashes = [];
        $duplicateFilesSkipped = 0;
        $oaFilesCount = 0;
        $cashFilesCount = 0;
        $oaRevenueByPeriod = [];
        $briCashByPeriod = [];
        $pettyCashByPeriod = [];
        $extraBankDeltaByPeriod = [];
        $extraBankBsByPeriod = [];
        $extraBankPendingNotes = [];

        foreach ($files as $file) {
            $path = $file['path'];
            $filename = $file['name'];
            $fileHash = hash_file('sha256', $path);
            if ($fileHash !== false && isset($seenHashes[$fileHash])) {
                $duplicateFilesSkipped++;

                continue;
            }
            if ($fileHash !== false) {
                $seenHashes[$fileHash] = $filename;
            }

            $detected = $this->detectXtransWorkbookRole($path, $filename);

            if ($detected['role'] === 'oa') {
                $oaFilesCount++;
                $parsed = $this->parseXtransMasterDataRows($path, $filename, $detected['sheet'], $targetPeriod, $filterPeriod);
                $notes = "Rekap sementara Xtrans OA: {$filename}";

                foreach ($parsed['rows'] as $item) {
                    $mapped = $this->classifyXtransOaProduct($item['product']);
                    $oaRevenueByPeriod[$item['period']] = ($oaRevenueByPeriod[$item['period']] ?? 0.0) + $item['omset'];

                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $item['period'],
                        'pnl',
                        'revenue',
                        $mapped['rev_code'],
                        $mapped['rev_name'],
                        $item['omset'],
                        $notes
                    );

                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $item['period'],
                        'pnl',
                        'cogs',
                        $mapped['cogs_code'],
                        $mapped['cogs_name'],
                        $item['borongan'],
                        $notes
                    );
                }

                $filesSummary[] = "{$filename} [OA Trip]: {$parsed['tx_count']} trip, Omset Rp "
                    .number_format($parsed['omset_total'], 0, ',', '.')
                    .' | Borongan Rp '.number_format($parsed['borongan_total'], 0, ',', '.');

                if ($parsed['skipped_period'] > 0) {
                    $info[] = "{$filename}: {$parsed['skipped_period']} baris di luar periode target disaring.";
                }
            } elseif ($detected['role'] === 'kas_bri') {
                $cashFilesCount++;
                $parsed = $this->parseXtransBriCashRows($path, $filename, $detected['sheet'], $targetPeriod, $filterPeriod);
                $notes = "Rekap sementara Xtrans Kas BRI: {$filename}";

                foreach ($parsed['cash_balances'] as $cbPeriod => $cb) {
                    $briCashByPeriod[$cbPeriod][] = $cb;
                }

                foreach ($parsed['rows'] as $item) {
                    $mapped = $this->classifyXtransCashExpense($item['armada'], $item['rute'], $item['desc']);
                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $item['period'],
                        'pnl',
                        $mapped['category'],
                        $mapped['account_code'],
                        $mapped['account_name'],
                        $item['amount'],
                        $notes
                    );
                }

                foreach ($parsed['income_rows'] as $incItem) {
                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $incItem['period'],
                        'pnl',
                        $incItem['category'],
                        $incItem['account_code'],
                        $incItem['account_name'],
                        $incItem['amount'],
                        $notes
                    );
                }

                $filesSummary[] = "{$filename} [Kas BRI — {$detected['sheet']}]: {$parsed['included_count']} biaya non-borongan (Rp "
                    .number_format($parsed['included_total'], 0, ',', '.')
                    ."), mengecualikan {$parsed['skipped_borongan']} borongan rute & {$parsed['skipped_internal']} transfer kas kecil/internal.";

                if ($parsed['skipped_period'] > 0) {
                    $info[] = "{$filename}: {$parsed['skipped_period']} baris di luar periode target disaring.";
                }
            } elseif ($detected['role'] === 'bank_tambahan') {
                $cashFilesCount++;
                $parsed = $this->parseXtransExtraBankRows($path, $filename, $detected['sheet'], $targetPeriod, $filterPeriod);
                $notes = "Rekap sementara Xtrans Mutasi Bank: {$filename}";

                foreach ($parsed['pnl_rows'] as $pnlItem) {
                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $pnlItem['period'],
                        'pnl',
                        $pnlItem['category'],
                        $pnlItem['account_code'],
                        $pnlItem['account_name'],
                        $pnlItem['amount'],
                        $notes
                    );
                }

                foreach ($parsed['bank_delta_by_period'] as $bPeriod => $bDelta) {
                    $extraBankDeltaByPeriod[$bPeriod] = ($extraBankDeltaByPeriod[$bPeriod] ?? 0.0) + $bDelta;
                }

                foreach ($parsed['bs_rows_by_period'] as $bPeriod => $bsMap) {
                    foreach ($bsMap as $bsKey => $bsEntry) {
                        if (! isset($extraBankBsByPeriod[$bPeriod][$bsKey])) {
                            $extraBankBsByPeriod[$bPeriod][$bsKey] = $bsEntry;
                        } else {
                            $extraBankBsByPeriod[$bPeriod][$bsKey]['amount'] += $bsEntry['amount'];
                        }
                    }
                }

                $filesSummary[] = "{$filename} [Mutasi Bank Tambahan — {$detected['sheet']}]: {$parsed['tx_count']} transaksi, net saldo bank Rp "
                    .number_format($parsed['bank_net_delta'], 0, ',', '.')
                    .", {$parsed['pending_count']} pos menunggu konfirmasi.";

                if ($parsed['pending_count'] > 0) {
                    $extraBankPendingNotes[] = "{$filename}: {$parsed['pending_count']} baris bertanda 'Menunggu Konfirmasi' sementara ditampung di Neraca (Cash in transit / Titipan / Penerimaan Belum Terklasifikasi). Ubah kolom Tipe Dampak & Akun Lawan di Excel setelah dikonfirmasi Bu Titik lalu unggah ulang.";
                }

                if ($parsed['skipped_period'] > 0) {
                    $info[] = "{$filename}: {$parsed['skipped_period']} baris di luar periode target disaring.";
                }
            } else {
                $cashFilesCount++;
                $parsed = $this->parseXtransPettyCashRows($path, $filename, $detected['sheet'], $targetPeriod, $filterPeriod);
                $notes = "Rekap sementara Xtrans Kas Kecil: {$filename}";

                foreach ($parsed['cash_balances'] as $cbPeriod => $cb) {
                    $pettyCashByPeriod[$cbPeriod][] = $cb;
                }

                foreach ($parsed['rows'] as $item) {
                    $mapped = $this->classifyXtransCashExpense($item['armada'], '', $item['desc']);
                    $this->addAggregated(
                        $bucket,
                        'xtrans',
                        'XTRANS',
                        $item['period'],
                        'pnl',
                        $mapped['category'],
                        $mapped['account_code'],
                        $mapped['account_name'],
                        $item['amount'],
                        $notes
                    );
                }

                $filesSummary[] = "{$filename} [Kas Kecil — {$detected['sheet']}]: {$parsed['included_count']} biaya harian (Rp "
                    .number_format($parsed['included_total'], 0, ',', '.').').';

                if ($parsed['skipped_period'] > 0) {
                    $info[] = "{$filename}: {$parsed['skipped_period']} baris di luar periode target disaring.";
                }
            }
        }

        if ($duplicateFilesSkipped > 0) {
            $info[] = "{$duplicateFilesSkipped} file duplikat identik dilewati agar tidak double counting.";
        }

        if (empty($bucket)) {
            throw new \InvalidArgumentException('Tidak ada baris Omset OA atau Biaya Xtrans yang terbaca dari berkas yang diunggah.');
        }

        $bsMeta = $this->appendXtransTempBalanceSheet(
            $bucket,
            $oaRevenueByPeriod,
            $briCashByPeriod,
            $pettyCashByPeriod,
            $extraBankDeltaByPeriod,
            $extraBankBsByPeriod
        );

        foreach ($extraBankPendingNotes as $pendingNote) {
            $warnings[] = $pendingNote;
        }

        if ($oaFilesCount > 0 && $cashFilesCount === 0) {
            $info[] = 'Catatan: File OA hanya memuat Omset (4000-*) & Borongan Supir (5000-*). Unggah bersama LAP KAS BRI & LAP KAS KECIL sekaligus jika ingin melengkapi Biaya Armada & Biaya Umum.';
        } elseif ($cashFilesCount > 0 && $oaFilesCount === 0) {
            $warnings[] = 'Perhatian: Anda mengunggah file Kas tanpa file OA List Galon/SPS. Karena kategori COGS ditimpa per upload, unggah ke-4 file Xtrans bersamaan agar HPP Borongan & Biaya Armada tergabung utuh.';
        }

        if ($bsMeta['used_carry_forward']) {
            $warnings[] = 'Neraca Sementara Xtrans disusun apa adanya dari saldo akhir bulan sebelumnya (carry-forward) + mutasi Kas BRI/Kas Kecil/Piutang OA tanpa akun penyeimbang paksa. Selisih Aktiva vs Pasiva tetap ditampilkan jika rekening bank pusat, hutang tempo, atau depresiasi bulanan belum masuk.';
        } else {
            $warnings[] = 'Neraca Sementara Xtrans disusun apa adanya dari mutasi kas & OA pada 4 file ini (tanpa saldo awal bulan sebelumnya dan tanpa akun penyeimbang paksa), sehingga selisih antar pos non-kas tetap terlihat.';
        }

        return [
            'mode' => 'xtrans',
            'business_unit_code' => 'xtrans',
            'filename_label' => implode(' + ', array_map(fn (array $f): string => $f['name'], $files)),
            'files_summary' => $filesSummary,
            'warnings' => $warnings,
            'info' => $info,
            'records' => array_values($bucket),
        ];
    }

    /**
     * Susun Neraca Sementara (balance_sheet) Xtrans yang seimbang dari saldo bulan lalu + mutasi kas/bank & OA.
     *
     * @param  array<string, array<string, mixed>>  $bucket
     * @param  array<string, float>  $oaRevenueByPeriod
     * @param  array<string, array<int, array{opening: float, closing: float, customer_receipts: float}>>  $briCashByPeriod
     * @param  array<string, array<int, array{opening: float, closing: float}>>  $pettyCashByPeriod
     * @param  array<string, float>  $extraBankDeltaByPeriod
     * @param  array<string, array<string, array{category: string, account_code: string, account_name: string, amount: float, notes: string}>>  $extraBankBsByPeriod
     * @return array{used_carry_forward: bool}
     */
    protected function appendXtransTempBalanceSheet(
        array &$bucket,
        array $oaRevenueByPeriod,
        array $briCashByPeriod,
        array $pettyCashByPeriod,
        array $extraBankDeltaByPeriod = [],
        array $extraBankBsByPeriod = []
    ): array {
        $activePeriods = array_values(array_unique(array_map(
            fn (array $r): string => (string) $r['period'],
            $bucket
        )));
        sort($activePeriods);

        $usedCarryForward = false;

        foreach ($activePeriods as $period) {
            $pnlSummary = $this->calculateSummary(array_values(array_filter(
                $bucket,
                fn (array $r): bool => $r['period'] === $period && ($r['report_type'] ?? 'pnl') === 'pnl'
            )));
            $netProfit = (float) ($pnlSummary['net_profit'] ?? 0.0);

            $oaRev = (float) ($oaRevenueByPeriod[$period] ?? 0.0);

            $briEntries = $briCashByPeriod[$period] ?? [];
            $hasBri = ! empty($briEntries);
            $briOpening = array_sum(array_column($briEntries, 'opening'));
            $briClosing = array_sum(array_column($briEntries, 'closing'));
            $briDelta = $briClosing - $briOpening;
            $briReceipts = array_sum(array_column($briEntries, 'customer_receipts'));

            $pettyEntries = $pettyCashByPeriod[$period] ?? [];
            $hasPetty = ! empty($pettyEntries);
            $pettyOpening = array_sum(array_column($pettyEntries, 'opening'));
            $pettyClosing = array_sum(array_column($pettyEntries, 'closing'));
            $pettyDelta = $pettyClosing - $pettyOpening;

            $prevPeriod = GlobalFinancialRecord::query()
                ->where('business_unit_code', 'xtrans')
                ->where('report_type', 'balance_sheet')
                ->whereDate('period', '<', $period)
                ->orderByDesc('period')
                ->value('period');

            $bsRows = [];

            if ($prevPeriod) {
                $prevQuery = GlobalFinancialRecord::query()
                    ->where('business_unit_code', 'xtrans')
                    ->where('report_type', 'balance_sheet')
                    ->whereDate('period', $prevPeriod)
                    ->orderBy('id');

                $prevRows = (clone $prevQuery)
                    ->where('status', '!=', 'running')
                    ->whereIn('source_type', ['excel_upload', 'database_sync', 'api'])
                    ->get();

                if ($prevRows->isEmpty()) {
                    $prevRows = $prevQuery->get();
                }

                if ($prevRows->isNotEmpty()) {
                    $usedCarryForward = true;
                    foreach ($prevRows as $row) {
                        $norm = $this->normalizeXtransLegacyBsRow((string) ($row->account_code ?? ''), (string) $row->account_name);
                        $bsRows[] = [
                            'category' => (string) $row->category,
                            'account_code' => $norm['code'] !== '' ? $norm['code'] : null,
                            'account_name' => $norm['name'],
                            'amount' => (float) $row->amount,
                            'notes' => 'Neraca Sementara Xtrans (carry-forward + mutasi 4 file)',
                        ];
                    }
                }
            }

            $pettyIdx = null;
            $bankIdx = null;
            $receivableIdx = null;
            $incomeIdx = null;

            foreach ($bsRows as $idx => $bsRow) {
                $cat = strtolower($bsRow['category']);
                $code = strtoupper((string) ($bsRow['account_code'] ?? ''));
                $lowerName = strtolower($bsRow['account_name']);

                if ($cat === 'asset') {
                    if ($pettyIdx === null && ($code === 'A.1' || $code === '1100-01-001' || str_contains($lowerName, 'kas kecil'))) {
                        $pettyIdx = $idx;
                    } elseif ($bankIdx === null && ($code === 'A.2' || str_contains($lowerName, 'kas di bank') || str_contains($lowerName, 'bank bri 9560'))) {
                        $bankIdx = $idx;
                    } elseif ($receivableIdx === null && ($code === 'B' || str_contains($lowerName, 'piutang dagang') || str_contains($lowerName, 'piutang usaha'))) {
                        $receivableIdx = $idx;
                    }
                } elseif ($cat === 'equity') {
                    if ($incomeIdx === null && (str_contains($lowerName, 'current year income') || str_contains($lowerName, 'laba (rugi) tahun berjalan') || $code === '320002')) {
                        $incomeIdx = $idx;
                    } elseif ($incomeIdx !== null && str_contains($lowerName, 'current year income')) {
                        $incomeIdx = $idx;
                    }
                }
            }

            if ($hasPetty) {
                if ($pettyIdx !== null) {
                    $bsRows[$pettyIdx]['amount'] = round($bsRows[$pettyIdx]['amount'] + $pettyDelta, 2);
                } else {
                    $bsRows[] = [
                        'category' => 'asset',
                        'account_code' => 'A.1',
                        'account_name' => 'Kas Kecil dan Kas Besar',
                        'amount' => round($pettyClosing, 2),
                        'notes' => 'Saldo akhir LAP KAS KECIL Xtrans',
                    ];
                }
            }

            $extraBankDelta = (float) ($extraBankDeltaByPeriod[$period] ?? 0.0);
            $hasExtraBank = array_key_exists($period, $extraBankDeltaByPeriod);

            if ($hasBri || $hasExtraBank) {
                $totalBankDelta = ($hasBri ? $briDelta : 0.0) + $extraBankDelta;
                if ($bankIdx !== null) {
                    $bsRows[$bankIdx]['amount'] = round($bsRows[$bankIdx]['amount'] + $totalBankDelta, 2);
                } else {
                    $bsRows[] = [
                        'category' => 'asset',
                        'account_code' => 'A.2',
                        'account_name' => 'Kas Di Bank',
                        'amount' => round(($hasBri ? $briClosing : 0.0) + $extraBankDelta, 2),
                        'notes' => 'Saldo kas di bank Xtrans',
                    ];
                }
            }

            $receivableDelta = round($oaRev - $briReceipts, 2);
            if (abs($receivableDelta) > 0.001) {
                if ($receivableIdx !== null) {
                    $bsRows[$receivableIdx]['amount'] = round($bsRows[$receivableIdx]['amount'] + $receivableDelta, 2);
                } else {
                    $bsRows[] = [
                        'category' => 'asset',
                        'account_code' => 'B',
                        'account_name' => 'Piutang Dagang',
                        'amount' => $receivableDelta,
                        'notes' => 'Tagihan Omset OA List (dikurangi pelunasan kas BRI)',
                    ];
                }
            }

            if ($incomeIdx !== null) {
                $bsRows[$incomeIdx]['amount'] = round($bsRows[$incomeIdx]['amount'] + $netProfit, 2);
            } else {
                $bsRows[] = [
                    'category' => 'equity',
                    'account_code' => '320002',
                    'account_name' => 'Current year income',
                    'amount' => round($netProfit, 2),
                    'notes' => 'Laba (Rugi) Sementara P&L Xtrans',
                ];
            }

            foreach ($extraBankBsByPeriod[$period] ?? [] as $adjEntry) {
                if (abs((float) $adjEntry['amount']) < 0.001) {
                    continue;
                }
                $this->applyXtransExtraBankBsAdjustment($bsRows, $adjEntry);
            }

            foreach ($bsRows as $bsRow) {
                $this->addAggregated(
                    $bucket,
                    'xtrans',
                    'XTRANS',
                    $period,
                    'balance_sheet',
                    $bsRow['category'],
                    $bsRow['account_code'],
                    $bsRow['account_name'],
                    (float) $bsRow['amount'],
                    $bsRow['notes']
                );
            }
        }

        return ['used_carry_forward' => $usedCarryForward];
    }

    /**
     * Terjemahkan kode/nama rumus Excel lawas BS Oct MJX ('=[3]BS Det.'!A7..) ke label resmi agar bersih.
     *
     * @return array{code: string, name: string}
     */
    protected function normalizeXtransLegacyBsRow(string $code, string $name): array
    {
        $map = [
            '7' => ['code' => 'A.1', 'name' => 'Kas Kecil dan Kas Besar'],
            '14' => ['code' => 'A.2', 'name' => 'Kas Di Bank'],
            '22' => ['code' => 'B', 'name' => 'Piutang Dagang'],
            '35' => ['code' => 'C', 'name' => 'Biaya Dibayar Dimuka'],
            '54' => ['code' => 'D', 'name' => 'Pajak Dibayar Dimuka'],
            '71' => ['code' => 'E', 'name' => 'Harta lancar lainnya'],
            '94' => ['code' => 'F', 'name' => 'Advance Payment'],
            '97' => ['code' => 'G', 'name' => 'Aktiva Tetap & Akumulasi Penyusutannya'],
        ];

        $trimmedCode = trim($code);
        $trimmedName = trim($name);

        if ((str_starts_with($trimmedCode, '=') || str_starts_with($trimmedName, '='))
            && preg_match('/!\$?[AB]\$?(\d+)\b/i', $trimmedCode.' '.$trimmedName, $m)
            && isset($map[$m[1]])
        ) {
            return $map[$m[1]];
        }

        return ['code' => $trimmedCode, 'name' => $trimmedName];
    }

    /**
     * Identifikasi jenis berkas Xtrans ('oa', 'kas_bri', 'kas_kecil') beserta nama sheet utamanya.
     *
     * @return array{role: string, sheet: string}
     */
    protected function detectXtransWorkbookRole(string $filePath, string $filename): array
    {
        $sheetNames = $this->getWorkbookSheetNames($filePath);

        foreach ($sheetNames as $sn) {
            if (strcasecmp(trim($sn), 'Master Data') === 0 || str_contains(strtoupper($sn), 'MASTER DATA')) {
                return ['role' => 'oa', 'sheet' => $sn];
            }
            if (strcasecmp(trim($sn), 'MUTASI BANK') === 0) {
                return ['role' => 'bank_tambahan', 'sheet' => $sn];
            }
        }

        // Prioritaskan sheet bulan utama tanpa akhiran duplikat " (2)", " (3)", dll.
        $candidateSheets = array_values(array_filter(
            $sheetNames,
            fn (string $sn): bool => ! preg_match('/\(\d+\)\s*$/', trim($sn))
        ));
        if (empty($candidateSheets)) {
            $candidateSheets = $sheetNames;
        }

        usort($candidateSheets, function (string $a, string $b): int {
            $aMonth = preg_match('/^(JAN|FEB|MAR|APR|MEI|MAY|JUN|JUL|AGU|AGT|AUG|SEP|OKT|OCT|NOV|DES|DEC)\b/i', trim($a)) ? 0 : 1;
            $bMonth = preg_match('/^(JAN|FEB|MAR|APR|MEI|MAY|JUN|JUL|AGU|AGT|AUG|SEP|OKT|OCT|NOV|DES|DEC)\b/i', trim($b)) ? 0 : 1;

            return $aMonth <=> $bMonth;
        });

        foreach ($candidateSheets as $sn) {
            $previewText = '';
            $this->readWorkbookSheetRows($filePath, $sn, function (array $row, int $rowNum) use (&$previewText): bool {
                $previewText .= ' '.strtoupper(implode(' ', array_map(fn (mixed $v): string => trim((string) $v), $row)));

                return $rowNum < 7;
            });

            if (str_contains($previewText, 'LAPORAN KAS KECIL')
                || (str_contains($previewText, 'KETERANGAN') && str_contains($previewText, 'ARMADA') && str_contains($previewText, 'SALDO'))
            ) {
                return ['role' => 'kas_kecil', 'sheet' => $sn];
            }

            if (str_contains($previewText, 'LAPORAN KAS BRI')
                || (str_contains($previewText, 'ARMADA') && str_contains($previewText, 'RUTE') && str_contains($previewText, 'DEBET'))
            ) {
                return ['role' => 'kas_bri', 'sheet' => $sn];
            }

            if (str_contains($previewText, 'KODE AKUN BANK')
                && (str_contains($previewText, 'UANG MASUK') || str_contains($previewText, 'TIPE DAMPAK'))
            ) {
                return ['role' => 'bank_tambahan', 'sheet' => $sn];
            }
        }

        throw new \InvalidArgumentException(
            "File '{$filename}' tidak dikenali sebagai berkas Xtrans (OA List, LAP KAS BRI, LAP KAS KECIL, atau MUTASI BANK TAMBAHAN)."
        );
    }

    /**
     * Daftar nama sheet workbook (.xlsx cepat / .xls fallback).
     *
     * @return array<int, string>
     */
    protected function getWorkbookSheetNames(string $filePath): array
    {
        if ($this->isZipXlsx($filePath)) {
            return $this->listWorksheetNamesFast($filePath);
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);

        return $reader->listWorksheetNames($filePath);
    }

    /**
     * Baca baris sheet tertentu dari baris 1 ke atas secara cepat (streaming XML untuk XLSX).
     *
     * @param  callable(array<int, mixed>, int): (bool|void)  $onRow
     */
    protected function readWorkbookSheetRows(string $filePath, string $targetSheet, callable $onRow): void
    {
        if ($this->isZipXlsx($filePath)) {
            $this->streamXlsxSheet($filePath, function (array $row, int $rowNum) use ($onRow): bool {
                return $onRow($row, $rowNum) !== false;
            }, $targetSheet);

            return;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$targetSheet]);
        $ws = $reader->load($filePath)->getSheet(0);
        $maxR = $ws->getHighestDataRow();
        $maxC = Coordinate::columnIndexFromString($ws->getHighestDataColumn());

        for ($r = 1; $r <= $maxR; $r++) {
            $rowArr = [];
            for ($c = 1; $c <= $maxC; $c++) {
                $col = Coordinate::stringFromColumnIndex($c);
                $rowArr[$c - 1] = $this->readSheetCellFast($ws, $col.$r);
            }
            if ($onRow($rowArr, $r) === false) {
                break;
            }
        }
    }

    /**
     * Ekstrak baris trip dari sheet 'Master Data' workpapersheet MJX OA List secara cepat.
     *
     * @return array{rows: array<int, array{product: string, period: string, omset: float, borongan: float}>, tx_count: int, omset_total: float, borongan_total: float, skipped_period: int}
     */
    protected function parseXtransMasterDataRows(
        string $filePath,
        string $filename,
        string $targetSheet,
        string $targetPeriod,
        bool $filterPeriod
    ): array {
        $colMap = null;
        $rows = [];
        $omsetTotal = 0.0;
        $boronganTotal = 0.0;
        $skippedPeriod = 0;

        $this->readWorkbookSheetRows($filePath, $targetSheet, function (array $row) use (&$colMap, &$rows, &$omsetTotal, &$boronganTotal, &$skippedPeriod, $targetPeriod, $filterPeriod): bool {
            if ($colMap === null) {
                $upperRow = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $hasProduct = false;
                $hasMetric = false;
                $detected = [];

                foreach ($upperRow as $idx => $cellText) {
                    if ($cellText === '') {
                        continue;
                    }
                    if ($cellText === 'NAMA PRODUK' || str_contains($cellText, 'NAMA PRODUK') || $cellText === 'PRODUK') {
                        $detected['product'] = (int) $idx;
                        $hasProduct = true;
                    } elseif ($cellText === 'TGL' || $cellText === 'TANGGAL') {
                        $detected['date'] = (int) $idx;
                    } elseif ($cellText === 'TOTAL' || $cellText === 'OMSET') {
                        $detected['total'] = (int) $idx;
                        $hasMetric = true;
                    } elseif ($cellText === 'BORONGAN') {
                        $detected['borongan'] = (int) $idx;
                        $hasMetric = true;
                    }
                }

                if ($hasProduct && $hasMetric) {
                    $colMap = $detected;
                }

                return true;
            }

            $product = trim((string) ($row[$colMap['product']] ?? ''));
            if ($product === '' || preg_match('/^(total|grand total|subtotal|nama produk)\b/i', $product)) {
                return true;
            }

            $omset = isset($colMap['total']) ? $this->cleanNumeric($row[$colMap['total']] ?? 0) : 0.0;
            $borongan = isset($colMap['borongan']) ? $this->cleanNumeric($row[$colMap['borongan']] ?? 0) : 0.0;
            if (abs($omset) < 0.001 && abs($borongan) < 0.001) {
                return true;
            }

            $dateRaw = isset($colMap['date']) ? ($row[$colMap['date']] ?? null) : null;
            $parsedDate = $this->parseFlexibleDate($dateRaw);
            $rowPeriod = $parsedDate ? $parsedDate->copy()->startOfMonth()->format('Y-m-d') : $targetPeriod;

            if ($filterPeriod && $rowPeriod !== $targetPeriod) {
                $skippedPeriod++;

                return true;
            }

            $rows[] = [
                'product' => $product,
                'period' => $rowPeriod,
                'omset' => $omset,
                'borongan' => $borongan,
            ];
            $omsetTotal += $omset;
            $boronganTotal += $borongan;

            return true;
        });

        if ($colMap === null) {
            throw new \InvalidArgumentException(
                "Header kolom (Nama Produk, Total, BORONGAN) pada sheet '{$targetSheet}' file '{$filename}' tidak ditemukan."
            );
        }

        return [
            'rows' => $rows,
            'tx_count' => count($rows),
            'omset_total' => $omsetTotal,
            'borongan_total' => $boronganTotal,
            'skipped_period' => $skippedPeriod,
        ];
    }

    /**
     * Ekstrak pengeluaran non-borongan & non-transfer kas kecil serta ringkasan saldo kas dari LAP KAS BRI Xtrans.
     *
     * @return array{
     *   rows: array<int, array{period: string, armada: string, rute: string, desc: string, amount: float}>,
     *   income_rows: array<int, array{period: string, category: string, account_code: string, account_name: string, amount: float}>,
     *   included_count: int,
     *   included_total: float,
     *   skipped_borongan: int,
     *   skipped_internal: int,
     *   skipped_period: int,
     *   cash_balances: array<string, array{opening: float, closing: float, customer_receipts: float}>
     * }
     */
    protected function parseXtransBriCashRows(
        string $filePath,
        string $filename,
        string $targetSheet,
        string $targetPeriod,
        bool $filterPeriod
    ): array {
        $colMap = null;
        $rows = [];
        $incomeRows = [];
        $includedTotal = 0.0;
        $skippedBorongan = 0;
        $skippedInternal = 0;
        $skippedPeriod = 0;
        $openingSaldo = null;
        $cashBalances = [];

        $this->readWorkbookSheetRows($filePath, $targetSheet, function (array $row) use (&$colMap, &$rows, &$incomeRows, &$includedTotal, &$skippedBorongan, &$skippedInternal, &$skippedPeriod, &$openingSaldo, &$cashBalances, $targetPeriod, $filterPeriod): bool {
            if ($colMap === null) {
                $upperRow = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $detected = [];
                foreach ($upperRow as $idx => $cellText) {
                    if ($cellText === 'TANGGAL' && ! isset($detected['date'])) {
                        $detected['date'] = (int) $idx;
                    } elseif ($cellText === 'ARMADA') {
                        $detected['armada'] = (int) $idx;
                    } elseif ($cellText === 'DRIVER') {
                        $detected['driver'] = (int) $idx;
                    } elseif ($cellText === 'RUTE') {
                        $detected['rute'] = (int) $idx;
                    } elseif ($cellText === 'SJ') {
                        $detected['sj'] = (int) $idx;
                    } elseif ($cellText === 'TRANSAKSI' && ! isset($detected['desc'])) {
                        $detected['desc'] = (int) $idx;
                    } elseif ($cellText === 'DEBET') {
                        $detected['debet'] = (int) $idx;
                    } elseif ($cellText === 'SALDO') {
                        $detected['saldo'] = (int) $idx;
                    }
                }

                if (isset($detected['armada'], $detected['rute'], $detected['debet'])) {
                    $detected['kredit'] = $detected['debet'] + 1;
                    $detected['note'] = ($detected['saldo'] ?? ($detected['debet'] + 2)) + 1;
                    $colMap = $detected;
                }

                return true;
            }

            $armada = strtoupper(trim((string) ($row[$colMap['armada']] ?? '')));
            $rute = strtoupper(trim((string) ($row[$colMap['rute']] ?? '')));
            $debet = $this->cleanNumeric($row[$colMap['debet']] ?? 0);
            $kredit = $this->cleanNumeric($row[$colMap['kredit']] ?? 0);
            $rawSaldo = isset($colMap['saldo']) ? ($row[$colMap['saldo']] ?? null) : null;
            $hasSaldo = $rawSaldo !== null && $rawSaldo !== '' && is_numeric($rawSaldo);
            $saldoVal = $hasSaldo ? $this->cleanNumeric($rawSaldo) : null;

            $parsedDate = $this->parseFlexibleDate($row[$colMap['date'] ?? 0] ?? null);
            $rowPeriod = $parsedDate ? $parsedDate->copy()->startOfMonth()->format('Y-m-d') : $targetPeriod;

            if (str_contains($armada, 'SALDO')) {
                if ($openingSaldo === null) {
                    $openingSaldo = $saldoVal ?? $debet;
                }

                return true;
            }

            if (! $filterPeriod || $rowPeriod === $targetPeriod) {
                if (! isset($cashBalances[$rowPeriod])) {
                    $cashBalances[$rowPeriod] = [
                        'opening' => (float) ($openingSaldo ?? 0.0),
                        'closing' => (float) ($openingSaldo ?? 0.0),
                        'customer_receipts' => 0.0,
                    ];
                }
                if ($saldoVal !== null && ($debet > 0.001 || $kredit > 0.001 || abs($saldoVal) > 0.001)) {
                    $cashBalances[$rowPeriod]['closing'] = $saldoVal;
                }
                if ($debet > 0.001 && ($armada === 'PENDAPATAN LAIN2' || str_contains($rute, 'PENDAPATAN'))) {
                    $cashBalances[$rowPeriod]['customer_receipts'] += $debet;
                }
                if ($debet > 0.001 && (str_contains($armada, 'INTEREST') || str_contains($rute, 'INTEREST'))) {
                    $incomeRows[] = [
                        'period' => $rowPeriod,
                        'category' => 'other_income',
                        'account_code' => '9000-001',
                        'account_name' => 'Pendapatan Atas Bunga Bank',
                        'amount' => $debet,
                    ];
                }
            }

            if ($kredit <= 0.001) {
                return true;
            }

            $driver = strtoupper(trim((string) ($row[$colMap['driver'] ?? -1] ?? '')));
            $sj = strtoupper(trim((string) ($row[$colMap['sj'] ?? -1] ?? '')));
            $desc = trim((string) ($row[$colMap['desc'] ?? -1] ?? ''));
            $extraNote = trim((string) ($row[$colMap['note'] ?? -1] ?? ''));
            if ($extraNote !== '' && ! is_numeric($extraNote) && ! str_starts_with($extraNote, '=')) {
                $desc = trim($desc.' '.$extraNote);
            }
            $upperDesc = strtoupper($desc);

            if (str_contains($armada, 'BRI KAS')) {
                return true;
            }

            // Pengecualian 1: transfer internal ke Kas Kecil, mutasi saldo, & bon sementara
            if (str_contains($armada, 'KAS KECIL')
                || str_contains($rute, 'KAS KECIL')
                || str_contains($armada, 'BON ')
                || str_contains($rute, 'BON ')
                || $armada === 'MUTASI'
                || $rute === 'MUTASI'
            ) {
                $skippedInternal++;

                return true;
            }

            $isExplicitExpense = str_contains($rute, 'BIAYA')
                || str_contains($sj, 'BIAYA')
                || str_contains($armada, 'BIAYA')
                || str_contains($driver, 'BIAYA')
                || str_contains($rute, 'LAKA')
                || str_contains($sj, 'LAKA')
                || str_contains($upperDesc, 'TKBM')
                || str_starts_with($armada, 'ADM')
                || str_contains($armada, 'CLAIM')
                || $armada === 'TAX'
                || str_starts_with($upperDesc, 'PLN')
                || str_starts_with($upperDesc, 'TLKM')
                || str_starts_with($upperDesc, 'BRIVA');

            // Pengecualian 2: transfer borongan / uang jalan supir per rute (sudah dihitung di OA List)
            if (! $isExplicitExpense || str_contains($armada, 'BORG')) {
                $skippedBorongan++;

                return true;
            }

            if ($filterPeriod && $rowPeriod !== $targetPeriod) {
                $skippedPeriod++;

                return true;
            }

            $rows[] = [
                'period' => $rowPeriod,
                'armada' => $armada,
                'rute' => $rute,
                'desc' => $desc,
                'amount' => $kredit,
            ];
            $includedTotal += $kredit;

            return true;
        });

        if ($colMap === null) {
            throw new \InvalidArgumentException(
                "Header tabel Laporan Kas BRI (ARMADA, RUTE, Debet) pada sheet '{$targetSheet}' file '{$filename}' tidak ditemukan."
            );
        }

        return [
            'rows' => $rows,
            'income_rows' => $incomeRows,
            'included_count' => count($rows),
            'included_total' => $includedTotal,
            'skipped_borongan' => $skippedBorongan,
            'skipped_internal' => $skippedInternal,
            'skipped_period' => $skippedPeriod,
            'cash_balances' => $cashBalances,
        ];
    }

    /**
     * Ekstrak pengeluaran biaya harian & ringkasan saldo dari LAP KAS KECIL Xtrans (kolom Keluar K; abaikan kolom Masuk D saat hitung P&L).
     *
     * @return array{
     *   rows: array<int, array{period: string, armada: string, desc: string, amount: float}>,
     *   included_count: int,
     *   included_total: float,
     *   skipped_period: int,
     *   cash_balances: array<string, array{opening: float, closing: float}>
     * }
     */
    protected function parseXtransPettyCashRows(
        string $filePath,
        string $filename,
        string $targetSheet,
        string $targetPeriod,
        bool $filterPeriod
    ): array {
        $colMap = null;
        $rows = [];
        $includedTotal = 0.0;
        $skippedPeriod = 0;
        $openingSaldo = null;
        $cashBalances = [];

        $this->readWorkbookSheetRows($filePath, $targetSheet, function (array $row) use (&$colMap, &$rows, &$includedTotal, &$skippedPeriod, &$openingSaldo, &$cashBalances, $targetPeriod, $filterPeriod): bool {
            if ($colMap === null) {
                $upperRow = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $detected = [];
                foreach ($upperRow as $idx => $cellText) {
                    if ($cellText === 'TANGGAL' && ! isset($detected['date'])) {
                        $detected['date'] = (int) $idx;
                    } elseif ($cellText === 'KETERANGAN') {
                        $detected['desc'] = (int) $idx;
                    } elseif ($cellText === 'ARMADA') {
                        $detected['armada'] = (int) $idx;
                    } elseif ($cellText === 'D') {
                        $detected['debet'] = (int) $idx;
                    } elseif ($cellText === 'K') {
                        $detected['kredit'] = (int) $idx;
                    } elseif ($cellText === 'SALDO') {
                        $detected['saldo'] = (int) $idx;
                    }
                }

                if (isset($detected['desc'], $detected['armada'], $detected['kredit'])) {
                    $colMap = $detected;
                }

                return true;
            }

            $desc = trim((string) ($row[$colMap['desc']] ?? ''));
            $armada = strtoupper(trim((string) ($row[$colMap['armada']] ?? '')));
            $debet = isset($colMap['debet']) ? $this->cleanNumeric($row[$colMap['debet']] ?? 0) : 0.0;
            $kredit = $this->cleanNumeric($row[$colMap['kredit']] ?? 0);
            $rawSaldo = isset($colMap['saldo']) ? ($row[$colMap['saldo']] ?? null) : null;
            $hasSaldo = $rawSaldo !== null && $rawSaldo !== '' && is_numeric($rawSaldo);
            $saldoVal = $hasSaldo ? $this->cleanNumeric($rawSaldo) : null;

            if ($desc === '' && $debet <= 0.001 && $kredit <= 0.001) {
                return true;
            }

            if (preg_match('/^(total|grand total)\b/i', $desc)) {
                return true;
            }

            if (preg_match('/^saldo\b/i', $desc)) {
                if ($openingSaldo === null) {
                    $openingSaldo = $saldoVal ?? $debet;
                }

                return true;
            }

            $parsedDate = $this->parseFlexibleDate($row[$colMap['date'] ?? 0] ?? null);
            $rowPeriod = $parsedDate ? $parsedDate->copy()->startOfMonth()->format('Y-m-d') : $targetPeriod;

            if (! $filterPeriod || $rowPeriod === $targetPeriod) {
                if (! isset($cashBalances[$rowPeriod])) {
                    $cashBalances[$rowPeriod] = [
                        'opening' => (float) ($openingSaldo ?? 0.0),
                        'closing' => (float) ($openingSaldo ?? 0.0),
                    ];
                }
                if ($saldoVal !== null) {
                    $cashBalances[$rowPeriod]['closing'] = $saldoVal;
                } elseif ($debet > 0.001 || $kredit > 0.001) {
                    $cashBalances[$rowPeriod]['closing'] += ($debet - $kredit);
                }
            }

            if ($kredit <= 0.001) {
                return true;
            }

            if ($filterPeriod && $rowPeriod !== $targetPeriod) {
                $skippedPeriod++;

                return true;
            }

            $rows[] = [
                'period' => $rowPeriod,
                'armada' => $armada,
                'desc' => $desc,
                'amount' => $kredit,
            ];
            $includedTotal += $kredit;

            return true;
        });

        if ($colMap === null) {
            throw new \InvalidArgumentException(
                "Header tabel Kas Kecil (KETERANGAN, ARMADA, K) pada sheet '{$targetSheet}' file '{$filename}' tidak ditemukan."
            );
        }

        return [
            'rows' => $rows,
            'included_count' => count($rows),
            'included_total' => $includedTotal,
            'skipped_period' => $skippedPeriod,
            'cash_balances' => $cashBalances,
        ];
    }

    /**
     * Ekstrak mutasi bank tambahan Xtrans (BRI 3309, BRI 8504, BNI 8659) dari sheet 'MUTASI BANK'.
     *
     * @return array{
     *     pnl_rows: array<int, array{period: string, category: string, account_code: string, account_name: string, amount: float}>,
     *     bank_delta_by_period: array<string, float>,
     *     bs_rows_by_period: array<string, array<string, array{category: string, account_code: string, account_name: string, amount: float, notes: string}>>,
     *     tx_count: int,
     *     pending_count: int,
     *     bank_net_delta: float,
     *     skipped_period: int
     * }
     */
    protected function parseXtransExtraBankRows(
        string $filePath,
        string $filename,
        string $targetSheet,
        string $targetPeriod,
        bool $filterPeriod
    ): array {
        $colMap = null;
        $pnlRows = [];
        $bankDeltaByPeriod = [];
        $bsRowsByPeriod = [];
        $txCount = 0;
        $pendingCount = 0;
        $bankNetDelta = 0.0;
        $skippedPeriod = 0;

        $this->readWorkbookSheetRows($filePath, $targetSheet, function (array $row, int $rowNum) use (
            &$colMap,
            &$pnlRows,
            &$bankDeltaByPeriod,
            &$bsRowsByPeriod,
            &$txCount,
            &$pendingCount,
            &$bankNetDelta,
            &$skippedPeriod,
            $targetPeriod,
            $filterPeriod,
            $filename
        ): bool {
            if ($colMap === null) {
                $upper = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $joined = implode('|', $upper);
                if (str_contains($joined, 'KODE AKUN BANK') && (str_contains($joined, 'UANG MASUK') || str_contains($joined, 'TIPE DAMPAK'))) {
                    $colMap = [];
                    foreach ($upper as $idx => $h) {
                        if ($h === 'TANGGAL') {
                            $colMap['date'] = $idx;
                        } elseif (str_contains($h, 'KODE AKUN BANK')) {
                            $colMap['bank_code'] = $idx;
                        } elseif (str_contains($h, 'URAIAN')) {
                            $colMap['desc'] = $idx;
                        } elseif (str_contains($h, 'UANG MASUK')) {
                            $colMap['in'] = $idx;
                        } elseif (str_contains($h, 'UANG KELUAR')) {
                            $colMap['out'] = $idx;
                        } elseif (str_contains($h, 'DROPPING')) {
                            $colMap['drop'] = $idx;
                        } elseif ($h === 'STATUS') {
                            $colMap['status'] = $idx;
                        } elseif (str_contains($h, 'TIPE DAMPAK')) {
                            $colMap['impact'] = $idx;
                        } elseif (str_contains($h, 'KATEGORI')) {
                            $colMap['category'] = $idx;
                        } elseif (str_contains($h, 'KODE AKUN LAWAN')) {
                            $colMap['acc_code'] = $idx;
                        } elseif (str_contains($h, 'NAMA AKUN LAWAN')) {
                            $colMap['acc_name'] = $idx;
                        }
                    }
                }

                return true;
            }

            $impact = strtolower(trim((string) ($row[$colMap['impact'] ?? -1] ?? '')));
            if ($impact === 'opening_balance' || $impact === 'closing_balance') {
                return true;
            }

            $in = $this->cleanNumeric($row[$colMap['in'] ?? -1] ?? 0);
            $out = $this->cleanNumeric($row[$colMap['out'] ?? -1] ?? 0);
            if ($in < 0.001 && $out < 0.001) {
                return true;
            }

            $rowPeriod = $targetPeriod;
            $rawDt = $row[$colMap['date'] ?? 0] ?? null;
            $dt = $this->parseFlexibleDate($rawDt);
            if ($dt) {
                $rowPeriod = $dt->format('Y-m-01');
            }

            if ($filterPeriod && $rowPeriod !== $targetPeriod) {
                $skippedPeriod++;

                return true;
            }

            $txCount++;
            $delta = round($in - $out, 2);
            $bankDeltaByPeriod[$rowPeriod] = ($bankDeltaByPeriod[$rowPeriod] ?? 0.0) + $delta;
            $bankNetDelta += $delta;

            $status = strtolower(trim((string) ($row[$colMap['status'] ?? -1] ?? '')));
            if (str_contains($status, 'menunggu') || str_contains($impact, 'pending')) {
                $pendingCount++;
            }

            if ($impact === 'dropping_internal') {
                return true;
            }

            $category = strtolower(trim((string) ($row[$colMap['category'] ?? -1] ?? '')));
            $accCode = trim((string) ($row[$colMap['acc_code'] ?? -1] ?? ''));
            $accName = trim((string) ($row[$colMap['acc_name'] ?? -1] ?? ''));
            $drop = isset($colMap['drop']) ? $this->cleanNumeric($row[$colMap['drop']] ?? 0) : 0.0;

            if ($impact === 'pnl') {
                $amount = $in > 0.001 ? $in : $out;
                $validPnlCats = ['revenue', 'cogs', 'opex', 'other_income', 'other_expense'];
                $pnlCat = in_array($category, $validPnlCats, true)
                    ? $category
                    : ($in > 0.001 ? 'other_income' : 'other_expense');

                if ($accName !== '' && $amount > 0.001) {
                    $pnlRows[] = [
                        'period' => $rowPeriod,
                        'category' => $pnlCat,
                        'account_code' => $accCode,
                        'account_name' => $accName,
                        'amount' => $amount,
                    ];
                }

                return true;
            }

            if (in_array($impact, ['balance_sheet_delta', 'pending_asset', 'pending_liability'], true)) {
                $netIn = $in;
                $netOut = max(0.0, round($out - $drop, 2));
                if ($netIn < 0.001 && $netOut < 0.001) {
                    return true;
                }

                $bsCat = in_array($category, ['asset', 'liability', 'equity'], true)
                    ? $category
                    : ($netOut > 0.001 ? 'asset' : 'liability');

                $signedDelta = $bsCat === 'asset'
                    ? round($netOut - $netIn, 2)
                    : round($netIn - $netOut, 2);

                if (abs($signedDelta) < 0.001 || $accName === '') {
                    return true;
                }

                $key = "{$bsCat}|{$accCode}|{$accName}";
                if (! isset($bsRowsByPeriod[$rowPeriod][$key])) {
                    $bsRowsByPeriod[$rowPeriod][$key] = [
                        'category' => $bsCat,
                        'account_code' => $accCode,
                        'account_name' => $accName,
                        'amount' => 0.0,
                        'notes' => "Mutasi Bank Tambahan Xtrans ({$filename})",
                    ];
                }
                $bsRowsByPeriod[$rowPeriod][$key]['amount'] += $signedDelta;
            }

            return true;
        });

        if ($colMap === null) {
            throw new \InvalidArgumentException(
                "Header tabel Mutasi Bank Tambahan (Kode Akun Bank, Uang Masuk, Uang Keluar, Tipe Dampak) pada sheet '{$targetSheet}' file '{$filename}' tidak ditemukan."
            );
        }

        return [
            'pnl_rows' => $pnlRows,
            'bank_delta_by_period' => $bankDeltaByPeriod,
            'bs_rows_by_period' => $bsRowsByPeriod,
            'tx_count' => $txCount,
            'pending_count' => $pendingCount,
            'bank_net_delta' => round($bankNetDelta, 2),
            'skipped_period' => $skippedPeriod,
        ];
    }

    /**
     * Terapkan penyesuaian pos Neraca Sementara dari Mutasi Bank Tambahan (gabung ke akun carry-forward bila cocok).
     *
     * @param  array<int, array{category: string, account_code: ?string, account_name: string, amount: float, notes: string}>  $bsRows
     * @param  array{category: string, account_code: string, account_name: string, amount: float, notes: string}  $adjEntry
     */
    protected function applyXtransExtraBankBsAdjustment(array &$bsRows, array $adjEntry): void
    {
        $targetCat = strtolower($adjEntry['category']);
        $targetCode = strtoupper(trim($adjEntry['account_code']));
        $targetName = trim($adjEntry['account_name']);
        $delta = round((float) $adjEntry['amount'], 2);

        $matchIdx = null;
        foreach ($bsRows as $idx => $row) {
            if (strtolower($row['category']) !== $targetCat) {
                continue;
            }
            $rowCode = strtoupper(trim((string) ($row['account_code'] ?? '')));
            if ($targetCode !== '' && $rowCode === $targetCode) {
                $matchIdx = $idx;
                break;
            }
        }

        if ($matchIdx === null && $targetCode !== '') {
            $rollUpCode = match (true) {
                $targetCat === 'asset' && str_starts_with($targetCode, '1400-03-') => 'E',
                $targetCat === 'liability' && str_starts_with($targetCode, '2100-01-') => 'H',
                $targetCat === 'liability' && str_starts_with($targetCode, '2100-02-') => 'I',
                $targetCat === 'liability' && str_starts_with($targetCode, '2200-') => 'K',
                default => null,
            };

            if ($rollUpCode !== null) {
                foreach ($bsRows as $idx => $row) {
                    if (strtolower($row['category']) === $targetCat
                        && strtoupper(trim((string) ($row['account_code'] ?? ''))) === $rollUpCode
                    ) {
                        $matchIdx = $idx;
                        break;
                    }
                }
            }
        }

        if ($matchIdx !== null) {
            $bsRows[$matchIdx]['amount'] = round((float) $bsRows[$matchIdx]['amount'] + $delta, 2);

            return;
        }

        $bsRows[] = [
            'category' => $targetCat,
            'account_code' => $targetCode !== '' ? $targetCode : null,
            'account_name' => $targetName,
            'amount' => $delta,
            'notes' => $adjEntry['notes'],
        ];
    }

    /**
     * Petakan beban kas Xtrans (BRI & Kas Kecil) ke kode & nama akun resmi P&L Xtrans (5000-*, 6000-*, 8000-*).
     *
     * @return array{category: string, account_code: string, account_name: string}
     */
    protected function classifyXtransCashExpense(string $armada, string $rute, string $desc): array
    {
        $uArm = strtoupper(trim($armada));
        $uRute = strtoupper(trim($rute));
        $uDesc = strtoupper(trim($desc));
        $text = "{$uArm} {$uRute} {$uDesc}";
        $isGeneral = str_contains($uArm, 'BIAYA UMUM') || str_contains($uRute, 'BIAYA UMUM');
        $hasTruckPlate = preg_match('/\b(G|B|H|R|K|AB|AD|AE|AA)\s*\d{3,4}\s*[A-Z]{1,3}\b/i', $uArm) === 1
            || str_contains($uRute, 'BIAYA ARMADA');

        if (str_starts_with($uArm, 'ADM')) {
            return ['category' => 'other_expense', 'account_code' => '8000-002', 'account_name' => 'Biaya Administrasi Bank & Buku Cek/Giro'];
        }
        if ($uArm === 'TAX') {
            return ['category' => 'other_expense', 'account_code' => '8000-001', 'account_name' => 'Biaya Pajak Final Atas Bunga Bank'];
        }
        if (str_contains($uArm, 'CLAIM') || str_contains($uDesc, 'CLAIM')) {
            return ['category' => 'opex', 'account_code' => '6000-02-003', 'account_name' => 'Biaya Klaim Barang Rusak dari depo'];
        }
        if (str_contains($text, 'LAKA')) {
            return ['category' => 'opex', 'account_code' => '6000-02-038', 'account_name' => 'Biaya LAKA'];
        }
        if (str_contains($text, 'STNK') || str_contains($text, 'SKRB') || str_contains($text, 'KIR ') || str_contains($text, 'CEK FISIK')) {
            return ['category' => 'cogs', 'account_code' => '5000-017', 'account_name' => 'COGS - Pengurusan adm Kendaraan (STNK dll)'];
        }

        // Aturan OPEX kantor hanya dijalankan jika baris bukan biaya operasional armada berplat/BIAYA ARMADA
        if (! $hasTruckPlate || $isGeneral) {
            if (str_contains($text, 'PPH') || str_contains($text, 'PAJAK')) {
                return ['category' => 'opex', 'account_code' => '6000-02-019', 'account_name' => 'Biaya Pajak'];
            }
            if (str_contains($text, 'BPJS')) {
                return ['category' => 'opex', 'account_code' => '6000-01-002', 'account_name' => 'Biaya BPJS Ditanggung perusahaan'];
            }
            if (str_contains($text, 'GAJI') || str_contains($text, 'UPAH')) {
                return ['category' => 'opex', 'account_code' => '6000-01-001', 'account_name' => 'Biaya Gaji'];
            }
            if (str_contains($text, 'THR')) {
                return ['category' => 'opex', 'account_code' => '6000-01-003', 'account_name' => 'Biaya THR'];
            }
            if (str_contains($text, 'UANG MAKAN') || preg_match('/(?:BIAYA\s+UMUM|\b)UM(?:MNTR|SLAMET|SLMET|IRMAN)\w*\b/', $text)) {
                return ['category' => 'opex', 'account_code' => '6000-01-004', 'account_name' => 'Uang Makan'];
            }
            if (str_contains($text, 'ASURANSI') || preg_match('/(?:UMUM|\b)ASS\d*\b/', $text) || str_contains($text, 'UMUMASS')) {
                return ['category' => 'opex', 'account_code' => '6000-02-007', 'account_name' => 'Biaya Asuransi'];
            }
            if (str_contains($text, 'GPS')) {
                return ['category' => 'opex', 'account_code' => '6000-02-008', 'account_name' => 'Biaya GPS'];
            }
            if (str_contains($text, 'SEWA')) {
                if (str_contains($text, 'GARASI') || str_contains($text, 'GUDANG') || str_contains($text, 'LAHAN')) {
                    return ['category' => 'opex', 'account_code' => '6000-02-001', 'account_name' => 'Biaya Sewa Garasi'];
                }

                return ['category' => 'opex', 'account_code' => '6000-02-011', 'account_name' => 'Biaya Sewa Mobil'];
            }
            if (preg_match('/(\bPLN\b|PLN-PRA|LISTRIK|PDAM)/', $text)) {
                return ['category' => 'opex', 'account_code' => '6000-02-005', 'account_name' => 'Biaya Listrik & Air'];
            }
            if (str_contains($text, 'ABONEMEN')) {
                return ['category' => 'opex', 'account_code' => '6000-02-012', 'account_name' => 'Biaya Abonemen'];
            }
            if (str_contains($text, 'TLKM') || str_contains($text, 'INTERNET') || str_contains($text, 'INTRNT') || str_contains($text, 'WIFI') || str_contains($text, 'TELEPON') || str_contains($text, 'TELPON') || str_contains($text, 'PULSA') || str_contains($text, 'QUOTA') || str_contains($text, 'BRIVA')) {
                return ['category' => 'opex', 'account_code' => '6000-02-004', 'account_name' => 'Biaya Internet, Telepon & Kabel'];
            }
            if (preg_match('/(\bATK\b|TAG ATK|FOTOCOPY|MATERAI)/', $text)) {
                return ['category' => 'opex', 'account_code' => '6000-02-015', 'account_name' => 'Perlengkapan dan alat tulis kantor'];
            }
            if (str_contains($text, 'JAGA') && (str_contains($text, 'MALAM') || str_contains($text, 'MALM'))) {
                return ['category' => 'opex', 'account_code' => '6000-02-009', 'account_name' => 'Biaya Keamanan'];
            }
            if (str_contains($text, 'PAKET') && ! str_contains($text, 'INTRNT') && ! str_contains($text, 'INTERNET')) {
                return ['category' => 'opex', 'account_code' => '6000-02-017', 'account_name' => 'Biaya Kurir & Pengiriman'];
            }
            if (preg_match('/(\bSAPU\b|DAPUR|\bBI RT\b)/', $text)) {
                return ['category' => 'opex', 'account_code' => '6000-02-013', 'account_name' => 'Biaya Keperluan & Perlengkapan Dapur'];
            }
        }
        $isSolarPartOrRepair = str_contains($text, 'FILTER')
            || str_contains($text, 'FLTR')
            || str_contains($text, 'RINGSOLAR')
            || str_contains($text, 'RING SOLAR')
            || str_contains($text, 'TANGKI SOLAR')
            || str_contains($text, 'BARCODE');
        if (! $isSolarPartOrRepair && (str_contains($text, 'SOLAR') || str_contains($text, 'BBM') || str_contains($text, 'SPBU'))) {
            if ($isGeneral && ! $hasTruckPlate) {
                return ['category' => 'opex', 'account_code' => '6000-02-006', 'account_name' => 'Biaya BBM operasinal (non armada)'];
            }

            return ['category' => 'cogs', 'account_code' => '5000-011', 'account_name' => 'COGS - BBM tambahan'];
        }
        if (str_contains($text, 'STORING')) {
            return ['category' => 'cogs', 'account_code' => '5000-018', 'account_name' => 'COGS - Biaya Storing'];
        }
        if (str_contains($text, 'TKBM') || str_contains($text, 'BONGKAR')) {
            return ['category' => 'cogs', 'account_code' => '5000-013', 'account_name' => 'COGS - Biaya Bongkar'];
        }
        if (str_contains($text, 'ATNSI') || str_contains($text, 'ATNTSI') || str_contains($text, 'ATENSI') || preg_match('/\bMEL\b/', $text)) {
            return ['category' => 'cogs', 'account_code' => '5000-015', 'account_name' => 'COGS - Atensi & Mel'];
        }
        if (str_contains($text, 'BRMLM') || str_contains($text, 'BERMALAM') || str_contains($text, 'PARKIR') || str_contains($text, 'PARKR')) {
            return ['category' => 'cogs', 'account_code' => '5000-014', 'account_name' => 'COGS - Parkir & Bermalam'];
        }
        if (str_contains($text, 'PLAT B') || (preg_match('/^B\s*\d{3,4}/', $uArm) && str_contains($text, 'PNDPTN'))) {
            return ['category' => 'cogs', 'account_code' => '5000-012', 'account_name' => 'COGS - Transfer ke Plat B'];
        }
        if (preg_match('/(ONDERDIL|BAUT|\bBAN\b|TMBL|TAMBAL|BEARING|FILTER|FLTR|SLNG|SELANG|\bOLI\b|LTROLI|OLIMESIN|OLIPOWER|DYNAMO|DINAMO|LAMPU|WIPER|RADIATOR|SIEL|SEAL|KRUK|KOPLING|KPLNG|LAGHR|LGHR|KMPS|PERNO|TROLLR|CAT|SIKAFLEX|RINGSOLAR|RING\s*SOLAR|RING\s*CINCIN|SPION|SEKRING|SEKERING|PACKING|BEGEL|BOSHPMP|BOSHPM|TUTUPTANGKI|HENDLE|PIPA)/', $text)) {
            return ['category' => 'cogs', 'account_code' => '5000-700', 'account_name' => 'COGS - Biaya Onderdil'];
        }
        if ($hasTruckPlate) {
            return ['category' => 'cogs', 'account_code' => '5000-016', 'account_name' => 'COGS - Service Kecil & UM yang melekat'];
        }

        return ['category' => 'opex', 'account_code' => '6000-02-034', 'account_name' => 'Biaya Lain-Lain'];
    }

    /**
     * Petakan nama produk MJX OA ke kode & nama akun resmi P&L Xtrans (4000-* Omset, 5000-* HPP Borongan).
     *
     * @return array{rev_code: string, rev_name: string, cogs_code: string, cogs_name: string}
     */
    protected function classifyXtransOaProduct(string $product): array
    {
        $u = strtoupper(trim($product));

        return match (true) {
            str_contains($u, 'RETUR') || str_contains($u, 'BOTOL KOSONG') => [
                'rev_code' => '4000-05',
                'rev_name' => 'Pendapatan Ekspedisi - Galon Aqua Botol Kosong',
                'cogs_code' => '5000-005',
                'cogs_name' => 'COGS - Biaya Borongan - Galon Aqua Botol Kosong',
            ],
            (str_contains($u, 'GALLON') || str_contains($u, 'GALON')) && str_contains($u, 'AQUA') => [
                'rev_code' => '4000-03',
                'rev_name' => 'Pendapatan Ekspedisi - Galon Aqua',
                'cogs_code' => '5000-003',
                'cogs_name' => 'COGS - Biaya Borongan-Galon AQua',
            ],
            (str_contains($u, 'GALLON') || str_contains($u, 'GALON')) && str_contains($u, 'VIT') => [
                'rev_code' => '4000-04',
                'rev_name' => 'Pendapatan Ekspedisi - Galon VIT',
                'cogs_code' => '5000-004',
                'cogs_name' => 'COGS - Biaya Borongan- Galon VIT',
            ],
            str_contains($u, 'BUSA') && str_contains($u, 'NON PPH') => [
                'rev_code' => '4000-09',
                'rev_name' => 'Pendapatan Ekspedisi - Busa Non PPh',
                'cogs_code' => '5000-009',
                'cogs_name' => 'COGS - Biaya Borongan- Busa Non Pph',
            ],
            str_contains($u, 'BUSA') => [
                'rev_code' => '4000-06',
                'rev_name' => 'Pendapatan Ekspedisi - Busa',
                'cogs_code' => '5000-006',
                'cogs_name' => 'COGS - Biaya Borongan- Busa',
            ],
            str_contains($u, 'ABC') && str_contains($u, 'MULTI DROP') => [
                'rev_code' => '4000-08',
                'rev_name' => 'Pendapatan Ekspedisi - Multi Drop ABC',
                'cogs_code' => '5000-008',
                'cogs_name' => 'COGS - Biaya Borongan- Multi Drop ABC',
            ],
            str_contains($u, 'ABC') => [
                'rev_code' => '4000-07',
                'rev_name' => 'Pendapatan Ekspedisi - ABC',
                'cogs_code' => '5000-007',
                'cogs_name' => 'COGS - Biaya Borongan- ABC',
            ],
            str_contains($u, 'TIV') => [
                'rev_code' => '4000-10',
                'rev_name' => 'Pendapatan Ekspedisi - TIV',
                'cogs_code' => '5000-010',
                'cogs_name' => 'COGS - Biaya Borongan-TIV',
            ],
            str_contains($u, 'AQUA') => [
                'rev_code' => '4000-01',
                'rev_name' => 'Pendapatan Ekspedisi - SPS Aqua',
                'cogs_code' => '5000-001',
                'cogs_name' => 'COGS - Biaya Borongan - SPS Aqua',
            ],
            str_contains($u, 'VIT') => [
                'rev_code' => '4000-02',
                'rev_name' => 'Pendapatan Ekspedisi - SPS VIT',
                'cogs_code' => '5000-002',
                'cogs_name' => 'COGS - Biaya Borongan - SPS VIT',
            ],
            default => [
                'rev_code' => '4000-11',
                'rev_name' => 'Pendapatan Ekspedisi - lainnya',
                'cogs_code' => '5000-023',
                'cogs_name' => 'COGS - Biaya Borongan - Lainnya',
            ],
        };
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
        $bsMeta = [
            'kas_besar_closing' => null,
            'bank_closing_by_code' => [],
            'bank_delta_by_code' => [],
            'prior_receivables_paid' => 0.0,
            'payables_paid' => [],
            'inventaris_bought' => 0.0,
        ];

        foreach ($files as $file) {
            $path = $file['path'];
            $name = $file['name'];
            $upperName = strtoupper($name);

            $sheetNames = $this->getWorkbookSheetNames($path);
            $upperSheets = array_map(fn (string $s): string => strtoupper(trim($s)), $sheetNames);

            if (in_array('KAS BESAR', $upperSheets, true) && in_array('PENDAPATAN', $upperSheets, true)) {
                $detectedUnit = str_contains($upperName, 'SANGRIA') ? 'sangria' : 'mohala';
                if ($detectedUnit !== $expectedUnitCode) {
                    $detectedLabel = strtoupper($detectedUnit);
                    $warnings[] = "File '{$name}' terdeteksi untuk unit {$detectedLabel}, bukan {$expectedEntityCode}, dan dilewati. Silakan unggah pada kartu {$detectedLabel}.";

                    continue;
                }

                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
                $reader->setLoadSheetsOnly([
                    $sheetNames[array_search('PENDAPATAN', $upperSheets, true)],
                    $sheetNames[array_search('KAS BESAR', $upperSheets, true)],
                ]);
                $ss = $reader->load($path);

                $this->parseMbaVioKasBesarWorkbook($ss, $expectedUnitCode, $expectedEntityCode, $name, $targetPeriod, $dateFrom, $dateTo, $aggregated, $filesSummary, $info, $bsMeta);

                if (in_array('MUTASI BANK', $upperSheets, true)) {
                    $hasBankMutation = true;
                    $this->parseMbaVioTemplateBankSheet(
                        $path,
                        $sheetNames[array_search('MUTASI BANK', $upperSheets, true)],
                        $expectedUnitCode,
                        $expectedEntityCode,
                        $name,
                        $targetPeriod,
                        $dateFrom,
                        $dateTo,
                        $aggregated,
                        $filesSummary,
                        $info,
                        $warnings,
                        $bsMeta
                    );
                }
            } elseif (in_array('MUTASI BANK', $upperSheets, true)) {
                $hasBankMutation = true;
                $this->parseMbaVioTemplateBankSheet(
                    $path,
                    $sheetNames[array_search('MUTASI BANK', $upperSheets, true)],
                    $expectedUnitCode,
                    $expectedEntityCode,
                    $name,
                    $targetPeriod,
                    $dateFrom,
                    $dateTo,
                    $aggregated,
                    $filesSummary,
                    $info,
                    $warnings,
                    $bsMeta
                );
            } elseif (
                str_contains($upperName, 'MUTASI')
                || str_contains($upperName, 'REKENING')
                || str_contains($upperName, 'BANK')
                || collect($upperSheets)->contains(fn (string $s): bool => str_contains($s, 'BCA') || str_contains($s, 'SIMAS') || str_contains($s, 'DANAMON'))
            ) {
                $hasBankMutation = true;
                $this->parseMbaVioBankMutationWorkbook(
                    $path,
                    $sheetNames,
                    $expectedUnitCode,
                    $expectedEntityCode,
                    $name,
                    $targetPeriod,
                    $dateFrom,
                    $dateTo,
                    $aggregated,
                    $filesSummary,
                    $info,
                    $warnings,
                    $bsMeta
                );
            } else {
                $warnings[] = "File '{$name}' tidak dikenali sebagai KAS BESAR HO {$expectedEntityCode} maupun Mutasi Bank Mba Vio dan dilewati.";
            }
        }

        if (! $hasBankMutation) {
            $warnings[] = "Mutasi Bank Mba Vio belum diunggah — biaya transfer rekening {$expectedEntityCode} (Gaji, Listrik, Sewa Tempat, dan HPP utama) belum masuk ke P&L sementara ini.";
        }

        if (! empty($aggregated)) {
            $this->appendMbaVioTempBalanceSheet($expectedUnitCode, $expectedEntityCode, $targetPeriod, $aggregated, $bsMeta, $warnings);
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
        array &$info,
        array &$bsMeta = []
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
                $rawSaldoKb = $wsKasBesar->getCell('F'.$r)->getCalculatedValue();
                if ($rawSaldoKb !== null && $rawSaldoKb !== '' && is_numeric($rawSaldoKb)) {
                    $bsMeta['kas_besar_closing'] = round((float) $rawSaldoKb, 2);
                }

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
     * Ekstrak Mutasi Rekening gabungan Mba Vio (Sangria, Mohala, & IQOS) secara selektif untuk satu unit target.
     *
     * @param  array<int, string>  $sheetNames
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $info
     * @param  array<int, string>  $warnings
     */
    protected function parseMbaVioBankMutationWorkbook(
        string $filePath,
        array $sheetNames,
        string $unitCode,
        string $entityCode,
        string $filename,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated,
        array &$filesSummary,
        array &$info,
        array &$warnings,
        array &$bsMeta = []
    ): void {
        $bankSheets = $unitCode === 'mohala'
            ? ['SIMAS M', 'NOBU M', 'BRI M', 'BTN M', 'CIMB M', 'BCA PT']
            : ['BCA', 'DANAMON S', 'NOBU S', 'BRI S', 'BNI', 'MANDIRI', 'BTN S', 'CIMB S', 'BCA PT'];

        $merchantSheets = $unitCode === 'mohala'
            ? ['EDC & QR M', 'GOJEK M', 'GRAB M', 'SHOPEE M', 'QR NOBU M', 'EDC&QR BRI M', 'EDC&QR CIMB M', 'EDC BNI M']
            : ['EDC&QR', 'GRAB', 'SHOPEE', 'GOJEK S', 'QR DANAMON S', 'EDC & QR BRI S', 'QR NOBU S', 'EDC BNI S', 'EDC&QR CIMB S', 'EDC, QR MANDIRI', 'EDC', 'QR MANDIRI'];

        $sheetLookup = [];
        foreach ($sheetNames as $sn) {
            $sheetLookup[strtoupper(trim($sn))] = $sn;
        }

        $stats = [
            'included_tx' => 0,
            'mdr_total' => 0.0,
            'cogs_total' => 0.0,
            'opex_total' => 0.0,
            'other_rev_total' => 0.0,
            'other_inc_total' => 0.0,
            'skipped_iqos' => 0,
            'skipped_other_unit' => 0,
            'skipped_non_pnl' => 0,
            'skipped_prior_period' => 0,
            'active_sheets' => [],
        ];

        $indonesianMonths = [
            'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MEI' => 5, 'MAY' => 5,
            'JUN' => 6, 'JUL' => 7, 'AGT' => 8, 'AGU' => 8, 'AUG' => 8,
            'SEP' => 9, 'OKT' => 10, 'OCT' => 10, 'NOV' => 11, 'DES' => 12, 'DEC' => 12,
        ];
        $targetMonthNum = $dateFrom->month;

        foreach ($bankSheets as $upperTarget) {
            if (! isset($sheetLookup[$upperTarget])) {
                continue;
            }
            $actualSheet = $sheetLookup[$upperTarget];
            $this->parseMbaVioBankSheetRows(
                $filePath,
                $actualSheet,
                $upperTarget,
                $unitCode,
                $entityCode,
                $filename,
                $targetPeriod,
                $dateFrom,
                $dateTo,
                $indonesianMonths,
                $targetMonthNum,
                $aggregated,
                $stats,
                $bsMeta
            );
        }

        foreach ($merchantSheets as $upperTarget) {
            if (! isset($sheetLookup[$upperTarget])) {
                continue;
            }
            $actualSheet = $sheetLookup[$upperTarget];
            $this->parseMbaVioMerchantFeeSheet(
                $filePath,
                $actualSheet,
                $upperTarget,
                $unitCode,
                $entityCode,
                $filename,
                $targetPeriod,
                $dateFrom,
                $dateTo,
                $aggregated,
                $stats,
                $bsMeta
            );
        }

        $activeLabel = ! empty($stats['active_sheets']) ? implode(', ', array_unique($stats['active_sheets'])) : '-';
        $filesSummary[] = "{$filename} [Mutasi Bank {$entityCode}]: {$stats['included_tx']} transaksi P&L "
            ."(sheet aktif: {$activeLabel}) — Omset Lain-lain Rp ".number_format($stats['other_rev_total'], 0, ',', '.')
            .' | Belanja/COGS Rp '.number_format($stats['cogs_total'], 0, ',', '.')
            .' | Biaya Bank/Opex/MDR Rp '.number_format($stats['opex_total'] + $stats['mdr_total'], 0, ',', '.').'.';

        $notesParts = [];
        if ($stats['skipped_iqos'] > 0) {
            $notesParts[] = "{$stats['skipped_iqos']} transaksi IQOS dilewati";
        }
        if ($stats['skipped_other_unit'] > 0) {
            $notesParts[] = "{$stats['skipped_other_unit']} baris unit lain/silang dilewati";
        }
        if ($stats['skipped_non_pnl'] > 0) {
            $notesParts[] = "{$stats['skipped_non_pnl']} pelunasan hutang bulan lalu/aset/pemindahan dilewati";
        }
        if ($stats['skipped_prior_period'] > 0) {
            $notesParts[] = "{$stats['skipped_prior_period']} piutang bulan sebelumnya dilewati";
        }
        if (! empty($notesParts)) {
            $info[] = "{$filename} ({$entityCode}): ".implode('; ', $notesParts).'.';
        }

        if ($stats['included_tx'] === 0) {
            $warnings[] = "Tidak ditemukan transaksi P&L {$entityCode} pada rentang {$dateFrom->format('d/m/Y')}–{$dateTo->format('d/m/Y')} di '{$filename}'.";
        }
    }

    /**
     * Stream satu sheet rekening bank pada Mutasi Bank Mba Vio dan petakan transaksi P&L milik unit target.
     *
     * @param  array<string, int>  $indonesianMonths
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, mixed>  $stats
     */
    protected function parseMbaVioBankSheetRows(
        string $filePath,
        string $actualSheet,
        string $upperSheet,
        string $unitCode,
        string $entityCode,
        string $filename,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $indonesianMonths,
        int $targetMonthNum,
        array &$aggregated,
        array &$stats,
        array &$bsMeta = []
    ): void {
        $colMap = null;
        $sheetUsed = false;
        $dedicatedBsCode = $unitCode === 'mohala'
            ? match ($upperSheet) {
                'SIMAS M' => '1003',
                'NOBU M' => '1005',
                'BRI M' => '1006',
                default => null,
            }
        : match ($upperSheet) {
            'BCA' => '1005',
            'NOBU S' => '1007',
            'BNI' => '1009',
            'DANAMON S' => '1010',
            default => null,
        };
        $bcaPtBsCode = $unitCode === 'mohala' ? '1004' : '1006';

        $this->readWorkbookSheetRows($filePath, $actualSheet, function (array $row, int $rowNum) use (
            &$colMap,
            &$sheetUsed,
            &$aggregated,
            &$stats,
            &$bsMeta,
            $actualSheet,
            $upperSheet,
            $unitCode,
            $dedicatedBsCode,
            $bcaPtBsCode,
            $filename,
            $targetPeriod,
            $dateFrom,
            $dateTo,
            $indonesianMonths,
            $targetMonthNum
        ): bool {
            if ($rowNum > 5 && $colMap === null) {
                return false;
            }

            if ($colMap === null) {
                $upper = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $joined = implode('|', $upper);
                if (str_contains($joined, 'TANGGAL') && (str_contains($joined, 'DEBIT') || str_contains($joined, 'KREDIT'))) {
                    $detected = [];
                    foreach ($upper as $idx => $h) {
                        if ($h === 'TANGGAL' && ! isset($detected['date'])) {
                            $detected['date'] = (int) $idx;
                        } elseif (str_contains($h, 'KETERANGAN') && ! isset($detected['ket'])) {
                            $detected['ket'] = (int) $idx;
                        } elseif (str_contains($h, 'SETORAN TANGGAL')) {
                            $detected['setoran_tgl'] = (int) $idx;
                        } elseif ($h === 'TYPE') {
                            $detected['type'] = (int) $idx;
                        } elseif ($h === 'DEBIT' || $h === 'DEBET') {
                            $detected['out'] = (int) $idx;
                        } elseif ($h === 'KREDIT') {
                            $detected['in'] = (int) $idx;
                        } elseif ($h === 'SALDO') {
                            $detected['saldo'] = (int) $idx;
                        }
                    }

                    if (isset($detected['date'], $detected['out'], $detected['in'])) {
                        $colMap = $detected;
                    }
                }

                return true;
            }

            $dt = $this->parseFlexibleDate($row[$colMap['date']] ?? null);
            if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                return true;
            }

            $in = $this->cleanNumeric($row[$colMap['in']] ?? 0);
            $out = $this->cleanNumeric($row[$colMap['out']] ?? 0);

            if ($dedicatedBsCode !== null && isset($colMap['saldo'])) {
                $rawSaldo = $row[$colMap['saldo']] ?? null;
                if ($rawSaldo !== null && $rawSaldo !== '' && is_numeric($rawSaldo) && ($in > 0.001 || $out > 0.001)) {
                    $bsMeta['bank_closing_by_code'][$dedicatedBsCode] = round((float) $rawSaldo, 2);
                }
            }

            if ($in < 0.001 && $out < 0.001) {
                return true;
            }

            $ket = strtoupper(trim((string) ($row[$colMap['ket'] ?? 1] ?? '')));
            $setoranTgl = strtoupper(trim((string) ($row[$colMap['setoran_tgl'] ?? 2] ?? '')));
            $typeColIdx = $colMap['type'] ?? null;
            $typeVal = $typeColIdx !== null ? strtoupper(trim((string) ($row[$typeColIdx] ?? ''))) : '';
            $subTypeIdx = $upperSheet === 'BRI S' ? 4 : ($typeColIdx !== null ? $typeColIdx + 1 : 4);
            $subType = strtoupper(trim((string) ($row[$subTypeIdx] ?? '')));

            // Pada BRI S, kolom D menyimpan Pendapatan/Biaya dan kolom E menyimpan IQOS/Sangria
            if ($upperSheet === 'BRI S') {
                $typeVal = strtoupper(trim((string) ($row[3] ?? '')));
            }

            $fullText = "{$ket} {$setoranTgl} {$typeVal} {$subType}";
            if (str_contains($fullText, 'IQOS')
                || str_contains($fullText, 'ILLUMA')
                || str_contains($fullText, 'SAMPOERNA')
                || str_contains($fullText, 'MC RESELLER')
            ) {
                $stats['skipped_iqos']++;

                return true;
            }

            // BRI S kini didominasi IQOS; untuk Sangria hanya terima baris yang eksplisit ditandai SANGRIA (bukan transfer reseller tak bertipe)
            if ($upperSheet === 'BRI S' && $typeVal !== 'SANGRIA' && $subType !== 'SANGRIA') {
                $stats['skipped_iqos']++;

                return true;
            }

            // Pisahkan mutasi silang antar unit pada BCA & BCA PT
            if ($upperSheet === 'BCA') {
                if ($typeVal === '+-' || str_contains($fullText, 'MOHALA')) {
                    $stats['skipped_other_unit']++;

                    return true;
                }
            } elseif ($upperSheet === 'BCA PT') {
                if ($unitCode === 'mohala') {
                    if ($typeVal === 'SANGRIA' || str_contains($fullText, 'SANGRIA')) {
                        $stats['skipped_other_unit']++;

                        return true;
                    }
                    $bsMeta['bank_delta_by_code'][$bcaPtBsCode] = ($bsMeta['bank_delta_by_code'][$bcaPtBsCode] ?? 0.0) + ($in - $out);
                    if ($typeVal === 'MOHALA') {
                        $stats['skipped_non_pnl']++;

                        return true;
                    }
                } else {
                    if ($typeVal === 'MOHALA' || $typeVal === 'LAIN - LAIN' || $typeVal === 'LAIN-LAIN' || $typeVal === 'BIAYA') {
                        $stats['skipped_other_unit']++;

                        return true;
                    }
                    $bsMeta['bank_delta_by_code'][$bcaPtBsCode] = ($bsMeta['bank_delta_by_code'][$bcaPtBsCode] ?? 0.0) + ($in - $out);
                }
            }

            $effType = $typeVal;
            if ($effType === '' && ($upperSheet === 'NOBU M' || $upperSheet === 'NOBU S')) {
                if (str_contains($ket, 'BUNGA') || str_contains($ket, 'ADMIN') || str_contains($ket, 'PAJAK')) {
                    $effType = 'BIAYA';
                }
            }

            // Lewati setoran harian/POS (sudah tercatat di Kas Besar PENDAPATAN), pemindahan antar bank, hutang bulan lalu, aset, piutang
            if (in_array($effType, ['PENDAPATAN', 'EDC', 'QR', 'GRAB', 'GOJEK', 'SHOPEE', 'SHOPEEFOOD', 'TRANSFER', 'BAYAR HUTANG', 'INVENTARIS', 'PIUTANG', '+-'], true)
                || str_contains($effType, 'PEMINDAHAN')
                || str_contains($setoranTgl, 'PEMINDAHAN')
                || ($effType === '' && $in > 0 && ! str_contains($ket, 'BUNGA'))
            ) {
                if ($effType === 'BAYAR HUTANG' && $out > 0.001) {
                    $this->trackMbaVioPayablePayment($unitCode, $fullText, $out, $bsMeta);
                } elseif ($effType === 'INVENTARIS' && $out > 0.001) {
                    $bsMeta['inventaris_bought'] = ($bsMeta['inventaris_bought'] ?? 0.0) + $out;
                } elseif ($effType === 'PIUTANG' && $in > 0.001) {
                    $bsMeta['prior_receivables_paid'] = ($bsMeta['prior_receivables_paid'] ?? 0.0) + $in;
                }
                $stats['skipped_non_pnl']++;

                return true;
            }

            // Saring piutang omset lain-lain bulan sebelumnya pada SIMAS M (mis. kolom I = 'Okt' pada November)
            $periodTag = strtoupper(trim((string) ($row[8] ?? '')));
            if (($effType === 'LAIN-LAIN' || $effType === 'LAIN - LAIN')
                && isset($indonesianMonths[$periodTag])
                && $indonesianMonths[$periodTag] !== $targetMonthNum
            ) {
                if ($in > 0.001) {
                    $bsMeta['prior_receivables_paid'] = ($bsMeta['prior_receivables_paid'] ?? 0.0) + $in;
                }
                $stats['skipped_prior_period']++;

                return true;
            }

            $notes = "Mutasi Bank {$actualSheet}: {$filename}";
            $matched = false;

            if ($unitCode === 'mohala') {
                if ($effType === 'BELANJA' && $out > 0.001) {
                    $this->addAggregated($aggregated, 'mohala', 'MOHALA', $targetPeriod, 'pnl', 'cogs', '5001', 'Pembelian Bahan Mohala (Mutasi Bank)', $out, $notes);
                    $stats['cogs_total'] += $out;
                    $matched = true;
                } elseif (($effType === 'LAIN-LAIN' || $effType === 'LAIN - LAIN') && $in > 0.001) {
                    $this->addAggregated($aggregated, 'mohala', 'MOHALA', $targetPeriod, 'pnl', 'revenue', '4003', 'Omset Lain-lain Mohala (Mutasi Bank)', $in, $notes);
                    $stats['other_rev_total'] += $in;
                    $matched = true;
                } elseif ($effType === 'BIAYA') {
                    if ($out > 0.001) {
                        [$code, $accName] = match (true) {
                            str_contains($fullText, 'TABUNGAN THR') => ['6005', 'Biaya Tabungan THR 2027'],
                            str_contains($fullText, 'LISTRIK') => ['6002', 'Biaya Listrik'],
                            str_contains($fullText, 'GAJI') => ['6001', 'Biaya Gaji'],
                            default => ['6003', 'Biaya Lain2 Mohala (Mutasi Bank)'],
                        };
                        $this->addAggregated($aggregated, 'mohala', 'MOHALA', $targetPeriod, 'pnl', 'opex', $code, $accName, $out, $notes);
                        $stats['opex_total'] += $out;
                        $matched = true;
                    } elseif ($in > 0.001) {
                        if (str_contains($ket, 'BUNGA') || str_contains($ket, 'INTEREST')) {
                            $this->addAggregated($aggregated, 'mohala', 'MOHALA', $targetPeriod, 'pnl', 'other_income', '9001', 'Pendapatan Bunga & Lain-lain Mohala', $in, $notes);
                            $stats['other_inc_total'] += $in;
                        } else {
                            $this->addAggregated($aggregated, 'mohala', 'MOHALA', $targetPeriod, 'pnl', 'opex', '6003', 'Biaya Lain2 Mohala (Mutasi Bank)', -$in, $notes);
                            $stats['opex_total'] -= $in;
                        }
                        $matched = true;
                    }
                }
            } else {
                if (in_array($effType, ['GUDANG', 'BAHAN BAKU', 'MBA ULIL', 'BELANJA'], true) && $out > 0.001) {
                    $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'cogs', '5001', 'Belanja Gudang & Bahan (Mutasi Bank Sangria)', $out, $notes);
                    $stats['cogs_total'] += $out;
                    $matched = true;
                } elseif (($effType === 'LAIN-LAIN' || $effType === 'LAIN - LAIN') && $in > 0.001) {
                    if (str_contains($fullText, 'SOUND SYSTEM')) {
                        $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'other_income', '9002', 'Pendapatan Lain-lain Sangria', $in, $notes);
                        $stats['other_inc_total'] += $in;
                    } else {
                        $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'revenue', '4002', 'Omset Lain-lain Sangria (Mutasi Bank)', $in, $notes);
                        $stats['other_rev_total'] += $in;
                    }
                    $matched = true;
                } elseif ($effType === 'BIAYA' || ($upperSheet === 'BRI S' && $out > 0.001)) {
                    if ($out > 0.001) {
                        [$code, $accName] = match (true) {
                            str_contains($fullText, 'BPJS KS') || str_contains($fullText, 'BPJS KESEHATAN') => ['6002', 'Biaya BPJS Kesehatan'],
                            str_contains($fullText, 'BPJS TK') || str_contains($fullText, 'KETENAGAKERJAAN') => ['6003', 'Biaya BPJS Ketenagakerjaan'],
                            str_contains($fullText, 'LISTRIK') => ['6004', 'Biaya Listrik'],
                            str_contains($fullText, 'INTERNET') => ['6005', 'Biaya Internet'],
                            str_contains($fullText, 'GAJI') => ['6001', 'Biaya Gaji'],
                            str_contains($fullText, 'TABUNGAN THR') => ['6009', 'Biaya Tabungan THR 2027'],
                            str_contains($fullText, 'SEWA') => ['6010', 'Biaya Sewa Tempat'],
                            default => ['6006', 'Biaya Lain - Lain (Mutasi Bank Sangria)'],
                        };
                        $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'opex', $code, $accName, $out, $notes);
                        $stats['opex_total'] += $out;
                        $matched = true;
                    } elseif ($in > 0.001) {
                        if (str_contains($ket, 'BUNGA') || str_contains($ket, 'INTEREST')) {
                            $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'other_income', '9002', 'Pendapatan Lain-lain Sangria', $in, $notes);
                            $stats['other_inc_total'] += $in;
                        } else {
                            $this->addAggregated($aggregated, 'sangria', 'SANGRIA', $targetPeriod, 'pnl', 'opex', '6006', 'Biaya Lain - Lain (Mutasi Bank Sangria)', -$in, $notes);
                            $stats['opex_total'] -= $in;
                        }
                        $matched = true;
                    }
                }
            }

            if ($matched) {
                $stats['included_tx']++;
                $sheetUsed = true;
            }

            return true;
        });

        if ($sheetUsed) {
            $stats['active_sheets'][] = $actualSheet;
        }
    }

    /**
     * Stream sheet EDC/QR/Gojek/Grab/Shopee Mba Vio untuk mengekstrak potongan biaya admin/MDR non-IQOS.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, mixed>  $stats
     */
    protected function parseMbaVioMerchantFeeSheet(
        string $filePath,
        string $actualSheet,
        string $upperSheet,
        string $unitCode,
        string $entityCode,
        string $filename,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated,
        array &$stats
    ): void {
        $colMap = null;
        $sheetFeeTotal = 0.0;
        $sheetFeeCount = 0;
        $isGojekSheet = str_contains($upperSheet, 'GOJEK');

        $this->readWorkbookSheetRows($filePath, $actualSheet, function (array $row, int $rowNum) use (
            &$colMap,
            &$sheetFeeTotal,
            &$sheetFeeCount,
            &$stats,
            $isGojekSheet,
            $dateFrom,
            $dateTo
        ): bool {
            if ($rowNum > 5 && $colMap === null) {
                return false;
            }

            if ($colMap === null) {
                $upper = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $joined = implode('|', $upper);
                if (str_contains($joined, 'KETERANGAN') || (str_contains($joined, 'TANGGAL') && str_contains($joined, 'DEBIT'))) {
                    $detected = ['date' => 0, 'ket' => 1, 'setoran' => 2, 'masuk' => 3, 'debit' => 4, 'kredit' => 5];
                    foreach ($upper as $idx => $h) {
                        if ($h === 'TANGGAL') {
                            $detected['date'] = (int) $idx;
                        } elseif (str_contains($h, 'KETERANGAN')) {
                            $detected['ket'] = (int) $idx;
                        } elseif (str_contains($h, 'SETORAN')) {
                            $detected['setoran'] = (int) $idx;
                        } elseif (str_contains($h, 'MASUK BANK')) {
                            $detected['masuk'] = (int) $idx;
                        } elseif ($h === 'DEBIT' || $h === 'DEBET') {
                            $detected['debit'] = (int) $idx;
                        } elseif ($h === 'KREDIT') {
                            $detected['kredit'] = (int) $idx;
                        }
                    }
                    $colMap = $detected;
                }

                return true;
            }

            $dt = $this->parseFlexibleDate($row[$colMap['date']] ?? null);
            if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                return true;
            }

            $ket = strtoupper(trim((string) ($row[$colMap['ket']] ?? '')));
            $setoran = strtoupper(trim((string) ($row[$colMap['setoran']] ?? '')));
            if (str_contains($ket, 'IQOS') || str_contains($setoran, 'IQOS')) {
                $stats['skipped_iqos']++;

                return true;
            }

            $fee = 0.0;
            if (str_contains($ket, 'BIAYA') || str_contains($setoran, 'BIAYA')) {
                $fee = abs($this->cleanNumeric($row[$colMap['debit']] ?? 0));
            } elseif ($isGojekSheet) {
                $masuk = $this->cleanNumeric($row[$colMap['masuk']] ?? 0);
                $kredit = $this->cleanNumeric($row[$colMap['kredit']] ?? 0);
                if ($masuk > 0.001 && $kredit > $masuk + 0.001) {
                    $fee = round($kredit - $masuk, 2);
                }
            }

            if ($fee > 0.001) {
                $sheetFeeTotal += $fee;
                $sheetFeeCount++;
            }

            return true;
        });

        if ($sheetFeeTotal > 0.001) {
            $opexCode = $unitCode === 'mohala' ? '6004' : '6007';
            $this->addAggregated(
                $aggregated,
                $unitCode,
                $entityCode,
                $targetPeriod,
                'pnl',
                'opex',
                $opexCode,
                'Biaya EDC Grab dll',
                round($sheetFeeTotal, 2),
                "Biaya MDR/Admin {$actualSheet}: {$filename}"
            );
            $stats['mdr_total'] += $sheetFeeTotal;
            $stats['included_tx'] += $sheetFeeCount;
            $stats['active_sheets'][] = $actualSheet;
        }
    }

    /**
     * Ekstrak sheet MUTASI BANK dari Template Keuangan Mba Vio (mulai Desember 2026) per unit.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<int, string>  $filesSummary
     * @param  array<int, string>  $info
     * @param  array<int, string>  $warnings
     */
    protected function parseMbaVioTemplateBankSheet(
        string $filePath,
        string $actualSheet,
        string $unitCode,
        string $entityCode,
        string $filename,
        string $targetPeriod,
        Carbon $dateFrom,
        Carbon $dateTo,
        array &$aggregated,
        array &$filesSummary,
        array &$info,
        array &$warnings,
        array &$bsMeta = []
    ): void {
        $colMap = null;
        $includedTx = 0;
        $skippedNonPnl = 0;
        $skippedPrior = 0;
        $skippedIqos = 0;
        $cogsTotal = 0.0;
        $opexTotal = 0.0;
        $otherRevTotal = 0.0;

        $this->readWorkbookSheetRows($filePath, $actualSheet, function (array $row, int $rowNum) use (
            &$colMap,
            &$includedTx,
            &$skippedNonPnl,
            &$skippedPrior,
            &$skippedIqos,
            &$cogsTotal,
            &$opexTotal,
            &$otherRevTotal,
            &$aggregated,
            &$bsMeta,
            $unitCode,
            $entityCode,
            $filename,
            $targetPeriod,
            $dateFrom,
            $dateTo
        ): bool {
            if ($rowNum > 10 && $colMap === null) {
                return false;
            }

            if ($colMap === null) {
                $upper = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                $joined = implode('|', $upper);
                if (str_contains($joined, 'TANGGAL') && str_contains($joined, 'JENIS TRANSAKSI')) {
                    $detected = ['date' => 0, 'bank' => 1, 'ket' => 2, 'jenis' => 3, 'in' => 4, 'out' => 5, 'periode_asal' => 6];
                    foreach ($upper as $idx => $h) {
                        if ($h === 'TANGGAL') {
                            $detected['date'] = (int) $idx;
                        } elseif (str_contains($h, 'REKENING')) {
                            $detected['bank'] = (int) $idx;
                        } elseif (str_contains($h, 'URAIAN')) {
                            $detected['ket'] = (int) $idx;
                        } elseif (str_contains($h, 'JENIS TRANSAKSI')) {
                            $detected['jenis'] = (int) $idx;
                        } elseif (str_contains($h, 'UANG MASUK')) {
                            $detected['in'] = (int) $idx;
                        } elseif (str_contains($h, 'UANG KELUAR')) {
                            $detected['out'] = (int) $idx;
                        } elseif (str_contains($h, 'UNTUK PERIODE')) {
                            $detected['periode_asal'] = (int) $idx;
                        }
                    }
                    $colMap = $detected;
                }

                return true;
            }

            $dt = $this->parseFlexibleDate($row[$colMap['date']] ?? null);
            if (! $dt || $dt->lt($dateFrom) || $dt->gt($dateTo)) {
                return true;
            }

            $in = $this->cleanNumeric($row[$colMap['in']] ?? 0);
            $out = $this->cleanNumeric($row[$colMap['out']] ?? 0);
            if ($in < 0.001 && $out < 0.001) {
                return true;
            }

            $bank = strtoupper(trim((string) ($row[$colMap['bank']] ?? '')));
            $ket = strtoupper(trim((string) ($row[$colMap['ket']] ?? '')));
            $jenis = strtoupper(trim((string) ($row[$colMap['jenis']] ?? '')));
            $asal = strtoupper(trim((string) ($row[$colMap['periode_asal']] ?? '')));

            if (str_contains("{$bank} {$ket} {$jenis}", 'IQOS')) {
                $skippedIqos++;

                return true;
            }

            $bankBsCode = $this->resolveMbaVioTemplateBankCode($unitCode, $bank);
            if ($bankBsCode !== null) {
                $bsMeta['bank_delta_by_code'][$bankBsCode] = ($bsMeta['bank_delta_by_code'][$bankBsCode] ?? 0.0) + ($in - $out);
            }

            if (str_contains($asal, 'SEBELUMNYA') || str_contains($asal, 'PIUTANG LALU')) {
                if ($in > 0.001) {
                    $bsMeta['prior_receivables_paid'] = ($bsMeta['prior_receivables_paid'] ?? 0.0) + $in;
                }
                $skippedPrior++;

                return true;
            }

            if (str_starts_with($jenis, 'SETORAN POS')
                || str_starts_with($jenis, 'BAYAR HUTANG')
                || str_starts_with($jenis, 'PEMINDAHAN')
                || str_starts_with($jenis, 'BELI ASET')
            ) {
                if (str_starts_with($jenis, 'BAYAR HUTANG') && $out > 0.001) {
                    $this->trackMbaVioPayablePayment($unitCode, "{$ket} {$jenis}", $out, $bsMeta);
                } elseif (str_starts_with($jenis, 'BELI ASET') && $out > 0.001) {
                    $bsMeta['inventaris_bought'] = ($bsMeta['inventaris_bought'] ?? 0.0) + $out;
                }
                $skippedNonPnl++;

                return true;
            }

            $notes = "Template Mutasi Bank {$entityCode}: {$filename}";
            $matched = false;

            if ($jenis === 'OMSET LAIN-LAIN' && $in > 0.001) {
                $revCode = $unitCode === 'sangria' ? '4002' : '4003';
                $revName = $unitCode === 'sangria' ? 'Omset Lain-lain Sangria (Mutasi Bank)' : 'Omset Lain-lain Mohala (Mutasi Bank)';
                $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'revenue', $revCode, $revName, $in, $notes);
                $otherRevTotal += $in;
                $matched = true;
            } elseif ((str_contains($jenis, 'BELANJA BAHAN') || str_contains($jenis, 'GUDANG')) && $out > 0.001) {
                $cogsName = $unitCode === 'sangria' ? 'Belanja Gudang & Bahan (Mutasi Bank Sangria)' : 'Pembelian Bahan Mohala (Mutasi Bank)';
                $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'cogs', '5001', $cogsName, $out, $notes);
                $cogsTotal += $out;
                $matched = true;
            } elseif ($jenis === 'PENDAPATAN BUNGA BANK' && $in > 0.001) {
                $incCode = $unitCode === 'sangria' ? '9002' : '9001';
                $incName = $unitCode === 'sangria' ? 'Pendapatan Lain-lain Sangria' : 'Pendapatan Bunga & Lain-lain Mohala';
                $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'other_income', $incCode, $incName, $in, $notes);
                $matched = true;
            } elseif ($out > 0.001 || ($in > 0.001 && str_contains($jenis, 'BIAYA'))) {
                $amount = $out > 0.001 ? $out : -$in;
                if ($unitCode === 'sangria') {
                    [$code, $accName] = match (true) {
                        $jenis === 'BIAYA GAJI' => ['6001', 'Biaya Gaji'],
                        $jenis === 'BIAYA BPJS KESEHATAN' => ['6002', 'Biaya BPJS Kesehatan'],
                        $jenis === 'BIAYA BPJS KETENAGAKERJAAN' => ['6003', 'Biaya BPJS Ketenagakerjaan'],
                        $jenis === 'BIAYA LISTRIK' => ['6004', 'Biaya Listrik'],
                        $jenis === 'BIAYA INTERNET' => ['6005', 'Biaya Internet'],
                        str_contains($jenis, 'BIAYA EDC') => ['6007', 'Biaya EDC Grab dll'],
                        $jenis === 'BIAYA TABUNGAN THR' => ['6009', 'Biaya Tabungan THR 2027'],
                        $jenis === 'BIAYA SEWA TEMPAT' => ['6010', 'Biaya Sewa Tempat'],
                        default => ['6006', 'Biaya Lain - Lain (Mutasi Bank Sangria)'],
                    };
                } else {
                    [$code, $accName] = match (true) {
                        $jenis === 'BIAYA GAJI' => ['6001', 'Biaya Gaji'],
                        $jenis === 'BIAYA LISTRIK' => ['6002', 'Biaya Listrik'],
                        str_contains($jenis, 'BIAYA EDC') => ['6004', 'Biaya EDC Grab dll'],
                        $jenis === 'BIAYA TABUNGAN THR' => ['6005', 'Biaya Tabungan THR 2027'],
                        default => ['6003', 'Biaya Lain2 Mohala (Mutasi Bank)'],
                    };
                }

                $this->addAggregated($aggregated, $unitCode, $entityCode, $targetPeriod, 'pnl', 'opex', $code, $accName, $amount, $notes);
                $opexTotal += $amount;
                $matched = true;
            }

            if ($matched) {
                $includedTx++;
            }

            return true;
        });

        if ($colMap === null) {
            $warnings[] = "Header sheet '{$actualSheet}' pada '{$filename}' tidak terbaca.";

            return;
        }

        $filesSummary[] = "{$filename} [Template Bank {$entityCode}]: {$includedTx} transaksi P&L — Omset Lain-lain Rp "
            .number_format($otherRevTotal, 0, ',', '.')
            .' | Belanja/COGS Rp '.number_format($cogsTotal, 0, ',', '.')
            .' | Opex Rp '.number_format($opexTotal, 0, ',', '.').'.';

        $notesParts = [];
        if ($skippedIqos > 0) {
            $notesParts[] = "{$skippedIqos} baris IQOS dilewati";
        }
        if ($skippedPrior > 0) {
            $notesParts[] = "{$skippedPrior} piutang bulan sebelumnya dilewati";
        }
        if ($skippedNonPnl > 0) {
            $notesParts[] = "{$skippedNonPnl} setoran POS/bayar hutang/pemindahan/aset dilewati";
        }
        if (! empty($notesParts)) {
            $info[] = "{$filename} ({$entityCode} Bank): ".implode('; ', $notesParts).'.';
        }
    }

    /**
     * Petakan pilihan Rekening Bank pada Template Desember 2026 Mba Vio ke kode akun Neraca.
     */
    protected function resolveMbaVioTemplateBankCode(string $unitCode, string $upperBank): ?string
    {
        if ($unitCode === 'mohala') {
            return match (true) {
                str_contains($upperBank, 'SINARMAS') || str_contains($upperBank, '3333') => '1003',
                str_contains($upperBank, 'BCA PT') => '1004',
                str_contains($upperBank, 'NOBU') || str_contains($upperBank, '48693') => '1005',
                str_contains($upperBank, 'BRI') || str_contains($upperBank, '9268') => '1006',
                str_contains($upperBank, 'MANDIRI') => '1007',
                default => null,
            };
        }

        return match (true) {
            str_contains($upperBank, 'BCA PT') => '1006',
            str_contains($upperBank, 'BCA') || str_contains($upperBank, '1622') => '1005',
            str_contains($upperBank, 'NOBU') || str_contains($upperBank, '48064') => '1007',
            str_contains($upperBank, 'BNI') => '1009',
            str_contains($upperBank, 'DANAMON') || str_contains($upperBank, '7700') => '1010',
            default => null,
        };
    }

    /**
     * Catat pembayaran hutang bulan sebelumnya pada Mutasi Bank Mba Vio ke akun kewajiban terkait.
     *
     * @param  array<string, mixed>  $bsMeta
     */
    protected function trackMbaVioPayablePayment(string $unitCode, string $upperText, float $amount, array &$bsMeta): void
    {
        if ($unitCode === 'mohala') {
            $code = match (true) {
                str_contains($upperText, 'SANGRIA') || str_contains($upperText, 'GUDANG') => 'SANGRIA_COMBINED',
                str_contains($upperText, 'GAJI') => '2005',
                str_contains($upperText, 'LISTRIK') => '2006',
                str_contains($upperText, 'PAJAK') => '2004',
                default => '2007',
            };
        } else {
            $code = match (true) {
                str_contains($upperText, 'GAJI') => '2017',
                str_contains($upperText, 'LISTRIK') => '2018',
                str_contains($upperText, 'INTERNET') => '2019',
                str_contains($upperText, 'GUDANG') => '2020',
                str_contains($upperText, 'SEWA') => '2021',
                str_contains($upperText, 'PAJAK') => '2016',
                default => '2024',
            };
        }

        $bsMeta['payables_paid'][$code] = ($bsMeta['payables_paid'][$code] ?? 0.0) + $amount;
    }

    /**
     * Susun Neraca Sementara Sangria/Mohala berbasis carry-forward + saldo akhir Kas/Bank + pelunasan hutang & piutang.
     *
     * @param  array<string, array<string, mixed>>  $aggregated
     * @param  array<string, mixed>  $bsMeta
     * @param  array<int, string>  $warnings
     */
    protected function appendMbaVioTempBalanceSheet(
        string $unitCode,
        string $entityCode,
        string $targetPeriod,
        array &$aggregated,
        array $bsMeta,
        array &$warnings
    ): void {
        $cf = $this->loadCarryForwardBalanceSheetRows($unitCode, $targetPeriod, "Neraca Sementara {$entityCode} (carry-forward + mutasi kas/bank)");
        if (! $cf['used_carry_forward']) {
            return;
        }

        $bsRows = $cf['rows'];
        $pnlSummary = $this->calculateSummary(array_values(array_filter(
            $aggregated,
            fn (array $r): bool => $r['period'] === $targetPeriod && ($r['report_type'] ?? 'pnl') === 'pnl'
        )));
        $netProfit = (float) ($pnlSummary['net_profit'] ?? 0.0);

        if (($bsMeta['kas_besar_closing'] ?? null) !== null) {
            $kasHoCode = $unitCode === 'sangria' ? '1004' : '1002';
            $this->mutateTempBsRow($bsRows, 'asset', $kasHoCode, 'Kas Setoran HO', (float) $bsMeta['kas_besar_closing'], false, "Saldo akhir KAS BESAR {$entityCode}");
        }

        $bankFallback = $unitCode === 'mohala'
            ? [
                '1003' => 'Bank Sinarmas an Albertus Adrian D',
                '1004' => 'Bank BCA an PT MJAB',
                '1005' => 'Bank Nobu an Hie Carolina',
                '1006' => 'Bank BRI an Albertus Adrian D',
                '1007' => 'Bank Mandiri an Albertus Adrian D',
            ]
            : [
                '1005' => 'Bank BCA an Albertus Adrian D',
                '1006' => 'Bank BCA an PT MJAB',
                '1007' => 'Bank Nobu an Hie Carolina',
                '1009' => 'Bank BNI an Albertus Adrian D',
                '1010' => 'Bank Danamon an Albertus Adrian',
            ];

        foreach ($bsMeta['bank_closing_by_code'] ?? [] as $code => $val) {
            $this->mutateTempBsRow($bsRows, 'asset', (string) $code, $bankFallback[(string) $code] ?? "Bank {$code}", (float) $val, false, "Saldo akhir Mutasi Bank {$entityCode}");
        }
        foreach ($bsMeta['bank_delta_by_code'] ?? [] as $code => $delta) {
            $this->mutateTempBsRow($bsRows, 'asset', (string) $code, $bankFallback[(string) $code] ?? "Bank {$code}", (float) $delta, true, "Mutasi bersih Bank {$entityCode}");
        }

        if (($bsMeta['prior_receivables_paid'] ?? 0.0) > 0.001) {
            $arCode = $unitCode === 'sangria' ? '1015' : '1010';
            $arName = $unitCode === 'sangria' ? 'Pendapatan Lain" masuk Nov' : 'Pendapatan Lain-lain belum masuk Bank';
            $this->mutateTempBsRow($bsRows, 'asset', $arCode, $arName, -(float) $bsMeta['prior_receivables_paid'], true, 'Pelunasan piutang lain-lain bulan lalu');
        }

        if (($bsMeta['inventaris_bought'] ?? 0.0) > 0.001) {
            $assetCode = $unitCode === 'sangria' ? '1020' : '1014';
            $this->mutateTempBsRow($bsRows, 'asset', $assetCode, 'Invetasi Awal', (float) $bsMeta['inventaris_bought'], true, 'Penambahan inventaris/aset Mutasi Bank');
        }

        $payablesPaid = $bsMeta['payables_paid'] ?? [];
        if ($unitCode === 'mohala' && ! empty($payablesPaid['SANGRIA_COMBINED'])) {
            $rem = (float) $payablesPaid['SANGRIA_COMBINED'];
            unset($payablesPaid['SANGRIA_COMBINED']);
            $bal2007 = 0.0;
            foreach ($bsRows as $row) {
                if (strtolower($row['category']) === 'liability' && (string) ($row['account_code'] ?? '') === '2007') {
                    $bal2007 = max(0.0, (float) $row['amount']);
                    break;
                }
            }
            $pay2007 = $bal2007 > 0 ? min($rem, $bal2007) : $rem;
            $payablesPaid['2007'] = ($payablesPaid['2007'] ?? 0.0) + $pay2007;
            $leftover = round($rem - $pay2007, 2);
            if ($leftover > 0.001) {
                $payablesPaid['2008'] = ($payablesPaid['2008'] ?? 0.0) + $leftover;
            }
        }

        foreach ($payablesPaid as $code => $paid) {
            if ($paid > 0.001) {
                $this->mutateTempBsRow($bsRows, 'liability', (string) $code, "Hutang {$code}", -(float) $paid, true, 'Pembayaran hutang bulan lalu');
            }
        }

        $periodLabel = Carbon::parse($targetPeriod)->translatedFormat('F Y');
        $this->mutateTempBsRow($bsRows, 'equity', '3099', "Laba {$periodLabel} (Sementara)", $netProfit, false, "Laba (Rugi) Sementara P&L {$entityCode}");

        foreach ($bsRows as $bsRow) {
            $this->addAggregated(
                $aggregated,
                $unitCode,
                $entityCode,
                $targetPeriod,
                'balance_sheet',
                $bsRow['category'],
                $bsRow['account_code'],
                $bsRow['account_name'],
                (float) $bsRow['amount'],
                $bsRow['notes']
            );
        }

        $warnings[] = "Neraca Sementara {$entityCode} disusun apa adanya dari saldo bulan lalu + saldo akhir Kas Besar/rekening bank, pelunasan piutang & hutang lalu, serta laba berjalan. Selisih Aktiva vs Pasiva tetap tampil karena stok akhir audit & tagihan akrual baru bulan berjalan (Gaji/Listrik/Sewa/Gudang) belum termasuk.";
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
     * Cari sheet yang memuat tabel DBE atau BKUBTU MJS (termasuk jika sheet ke-1 adalah PIVOT/REKAP).
     *
     * @return array{sheetName: ?string, headers: array<int, string>}
     */
    protected function resolveAquaSheetAndHeaders(string $filePath): array
    {
        $firstHeaders = $this->readFirstRowHeaders($filePath);
        $isAquaHeader = function (array $headers): bool {
            $upper = array_map(fn (string $h): string => strtoupper(trim($h)), $headers);
            $joined = implode('|', $upper);

            return ((str_contains($joined, 'ID DO') || str_contains($joined, 'ID_DO')) && str_contains($joined, 'DPP'))
                || str_contains($joined, 'SZDOCSTATUS')
                || str_contains($joined, 'NAMA_TRANSAKSI')
                || $this->isAquaPriceListHeader($upper);
        };

        if ($isAquaHeader($firstHeaders)) {
            return ['sheetName' => null, 'headers' => $firstHeaders];
        }

        $sheetNames = $this->listWorksheetNamesFast($filePath);
        foreach ($sheetNames as $idx => $sheetName) {
            if ($idx === 0) {
                continue;
            }
            $candidateHeaders = $this->readFirstRowHeaders($filePath, $sheetName);
            if ($isAquaHeader($candidateHeaders)) {
                return ['sheetName' => $sheetName, 'headers' => $candidateHeaders];
            }
        }

        foreach ($sheetNames as $sheetName) {
            $matchedRowHeaders = null;
            $this->readWorkbookSheetRows($filePath, $sheetName, function (array $row, int $rowNum) use (&$matchedRowHeaders): bool {
                $upper = array_map(fn (mixed $v): string => strtoupper(trim((string) $v)), $row);
                if ($this->isAquaPriceListHeader($upper)) {
                    $matchedRowHeaders = array_map(fn (mixed $v): string => trim((string) $v), $row);

                    return false;
                }

                return $rowNum < 6;
            });

            if ($matchedRowHeaders !== null) {
                return ['sheetName' => $sheetName, 'headers' => $matchedRowHeaders];
            }
        }

        return ['sheetName' => null, 'headers' => $firstHeaders];
    }

    /**
     * Cek apakah baris header merupakan tabel daftar harga pokok AQUA (kolom EXC PPN / INC PPN).
     *
     * @param  array<int, string>  $upperHeaders
     */
    protected function isAquaPriceListHeader(array $upperHeaders): bool
    {
        $joined = implode('|', $upperHeaders);

        return str_contains($joined, 'EXC PPN')
            || str_contains($joined, 'EXCL PPN')
            || (str_contains($joined, 'INC PPN') && ! str_contains($joined, 'ID DO') && ! str_contains($joined, 'ID_DO'));
    }

    /**
     * Baca daftar harga beli satuan per produk (EXC PPN) dari file HARGA BARU PER ... xlsx.
     *
     * @return array<string, float>
     */
    protected function parseAquaPriceListWorkbook(string $path, ?string $sheetName = null): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        if ($sheetName !== null && method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly([$sheetName]);
        }

        $spreadsheet = $reader->load($path);
        $ws = $sheetName !== null ? ($spreadsheet->getSheetByName($sheetName) ?? $spreadsheet->getSheet(0)) : $spreadsheet->getSheet(0);
        $maxRow = $ws->getHighestDataRow();
        $maxCol = Coordinate::columnIndexFromString($ws->getHighestDataColumn());

        $headerRow = null;
        $excCol = null;
        $incCol = null;
        $nameCol = null;

        for ($r = 1; $r <= min(10, $maxRow); $r++) {
            $rowUpper = [];
            for ($c = 1; $c <= $maxCol; $c++) {
                $val = $ws->getCell(Coordinate::stringFromColumnIndex($c).$r)->getCalculatedValue();
                $rowUpper[$c] = strtoupper(trim((string) $val));
            }

            if ($this->isAquaPriceListHeader(array_values($rowUpper))) {
                $headerRow = $r;
                foreach ($rowUpper as $colIdx => $label) {
                    if ($excCol === null && str_contains($label, 'EXC') && str_contains($label, 'PPN')) {
                        $excCol = $colIdx;
                    } elseif ($incCol === null && str_contains($label, 'INC') && str_contains($label, 'PPN')) {
                        $incCol = $colIdx;
                    } elseif ($nameCol === null && (str_contains($label, 'PRODUK') || str_contains($label, 'NAMA') || str_contains($label, 'ITEM') || str_contains($label, 'BARANG'))) {
                        $nameCol = $colIdx;
                    }
                }
                if ($nameCol === null) {
                    $refCol = $excCol ?? $incCol ?? 3;
                    $nameCol = max(1, $refCol - 1);
                }

                break;
            }
        }

        $prices = [];
        if ($headerRow !== null && ($excCol !== null || $incCol !== null)) {
            for ($r = $headerRow + 1; $r <= $maxRow; $r++) {
                $skuRaw = $ws->getCell(Coordinate::stringFromColumnIndex($nameCol).$r)->getCalculatedValue();
                $sku = strtoupper(trim((string) $skuRaw));
                if ($sku === '' || str_starts_with($sku, 'TOTAL')) {
                    continue;
                }

                $exc = $excCol !== null ? $this->cleanNumeric($ws->getCell(Coordinate::stringFromColumnIndex($excCol).$r)->getCalculatedValue()) : 0.0;
                $inc = $incCol !== null ? $this->cleanNumeric($ws->getCell(Coordinate::stringFromColumnIndex($incCol).$r)->getCalculatedValue()) : 0.0;

                if ($exc <= 0.0 && $inc > 0.0) {
                    $exc = round($inc / 1.11, 6);
                }

                if ($exc > 0.0) {
                    $prices[$sku] = $exc;
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $prices;
    }

    /**
     * Cocokkan nama SKU dari DBE terhadap daftar harga pokok (termasuk konversi eceran/galon kosong).
     *
     * @param  array<string, float>  $priceMap
     * @return array{price: float, factor: float, bucket: string}
     */
    protected function matchAquaPriceEntry(string $prodName, array $priceMap): array
    {
        $u = strtoupper(trim($prodName));
        if ($u === '' || str_contains($u, 'SGM') || str_contains($u, 'TISSUE') || str_starts_with($u, 'FOC')) {
            return ['price' => 0.0, 'factor' => 0.0, 'bucket' => 'main'];
        }

        if (isset($priceMap[$u])) {
            $bucket = str_contains($u, 'JUG ')
                ? (str_contains($u, 'VIT') ? 'jug_vit' : 'jug_aqua')
                : 'main';

            return ['price' => $priceMap[$u], 'factor' => 1.0, 'bucket' => $bucket];
        }

        if (str_contains($u, 'EMPTY BOTTLE') || str_contains($u, '5GLN BTL') || str_contains($u, '5GALLON BTL')) {
            $isVit = str_contains($u, 'VIT');
            $jugKey = $isVit ? 'JUG VIT 19L PC 55 MM' : 'JUG AQUA 19L PC 55 MM';
            $jugPrice = $priceMap[$jugKey] ?? 0.0;
            if ($jugPrice <= 0.0) {
                foreach ($priceMap as $pk => $pv) {
                    if (str_contains($pk, 'JUG') && (($isVit && str_contains($pk, 'VIT')) || (! $isVit && str_contains($pk, 'AQUA')))) {
                        $jugPrice = $pv;
                        break;
                    }
                }
            }

            return ['price' => $jugPrice, 'factor' => 1.0, 'bucket' => $isVit ? 'jug_vit' : 'jug_aqua'];
        }

        if (str_contains($u, '5GLN ISI') || str_contains($u, '5 GALLON')) {
            $isVit = str_contains($u, 'VIT');
            $key = $isVit ? '5 GALLON VIT LOCAL' : '5 GALLON AQUA LOCAL';
            $gallonPrice = $priceMap[$key] ?? 0.0;
            if ($gallonPrice <= 0.0) {
                foreach ($priceMap as $pk => $pv) {
                    if (str_contains($pk, '5 GALLON') && (($isVit && str_contains($pk, 'VIT')) || (! $isVit && str_contains($pk, 'AQUA')))) {
                        $gallonPrice = $pv;
                        break;
                    }
                }
            }

            return ['price' => $gallonPrice, 'factor' => 1.0, 'bucket' => 'main'];
        }

        if (str_contains($u, '10L')) {
            foreach ($priceMap as $pk => $pv) {
                if (str_contains($pk, '10L')) {
                    return ['price' => $pv, 'factor' => 1.0, 'bucket' => 'main'];
                }
            }
        }

        $packQty = preg_match('/1\s*X\s*(\d+)/', $u, $pm) === 1 ? (int) $pm[1] : null;
        $brand = str_contains($u, 'MIZONE') ? 'MIZONE' : (str_contains($u, 'VIT') ? 'VIT' : 'AQUA');

        if ($brand === 'MIZONE') {
            $needle = match (true) {
                str_contains($u, 'LYCHEE') => 'LYCHEE',
                str_contains($u, 'COCO') => 'COCO',
                str_contains($u, 'CRANBERRY') => 'CRANBERRY',
                default => null,
            };
            if ($needle !== null) {
                foreach ($priceMap as $pk => $pv) {
                    if (str_contains($pk, 'MIZONE') && str_contains($pk, $needle)) {
                        $basePack = preg_match('/1\s*X\s*(\d+)/', $pk, $bm) === 1 ? (int) $bm[1] : 12;
                        $factor = ($packQty !== null && $basePack > 1 && $packQty !== $basePack) ? ($packQty / $basePack) : 1.0;

                        return ['price' => $pv, 'factor' => $factor, 'bucket' => 'main'];
                    }
                }
            }
        }

        if (preg_match('/(\d{3,4})\s*ML/', $u, $mlMatch) === 1) {
            $mlToken = $mlMatch[1].'ML';
            $candidates = [];
            foreach ($priceMap as $pk => $pv) {
                if (str_contains($pk, $brand) && str_contains($pk, $mlToken)) {
                    $candidates[$pk] = $pv;
                }
            }

            $chosen = null;
            foreach (['GOSOK', 'REFLECTIONS', 'CUBE'] as $variantTag) {
                if (str_contains($u, $variantTag)) {
                    foreach ($candidates as $pk => $pv) {
                        if (str_contains($pk, $variantTag)) {
                            $chosen = $pk;
                            break 2;
                        }
                    }
                }
            }

            if ($chosen === null) {
                foreach ($candidates as $pk => $pv) {
                    if (! str_contains($pk, 'GOSOK') && ! str_contains($pk, 'CUBE') && ! str_contains($pk, 'REFLECTIONS')) {
                        $chosen = $pk;
                        break;
                    }
                }
            }

            if ($chosen === null && ! empty($candidates)) {
                $chosen = array_key_first($candidates);
            }

            if ($chosen !== null) {
                $basePack = preg_match('/1\s*X\s*(\d+)/', $chosen, $bm) === 1 ? (int) $bm[1] : 1;
                $factor = ($packQty !== null && $basePack > 1 && $packQty !== $basePack) ? ($packQty / $basePack) : 1.0;

                return ['price' => $priceMap[$chosen], 'factor' => $factor, 'bucket' => 'main'];
            }
        }

        return ['price' => 0.0, 'factor' => 0.0, 'bucket' => 'main'];
    }

    /**
     * Daftar nama worksheet tanpa memuat isi sel (ringan untuk XLSX besar).
     *
     * @return array<int, string>
     */
    protected function listWorksheetNamesFast(string $filePath): array
    {
        if ($this->isZipXlsx($filePath)) {
            $zip = new ZipArchive;
            if ($zip->open($filePath) === true) {
                try {
                    $wbXml = $zip->getFromName('xl/workbook.xml');
                    if ($wbXml !== false) {
                        $wb = @simplexml_load_string($wbXml);
                        if ($wb !== false && isset($wb->sheets->sheet)) {
                            $names = [];
                            foreach ($wb->sheets->sheet as $sNode) {
                                $names[] = (string) $sNode['name'];
                            }

                            return $names;
                        }
                    }
                } finally {
                    $zip->close();
                }
            }
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);

        return $reader->listWorksheetNames($filePath);
    }

    /**
     * Baca baris header pertama dari file XLSX secara ringan (streaming) atau XLS via PhpSpreadsheet.
     *
     * @return array<int, string>
     */
    protected function readFirstRowHeaders(string $filePath, ?string $targetSheetName = null): array
    {
        $headers = [];
        if ($this->isZipXlsx($filePath)) {
            $zip = new ZipArchive;
            if ($zip->open($filePath) === true) {
                try {
                    $sheetEntry = $this->resolveFirstWorksheetEntry($zip, $targetSheetName);
                    $stream = $zip->getStream($sheetEntry);
                    if ($stream !== false) {
                        $buf = '';
                        while (! feof($stream)) {
                            $buf .= (string) fread($stream, 65536);
                            if (str_contains($buf, '</row>') || str_contains($buf, '<sheetData/>')) {
                                break;
                            }
                        }
                        fclose($stream);

                        $firstRowPos = strpos($buf, '<row');
                        $firstEndPos = $firstRowPos !== false ? strpos($buf, '</row>', $firstRowPos) : false;
                        if ($firstRowPos !== false && $firstEndPos !== false) {
                            $rowXml = substr($buf, $firstRowPos, $firstEndPos - $firstRowPos + 6);
                            $openEnd = strpos($rowXml, '>');
                            $rowAttr = $openEnd !== false ? substr($rowXml, 0, $openEnd) : '';
                            $rowNum = preg_match('/\br="(\d+)"/', $rowAttr, $rm) === 1 ? (int) $rm[1] : 1;

                            if ($rowNum === 1) {
                                $colCache = [];
                                $rawCells = $this->extractXlsxRowCells($rowXml, $colCache);
                                $neededStrings = [];
                                foreach ($rawCells as $cellInfo) {
                                    if ($cellInfo['is_shared'] && $cellInfo['value'] !== '') {
                                        $neededStrings[] = (int) $cellInfo['value'];
                                    }
                                }
                                $sharedStrings = ! empty($neededStrings)
                                    ? $this->readXlsxSharedStringsUpTo($zip, max($neededStrings))
                                    : [];

                                foreach ($rawCells as $colIdx => $cellInfo) {
                                    $val = $cellInfo['is_shared']
                                        ? ($sharedStrings[(int) $cellInfo['value']] ?? '')
                                        : $cellInfo['value'];
                                    $headers[(int) $colIdx] = trim((string) $val);
                                }
                            }
                        }
                    }
                } finally {
                    $zip->close();
                }

                return $headers;
            }
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetNames($filePath);
        $sheetToLoad = $targetSheetName ?? ($sheets[0] ?? null);
        if ($sheetToLoad !== null) {
            $reader->setLoadSheetsOnly([$sheetToLoad]);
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
     * @param  array<int, int>|null  $onlyColIndices
     */
    protected function iterateFileRows(string $filePath, callable $callback, ?string $targetSheetName = null, ?array $onlyColIndices = null): void
    {
        if ($this->isZipXlsx($filePath)) {
            $this->streamXlsxSheet($filePath, function (array $row, int $rowNumber) use ($callback): bool {
                if ($rowNumber >= 2) {
                    $callback($row);
                }

                return true;
            }, $targetSheetName, $onlyColIndices);

            return;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetNames($filePath);
        $sheetToLoad = $targetSheetName ?? ($sheets[0] ?? null);
        if ($sheetToLoad !== null) {
            $reader->setLoadSheetsOnly([$sheetToLoad]);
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
     * Streaming reader XLSX berbasis ZipArchive tanpa menyalin XML ke disk, mendukung filter kolom opsional.
     *
     * @param  callable(array<int, mixed>, int): bool  $onRow  Return false untuk berhenti lebih awal.
     * @param  array<int, int>|null  $onlyColIndices
     */
    protected function streamXlsxSheet(string $filePath, callable $onRow, ?string $targetSheetName = null, ?array $onlyColIndices = null): void
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException("Gagal membuka arsip XLSX: {$filePath}");
        }

        try {
            $sharedStrings = $this->readXlsxSharedStrings($zip);
            $sheetEntry = $this->resolveFirstWorksheetEntry($zip, $targetSheetName);

            $stream = $zip->getStream($sheetEntry);
            if ($stream === false) {
                throw new \RuntimeException("Worksheet '{$sheetEntry}' tidak ditemukan dalam XLSX.");
            }

            $wantedMap = $onlyColIndices !== null ? array_flip($onlyColIndices) : null;
            $wantedLetters = null;
            if ($onlyColIndices !== null) {
                $wantedLetters = [];
                foreach ($onlyColIndices as $cIdx) {
                    $colStr = Coordinate::stringFromColumnIndex((int) $cIdx + 1);
                    $wantedLetters[$colStr] = (int) $cIdx;
                }
            }

            try {
                $buf = '';
                $currentRowNum = 0;
                $colCache = [];
                $stopped = false;

                $processXmlBlock = function (string $block) use (
                    &$currentRowNum,
                    &$colCache,
                    &$stopped,
                    $wantedMap,
                    $wantedLetters,
                    &$sharedStrings,
                    $onRow
                ): void {
                    $rowParts = explode('</row>', $block);
                    array_pop($rowParts);

                    foreach ($rowParts as $rp) {
                        $rowStart = strpos($rp, '<row');
                        if ($rowStart === false) {
                            continue;
                        }
                        $tagEnd = strpos($rp, '>', $rowStart);
                        if ($tagEnd === false) {
                            continue;
                        }
                        $rowHeader = substr($rp, $rowStart, $tagEnd - $rowStart);
                        if (preg_match('/\br="(\d+)"/', $rowHeader, $rm) === 1) {
                            $currentRowNum = (int) $rm[1];
                        } else {
                            $currentRowNum++;
                        }

                        if ($rp[$tagEnd - 1] === '/') {
                            if ($onRow([], $currentRowNum) === false) {
                                $stopped = true;

                                return;
                            }

                            continue;
                        }

                        $rowVals = [];
                        $cParts = explode('<c ', substr($rp, $tagEnd + 1));
                        $cCount = count($cParts);
                        $seqCol = 0;

                        for ($i = 1; $i < $cCount; $i++) {
                            $cell = $cParts[$i];
                            $cOpenEnd = strpos($cell, '>');
                            if ($cOpenEnd === false) {
                                continue;
                            }

                            $attrs = substr($cell, 0, $cOpenEnd);
                            $rPos = strpos($attrs, 'r="');
                            if ($rPos !== false) {
                                $rStart = $rPos + 3;
                                $rEnd = strpos($attrs, '"', $rStart);
                                $ref = $rEnd !== false ? substr($attrs, $rStart, $rEnd - $rStart) : '';

                                if ($wantedLetters !== null && $ref !== '') {
                                    $colLetters = rtrim($ref, '0123456789');
                                    if (! isset($wantedLetters[$colLetters])) {
                                        continue;
                                    }
                                    $colIdx = $wantedLetters[$colLetters];
                                } else {
                                    $colIdx = $ref !== '' ? $this->cellRefToColIndex($ref, $colCache) : $seqCol;
                                    if ($wantedMap !== null && ! isset($wantedMap[$colIdx])) {
                                        $seqCol = $colIdx + 1;

                                        continue;
                                    }
                                }
                            } else {
                                $colIdx = $seqCol;
                                if ($wantedMap !== null && ! isset($wantedMap[$colIdx])) {
                                    $seqCol++;

                                    continue;
                                }
                            }
                            $seqCol = $colIdx + 1;

                            if ($cOpenEnd > 0 && $cell[$cOpenEnd - 1] === '/') {
                                $rowVals[$colIdx] = '';

                                continue;
                            }

                            $body = substr($cell, $cOpenEnd + 1);
                            $val = '';

                            if (str_contains($body, '<v')) {
                                $vStart = strpos($body, '<v');
                                $vGt = strpos($body, '>', $vStart);
                                $vEnd = $vGt !== false ? strpos($body, '</v>', $vGt + 1) : false;
                                if ($vGt !== false && $vEnd !== false && $body[$vGt - 1] !== '/') {
                                    $raw = substr($body, $vGt + 1, $vEnd - $vGt - 1);
                                    if (str_contains($attrs, 't="s"')) {
                                        $val = $sharedStrings[(int) $raw] ?? '';
                                    } else {
                                        $val = str_contains($raw, '&')
                                            ? html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8')
                                            : $raw;
                                    }
                                }
                            } elseif (str_contains($body, '<is')) {
                                $isStart = strpos($body, '<is');
                                $isGt = strpos($body, '>', $isStart);
                                $isEnd = $isGt !== false ? strpos($body, '</is>', $isGt + 1) : false;
                                if ($isGt !== false && $isEnd !== false) {
                                    $isBody = substr($body, $isGt + 1, $isEnd - $isGt - 1);
                                    if (str_contains($isBody, '<rPr>')) {
                                        $isBody = preg_replace('/<rPr>.*?<\/rPr>/s', '', $isBody) ?? $isBody;
                                    }
                                    $stripped = strip_tags($isBody);
                                    $val = str_contains($stripped, '&')
                                        ? html_entity_decode($stripped, ENT_QUOTES | ENT_XML1, 'UTF-8')
                                        : $stripped;
                                }
                            }

                            $rowVals[$colIdx] = $val;
                        }

                        if ($onRow($rowVals, $currentRowNum) === false) {
                            $stopped = true;

                            return;
                        }
                    }
                };

                while (! feof($stream) && ! $stopped) {
                    $buf .= (string) fread($stream, 2097152);
                    $lastEnd = strrpos($buf, '</row>');
                    if ($lastEnd === false) {
                        continue;
                    }
                    $ready = substr($buf, 0, $lastEnd + 6);
                    $buf = substr($buf, $lastEnd + 6);
                    $processXmlBlock($ready);
                }

                if (! $stopped && $buf !== '' && str_contains($buf, '</row>')) {
                    $processXmlBlock($buf);
                }
            } finally {
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Ekstrak pasangan indeks kolom & metadata sel mentah dari XML satu baris &lt;row&gt; (khusus pembacaan header cepat).
     *
     * @param  array<string, int>  $colCache
     * @return array<int, array{is_shared: bool, value: string}>
     */
    protected function extractXlsxRowCells(string $rowXml, array &$colCache): array
    {
        $cells = [];
        $tagEnd = strpos($rowXml, '>');
        if ($tagEnd === false) {
            return $cells;
        }
        $cParts = explode('<c ', substr($rowXml, $tagEnd + 1));
        $seqCol = 0;

        for ($i = 1, $n = count($cParts); $i < $n; $i++) {
            $cell = $cParts[$i];
            $cOpenEnd = strpos($cell, '>');
            if ($cOpenEnd === false) {
                continue;
            }

            $attrs = substr($cell, 0, $cOpenEnd);
            $colIdx = $seqCol;
            if (preg_match('/\br="([^"]+)"/', $attrs, $rm) === 1) {
                $colIdx = $this->cellRefToColIndex($rm[1], $colCache);
            }
            $seqCol = $colIdx + 1;

            $isShared = str_contains($attrs, 't="s"');
            $body = substr($cell, $cOpenEnd + 1);
            $val = '';
            if (preg_match('/<v[^>]*>(.*?)<\/v>/s', $body, $vm) === 1) {
                $val = $isShared
                    ? $vm[1]
                    : (str_contains($vm[1], '&') ? html_entity_decode($vm[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : $vm[1]);
            } elseif (preg_match('/<is[^>]*>(.*?)<\/is>/s', $body, $im) === 1) {
                $isBody = preg_replace('/<rPr>.*?<\/rPr>/s', '', $im[1]) ?? $im[1];
                $stripped = strip_tags($isBody);
                $val = str_contains($stripped, '&') ? html_entity_decode($stripped, ENT_QUOTES | ENT_XML1, 'UTF-8') : $stripped;
                $isShared = false;
            }

            $cells[$colIdx] = ['is_shared' => $isShared, 'value' => $val];
        }

        return $cells;
    }

    /**
     * Ekstrak daftar sharedStrings dari arsip XLSX hingga indeks tertentu saja (untuk header baris 1).
     *
     * @return array<int, string>
     */
    protected function readXlsxSharedStringsUpTo(ZipArchive $zip, int $maxIndex): array
    {
        $stream = $zip->getStream('xl/sharedStrings.xml');
        if ($stream === false) {
            return [];
        }

        $tempXml = tempnam(sys_get_temp_dir(), 'xss_hdr_');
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
                        if (count($strings) > $maxIndex) {
                            break;
                        }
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
     * Cari path XML worksheet di dalam file XLSX (pertama secara default, atau berdasarkan nama sheet).
     */
    protected function resolveFirstWorksheetEntry(ZipArchive $zip, ?string $targetSheetName = null): string
    {
        if ($targetSheetName !== null) {
            $wbXml = $zip->getFromName('xl/workbook.xml');
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($wbXml !== false && $relsXml !== false) {
                $relMap = [];
                $rels = @simplexml_load_string($relsXml);
                if ($rels !== false) {
                    foreach ($rels->Relationship as $rel) {
                        $relMap[(string) $rel['Id']] = ltrim((string) $rel['Target'], '/');
                    }
                }
                $wb = @simplexml_load_string($wbXml);
                if ($wb !== false && isset($wb->sheets->sheet)) {
                    $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
                    foreach ($wb->sheets->sheet as $sNode) {
                        if (strcasecmp(trim((string) $sNode['name']), trim($targetSheetName)) === 0) {
                            $rId = (string) $sNode->attributes($rNs)['id'];
                            $target = $relMap[$rId] ?? '';
                            if ($target !== '') {
                                return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                            }
                        }
                    }
                }
            }
        }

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
