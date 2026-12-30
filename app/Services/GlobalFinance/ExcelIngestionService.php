<?php

namespace App\Services\GlobalFinance;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\GlobalIngestionLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ExcelIngestionService
{
    /**
     * Naikkan batas memori PHP sesuai kapasitas maksimal yang diizinkan server
     * agar tidak memicu warning saat max_memory_limit server lebih rendah dari target.
     */
    protected function ensureMemoryLimit(int $desiredMb = 1024): void
    {
        $desiredBytes = $desiredMb * 1024 * 1024;
        $currentBytes = $this->parseMemoryLimitToBytes(ini_get('memory_limit'));

        if ($currentBytes === -1 || $currentBytes >= $desiredBytes) {
            return;
        }

        $maxLimitRaw = ini_get('max_memory_limit');
        $maxBytes = $maxLimitRaw !== false ? $this->parseMemoryLimitToBytes($maxLimitRaw) : -1;
        $targetBytes = $maxBytes > 0 ? min($desiredBytes, $maxBytes) : $desiredBytes;

        if ($targetBytes <= $currentBytes) {
            return;
        }

        $targetMb = (int) floor($targetBytes / (1024 * 1024));
        if ($targetMb > 0) {
            @ini_set('memory_limit', $targetMb.'M');
        }
    }

    /**
     * Konversi nilai konfigurasi memori PHP (misal 512M, 1G, -1) menjadi byte.
     */
    protected function parseMemoryLimitToBytes(string|false $value): int
    {
        if ($value === false) {
            return 0;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '-1') {
            return $trimmed === '-1' ? -1 : 0;
        }

        $unit = strtolower(substr($trimmed, -1));
        $number = (int) $trimmed;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Deteksi tipe unit bisnis dari file Excel berdasarkan lembar kerja dan teks header.
     *
     * @return array{type: string, label: string, sheets: array<string>}
     */
    public function detectFileType(string $filePath): array
    {
        if (! file_exists($filePath)) {
            throw new \InvalidArgumentException("File tidak ditemukan: {$filePath}");
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $sheetNames = $reader->listWorksheetNames($filePath);

        // Fast probe: baca hanya sheet pertama baris 1-6
        $reader->setReadDataOnly(true);
        if ($sheetNames !== [] && method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly([$sheetNames[0]]);
        }
        $spreadsheet = $reader->load($filePath);
        $firstSheet = $spreadsheet->getSheet(0);

        $headerText = '';
        for ($r = 1; $r <= 6; $r++) {
            foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $col) {
                $val = $firstSheet->getCell($col.$r)->getValue();
                if ($val !== null && $val !== '') {
                    $headerText .= ' '.(string) $val;
                }
            }
        }
        $upperHeader = mb_strtoupper($headerText, 'UTF-8');
        $upperSheets = array_map(fn (string $s): string => mb_strtoupper($s, 'UTF-8'), $sheetNames);

        // 0. Deteksi Template Universal Holding
        if (
            in_array('LAPORAN KEUANGAN', $upperSheets) ||
            str_contains($upperHeader, 'TEMPLATE IMPORT') ||
            str_contains($upperHeader, 'KODE CABANG') ||
            str_contains($upperHeader, 'KODE ENTITAS')
        ) {
            return [
                'type' => 'universal_template',
                'label' => 'Template Universal Holding',
                'sheets' => $sheetNames,
            ];
        }

        // 0b. Deteksi File Gabungan Konsolidasi Multi-Unit (misal MJP + MJS + MJX)
        $hasMjpSheets = false;
        $hasMjsSheets = false;
        $hasMjxSheets = false;
        foreach ($upperSheets as $s) {
            if (str_contains($s, 'MJP')) {
                $hasMjpSheets = true;
            }
            if (str_contains($s, 'MJS') && ! str_contains($s, 'MJSM')) {
                $hasMjsSheets = true;
            }
            if (str_contains($s, 'MJX')) {
                $hasMjxSheets = true;
            }
        }
        $multiCount = ($hasMjpSheets ? 1 : 0) + ($hasMjsSheets ? 1 : 0) + ($hasMjxSheets ? 1 : 0);
        if ($multiCount >= 2) {
            $labels = [];
            if ($hasMjpSheets) {
                $labels[] = 'Unilever (MJP)';
            }
            if ($hasMjsSheets) {
                $labels[] = 'AQUA (MJS)';
            }
            if ($hasMjxSheets) {
                $labels[] = 'Xtrans (MJX)';
            }

            return [
                'type' => 'unified_multi_unit',
                'label' => 'Laporan Gabungan Konsolidasi ('.implode(', ', $labels).')',
                'sheets' => $sheetNames,
                'detected_units' => array_keys(array_filter([
                    'fmcg' => $hasMjpSheets,
                    'aqua' => $hasMjsSheets,
                    'xtrans' => $hasMjxSheets,
                ])),
            ];
        }

        // 0. Deteksi Mohala Bakery & Sangria Resto (PNL & Neraca)
        $isMohalaBrand = str_contains($upperHeader, 'MOHALA BAKERY')
            || in_array('INVESTASI AWAL MOHALA', $upperSheets, true)
            || str_contains($upperHeader, 'OMSET TO SANGRIA');
        $isSangriaBrand = str_contains($upperHeader, 'SANGRIA RESTO')
            || in_array('INVESTASI AWAL SANGRIA', $upperSheets, true)
            || str_contains($upperHeader, 'OMSET LAIN-LAIN DARI MOHALA');

        if ($isMohalaBrand) {
            if (in_array('PNL', $upperSheets, true) && ! str_contains($upperHeader, 'NERACA')) {
                return [
                    'type' => 'mohala_pnl',
                    'label' => 'Mohala Bakery — Laba Rugi (PNL)',
                    'sheets' => $sheetNames,
                ];
            }

            if (str_contains($upperHeader, 'NERACA') || str_contains($upperHeader, 'AKTIVA')) {
                return [
                    'type' => 'mohala_bs',
                    'label' => 'Mohala Bakery — Neraca (Balance Sheet)',
                    'sheets' => $sheetNames,
                ];
            }
        }

        if ($isSangriaBrand) {
            if (in_array('PNL', $upperSheets, true) && ! str_contains($upperHeader, 'NERACA')) {
                return [
                    'type' => 'sangria_pnl',
                    'label' => 'Sangria Resto — Laba Rugi (PNL)',
                    'sheets' => $sheetNames,
                ];
            }

            if (str_contains($upperHeader, 'NERACA') || str_contains($upperHeader, 'AKTIVA')) {
                return [
                    'type' => 'sangria_bs',
                    'label' => 'Sangria Resto — Neraca (Balance Sheet)',
                    'sheets' => $sheetNames,
                ];
            }
        }

        // 0c. Deteksi Café DKK (PT Mekar Jetayu Auto Boga - PNL & Neraca)
        $isDkkBrand = str_contains($upperHeader, 'CAFÉ DKK')
            || str_contains($upperHeader, 'CAFE DKK')
            || str_contains($upperHeader, 'MEKAR JETAYU AUTO BOGA');

        if ($isDkkBrand) {
            if (in_array('NERACA', $upperSheets, true) || str_contains($upperHeader, 'NERACA') || str_contains($upperHeader, 'AKTIVA')) {
                return [
                    'type' => 'dkk_bs',
                    'label' => 'Café DKK — Neraca (Balance Sheet)',
                    'sheets' => $sheetNames,
                ];
            }

            return [
                'type' => 'dkk_pnl',
                'label' => 'Café DKK — Laba Rugi (PNL)',
                'sheets' => $sheetNames,
            ];
        }

        // 1. Deteksi Xtrans (PT Mekar Jaya Xtrans Jaya)
        if (
            str_contains($upperHeader, 'XTRANS') ||
            str_contains($upperHeader, 'PT MEKAR JAYA XTRANS') ||
            in_array('BS DET.', $upperSheets) ||
            (in_array('PL', $upperSheets) && in_array('BS DET.', $upperSheets))
        ) {
            return [
                'type' => 'xtrans',
                'label' => 'Xtrans (PT Mekar Jaya Xtrans Jaya)',
                'sheets' => $sheetNames,
            ];
        }

        // 1b. Deteksi File Gabungan MJSM (ABC + CCOD) & Neraca (split ABC/CCOD maupun 1-sheet PL Depo + BS)
        $hasAbcSheets = false;
        $hasCcodSheets = false;
        $hasBsSheets = false;
        $hasPlDepoSheet = false;
        foreach ($upperSheets as $s) {
            if (str_contains($s, 'ABC')) {
                $hasAbcSheets = true;
            }
            if (str_contains($s, 'CCOD')) {
                $hasCcodSheets = true;
            }
            if ($s === 'BS' || str_contains($s, 'BS ') || str_contains($s, ' BS')) {
                $hasBsSheets = true;
            }
            if ($this->isMjsmPnlSheetTitle($s)) {
                $hasPlDepoSheet = true;
            }
        }
        $isCombinedMjsmPl = $hasPlDepoSheet
            && (str_contains($upperHeader, 'MULTIKARYA') || str_contains($upperHeader, 'PROFIT & LOSS DEPO'));
        if (($hasAbcSheets && $hasCcodSheets && $hasBsSheets) || $isCombinedMjsmPl) {
            return [
                'type' => 'mjsm_ccod',
                'label' => 'PL & BS MJSM+CCOD (PT Mekar Jaya Sentosa Multikarya)',
                'sheets' => $sheetNames,
            ];
        }

        // 2. Deteksi CCOD (PT Mekar Jaya Sentosa Multikarya - 12 Cabang)
        $isCcodDept = str_contains($upperHeader, 'MULTIKARYA') || str_contains($upperHeader, 'BY DEPARTMENT') || str_contains($upperHeader, 'CCOD');
        if ($isCcodDept) {
            return [
                'type' => 'ccod',
                'label' => 'CCOD (12 Cabang)',
                'sheets' => $sheetNames,
            ];
        }

        // 2a. Deteksi P&L + Neraca Konsolidasi CV Mekar Jaya Perkasa (Sheet PL + BS)
        if (
            str_contains($upperHeader, 'MEKAR JAYA PERKASA')
            && in_array('PL', $upperSheets, true)
            && in_array('BS', $upperSheets, true)
        ) {
            return [
                'type' => 'fmcg_mjp_pl_bs',
                'label' => 'Unilever / MJP (PL & BS Konsolidasi CV MJP)',
                'sheets' => $sheetNames,
            ];
        }

        // 2b. Deteksi Neraca FMCG (CV Mekar Jaya Perkasa - Balance Sheet)
        if (
            str_contains($upperHeader, 'MEKAR JAYA PERKASA') &&
            (str_contains($upperHeader, 'BALANCE SHEET') || str_contains($upperHeader, 'NERACA') || in_array('BALANCE SHEET', $upperSheets) || in_array('BS', $upperSheets))
        ) {
            return [
                'type' => 'fmcg_bs',
                'label' => 'Neraca FMCG (CV Mekar Jaya Perkasa)',
                'sheets' => $sheetNames,
            ];
        }

        // 3. Deteksi Unilever FMCG (9 Depo Cabang)
        $fmcgDepoKnown = ['BMG', 'PWT', 'PML GT', 'PML MT', 'WLR', 'RDK', 'PWJ', 'KBM', 'PKL', 'TGL', 'KDS', 'CRB', 'KNG'];
        $hasDepoSheets = count(array_intersect($upperSheets, $fmcgDepoKnown)) > 0;
        if ($hasDepoSheets) {
            return [
                'type' => 'fmcg',
                'label' => 'Unilever (9 Depo Cabang)',
                'sheets' => $sheetNames,
            ];
        }

        // 4. Deteksi AQUA (Danone - CV Mekar Jaya Sentosa - Sheet PL & BS)
        if (
            (in_array('PL', $upperSheets) && (in_array('BS', $upperSheets) || in_array('BS DET.', $upperSheets))) &&
            (str_contains($upperHeader, 'MEKAR JAYA SENTOSA') || str_contains($upperHeader, 'MJS') || str_contains($upperHeader, 'AQUA') || str_contains($upperHeader, 'TIV'))
        ) {
            return [
                'type' => 'aqua',
                'label' => 'AQUA (CV Mekar Jaya Sentosa)',
                'sheets' => $sheetNames,
            ];
        }

        // 3. Deteksi SPBU
        if (
            str_contains($upperHeader, 'SPBU') ||
            str_contains($upperHeader, 'PERTALITE') ||
            str_contains($upperHeader, 'PERTAMAX') ||
            str_contains($upperHeader, 'BIOSOLAR') ||
            in_array('DISPENSER', $upperSheets)
        ) {
            return [
                'type' => 'spbu',
                'label' => 'SPBU (PT Air Mekar Jaya)',
                'sheets' => $sheetNames,
            ];
        }

        // 4. Deteksi Retail Store
        if (
            str_contains($upperHeader, 'IQOS') ||
            str_contains($upperHeader, 'TEREA') ||
            str_contains($upperHeader, 'HEETS') ||
            str_contains($upperHeader, 'RETAIL')
        ) {
            return [
                'type' => 'iqos',
                'label' => 'Retail Store (PT Mekar Retail Jaya)',
                'sheets' => $sheetNames,
            ];
        }

        // 5. Deteksi Kandang (PT Mekar Jaya Kurnia Bersama - MJKB Pemalang & Kebumen)
        if (
            str_contains($upperHeader, 'KURNIA BERSAMA') ||
            str_contains($upperHeader, 'MJKB') ||
            str_contains($upperHeader, 'KANDANG') ||
            in_array('PNL PEMALANG', $upperSheets) ||
            in_array('PNL KEBUMEN', $upperSheets) ||
            in_array('BIAYA OPS KANDANG PEMALANG', $upperSheets)
        ) {
            return [
                'type' => 'kandang',
                'label' => 'Kandang (PT Mekar Jaya Kurnia Bersama)',
                'sheets' => $sheetNames,
            ];
        }

        return [
            'type' => 'unknown',
            'label' => 'Format Tidak Dikenal',
            'sheets' => $sheetNames,
        ];
    }

    /**
     * Validasi apakah file Excel sesuai dengan unit bisnis yang dipilih oleh pengguna.
     *
     * @throws \InvalidArgumentException
     */
    public function validateBusinessUnit(string $filePath, string $selectedType): void
    {
        $detected = $this->detectFileType($filePath);

        // Jika file berupa template universal holding atau file gabungan multi-unit, selalu valid
        if ($detected['type'] === 'universal_template' || $detected['type'] === 'unified_multi_unit' || $selectedType === 'auto') {
            return;
        }

        // File MJSM+CCOD atau CCOD valid untuk unit 'abc' dan 'ccod'
        if (in_array($detected['type'], ['mjsm_ccod', 'ccod']) && in_array($selectedType, ['abc', 'ccod'])) {
            return;
        }

        if (in_array($detected['type'], ['mohala_pnl', 'mohala_bs'], true) && $selectedType === 'mohala') {
            return;
        }

        if (in_array($detected['type'], ['sangria_pnl', 'sangria_bs'], true) && $selectedType === 'sangria') {
            return;
        }

        if (in_array($detected['type'], ['mohala_pnl', 'mohala_bs', 'sangria_pnl', 'sangria_bs'], true) && $selectedType === 'mohala_sangria') {
            return;
        }

        if (in_array($detected['type'], ['dkk_pnl', 'dkk_bs'], true) && $selectedType === 'dkk') {
            return;
        }

        if ($selectedType === 'ferdinand_satu_pintu') {
            $ferdinandAllowed = ['unified_multi_unit', 'universal_template', 'fmcg', 'fmcg_bs', 'fmcg_mjp_pl_bs', 'aqua', 'mjs_summary', 'xtrans', 'mjsm_ccod', 'ccod'];
            if (in_array($detected['type'], $ferdinandAllowed, true)) {
                return;
            }

            throw new \InvalidArgumentException(
                "Validasi Format Gagal: File ini terdeteksi sebagai {$detected['label']}, bukan bagian dari 5 unit Ferdinand Winoto (Unilever, AQUA, Xtrans, ABC, CCOD)."
            );
        }

        $selectedLabel = match ($selectedType) {
            'fmcg' => 'Unilever (9 Depo Cabang)',
            'aqua' => 'AQUA (CV Mekar Jaya Sentosa)',
            'xtrans' => 'Xtrans (PT Mekar Jaya Xtrans Jaya)',
            'ccod' => 'CCOD (12 Cabang)',
            'kandang' => 'Kandang (PT Mekar Jaya Kurnia Bersama)',
            'mohala_sangria' => 'Satu Pintu Viona — Mohala Bakery x Sangria Resto',
            'ferdinand_satu_pintu' => 'Satu Pintu Ferdinand Winoto (Unilever, AQUA, Xtrans, ABC, CCOD)',
            'dkk' => 'Café DKK (PT Mekar Jetayu Auto Boga)',
            default => strtoupper($selectedType),
        };

        // Jika terdeteksi jelas sebagai unit bisnis yang berbeda atau rekap pusat
        if ($detected['type'] !== 'unknown' && $detected['type'] !== $selectedType) {
            if ($selectedType === 'fmcg' && in_array($detected['type'], ['fmcg_bs', 'fmcg_mjp_pl_bs'], true)) {
                return;
            }

            if ($detected['type'] === 'aqua' && $selectedType === 'fmcg') {
                throw new \InvalidArgumentException(
                    "Validasi Format Gagal: File ini terdeteksi sebagai {$detected['label']}. ".
                    "Unit 'Unilever' mewajibkan file Laporan 9 Depo Cabang (yang memiliki sheet: BMG, PWT, PML GT, PML MT, WLR, RDK, PWJ, KBM, PKL seperti 'PL Depo Persentase MJP Jan 24 - Dec 26.xlsx'). ".
                    'File laporan rekapitulasi Danone AQUA harus diimpor melalui kotak unit AQUA.'
                );
            }

            throw new \InvalidArgumentException(
                "Validasi Format Gagal: File ini terdeteksi sebagai {$detected['label']}, bukan untuk {$selectedLabel}. ".
                "Mohon pastikan Anda mengunggah file pada kotak {$detected['label']}."
            );
        }

        // Cek kriteria lembar kerja untuk FMCG
        $upperSheets = array_map('strtoupper', $detected['sheets']);
        $fmcgDepoKnown = ['BMG', 'PWT', 'PML GT', 'PML MT', 'WLR', 'RDK', 'PWJ', 'KBM', 'PKL'];
        $hasDepoSheets = count(array_intersect($upperSheets, $fmcgDepoKnown)) > 0;

        if ($selectedType === 'fmcg' && ! $hasDepoSheets && ! in_array($detected['type'], ['fmcg_bs', 'fmcg_mjp_pl_bs'], true)) {
            throw new \InvalidArgumentException(
                'Validasi Format Gagal: File ini tidak memiliki lembar kerja cabang 9 Depo FMCG (BMG, PWT, PML GT, PML MT, WLR, RDK, PWJ, KBM, PKL) maupun format Neraca Resmi CV Mekar Jaya Perkasa. '.
                'Pastikan Anda mengunggah file laporan resmi per-depo FMCG atau menggunakan Template Universal Holding.'
            );
        }

        // Jika format tidak dikenali secara umum, cek kriteria lembar kerja minimal
        if ($detected['type'] === 'unknown') {
            if ($selectedType === 'xtrans' && ! in_array('PL', $upperSheets) && ! in_array('BS DET.', $upperSheets)) {
                throw new \InvalidArgumentException(
                    "Validasi Format Gagal: File tidak memiliki sheet 'PL' atau 'BS Det.'. Format tidak sesuai dengan laporan resmi PT Mekar Jaya Xtrans Jaya."
                );
            }
            if ($selectedType === 'kandang' && ! in_array('PNL PEMALANG', $upperSheets) && ! in_array('PNL KEBUMEN', $upperSheets) && ! in_array('NERACA', $upperSheets)) {
                throw new \InvalidArgumentException(
                    "Validasi Format Gagal: File tidak memiliki sheet 'pnl pemalang', 'pnl kebumen', atau 'neraca'. Format tidak sesuai dengan laporan resmi PT Mekar Jaya Kurnia Bersama."
                );
            }
        }
    }

    /**
     * Lakukan pratinjau dan analisis file Excel sebelum konfirmasi import (mirip sistem SIR-IQOS).
     *
     * @return array<string, mixed>
     */
    public function previewFile(string $filePath, string $targetType, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $filename = $filename ?: basename($filePath);
        $fileSize = file_exists($filePath) ? filesize($filePath) : 0;
        $fileHash = file_exists($filePath) ? hash_file('sha256', $filePath) : '';

        $sizeFormatted = $fileSize > 1048576
            ? round($fileSize / 1048576, 2).' MB'
            : round($fileSize / 1024, 1).' KB';

        $detected = $this->detectFileType($filePath);
        $detectedType = $detected['type'];
        $detectedLabel = $detected['label'];
        $sheets = $detected['sheets'] ?? [];

        $unit = ! in_array($targetType, ['auto', 'mohala_sangria', 'ferdinand_satu_pintu'], true)
            ? GlobalBusinessUnit::where('code', $targetType)->first()
            : null;
        $targetLabel = match ($targetType) {
            'auto' => 'Satu Pintu (Otomatis Multi-Unit)',
            'mohala_sangria' => 'Satu Pintu — Viona Delian (Mohala Bakery x Sangria Resto)',
            'ferdinand_satu_pintu' => 'Satu Pintu — Ferdinand Winoto (Unilever, AQUA, Xtrans, ABC, CCOD)',
            default => $unit ? $unit->name : strtoupper($targetType),
        };

        $ferdinandAllowedTypes = ['unified_multi_unit', 'universal_template', 'fmcg', 'fmcg_bs', 'fmcg_mjp_pl_bs', 'aqua', 'mjs_summary', 'xtrans', 'mjsm_ccod', 'ccod'];

        // Kesesuaian tipe usaha
        $isTypeMatch = ($targetType === 'auto'
            || ($targetType === 'ferdinand_satu_pintu' && in_array($detectedType, $ferdinandAllowedTypes, true))
            || ($targetType !== 'ferdinand_satu_pintu' && $targetType !== 'mohala_sangria' && (
                $detectedType === 'unified_multi_unit'
                || $detectedType === 'universal_template'
                || $detectedType === $targetType
                || ($targetType === 'fmcg' && in_array($detectedType, ['fmcg_bs', 'fmcg_mjp_pl_bs'], true))
                || ($detectedType === 'mjsm_ccod' && in_array($targetType, ['abc', 'ccod'], true))
                || (in_array($detectedType, ['mohala_pnl', 'mohala_bs'], true) && $targetType === 'mohala')
                || (in_array($detectedType, ['sangria_pnl', 'sangria_bs'], true) && $targetType === 'sangria')
                || (in_array($detectedType, ['dkk_pnl', 'dkk_bs'], true) && $targetType === 'dkk')
            ))
            || (in_array($detectedType, ['mohala_pnl', 'mohala_bs', 'sangria_pnl', 'sangria_bs'], true) && $targetType === 'mohala_sangria'));
        $matchError = null;
        if (! $isTypeMatch && $detectedType !== 'unknown') {
            if (($detectedType === 'aqua' || $detectedType === 'mjs_summary') && $targetType === 'fmcg') {
                $matchError = "File ini adalah Laporan AQUA Danone (CV Mekar Jaya Sentosa). Unit 'Unilever' mewajibkan file Laporan 9 Depo Cabang (memiliki sheet BMG, PWT, PML GT, dll). Silakan pilih kotak import AQUA.";
            } else {
                $matchError = "File ini terdeteksi sebagai '{$detectedLabel}', yang tidak cocok untuk diimpor ke unit '{$targetLabel}'.";
            }
        } elseif ($detectedType === 'unknown') {
            $matchError = 'Format file tidak dapat dikenali secara otomatis. Pastikan menggunakan format template resmi holding.';
        }

        // Cek duplikasi di log ingestion
        $duplicateData = self::findDuplicateUploadInfo($targetType, $filename, $fileHash);
        $isDuplicate = $duplicateData !== null;
        $duplicateInfo = $duplicateData ? [
            'date' => $duplicateData['date'],
            'records_count' => $duplicateData['records_count'],
            'is_exact_content' => $duplicateData['is_exact_content'],
            'message' => $duplicateData['preview_message'],
        ] : null;

        // Ekstrak ringkasan isi
        $summary = $this->extractPreviewSummary($filePath, $detectedType, $sheets);

        return [
            'success' => true,
            'filename' => $filename,
            'file_size' => $sizeFormatted,
            'file_hash' => $fileHash,
            'detected_type' => $detectedType,
            'detected_label' => $detectedLabel,
            'target_type' => $targetType,
            'target_label' => $targetLabel,
            'is_type_match' => $isTypeMatch,
            'match_error' => $matchError,
            'is_duplicate' => $isDuplicate,
            'duplicate_info' => $duplicateInfo,
            'sheets' => $sheets,
            'summary' => $summary,
            'can_import' => $isTypeMatch,
        ];
    }

    /**
     * Cari riwayat upload Excel yang cocok berdasarkan nama file atau SHA-256 hash beserta pesan pembedanya.
     *
     * @return array{log: GlobalIngestionLog, is_exact_content: bool, date: string, records_count: int, preview_message: string, upload_error: string}|null
     */
    public static function findDuplicateUploadInfo(string $targetType, string $filename, string $fileHash): ?array
    {
        $logTargetCodes = match ($targetType) {
            'mohala_sangria' => ['mohala', 'sangria', 'mohala_sangria'],
            'ferdinand_satu_pintu' => ['fmcg', 'aqua', 'xtrans', 'abc', 'ccod', 'mjsm_ccod', 'ferdinand_satu_pintu'],
            default => [$targetType],
        };

        $existingLog = GlobalIngestionLog::query()
            ->whereIn('business_unit_code', $logTargetCodes)
            ->where('source_type', 'excel_upload')
            ->where('status', 'success')
            ->where(function ($q) use ($filename, $fileHash): void {
                $q->where('filename', $filename)
                    ->orWhere('details', 'like', '%"file_hash":"'.$fileHash.'"%');
            })
            ->latest()
            ->first();

        if (! $existingLog) {
            return null;
        }

        $details = is_string($existingLog->details) ? (json_decode($existingLog->details, true) ?: []) : [];
        $isExactContent = ($details['file_hash'] ?? null) === $fileHash;
        $timeStr = $existingLog->created_at->translatedFormat('d M Y H:i');
        $count = (int) $existingLog->records_count;

        if ($isExactContent) {
            $previewMessage = "File '{$filename}' dengan isi yang persis sama sudah pernah diimpor pada {$timeStr} ({$count} baris data tersimpan).";
            $uploadError = "Peringatan Duplikasi: File '{$filename}' dengan isi yang persis sama sudah pernah diimpor pada {$timeStr} (tercatat {$count} data). Jika Anda bermaksud mengunggah ulang data file ini, silakan centang opsi 'Timpa data yang sudah ada (Overwrite)'.";
        } else {
            $previewMessage = "File '{$filename}' sudah pernah diimpor pada {$timeStr} ({$count} baris data tersimpan), namun isi file ini berbeda (kemungkinan file revisi). Centang Overwrite jika ingin memperbarui.";
            $uploadError = "Peringatan Duplikasi: File bernama '{$filename}' sudah pernah diimpor pada {$timeStr} (tercatat {$count} data), namun isi/ukuran file ini berbeda (kemungkinan file revisi). Silakan centang opsi 'Timpa data yang sudah ada (Overwrite)' untuk memperbarui data.";
        }

        return [
            'log' => $existingLog,
            'is_exact_content' => $isExactContent,
            'date' => $timeStr,
            'records_count' => $count,
            'preview_message' => $previewMessage,
            'upload_error' => $uploadError,
        ];
    }

    /**
     * Ekstrak ringkasan isi file Excel untuk pratinjau sebelum import.
     */
    protected function extractPreviewSummary(string $filePath, string $type, array $sheets): array
    {
        try {
            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadDataOnly(true);
            if ($type === 'dkk_bs' && method_exists($reader, 'setLoadSheetsOnly')) {
                $neracaSheets = array_values(array_filter(
                    $sheets,
                    fn (string $s): bool => strtoupper($s) === 'NERACA'
                ));
                if ($neracaSheets !== []) {
                    $reader->setLoadSheetsOnly($neracaSheets);
                }
            }
            $spreadsheet = $reader->load($filePath);
            $upperSheets = array_map('strtoupper', $sheets);

            $periods = [];
            $sampleRows = [];
            $totalRevenueLatest = 0.0;
            $estimatedRecords = 0;
            $latestPeriod = null;

            // Kasus 0: File Gabungan Konsolidasi Multi-Unit (MJP, MJS, MJX)
            if ($type === 'unified_multi_unit') {
                return $this->extractUnifiedMultiUnitPreviewSummary($spreadsheet, $sheets);
            }

            // Kasus 0b: Format PL & BS Konsolidasi CV Mekar Jaya Perkasa (Sheet PL + BS)
            if ($type === 'fmcg_mjp_pl_bs') {
                $parsed = $this->parseMjpConsolidatedPlBsSpreadsheet($spreadsheet, null);
                $targetPeriod = $parsed['period'];
                $periods = $targetPeriod ? [$targetPeriod] : [];
                $latestPeriod = $targetPeriod;
                $estimatedRecords = count($parsed['records']);

                foreach ($parsed['records'] as $rec) {
                    if (($rec['report_type'] ?? '') === 'pnl' && ($rec['category'] ?? '') === 'revenue') {
                        $totalRevenueLatest += (float) $rec['amount'];
                    }
                    if (count($sampleRows) < 5) {
                        $sampleRows[] = [
                            'category' => strtoupper((string) $rec['category']),
                            'code' => $rec['account_code'] ?: '-',
                            'name' => $rec['account_name'],
                            'amount' => (float) $rec['amount'],
                            'formatted_amount' => 'Rp '.number_format((float) $rec['amount'], 0, ',', '.'),
                        ];
                    }
                }
            }
            // Kasus 1: Laporan Resmi MJS (PL & BS) atau Ekspedisi MJX (PL & BS Det.)
            elseif (in_array('PL', $upperSheets)) {
                $plSheet = $spreadsheet->getSheetByName('PL');
                $rows = $plSheet ? $plSheet->toArray(null, true, false, true) : [];
                $headerRow = $rows[5] ?? [];
                $dateCols = [];

                foreach ($headerRow as $col => $val) {
                    if (empty($val)) {
                        continue;
                    }
                    $d = null;
                    if (is_numeric($val) && (float) $val > 40000 && (float) $val < 50000) {
                        $d = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                        $d = trim($val);
                    }
                    if ($d) {
                        $dateCols[$col] = $d;
                        $periods[] = $d;
                    }
                }

                $latestCol = array_key_last($dateCols);
                $latestPeriod = $dateCols[$latestCol] ?? null;

                for ($r = 6; $r <= count($rows); $r++) {
                    $row = $rows[$r] ?? [];
                    $code = trim($row['A'] ?? '');
                    $name = trim($row['B'] ?? '');
                    if (empty($name)) {
                        continue;
                    }
                    $val = (float) ($row[$latestCol] ?? 0);
                    $estimatedRecords += count($dateCols);

                    if (count($sampleRows) < 5 && ! empty($code)) {
                        $sampleRows[] = [
                            'code' => $code,
                            'name' => $name,
                            'amount' => $val,
                            'formatted_amount' => 'Rp '.number_format($val, 0, ',', '.'),
                        ];
                    }

                    if (str_starts_with($code, '4000') || stripos($name, 'penjualan') !== false || stripos($name, 'pendapatan') !== false) {
                        $totalRevenueLatest += $val;
                    }
                }
            }
            // Kasus 2a: Laporan Gabungan PT MJSM (PL Depo ABC+CCOD & BS)
            elseif ($type === 'mjsm_ccod') {
                $mjsmPreview = $this->extractMjsmCcodPreviewSummary($spreadsheet);
                $periods = $mjsmPreview['periods'];
                $latestPeriod = $mjsmPreview['latest_period'];
                $estimatedRecords = $mjsmPreview['estimated_records'];
                $totalRevenueLatest = $mjsmPreview['total_revenue_latest'];
                $sampleRows = $mjsmPreview['sample_rows'];
            }
            // Kasus 2: Laporan per Departemen CCOD (PT MJS Multikarya - Profit & Loss by Department)
            elseif ($type === 'ccod') {
                $firstSheet = $spreadsheet->getSheet(0);
                $rows = $firstSheet->toArray(null, true, false, true);
                $periodText = implode(' ', array_filter($rows[3] ?? []));
                $period = '2026-09-01';
                if (preg_match('/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/i', $periodText, $matches)) {
                    try {
                        $period = Carbon::parse($matches[1].' '.$matches[2].' '.$matches[3])->startOfMonth()->format('Y-m-d');
                    } catch (\Throwable $e) {
                        $period = '2026-09-01';
                    }
                }
                $periods = [$period];
                $latestPeriod = $period;

                $headerRow = $rows[5] ?? [];
                $deptCols = [];
                foreach ($headerRow as $colLetter => $val) {
                    $valTrim = trim((string) $val);
                    if (! empty($valTrim) && ! in_array(strtoupper($valTrim), ['GL ACCOUNT NO.', 'DESCRIPTION', 'NO', 'AKUN', 'TOTAL'])) {
                        $deptCols[$colLetter] = $valTrim;
                    }
                }

                $validLeafPattern = '/^(4000-01|4000-02|5000(\.0)?$|6000-01-01|6000-01-02|6000-01-03|6000-03-00|7000-0|9000-0|8000-0)/';
                for ($r = 6; $r <= count($rows); $r++) {
                    $row = $rows[$r] ?? [];
                    $code = trim((string) ($row['A'] ?? ''));
                    $name = trim((string) ($row['B'] ?? ''));
                    if (! preg_match($validLeafPattern, $code)) {
                        continue;
                    }

                    $estimatedRecords += count($deptCols);
                    $firstCol = array_key_first($deptCols);
                    $val = (float) ($row[$firstCol] ?? 0);

                    if (count($sampleRows) < 5) {
                        $sampleRows[] = [
                            'code' => $code,
                            'name' => $name,
                            'amount' => $val,
                            'formatted_amount' => 'Rp '.number_format($val, 0, ',', '.'),
                        ];
                    }

                    if (str_starts_with($code, '4000')) {
                        foreach ($deptCols as $cl => $dn) {
                            $totalRevenueLatest += (float) ($row[$cl] ?? 0);
                        }
                    }
                }
            }
            // Kasus 3: Multi-Depo Cabang FMCG (Sheet BMG, PWT, PML GT, dll)
            elseif ($type === 'fmcg' || count(array_intersect($upperSheets, ['BMG', 'PWT', 'PML GT', 'WLR'])) > 0) {
                $firstSheet = $spreadsheet->getSheet(0);
                $rows = $firstSheet ? $firstSheet->toArray(null, true, false, true) : [];
                $headerRow = $rows[1] ?? [];
                $dateCols = [];

                foreach ($headerRow as $col => $val) {
                    if (empty($val)) {
                        continue;
                    }
                    $d = null;
                    if (is_numeric($val) && (float) $val > 40000 && (float) $val < 50000) {
                        $d = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                        $d = trim($val);
                    }
                    if ($d) {
                        $dateCols[$col] = $d;
                        $periods[] = $d;
                    }
                }

                $latestCol = array_key_last($dateCols);
                $latestPeriod = $dateCols[$latestCol] ?? null;
                $accountsInSheet = 0;

                for ($r = 2; $r <= count($rows); $r++) {
                    $row = $rows[$r] ?? [];
                    $code = trim($row['A'] ?? '');
                    $name = trim($row['B'] ?? '');
                    if (empty($name)) {
                        continue;
                    }
                    $accountsInSheet++;
                    $val = (float) ($row[$latestCol] ?? 0);

                    if (count($sampleRows) < 5 && ! empty($code)) {
                        $sampleRows[] = [
                            'code' => $code,
                            'name' => $name,
                            'amount' => $val,
                            'formatted_amount' => 'Rp '.number_format($val, 0, ',', '.'),
                        ];
                    }

                    if (str_starts_with($code, '4000') || stripos($name, 'penjualan') !== false || stripos($name, 'operating revenue') !== false) {
                        $totalRevenueLatest += $val;
                    }
                }

                $estimatedRecords = count($sheets) * $accountsInSheet * count($dateCols);
            }
            // Kasus 3: Template Universal Holding
            elseif ($type === 'universal_template' || in_array('LAPORAN KEUANGAN', $upperSheets)) {
                $sheet = $spreadsheet->getSheet(0);
                $rows = $sheet ? $sheet->toArray(null, true, false, true) : [];
                for ($r = 5; $r <= count($rows); $r++) {
                    $row = $rows[$r] ?? [];
                    $period = trim($row['B'] ?? '');
                    $category = trim($row['D'] ?? '');
                    $code = trim($row['E'] ?? '');
                    $name = trim($row['F'] ?? '');
                    $val = (float) ($row['G'] ?? 0);

                    if (empty($name) && empty($period)) {
                        continue;
                    }

                    $estimatedRecords++;
                    if (! empty($period)) {
                        $periods[] = $period;
                    }

                    if (count($sampleRows) < 5 && ! empty($name)) {
                        $sampleRows[] = [
                            'code' => $code ?: '-',
                            'name' => $name,
                            'amount' => $val,
                            'formatted_amount' => 'Rp '.number_format($val, 0, ',', '.'),
                        ];
                    }

                    if ($category === 'revenue') {
                        $totalRevenueLatest += $val;
                    }
                }
                $latestPeriod = ! empty($periods) ? max($periods) : null;
            }
            // Kasus 4: Laporan Kandang PT MJKB (pnl pemalang, pnl kebumen, neraca)
            elseif ($type === 'kandang' || in_array('PNL PEMALANG', $upperSheets)) {
                $wsPml = $spreadsheet->getSheetByName('pnl pemalang');
                if ($wsPml) {
                    $maxCol = Coordinate::columnIndexFromString($wsPml->getHighestColumn());
                    for ($c = 1; $c <= $maxCol; $c++) {
                        $pVal = trim((string) $wsPml->getCell([$c, 3])->getFormattedValue());
                        $pDate = $this->parseKandangPeriod($pVal);
                        if ($pDate) {
                            $periods[] = $pDate;
                        }
                    }
                    $uniqueP = array_values(array_unique(array_filter($periods)));
                    sort($uniqueP);
                    $latestPeriod = ! empty($uniqueP) ? end($uniqueP) : null;

                    for ($r = 4; $r <= 25; $r++) {
                        $accName = trim((string) $wsPml->getCell([1, $r])->getFormattedValue());
                        $val = $this->cleanKandangAmount($wsPml->getCell([2, $r])->getFormattedValue());
                        if (! empty($accName) && $val != 0.0 && count($sampleRows) < 5) {
                            $sampleRows[] = [
                                'code' => 'KD-PML',
                                'name' => $accName,
                                'amount' => abs($val),
                                'formatted_amount' => 'Rp '.number_format(abs($val), 0, ',', '.'),
                            ];
                        }
                        if (stripos($accName, 'pendapatan') !== false && ! stripos($accName, 'afkir')) {
                            $totalRevenueLatest += abs($val);
                        }
                    }
                    $estimatedRecords = 3700;
                }
            }
            // Kasus 3b: Format Horizontal P&L / Multi-Sheet Neraca Mohala Bakery, Sangria Resto, & Café DKK
            elseif (in_array($type, ['mohala_pnl', 'sangria_pnl', 'mohala_bs', 'sangria_bs', 'dkk_pnl', 'dkk_bs'], true)) {
                $parsed = match ($type) {
                    'mohala_pnl' => $this->parseSangriaMohalaPnlSpreadsheet($spreadsheet, 'mohala'),
                    'sangria_pnl' => $this->parseSangriaMohalaPnlSpreadsheet($spreadsheet, 'sangria'),
                    'mohala_bs' => $this->parseSangriaMohalaBalanceSheetSpreadsheet($spreadsheet, 'mohala'),
                    'sangria_bs' => $this->parseSangriaMohalaBalanceSheetSpreadsheet($spreadsheet, 'sangria'),
                    'dkk_pnl' => $this->parseDkkPnlSpreadsheet($spreadsheet),
                    'dkk_bs' => $this->parseDkkBalanceSheetSpreadsheet($spreadsheet),
                };
                $sumCategory = str_ends_with($type, '_bs') ? 'asset' : 'revenue';
                $periods = $parsed['periods'];
                $latestPeriod = $periods !== [] ? max($periods) : null;
                $estimatedRecords = count($parsed['records']);

                foreach ($parsed['records'] as $rec) {
                    if ($rec['period'] === $latestPeriod) {
                        if ($rec['category'] === $sumCategory) {
                            $totalRevenueLatest += (float) $rec['amount'];
                        }
                        if (count($sampleRows) < 5) {
                            $sampleRows[] = [
                                'category' => strtoupper($rec['category']),
                                'code' => $rec['account_code'],
                                'name' => $rec['account_name'],
                                'amount' => (float) $rec['amount'],
                            ];
                        }
                    }
                }
            }
            // Kasus 4: File Lain (General Reader)
            else {
                $sheet = $spreadsheet->getSheet(0);
                $rows = $sheet ? $sheet->toArray(null, true, false, true) : [];
                for ($r = 1; $r <= min(count($rows), 30); $r++) {
                    $row = $rows[$r] ?? [];
                    $code = trim($row['A'] ?? '');
                    $name = trim($row['B'] ?? '');
                    if (! empty($name) && count($sampleRows) < 5) {
                        $val = (float) ($row['C'] ?? 0);
                        $sampleRows[] = [
                            'code' => $code ?: '-',
                            'name' => $name,
                            'amount' => $val,
                            'formatted_amount' => 'Rp '.number_format($val, 0, ',', '.'),
                        ];
                    }
                }
                $estimatedRecords = count($rows);
            }

            $uniquePeriods = array_values(array_unique(array_filter($periods)));
            sort($uniquePeriods);

            $periodRangeLabel = '-';
            if (! empty($uniquePeriods)) {
                $minP = Carbon::parse(min($uniquePeriods))->translatedFormat('F Y');
                $maxP = Carbon::parse(max($uniquePeriods))->translatedFormat('F Y');
                $periodRangeLabel = ($minP === $maxP) ? $minP : "{$minP} s.d. {$maxP}";
            }

            return [
                'sheets_count' => count($sheets),
                'periods_count' => count($uniquePeriods),
                'periods' => $uniquePeriods,
                'period_range' => $periodRangeLabel,
                'latest_period' => $latestPeriod ? Carbon::parse($latestPeriod)->translatedFormat('F Y') : '-',
                'estimated_records' => $estimatedRecords,
                'total_revenue_latest' => $totalRevenueLatest,
                'total_revenue_formatted' => $totalRevenueLatest > 0 ? 'Rp '.number_format($totalRevenueLatest, 0, ',', '.') : '-',
                'sample_rows' => $sampleRows,
            ];
        } catch (\Throwable $e) {
            return [
                'sheets_count' => count($sheets),
                'periods_count' => 0,
                'periods' => [],
                'period_range' => 'Gagal membaca periode',
                'latest_period' => '-',
                'estimated_records' => 0,
                'total_revenue_latest' => 0,
                'total_revenue_formatted' => '-',
                'sample_rows' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Ingest file Laporan Neraca (Balance Sheet) CV Mekar Jaya Perkasa (FMCG).
     *
     * @return array<string, mixed>
     */
    public function ingestFmcgBalanceSheetFile(string $filePath, ?string $filename = null): array
    {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || empty($lines)) {
            $spreadsheet = IOFactory::load($filePath);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, false, false);
            $lines = array_map(function ($row) {
                return implode(',', array_map(fn ($val) => '"'.str_replace('"', '""', (string) $val).'"', $row));
            }, $rows);
        }

        $periodsData = [];
        $currentPeriod = null;

        foreach ($lines as $line) {
            $cols = str_getcsv($line);

            // Deteksi baris awal periode: "Untuk Periode yang Berakhir 31 January 2026"
            if (isset($cols[0]) && str_contains($cols[0], 'Untuk Periode yang Berakhir')) {
                $rawDate = trim(str_replace('Untuk Periode yang Berakhir', '', $cols[0]));
                $dt = Carbon::parse($rawDate);
                $currentPeriod = $dt->startOfMonth()->toDateString();
                $periodsData[$currentPeriod] = [
                    'assets' => [],
                    'liabilities' => [],
                    'equity' => [],
                ];

                continue;
            }

            if (! $currentPeriod) {
                continue;
            }

            // Sisi Kiri (Aktiva)
            $codeLeft = trim($cols[0] ?? '');
            $nameLeft = trim($cols[1] ?? '');
            $valLeft = trim($cols[3] ?? '');

            if (! empty($nameLeft) && is_numeric($valLeft) && ! in_array(strtoupper($nameLeft), ['AKTIVA', 'PASSIVA'])) {
                $subCat = match (true) {
                    str_starts_with($codeLeft, 'A.') => 'cash',
                    str_starts_with($codeLeft, 'B.') => 'accounts_receivable',
                    str_starts_with($codeLeft, 'C.') => 'inventory',
                    str_contains(strtoupper($nameLeft), 'TETAP') => 'fixed_assets',
                    default => 'other_current_assets',
                };

                $periodsData[$currentPeriod]['assets'][] = [
                    'code' => $codeLeft ?: '1000',
                    'name' => $nameLeft,
                    'amount' => (float) $valLeft,
                    'sub_category' => $subCat,
                ];
            }

            // Sisi Kanan (Passiva)
            $codeRight = trim($cols[5] ?? '');
            $nameRight = trim($cols[6] ?? '');
            $valRight = trim($cols[8] ?? '');

            if (! empty($nameRight) && is_numeric($valRight) && ! in_array(strtoupper($nameRight), ['AKTIVA', 'PASSIVA'])) {
                $uName = strtoupper($nameRight);
                $isEquity = str_contains($uName, 'EQUITY') ||
                            str_contains($uName, 'INCOME') ||
                            str_contains($uName, 'PRIVE') ||
                            str_contains($uName, 'RETAINED') ||
                            str_contains($uName, 'EARNING');

                if ($isEquity) {
                    $subCat = match (true) {
                        str_contains($uName, 'INCOME') => 'current_year_earnings',
                        str_contains($uName, 'PRIVE') => 'drawings',
                        default => 'retained_earnings',
                    };

                    $periodsData[$currentPeriod]['equity'][] = [
                        'code' => $codeRight ?: '3000',
                        'name' => $nameRight,
                        'amount' => (float) $valRight,
                        'sub_category' => $subCat,
                    ];
                } else {
                    $subCat = match (true) {
                        $codeRight === 'E' || str_contains($uName, 'DAGANG') => 'accounts_payable',
                        $codeRight === 'F' || str_contains($uName, 'PAJAK') => 'taxes_payable',
                        $codeRight === 'H' || str_contains($uName, 'PANJANG') => 'long_term_debt',
                        default => 'other_current_liabilities',
                    };

                    $periodsData[$currentPeriod]['liabilities'][] = [
                        'code' => $codeRight ?: '2000',
                        'name' => $nameRight,
                        'amount' => (float) $valRight,
                        'sub_category' => $subCat,
                    ];
                }
            }
        }

        $allPeriods = array_keys($periodsData);
        if (! empty($allPeriods)) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'fmcg')
                ->where('report_type', 'balance_sheet')
                ->whereIn('period', $allPeriods)
                ->delete();
        }

        $recordsToInsert = [];
        $now = now();

        foreach ($periodsData as $period => $data) {
            $sumA = array_sum(array_column($data['assets'], 'amount'));
            $sumL = array_sum(array_column($data['liabilities'], 'amount'));
            $sumE = array_sum(array_column($data['equity'], 'amount'));
            $diff = round($sumA - ($sumL + $sumE), 2);

            foreach ($data['assets'] as $item) {
                $recordsToInsert[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'asset',
                    'sub_category' => $item['sub_category'],
                    'account_code' => $item['code'],
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'Neraca Resmi CV Mekar Jaya Perkasa (FMCG)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($data['liabilities'] as $item) {
                $recordsToInsert[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'liability',
                    'sub_category' => $item['sub_category'],
                    'account_code' => $item['code'],
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'Neraca Resmi CV Mekar Jaya Perkasa (FMCG)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($data['equity'] as $item) {
                $amount = $item['amount'];
                // Sesuaikan pembulatan pecahan pada Retained Earning agar Neraca 100% seimbang
                if ($item['sub_category'] === 'retained_earnings' && abs($diff) > 0.001) {
                    $amount += $diff;
                }

                $recordsToInsert[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => $item['sub_category'],
                    'account_code' => $item['code'],
                    'account_name' => $item['name'],
                    'amount' => $amount,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'Neraca Resmi CV Mekar Jaya Perkasa (FMCG)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($recordsToInsert, 100) as $chunk) {
            GlobalFinancialRecord::insert($chunk);
        }

        return [
            'records_inserted' => count($recordsToInsert),
            'periods_count' => count($allPeriods),
            'periods' => $allPeriods,
        ];
    }

    /**
     * Ingest file Excel Laporan Distributor FMCG (Multi-sheet 9 Depo atau Laporan Resmi MJS).
     */
    public function ingestFmcgFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);
        $sheetNames = $spreadsheet->getSheetNames();
        $upperSheets = array_map('strtoupper', $sheetNames);

        // 0. Cek apakah file berupa laporan "Profit & Loss by Department" (PT MJS Multikarya - CCOD)
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $r1 = strtoupper((string) $sheet->getCell('A1')->getValue().' '.(string) $sheet->getCell('B1')->getValue());
            $r2 = strtoupper((string) $sheet->getCell('A2')->getValue().' '.(string) $sheet->getCell('B2')->getValue());
            $r5 = strtoupper((string) $sheet->getCell('A5')->getValue().' '.(string) $sheet->getCell('B5')->getValue().' '.(string) $sheet->getCell('C5')->getValue());

            if (str_contains($r1, 'MULTIKARYA') || str_contains($r2, 'BY DEPARTMENT') || str_contains($r5, 'CCOD')) {
                return $this->ingestFmcgDepartmentFile($sheet, $filename);
            }
        }

        // Validasi keberadaan sheet 9 depo cabang FMCG
        $fmcgDepoKnown = ['BMG', 'PWT', 'PML GT', 'PML MT', 'WLR', 'RDK', 'PWJ', 'KBM', 'PKL'];
        $hasDepoSheets = count(array_intersect($upperSheets, $fmcgDepoKnown)) > 0;

        if (! $hasDepoSheets) {
            throw new \InvalidArgumentException(
                'Validasi Format Gagal: File ini tidak memiliki lembar kerja (sheet) cabang 9 Depo FMCG (BMG, PWT, PML GT, PML MT, WLR, RDK, PWJ, KBM, PKL). Import dibatalkan.'
            );
        }

        $totalRecords = 0;

        foreach ($sheetNames as $sheetName) {
            $sheet = $spreadsheet->getSheetByName($sheetName);
            $rows = $sheet->toArray(null, true, false, true);

            if (empty($rows)) {
                continue;
            }

            $entityCode = strtoupper(str_replace(' ', '_', trim($sheetName)));

            // Daftarkan entitas depo jika belum ada di master
            $fmcgBu = GlobalBusinessUnit::where('code', 'fmcg')->first();
            if ($fmcgBu) {
                GlobalEntity::firstOrCreate(
                    ['code' => $entityCode],
                    [
                        'business_unit_id' => $fmcgBu->id,
                        'name' => 'Depo '.ucwords(strtolower(str_replace('_', ' ', $sheetName))),
                        'location' => ucwords(strtolower(str_replace('_', ' ', $sheetName))),
                        'sort_order' => 50,
                        'is_active' => true,
                    ]
                );
            }

            // Header ada di row 1
            $headerRow = $rows[1] ?? [];
            $dateColumns = [];

            foreach ($headerRow as $colLetter => $val) {
                if (empty($val)) {
                    continue;
                }
                $dateStr = null;

                if (is_numeric($val) && (float) $val > 40000 && (float) $val < 50000) {
                    $dateStr = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                    $dateStr = trim($val);
                }

                if ($dateStr) {
                    $dateColumns[$colLetter] = $dateStr;
                }
            }

            // Hapus data lama untuk entitas ini
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'fmcg')
                ->where('entity_code', $entityCode)
                ->delete();

            $batch = [];
            $currentCategory = 'revenue';

            for ($r = 2; $r <= count($rows); $r++) {
                $row = $rows[$r] ?? [];
                $accCode = trim((string) ($row['A'] ?? ''));

                // Hanya ambil baris yang memiliki kode akun resmi FMCG (4000, 5000, 6000, 8000, 9000, atau a)
                if (! preg_match('/^(4000|5000|6000|8000|9000|a)/i', $accCode)) {
                    continue;
                }

                // Cari deskripsi
                $desc = '';
                foreach (['F', 'B', 'C', 'D', 'E'] as $col) {
                    if (! empty($row[$col]) && ! is_numeric($row[$col])) {
                        $desc = trim($row[$col]);
                        break;
                    }
                }

                if (empty($desc)) {
                    continue;
                }

                // Tentukan kategori dari kode akun secara presisi
                $currentCategory = 'opex';
                if (str_starts_with($accCode, '4000')) {
                    $currentCategory = 'revenue';
                } elseif (str_starts_with($accCode, '5000')) {
                    $currentCategory = 'cogs';
                } elseif (str_starts_with($accCode, '6000') || strtolower($accCode) === 'a') {
                    $currentCategory = 'opex';
                } elseif (str_starts_with($accCode, '8000')) {
                    $currentCategory = 'other_expense';
                } elseif (str_starts_with($accCode, '9000')) {
                    $currentCategory = 'other_income';
                }

                // Ambil nilai nominal untuk setiap kolom tanggal
                foreach ($dateColumns as $colLetter => $period) {
                    $val = $row[$colLetter] ?? 0;
                    if ($val === null || $val === '' || $val === '#DIV/0!' || $val === 'NaN') {
                        $val = 0;
                    }

                    $amount = (float) $val;
                    if ($amount == 0 && ($period >= '2026-10-01')) {
                        continue; // Lewati template kosong masa depan
                    }

                    $batch[] = [
                        'business_unit_code' => 'fmcg',
                        'entity_code' => $entityCode,
                        'period' => $period,
                        'report_type' => 'pnl',
                        'category' => $currentCategory,
                        'sub_category' => null,
                        'account_code' => $accCode ?: null,
                        'account_name' => $desc,
                        'amount' => $amount,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename ?: 'PL Depo Persentase MJP Jan 24 - Dec 26.xlsx',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if (count($batch) >= 500) {
                        GlobalFinancialRecord::insert($batch);
                        $totalRecords += count($batch);
                        $batch = [];
                    }
                }
            }

            if (! empty($batch)) {
                GlobalFinancialRecord::insert($batch);
                $totalRecords += count($batch);
            }
        }

        return [
            'success' => true,
            'business_unit' => 'fmcg',
            'sheets_processed' => $sheetNames,
            'records_inserted' => $totalRecords,
        ];
    }

    /**
     * Ingest format "Profit & Loss by Department" (PT Mekar Jaya Sentosa Multikarya - CCOD per cabang).
     */
    public function ingestFmcgDepartmentFile($sheetOrRows, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        if (is_string($sheetOrRows)) {
            $spreadsheet = IOFactory::load($sheetOrRows);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, false, true);
        } elseif (is_array($sheetOrRows)) {
            $rows = $sheetOrRows;
        } else {
            $rows = $sheetOrRows->toArray(null, true, false, true);
        }

        // 1. Ekstrak Periode dari Baris 3 (misal: "From 01 Sep 2026 to 30 Sep 2026")
        $periodText = '';
        foreach (['A', 'B', 'C', 'D'] as $col) {
            if (! empty($rows[3][$col])) {
                $periodText .= ' '.$rows[3][$col];
            }
        }

        $period = '2026-09-01'; // Default
        if (preg_match('/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/i', $periodText, $matches)) {
            try {
                $parsedDate = Carbon::parse($matches[1].' '.$matches[2].' '.$matches[3]);
                $period = $parsedDate->startOfMonth()->format('Y-m-d');
            } catch (\Throwable $e) {
                $period = '2026-09-01';
            }
        }

        // 2. Baca Kolom Departemen (Row 5)
        $headerRow = $rows[5] ?? [];
        $deptCols = [];
        foreach ($headerRow as $colLetter => $val) {
            $valTrim = trim((string) $val);
            if (! empty($valTrim) && ! in_array(strtoupper($valTrim), ['GL ACCOUNT NO.', 'DESCRIPTION', 'NO', 'AKUN', 'TOTAL'])) {
                $deptCols[$colLetter] = $valTrim;
            }
        }

        // 3. Pastikan Unit Bisnis CCOD Ada
        $ccodBu = GlobalBusinessUnit::firstOrCreate(
            ['code' => 'ccod'],
            [
                'name' => 'MJS Multikarya (CCOD)',
                'description' => 'PT Mekar Jaya Sentosa Multikarya - Jasa dan distribusi Cash Collection on Delivery (CCOD) 12 cabang.',
                'icon' => 'shopping-bag',
                'color' => '#f59e0b',
                'data_source' => 'excel',
                'sort_order' => 11,
                'is_active' => true,
            ]
        );

        // 4. Daftarkan Entitas CCOD ke global_entities jika belum ada
        $deptCodeMap = [
            'CCOD PATI' => 'CCOD_PATI',
            'CCOD SEMARANG' => 'CCOD_SMG',
            'CCOD PEKALONGAN' => 'CCOD_PKL',
            'CCOD TEGAL' => 'CCOD_TGL',
            'CCOD BANDUNG' => 'CCOD_BDG',
            'CCOD SUMEDANG' => 'CCOD_SMD',
            'CCOD SALATIGA' => 'CCOD_SLT',
            'CCOD MAGELANG' => 'CCOD_MGL',
            'CCOD CIREBON' => 'CCOD_CRB',
            'CCOD JATIWANGI' => 'CCOD_JTW',
            'CCOD KUNINGAN' => 'CCOD_KNG',
            'CCOD LOSARANG' => 'CCOD_LSR',
        ];

        $entityMap = [];
        $sortIdx = 20;
        foreach ($deptCols as $colLetter => $deptName) {
            $upperDept = strtoupper($deptName);
            $entCode = $deptCodeMap[$upperDept] ?? strtoupper(str_replace(['CCOD ', ' '], ['', '_'], $deptName));

            GlobalEntity::updateOrCreate(
                ['code' => $entCode],
                [
                    'business_unit_id' => $ccodBu->id,
                    'name' => $deptName,
                    'location' => str_replace('CCOD ', '', $deptName),
                    'sort_order' => $sortIdx++,
                    'is_active' => true,
                ]
            );

            $entityMap[$colLetter] = $entCode;
        }

        // 5. Hapus data lama untuk entitas dan periode ini
        $entCodes = array_values($entityMap);
        GlobalFinancialRecord::query()
            ->where('business_unit_code', 'ccod')
            ->whereIn('entity_code', $entCodes)
            ->where('period', $period)
            ->where('report_type', 'pnl')
            ->delete();

        // 6. Pola Akun Leaf (Akun rincian transaksi agar tidak terjadi double counting)
        $validLeafPattern = '/^(4000-01|4000-02|5000(\.0)?$|6000-01-01|6000-01-02|6000-01-03|6000-03-00|6000-03-999|7000-0|9000-0|8000-0)/';

        $batch = [];
        $totalRecords = 0;

        for ($r = 6; $r <= count($rows); $r++) {
            $row = $rows[$r] ?? [];
            $accCode = trim((string) ($row['A'] ?? ''));
            $desc = trim((string) ($row['B'] ?? ''));

            if ($accCode === '' && stripos($desc, 'HO Cost Prorate') !== false) {
                $accCode = '6000-03-999';
            }

            if (! preg_match($validLeafPattern, $accCode)) {
                continue;
            }

            $cat = 'opex';
            if (str_starts_with($accCode, '4000')) {
                $cat = 'revenue';
            } elseif (str_starts_with($accCode, '5000')) {
                $cat = 'cogs';
            } elseif (str_starts_with($accCode, '6000') || str_starts_with($accCode, '7000')) {
                $cat = 'opex';
            } elseif (str_starts_with($accCode, '8000')) {
                $cat = 'other_expense';
            } elseif (str_starts_with($accCode, '9000')) {
                $cat = 'other_income';
            }

            foreach ($deptCols as $colLetter => $deptName) {
                $entCode = $entityMap[$colLetter];
                $val = $row[$colLetter] ?? 0;
                if (! is_numeric($val)) {
                    $val = 0;
                }
                $amount = (float) $val;

                $batch[] = [
                    'business_unit_code' => 'ccod',
                    'entity_code' => $entCode,
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $cat,
                    'sub_category' => null,
                    'account_code' => $accCode,
                    'account_name' => $desc,
                    'amount' => $amount,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'Profit & Loss by Department PT MJS Multikarya',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (count($batch) >= 500) {
                    GlobalFinancialRecord::insert($batch);
                    $totalRecords += count($batch);
                    $batch = [];
                }
            }
        }

        if (! empty($batch)) {
            GlobalFinancialRecord::insert($batch);
            $totalRecords += count($batch);
        }

        return [
            'success' => true,
            'business_unit' => 'ccod',
            'records_inserted' => $totalRecords,
            'departments_count' => count($deptCols),
            'period' => $period,
        ];
    }

    /**
     * Ingest format "PL & BS MJSM+CCOD Jan-Sept 26.xlsx"
     * PnL ABC dan CCOD tetap terpisah per depo, Neraca digabung tingkat PT MJSM.
     */
    public function ingestMjsmCcodFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();

        $buAbc = GlobalBusinessUnit::updateOrCreate(
            ['code' => 'abc'],
            [
                'name' => 'ABC',
                'description' => 'PT Mekar Jaya Sentosa Multikarya - Jasa dan distribusi Heinz ABC.',
                'icon' => 'shopping-bag',
                'color' => '#EA580C',
                'data_source' => 'excel',
                'sort_order' => 12,
                'is_active' => true,
            ]
        );

        $buCcod = GlobalBusinessUnit::updateOrCreate(
            ['code' => 'ccod'],
            [
                'name' => 'CCOD',
                'description' => 'PT Mekar Jaya Sentosa Multikarya - Jasa dan distribusi Cash Collection on Delivery (CCOD) Heinz ABC 12 cabang.',
                'icon' => 'shopping-bag',
                'color' => '#6366F1',
                'data_source' => 'excel',
                'sort_order' => 11,
                'is_active' => true,
            ]
        );

        $abcEntities = [
            'SMG' => ['code' => 'ABC_SMG', 'name' => 'Depo Semarang (ABC)', 'location' => 'Semarang'],
            'TGL' => ['code' => 'ABC_TGL', 'name' => 'Depo Tegal (ABC)', 'location' => 'Tegal'],
            'PKL' => ['code' => 'ABC_PKL', 'name' => 'Depo Pekalongan (ABC)', 'location' => 'Pekalongan'],
            'WSB' => ['code' => 'ABC_WSB', 'name' => 'Depo Wonosobo (ABC)', 'location' => 'Wonosobo'],
            'YOG' => ['code' => 'ABC_YOG', 'name' => 'Depo Yogyakarta (ABC)', 'location' => 'Yogyakarta'],
            'SKH' => ['code' => 'ABC_SKH', 'name' => 'Depo Sukoharjo (ABC)', 'location' => 'Sukoharjo'],
            'PWD' => ['code' => 'ABC_PWD', 'name' => 'Depo Purwodadi (ABC)', 'location' => 'Purwodadi'],
            'SKA' => ['code' => 'ABC_SKA', 'name' => 'Depo Surakarta (ABC)', 'location' => 'Surakarta'],
            'STG' => ['code' => 'ABC_STG', 'name' => 'Depo Salatiga (ABC)', 'location' => 'Salatiga'],
            'CLP' => ['code' => 'ABC_CLP', 'name' => 'Depo Cilacap (ABC)', 'location' => 'Cilacap'],
            'MJG' => ['code' => 'ABC_MJG', 'name' => 'Depo Majenang (ABC)', 'location' => 'Majenang'],
            'PWT' => ['code' => 'ABC_PWT', 'name' => 'Depo Purwokerto (ABC)', 'location' => 'Purwokerto'],
            'BJR' => ['code' => 'ABC_BJR', 'name' => 'Depo Banjarnegara (ABC)', 'location' => 'Banjarnegara'],
            'CRB' => ['code' => 'ABC_CRB', 'name' => 'Depo Cirebon (ABC)', 'location' => 'Cirebon'],
            'HO' => ['code' => 'ABC_HO',  'name' => 'Head Office (ABC)', 'location' => 'Semarang'],
        ];

        $sortOrder = 1;
        foreach ($abcEntities as $key => $info) {
            GlobalEntity::updateOrCreate(
                ['code' => $info['code']],
                [
                    'business_unit_id' => $buAbc->id,
                    'name' => $info['name'],
                    'location' => $info['location'],
                    'sort_order' => $sortOrder++,
                    'is_active' => true,
                ]
            );
        }

        GlobalEntity::updateOrCreate(
            ['code' => 'MJSM'],
            [
                'business_unit_id' => $buAbc->id,
                'name' => 'PT Mekar Jaya Sentosa Multikarya',
                'location' => 'Semarang',
                'sort_order' => 99,
                'is_active' => true,
            ]
        );

        $ccodEntities = [
            'CCOD PTI' => ['code' => 'CCOD_PATI', 'name' => 'CCOD Pati', 'location' => 'Pati'],
            'CCOD SMG' => ['code' => 'CCOD_SMG',  'name' => 'CCOD Semarang', 'location' => 'Semarang'],
            'CCOD PKL' => ['code' => 'CCOD_PKL',  'name' => 'CCOD Pekalongan', 'location' => 'Pekalongan'],
            'CCOD TGL' => ['code' => 'CCOD_TGL',  'name' => 'CCOD Tegal', 'location' => 'Tegal'],
            'CCOD BDG' => ['code' => 'CCOD_BDG',  'name' => 'CCOD Bandung', 'location' => 'Bandung'],
            'CCOD SMD' => ['code' => 'CCOD_SMD',  'name' => 'CCOD Sumedang', 'location' => 'Sumedang'],
            'CCOD MGL' => ['code' => 'CCOD_MGL',  'name' => 'CCOD Magelang', 'location' => 'Magelang'],
            'CCOD STG' => ['code' => 'CCOD_SLT',  'name' => 'CCOD Salatiga', 'location' => 'Salatiga'],
            'CCOD CRB' => ['code' => 'CCOD_CRB',  'name' => 'CCOD Cirebon', 'location' => 'Cirebon'],
            'CCOD JTW' => ['code' => 'CCOD_JTW',  'name' => 'CCOD Jatiwangi', 'location' => 'Jatiwangi'],
            'CCOD KNG' => ['code' => 'CCOD_KNG',  'name' => 'CCOD Kuningan', 'location' => 'Kuningan'],
            'CCOD LSG' => ['code' => 'CCOD_LSR',  'name' => 'CCOD Losarang', 'location' => 'Losarang'],
            'HO' => ['code' => 'CCOD_HO',   'name' => 'Head Office (CCOD)', 'location' => 'Semarang'],
        ];

        foreach ($ccodEntities as $key => $info) {
            GlobalEntity::updateOrCreate(
                ['code' => $info['code']],
                [
                    'business_unit_id' => $buCcod->id,
                    'name' => $info['name'],
                    'location' => $info['location'],
                    'sort_order' => $sortOrder++,
                    'is_active' => true,
                ]
            );
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($filePath);

        $monthMap = [
            'Jan 26' => ['period' => '2026-01-01', 'abc' => 'PL Depo Jan 26 ABC',  'ccod' => 'PL Depo Jan 26 CCOD',  'bs' => 'BS Jan 26'],
            'Feb 26' => ['period' => '2026-02-01', 'abc' => 'PL Depo Feb 26 ABC',  'ccod' => 'PL Depo Feb 26 CCOD',  'bs' => 'BS Feb 26'],
            'Mar 26' => ['period' => '2026-03-01', 'abc' => 'PL Depo Mar 26 ABC',  'ccod' => 'PL Depo Mar 26 CCOD',  'bs' => 'BS Mar 26'],
            'Apr 26' => ['period' => '2026-04-01', 'abc' => 'PL Depo Apr 26 ABC',  'ccod' => 'PL Depo Apr 26 CCOD',  'bs' => 'BS Apr 26'],
            'May 26' => ['period' => '2026-05-01', 'abc' => 'PL Depo May 26 ABC',  'ccod' => 'PL Depo May 26 CCOD',  'bs' => 'BS May 26'],
            'June 26' => ['period' => '2026-06-01', 'abc' => 'PL Depo June 26 ABC', 'ccod' => 'PL Depo June 26 CCOD', 'bs' => 'BS June 26'],
            'July 26' => ['period' => '2026-07-01', 'abc' => 'PL Depo July 26 ABC', 'ccod' => 'PL Depo July 26 CCOD', 'bs' => 'BS July 26'],
            'Agst 26' => ['period' => '2026-08-01', 'abc' => 'PL Depo Agst 26 ABC', 'ccod' => 'PL Depo Agst 26 CCOD', 'bs' => 'BS Agst 26'],
            'Sept 26' => ['period' => '2026-09-01', 'abc' => 'PL Depo Sept 26 ABC', 'ccod' => 'PL Depo Sept 26 CCOD', 'bs' => 'BS Sept 26'],
        ];

        $bsAccountConfig = [
            'kas kecil' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1101'],
            'kas di bank' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1102'],
            'piutang outlet' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1103'],
            'piutang claim kpd hai' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1104'],
            'piutang ccod' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1105'],
            'persediaan barang dagang good' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1106'],
            'persedaain barang dagang bs & alokasi retur' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1107'],
            'persediaan barang dagang bs & alokasi retur' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1107'],
            'biaya-biaya dibayar dimuka' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1108'],
            'pendapatan yang masih harus diterima' => ['cat' => 'asset', 'sub' => 'Aktiva Lancar', 'code' => '1109'],
            'harta tetap (nett)' => ['cat' => 'asset', 'sub' => 'Aktiva Tetap',  'code' => '1201'],
            'hutang dagang' => ['cat' => 'liability', 'sub' => 'Kewajiban Lancar',        'code' => '2101'],
            'hutang pajak' => ['cat' => 'liability', 'sub' => 'Kewajiban Lancar',        'code' => '2102'],
            'hutang lancar lainnya' => ['cat' => 'liability', 'sub' => 'Kewajiban Lancar',        'code' => '2103'],
            'hutang jangka panjang' => ['cat' => 'liability', 'sub' => 'Kewajiban Jangka Panjang', 'code' => '2201'],
            'modal' => ['cat' => 'equity',    'sub' => 'Ekuitas',                 'code' => '3101'],
            'laba ditahan + adj' => ['cat' => 'equity',    'sub' => 'Ekuitas',                 'code' => '3201'],
            'laba tahun berjalan' => ['cat' => 'equity',    'sub' => 'Ekuitas',                 'code' => '3202'],
        ];

        $totalRecordsInserted = 0;
        $abcRecordsCount = 0;
        $ccodRecordsCount = 0;
        $prorateCount = 0;
        $processedPeriods = [];
        $processedSheets = [];

        // 1. Proses sheet format Jan-Sept 2026 (ABC, CCOD, BS terpisah per sheet)
        foreach ($monthMap as $mKey => $cfg) {
            $period = $cfg['period'];

            $sheetABC = $spreadsheet->getSheetByName($cfg['abc']);
            if ($sheetABC) {
                $processedSheets[$sheetABC->getTitle()] = true;
                $res = $this->ingestMjsmPnlColumns(
                    $sheetABC,
                    $this->resolveMjsmColumnTargets($sheetABC, 'abc', $abcEntities, $ccodEntities, $buCcod->id, $sortOrder),
                    ['abc'],
                    $period,
                    "PL Depo ABC {$mKey} - {$cfg['abc']}"
                );
                $totalRecordsInserted += $res['total'];
                $abcRecordsCount += $res['by_unit']['abc'] ?? 0;
                $prorateCount += $res['prorate_count'];
                $processedPeriods[] = $period;
            }

            $sheetCCOD = $spreadsheet->getSheetByName($cfg['ccod']);
            if ($sheetCCOD) {
                $processedSheets[$sheetCCOD->getTitle()] = true;
                $res = $this->ingestMjsmPnlColumns(
                    $sheetCCOD,
                    $this->resolveMjsmColumnTargets($sheetCCOD, 'ccod', $abcEntities, $ccodEntities, $buCcod->id, $sortOrder),
                    ['ccod'],
                    $period,
                    "PL Depo CCOD {$mKey} - {$cfg['ccod']}"
                );
                $totalRecordsInserted += $res['total'];
                $ccodRecordsCount += $res['by_unit']['ccod'] ?? 0;
                $prorateCount += $res['prorate_count'];
                $processedPeriods[] = $period;
            }

            $sheetBS = $spreadsheet->getSheetByName($cfg['bs']);
            if ($sheetBS) {
                $processedSheets[$sheetBS->getTitle()] = true;
                $bsInserted = $this->ingestMjsmBsSheet($sheetBS, $period, $bsAccountConfig, "Neraca Gabungan PT MJSM {$mKey} - {$cfg['bs']}");
                $totalRecordsInserted += $bsInserted;
                $abcRecordsCount += $bsInserted;
                $processedPeriods[] = $period;
            }
        }

        // 2. Proses sheet dinamis (Oct+ format gabungan 1-sheet PL Depo + BS, maupun sheet split bulan baru)
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetTitle = $sheet->getTitle();
            if (isset($processedSheets[$sheetTitle])) {
                continue;
            }
            $upperTitle = strtoupper(trim($sheetTitle));

            if ($this->isMjsmPnlSheetTitle($upperTitle)) {
                $processedSheets[$sheetTitle] = true;
                $period = $this->resolveMjsmSheetPeriod($sheet, $sheetTitle);
                if (! $period) {
                    continue;
                }

                $isExplicitAbc = preg_match('/\bABC$/i', $upperTitle) === 1;
                $isExplicitCcod = preg_match('/\bCCOD$/i', $upperTitle) === 1;
                $mode = $isExplicitAbc ? 'abc' : ($isExplicitCcod ? 'ccod' : 'combined');
                $unitsToReset = $mode === 'combined' ? ['abc', 'ccod'] : [$mode];

                $res = $this->ingestMjsmPnlColumns(
                    $sheet,
                    $this->resolveMjsmColumnTargets($sheet, $mode, $abcEntities, $ccodEntities, $buCcod->id, $sortOrder),
                    $unitsToReset,
                    $period,
                    "PL Depo {$sheetTitle}"
                );
                $totalRecordsInserted += $res['total'];
                $abcRecordsCount += $res['by_unit']['abc'] ?? 0;
                $ccodRecordsCount += $res['by_unit']['ccod'] ?? 0;
                $prorateCount += $res['prorate_count'];
                $processedPeriods[] = $period;
            } elseif ($upperTitle === 'BS' || preg_match('/^BS\b/i', $upperTitle) === 1) {
                $processedSheets[$sheetTitle] = true;
                $bsPeriod = $this->resolveMjsmBsPeriod($sheet, $sheetTitle, $processedPeriods);
                if (! $bsPeriod) {
                    continue;
                }

                $bsInserted = $this->ingestMjsmBsSheet($sheet, $bsPeriod, $bsAccountConfig, "Neraca Gabungan PT MJSM - {$sheetTitle}");
                $totalRecordsInserted += $bsInserted;
                $abcRecordsCount += $bsInserted;
                $processedPeriods[] = $bsPeriod;
            }
        }

        $uniquePeriods = array_values(array_unique($processedPeriods));
        sort($uniquePeriods);

        return [
            'success' => true,
            'business_unit' => 'abc',
            'records_inserted' => $totalRecordsInserted,
            'periods_count' => count($uniquePeriods),
            'periods' => $uniquePeriods,
            'prorate_count' => $prorateCount,
            'units_processed' => array_filter([
                'abc' => $abcRecordsCount > 0 ? ['records_inserted' => $abcRecordsCount] : null,
                'ccod' => $ccodRecordsCount > 0 ? ['records_inserted' => $ccodRecordsCount] : null,
            ]),
        ];
    }

    /**
     * Ekstrak ringkasan pratinjau untuk file gabungan PT MJSM (format split ABC/CCOD maupun 1-sheet PL Depo + BS).
     *
     * @return array{periods: array<int, string>, latest_period: ?string, estimated_records: int, total_revenue_latest: float, sample_rows: array<int, array<string, mixed>>}
     */
    protected function extractMjsmCcodPreviewSummary(Spreadsheet $spreadsheet): array
    {
        $periods = [];
        $plSheetsByPeriod = [];
        $bsCount = 0;

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = $sheet->getTitle();
            $upperTitle = strtoupper(trim($title));

            if ($this->isMjsmPnlSheetTitle($upperTitle)) {
                $p = $this->resolveMjsmSheetPeriod($sheet, $title);
                if ($p) {
                    $periods[] = $p;
                    $plSheetsByPeriod[$p][] = $sheet;
                }
            } elseif ($upperTitle === 'BS' || preg_match('/^BS\b/i', $upperTitle) === 1) {
                $bsCount++;
                $p = $this->resolveMjsmBsPeriod($sheet, $title, $periods);
                if ($p) {
                    $periods[] = $p;
                }
            }
        }

        $uniquePeriods = array_values(array_unique($periods));
        sort($uniquePeriods);
        $latestPeriod = $uniquePeriods !== [] ? end($uniquePeriods) : null;

        $totalRevenueLatest = 0.0;
        $sampleRows = [];
        $estimatedRecords = $bsCount * 16;

        foreach ($plSheetsByPeriod as $p => $sheetsForPeriod) {
            foreach ($sheetsForPeriod as $sheet) {
                $depoCols = [];
                $highestCol = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 50);
                for ($c = 1; $c <= $highestCol; $c++) {
                    $colLetter = Coordinate::stringFromColumnIndex($c);
                    $header = trim((string) $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}6")));
                    if ($header !== '' && strtoupper($header) !== 'TOTAL') {
                        $depoCols[] = $colLetter;
                    }
                }

                $maxRow = min($sheet->getHighestDataRow(), 200);
                for ($r = 7; $r <= $maxRow; $r++) {
                    $accCode = trim((string) $this->getSafeCalculatedValue($sheet->getCell("A{$r}")));
                    $descE = trim((string) $this->getSafeCalculatedValue($sheet->getCell("E{$r}")));
                    if ($accCode === '' && stripos($descE, 'HO Cost Prorate') !== false) {
                        $accCode = '6000-03-999';
                    }
                    if ($accCode === '' || stripos($accCode, 'Total') !== false) {
                        continue;
                    }

                    $rowSum = 0.0;
                    $nonZeroCols = 0;
                    foreach ($depoCols as $colLetter) {
                        $v = (float) $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}{$r}"));
                        if ($v != 0.0) {
                            $nonZeroCols++;
                            $rowSum += $v;
                        }
                    }
                    $estimatedRecords += $nonZeroCols;

                    if ($p === $latestPeriod) {
                        if (str_starts_with($accCode, '4000')) {
                            $totalRevenueLatest += $rowSum;
                        }
                        if (count($sampleRows) < 5 && $rowSum != 0.0) {
                            $desc = $descE ?: trim((string) $this->getSafeCalculatedValue($sheet->getCell("D{$r}"))) ?: trim((string) $this->getSafeCalculatedValue($sheet->getCell("C{$r}")));
                            $sampleRows[] = [
                                'code' => $accCode,
                                'name' => $desc ?: $accCode,
                                'amount' => $rowSum,
                                'formatted_amount' => 'Rp '.number_format($rowSum, 0, ',', '.'),
                            ];
                        }
                    }
                }
            }
        }

        return [
            'periods' => $uniquePeriods,
            'latest_period' => $latestPeriod,
            'estimated_records' => $estimatedRecords,
            'total_revenue_latest' => $totalRevenueLatest,
            'sample_rows' => $sampleRows,
        ];
    }

    /**
     * Tentukan periode YYYY-MM-01 dari sheet PL Depo MJSM (judul sheet maupun header baris 3 / 5).
     */
    protected function resolveMjsmSheetPeriod(Worksheet $sheet, string $sheetTitle): ?string
    {
        $probe = $sheetTitle;
        for ($r = 1; $r <= 5; $r++) {
            foreach (['C', 'F', 'I'] as $col) {
                $val = trim((string) $this->getSafeCalculatedValue($sheet->getCell("{$col}{$r}")));
                if ($val !== '') {
                    $probe .= ' '.$val;
                }
            }
        }

        return $this->extractPeriodFromSheetOrHeader($probe);
    }

    /**
     * Tentukan periode YYYY-MM-01 dari sheet Neraca BS MJSM.
     *
     * @param  array<int, string>  $fallbackPeriods
     */
    protected function resolveMjsmBsPeriod(Worksheet $sheetBS, string $sheetTitle, array $fallbackPeriods): ?string
    {
        $probe = $sheetTitle;
        foreach (['A3', 'B3', 'C3', 'D3'] as $coord) {
            $val = trim((string) $this->getSafeCalculatedValue($sheetBS->getCell($coord)));
            if ($val !== '') {
                $probe .= ' '.$val;
            }
        }

        return $this->extractPeriodFromSheetOrHeader($probe) ?? ($fallbackPeriods[0] ?? null);
    }

    /**
     * Petakan setiap kolom depo pada sheet P&L MJSM ke pasangan business_unit_code dan entity_code.
     *
     * @param  array<string, array{code: string, name: string, location: string}>  $abcEntities
     * @param  array<string, array{code: string, name: string, location: string}>  $ccodEntities
     * @return array<string, array{unit: string, entity: string}>
     */
    protected function resolveMjsmColumnTargets(
        Worksheet $sheet,
        string $mode,
        array $abcEntities,
        array $ccodEntities,
        int $ccodBuId,
        int &$sortOrder
    ): array {
        $targets = [];
        $highestCol = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 50);

        for ($c = 1; $c <= $highestCol; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $header = trim((string) $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}6")));
            if ($header === '' || strtoupper($header) === 'TOTAL') {
                continue;
            }

            if ($mode === 'abc') {
                if (isset($abcEntities[$header])) {
                    $targets[$colLetter] = ['unit' => 'abc', 'entity' => $abcEntities[$header]['code']];
                }
            } elseif ($mode === 'ccod') {
                if (isset($ccodEntities[$header])) {
                    $targets[$colLetter] = ['unit' => 'ccod', 'entity' => $ccodEntities[$header]['code']];
                }
            } else {
                // Combined sheet: ABC depos + HO -> 'abc', CCOD depos -> 'ccod' (hindari duplikasi HO)
                if (isset($abcEntities[$header])) {
                    $targets[$colLetter] = ['unit' => 'abc', 'entity' => $abcEntities[$header]['code']];
                } elseif (isset($ccodEntities[$header])) {
                    $targets[$colLetter] = ['unit' => 'ccod', 'entity' => $ccodEntities[$header]['code']];
                } elseif (str_starts_with(strtoupper($header), 'CCOD ')) {
                    $entCode = strtoupper(str_replace(['CCOD ', ' '], ['CCOD_', '_'], $header));
                    GlobalEntity::updateOrCreate(
                        ['code' => $entCode],
                        [
                            'business_unit_id' => $ccodBuId,
                            'name' => $header,
                            'location' => trim(substr($header, 5)),
                            'sort_order' => $sortOrder++,
                            'is_active' => true,
                        ]
                    );
                    $targets[$colLetter] = ['unit' => 'ccod', 'entity' => $entCode];
                }
            }
        }

        return $targets;
    }

    /**
     * Proses baris akun P&L pada satu sheet PT MJSM ke unit dan entitas targetnya.
     *
     * @param  array<string, array{unit: string, entity: string}>  $columnTargets
     * @param  array<int, string>  $unitsToReset
     * @return array{total: int, by_unit: array<string, int>, prorate_count: int}
     */
    protected function ingestMjsmPnlColumns(
        Worksheet $sheet,
        array $columnTargets,
        array $unitsToReset,
        string $period,
        string $notes
    ): array {
        foreach ($unitsToReset as $unitCode) {
            GlobalFinancialRecord::where('business_unit_code', $unitCode)
                ->where('period', $period)
                ->where('report_type', 'pnl')
                ->delete();
        }

        if ($columnTargets === []) {
            return ['total' => 0, 'by_unit' => [], 'prorate_count' => 0];
        }

        $batch = [];
        $inserted = 0;
        $byUnit = [];
        $prorateCount = 0;
        $now = now();
        $maxRow = min($sheet->getHighestDataRow(), 200);

        for ($r = 7; $r <= $maxRow; $r++) {
            $accCode = trim((string) $this->getSafeCalculatedValue($sheet->getCell("A{$r}")));
            $descE = trim((string) $this->getSafeCalculatedValue($sheet->getCell("E{$r}")));

            $isProrate = $accCode === '' && stripos($descE, 'HO Cost Prorate') !== false;
            if ($isProrate) {
                $accCode = '6000-03-999';
            }

            if ($accCode === '' || stripos($accCode, 'Total') !== false || stripos($accCode, 'GROSS') !== false || stripos($accCode, 'INCOME') !== false || stripos($accCode, 'NET') !== false) {
                continue;
            }

            $desc = '';
            foreach (['E', 'D', 'C', 'B'] as $cDesc) {
                $v = trim((string) $this->getSafeCalculatedValue($sheet->getCell("{$cDesc}{$r}")));
                if ($v !== '') {
                    $desc = $v;
                    break;
                }
            }
            if ($desc === '') {
                continue;
            }

            $cat = 'opex';
            if (str_starts_with($accCode, '4000')) {
                $cat = 'revenue';
            } elseif (str_starts_with($accCode, '5000') || str_starts_with($accCode, '5001')) {
                $cat = 'cogs';
            } elseif (str_starts_with($accCode, '6000') || str_starts_with($accCode, '7000')) {
                $cat = 'opex';
            } elseif (str_starts_with($accCode, '8000')) {
                $cat = 'other_expense';
            } elseif (str_starts_with($accCode, '9000')) {
                $cat = 'other_income';
            }

            foreach ($columnTargets as $col => $target) {
                $val = (float) $this->getSafeCalculatedValue($sheet->getCell("{$col}{$r}"));
                if ($val == 0) {
                    continue;
                }

                $unitCode = $target['unit'];
                $byUnit[$unitCode] = ($byUnit[$unitCode] ?? 0) + 1;
                if ($isProrate) {
                    $prorateCount++;
                }

                $batch[] = [
                    'business_unit_code' => $unitCode,
                    'entity_code' => $target['entity'],
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $cat,
                    'sub_category' => null,
                    'account_code' => $accCode,
                    'account_name' => $desc,
                    'amount' => $val,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $notes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batch) >= 500) {
                    GlobalFinancialRecord::insert($batch);
                    $inserted += count($batch);
                    $batch = [];
                }
            }
        }

        if (! empty($batch)) {
            GlobalFinancialRecord::insert($batch);
            $inserted += count($batch);
        }

        return [
            'total' => $inserted,
            'by_unit' => $byUnit,
            'prorate_count' => $prorateCount,
        ];
    }

    /**
     * Proses satu sheet Neraca Gabungan PT MJSM ke entitas MJSM (unit abc).
     *
     * @param  array<string, array{cat: string, sub: string, code: string}>  $bsAccountConfig
     */
    protected function ingestMjsmBsSheet(
        Worksheet $sheetBS,
        string $period,
        array $bsAccountConfig,
        string $notes
    ): int {
        GlobalFinancialRecord::where('entity_code', 'MJSM')
            ->where('period', $period)
            ->where('report_type', 'balance_sheet')
            ->delete();
        GlobalFinancialRecord::where('business_unit_code', 'abc')
            ->where('period', $period)
            ->where('report_type', 'balance_sheet')
            ->delete();

        $batchBS = [];
        $now = now();
        for ($r = 6; $r <= 20; $r++) {
            $descA = trim((string) $this->getSafeCalculatedValue($sheetBS->getCell("C{$r}")));
            $valA = $this->getSafeCalculatedValue($sheetBS->getCell("D{$r}"));
            $keyA = strtolower($descA);

            if ($descA !== '' && isset($bsAccountConfig[$keyA]) && is_numeric($valA) && (float) $valA != 0) {
                $conf = $bsAccountConfig[$keyA];
                $batchBS[] = [
                    'business_unit_code' => 'abc',
                    'entity_code' => 'MJSM',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => $conf['cat'],
                    'sub_category' => $conf['sub'],
                    'account_code' => $conf['code'],
                    'account_name' => $descA,
                    'amount' => (float) $valA,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $notes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $descP = trim((string) $this->getSafeCalculatedValue($sheetBS->getCell("H{$r}")));
            $valP = $this->getSafeCalculatedValue($sheetBS->getCell("I{$r}"));
            $keyP = strtolower($descP);

            if ($descP !== '' && isset($bsAccountConfig[$keyP]) && is_numeric($valP) && (float) $valP != 0) {
                $conf = $bsAccountConfig[$keyP];
                $batchBS[] = [
                    'business_unit_code' => 'abc',
                    'entity_code' => 'MJSM',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => $conf['cat'],
                    'sub_category' => $conf['sub'],
                    'account_code' => $conf['code'],
                    'account_name' => $descP,
                    'amount' => (float) $valP,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $notes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($batchBS)) {
            GlobalFinancialRecord::insert($batchBS);

            return count($batchBS);
        }

        return 0;
    }

    /**
     * Cek apakah nama sheet merupakan lembar P&L PT MJSM (format PL DEPO ... maupun PL MJSM + CCOD ...).
     */
    protected function isMjsmPnlSheetTitle(string $upperTitle): bool
    {
        return preg_match('/^PL\s+(?:DEPO|MJSM)\b/i', trim($upperTitle)) === 1;
    }

    /**
     * Ekstrak ringkasan pratinjau dinamis untuk workbook gabungan multi-unit (MJP, MJS, MJX).
     *
     * @param  array<int, string>  $sheets
     * @return array<string, mixed>
     */
    protected function extractUnifiedMultiUnitPreviewSummary(Spreadsheet $spreadsheet, array $sheets): array
    {
        $periods = [];
        $sampleRows = [];
        $totalRevenueLatest = 0.0;
        $estimatedRecords = 0;

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = $sheet->getTitle();
            $upper = strtoupper($title);
            $period = $this->extractPeriodFromSheetOrHeader($title);
            if (! $period && str_contains($upper, 'MJX') && str_contains($upper, 'PL')) {
                $period = $this->extractPeriodFromSheetOrHeader((string) $this->getSafeCalculatedValue($sheet->getCell('D3')));
            }
            if (! $period && str_contains($upper, 'BS')) {
                $period = $this->extractPeriodFromSheetOrHeader((string) $this->getSafeCalculatedValue($sheet->getCell('A3')));
            }
            if ($period) {
                $periods[] = $period;
            }

            if (str_contains($upper, 'MJP') && (str_contains($upper, 'PL') || str_contains($upper, 'DEPO'))) {
                $rev = 0.0;
                for ($r = 8; $r <= 18; $r++) {
                    $code = trim((string) $this->getSafeCalculatedValue($sheet->getCell("A{$r}")));
                    if (str_starts_with($code, '4')) {
                        for ($c = 9; $c <= 17; $c++) {
                            $colLetter = Coordinate::stringFromColumnIndex($c);
                            $val = $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}{$r}"));
                            if (is_numeric($val)) {
                                $rev += (float) $val;
                            }
                        }
                    }
                }
                $totalRevenueLatest += $rev;
                $estimatedRecords += 320;
                $sampleRows[] = [
                    'code' => 'MJP',
                    'name' => "Unilever — {$title} (Laba Rugi per Depo)",
                    'amount' => round($rev, 2),
                    'formatted_amount' => 'Rp '.number_format($rev, 0, ',', '.'),
                ];
            } elseif (str_contains($upper, 'MJS') && ! str_contains($upper, 'MJSM') && str_contains($upper, 'PL')) {
                $rev = 0.0;
                for ($r = 8; $r <= 25; $r++) {
                    $code = trim((string) $this->getSafeCalculatedValue($sheet->getCell("A{$r}")));
                    if (str_starts_with($code, '4')) {
                        $val = $this->getSafeCalculatedValue($sheet->getCell("AF{$r}"));
                        if (is_numeric($val)) {
                            $rev += (float) $val;
                        }
                    }
                }
                $totalRevenueLatest += $rev;
                $estimatedRecords += 107;
                $sampleRows[] = [
                    'code' => 'MJS',
                    'name' => "AQUA — {$title} (Laba Rugi per Depo)",
                    'amount' => round($rev, 2),
                    'formatted_amount' => 'Rp '.number_format($rev, 0, ',', '.'),
                ];
            } elseif (str_contains($upper, 'MJX') && str_contains($upper, 'PL')) {
                $startFleetCol = 8;
                $highestColIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
                $endFleetCol = null;
                for ($col = $startFleetCol; $col <= $highestColIndex; $col++) {
                    $colLetter = Coordinate::stringFromColumnIndex($col);
                    $m5 = strtolower(trim((string) $sheet->getCell("{$colLetter}5")->getValue()));
                    $m7 = strtolower(trim((string) $sheet->getCell("{$colLetter}7")->getValue()));
                    $m8 = strtolower(trim((string) $sheet->getCell("{$colLetter}8")->getValue()));
                    if ($m5 === 'x' || $m7 === 'x' || $m8 === 'x') {
                        $endFleetCol = $col - 1;
                        break;
                    }
                }

                $rev = 0.0;
                for ($r = 7; $r <= 30; $r++) {
                    $code = trim((string) $this->getSafeCalculatedValue($sheet->getCell("A{$r}")));
                    if (! str_starts_with($code, '4000-')) {
                        continue;
                    }
                    if ($endFleetCol !== null && $endFleetCol >= $startFleetCol) {
                        for ($col = $startFleetCol; $col <= $endFleetCol; $col++) {
                            $colLetter = Coordinate::stringFromColumnIndex($col);
                            $val = $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}{$r}"));
                            if (is_numeric($val)) {
                                $rev += (float) $val;
                            }
                        }
                    } else {
                        $val = $this->getSafeCalculatedValue($sheet->getCell("FM{$r}"));
                        if (is_numeric($val)) {
                            $rev += (float) $val;
                        }
                    }
                }
                $totalRevenueLatest += $rev;
                $estimatedRecords += 96;
                $sampleRows[] = [
                    'code' => 'MJX',
                    'name' => "Xtrans — {$title} (Laba Rugi Armada)",
                    'amount' => round($rev, 2),
                    'formatted_amount' => 'Rp '.number_format($rev, 0, ',', '.'),
                ];
            }
        }

        $uniquePeriods = array_values(array_unique(array_filter($periods)));
        sort($uniquePeriods);
        $latestPeriod = ! empty($uniquePeriods) ? end($uniquePeriods) : null;
        $periodRangeLabel = '-';
        if (! empty($uniquePeriods)) {
            $minP = Carbon::parse(min($uniquePeriods))->translatedFormat('F Y');
            $maxP = Carbon::parse(max($uniquePeriods))->translatedFormat('F Y');
            $periodRangeLabel = ($minP === $maxP) ? $minP : "{$minP} s.d. {$maxP}";
        }

        return [
            'detected_mode' => 'Laporan Gabungan Konsolidasi Multi-Unit',
            'sheets_count' => count($sheets),
            'periods' => $uniquePeriods,
            'periods_count' => count($uniquePeriods),
            'period_range' => $periodRangeLabel,
            'latest_period' => $latestPeriod ? Carbon::parse($latestPeriod)->translatedFormat('F Y') : '-',
            'estimated_records' => $estimatedRecords > 0 ? $estimatedRecords : 525,
            'total_revenue_latest' => $totalRevenueLatest,
            'total_revenue_formatted' => $totalRevenueLatest > 0 ? 'Rp '.number_format($totalRevenueLatest, 0, ',', '.') : '-',
            'sample_rows' => $sampleRows,
        ];
    }

    /**
     * Proses satu sheet P&L bulanan PT MJSM (ABC atau CCOD), termasuk baris HO Cost Prorate tanpa kode akun di kolom A.
     *
     * @param  array<string, array{code: string, name: string, location: string}>  $entityMap
     */
    protected function ingestMjsmPnlSheet(
        Worksheet $sheet,
        string $buCode,
        array $entityMap,
        string $period,
        string $notes
    ): int {
        $columnTargets = [];
        $highestCol = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 50);
        for ($c = 1; $c <= $highestCol; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $header = trim((string) $this->getSafeCalculatedValue($sheet->getCell("{$colLetter}6")));
            if (isset($entityMap[$header])) {
                $columnTargets[$colLetter] = ['unit' => $buCode, 'entity' => $entityMap[$header]['code']];
            }
        }

        $res = $this->ingestMjsmPnlColumns($sheet, $columnTargets, [$buCode], $period, $notes);

        return $res['total'];
    }

    /**
     * Ingest file Excel Ekspedisi (PT Mekar Jaya Xtrans Jaya)
     */
    public function ingestXtransFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);
        $totalRecords = 0;

        // --- 1. SHEET PL (Laba Rugi) ---
        $plSheet = $spreadsheet->getSheetByName('PL');
        if ($plSheet) {
            $rows = $plSheet->toArray(null, true, false, true);
            $headerRow = $rows[5] ?? []; // Row 5 ada tanggal-tanggal
            $dateColumns = [];

            foreach ($headerRow as $colLetter => $val) {
                if (empty($val)) {
                    continue;
                }
                $dateStr = null;

                if (is_numeric($val) && (float) $val > 40000 && (float) $val < 50000) {
                    $dateStr = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                    $dateStr = trim($val);
                }

                if ($dateStr) {
                    $dateColumns[$colLetter] = $dateStr;
                }
            }

            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'xtrans')
                ->where('entity_code', 'XTRANS')
                ->where('report_type', 'pnl')
                ->delete();

            $batch = [];
            $currentCategory = 'revenue';

            for ($r = 6; $r <= count($rows); $r++) {
                $row = $rows[$r] ?? [];
                $accCode = trim($row['A'] ?? '');
                $accName = trim($row['B'] ?? '');

                if (empty($accName)) {
                    continue;
                }

                $upper = strtoupper($accName);
                if (str_starts_with($accCode, '4000') || (empty($accCode) && str_contains($upper, 'PENDAPATAN') && ! str_contains($upper, 'DILUAR'))) {
                    $currentCategory = 'revenue';
                } elseif (str_starts_with($accCode, '5000') || (empty($accCode) && str_contains($upper, 'HARGA POKOK'))) {
                    $currentCategory = 'cogs';
                } elseif (str_starts_with($accCode, '6000') || (empty($accCode) && str_contains($upper, 'BIAYA UMUM'))) {
                    $currentCategory = 'opex';
                } elseif (str_starts_with($accCode, '8000') || (empty($accCode) && str_contains($upper, 'BIAYA DILUAR USAHA'))) {
                    $currentCategory = 'other_expense';
                } elseif (str_starts_with($accCode, '9000') || (empty($accCode) && str_contains($upper, 'PENDAPATAN DILUAR USAHA'))) {
                    $currentCategory = 'other_income';
                }

                // Lewati baris header/total murni jika tanpa akun
                if (empty($accCode) && (str_contains($upper, 'TOTAL') || str_contains($upper, 'LABA KOTOR'))) {
                    continue;
                }

                foreach ($dateColumns as $colLetter => $period) {
                    $val = $row[$colLetter] ?? 0;
                    if ($val === null || $val === '' || ! is_numeric($val)) {
                        $val = 0;
                    }

                    $amount = (float) $val;

                    $batch[] = [
                        'business_unit_code' => 'xtrans',
                        'entity_code' => 'XTRANS',
                        'period' => $period,
                        'report_type' => 'pnl',
                        'category' => $currentCategory,
                        'sub_category' => null,
                        'account_code' => $accCode ?: null,
                        'account_name' => $accName,
                        'amount' => $amount,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename ?: 'PL & BS Detail MJX Sept 26.xlsx',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if (count($batch) >= 500) {
                        GlobalFinancialRecord::insert($batch);
                        $totalRecords += count($batch);
                        $batch = [];
                    }
                }
            }

            if (! empty($batch)) {
                GlobalFinancialRecord::insert($batch);
                $totalRecords += count($batch);
            }
        }

        // --- 2. SHEET BS Det. (Neraca per 30 Sep 2026) ---
        $bsSheet = $spreadsheet->getSheetByName('BS Det.');
        if ($bsSheet) {
            $rows = $bsSheet->toArray(null, true, false, true);
            $period = '2026-09-01'; // As of September 30, 2026

            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'xtrans')
                ->where('entity_code', 'XTRANS')
                ->where('report_type', 'balance_sheet')
                ->delete();

            $batchBs = [];
            $currentBsCategory = 'asset';
            $currentSubCategory = null;
            $sumAsset = 0;
            $sumLiab = 0;
            $sumEquity = 0;

            foreach ($rows as $row) {
                $codeCol = trim((string) ($row['A'] ?? ''));
                $accNo = trim((string) ($row['C'] ?? ''));
                $accName = trim((string) ($row['D'] ?? ''));
                $amountVal = $row['I'] ?? null;

                // Identifikasi kategori A-L
                if (in_array($codeCol, ['A', 'A.1', 'A.2', 'B', 'C', 'D', 'E', 'F', 'G'])) {
                    $currentBsCategory = 'asset';
                    $currentSubCategory = $codeCol;
                } elseif (in_array($codeCol, ['H', 'I', 'J', 'K'])) {
                    $currentBsCategory = 'liability';
                    $currentSubCategory = $codeCol;
                } elseif ($codeCol === 'L') {
                    $currentBsCategory = 'equity';
                    $currentSubCategory = $codeCol;
                }

                // Hanya ambil baris yang memiliki nomor akun valid (misal: diawali angka 1, 2, atau 3)
                if (! preg_match('/^[1-3]\d{3}/', $accNo)) {
                    continue;
                }

                // Lewati baris rekapitulasi/subtotal
                if (str_starts_with(strtoupper($accNo), 'TOTAL') || str_starts_with(strtoupper($accName), 'TOTAL')) {
                    continue;
                }

                if (empty($accName) || ! is_numeric($amountVal)) {
                    continue;
                }

                $amount = (float) $amountVal;
                if ($currentBsCategory === 'asset') {
                    $sumAsset += $amount;
                } elseif ($currentBsCategory === 'liability') {
                    $sumLiab += $amount;
                } elseif ($currentBsCategory === 'equity') {
                    $sumEquity += $amount;
                }

                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => $currentBsCategory,
                    'sub_category' => $currentSubCategory,
                    'account_code' => $accNo,
                    'account_name' => $accName,
                    'amount' => $amount,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'PL & BS Detail MJX Sept 26.xlsx',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            // Hitung Laba/Rugi Tahun Berjalan 2026 agar Neraca Konsolidasi Balance Sempurna
            $netIncomeCurrentYear = $sumAsset - ($sumLiab + $sumEquity);
            if (abs($netIncomeCurrentYear) > 0.01) {
                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => 'L',
                    'account_code' => '320002',
                    'account_name' => 'Laba (Rugi) Tahun Berjalan 2026',
                    'amount' => (float) $netIncomeCurrentYear,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'PL & BS Detail MJX Sept 26.xlsx',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($batchBs)) {
                GlobalFinancialRecord::insert($batchBs);
                $totalRecords += count($batchBs);
            }
        }

        return [
            'success' => true,
            'business_unit' => 'xtrans',
            'records_inserted' => $totalRecords,
        ];
    }

    /**
     * Ingest file Excel Laporan Bulanan Resmi AQUA (CV Mekar Jaya Sentosa - Sheet PL & BS).
     */
    public function ingestAquaFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);

        return $this->ingestAquaSummaryFile($spreadsheet, $filename);
    }

    /**
     * Ingest Spreadsheet Laporan Bulanan Resmi AQUA (CV Mekar Jaya Sentosa - Sheet PL & BS).
     */
    public function ingestAquaSummaryFile(Spreadsheet $spreadsheet, ?string $filename = null): array
    {
        $totalRecords = 0;

        // Pastikan Unit Usaha AQUA terdaftar di master
        $aquaBu = GlobalBusinessUnit::firstOrCreate(
            ['code' => 'aqua'],
            [
                'name' => 'AQUA',
                'description' => 'CV Mekar Jaya Sentosa - Distributor resmi air minum dalam kemasan Danone AQUA & VIT.',
                'icon' => 'droplet',
                'color' => '#0284C7',
                'data_source' => 'excel',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );

        // Pastikan entitas MJS (AQUA) terdaftar di master
        GlobalEntity::firstOrCreate(
            ['code' => 'MJS'],
            [
                'business_unit_id' => $aquaBu->id,
                'name' => 'CV Mekar Jaya Sentosa (AQUA)',
                'location' => 'Pekalongan / Jawa Tengah',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );

        // 1. SHEET PL (Laba Rugi CV Mekar Jaya Sentosa)
        $plSheet = $spreadsheet->getSheetByName('PL');
        if ($plSheet) {
            $rows = $plSheet->toArray(null, true, false, true);
            $headerRow = $rows[5] ?? [];
            $dateColumns = [];

            foreach ($headerRow as $colLetter => $val) {
                if (empty($val)) {
                    continue;
                }
                $dateStr = null;

                if (is_numeric($val) && (float) $val > 40000 && (float) $val < 50000) {
                    $dateStr = ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                    $dateStr = trim($val);
                }

                if ($dateStr) {
                    $dateColumns[$colLetter] = $dateStr;
                }
            }

            $periodsToReplace = array_values(array_unique(array_values($dateColumns)));
            if (! empty($periodsToReplace)) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', 'aqua')
                    ->where('entity_code', 'MJS')
                    ->where('report_type', 'pnl')
                    ->whereIn('period', $periodsToReplace)
                    ->delete();
            }

            $batch = [];
            $currentCategory = 'revenue';

            for ($r = 6; $r <= count($rows); $r++) {
                $row = $rows[$r] ?? [];
                $accCode = trim($row['A'] ?? '');
                $accName = trim($row['B'] ?? '');

                if (empty($accName)) {
                    continue;
                }

                // Abaikan baris header, subtotal, dan ringkasan laba rugi yang tidak memiliki kode akun operasional
                if (empty($accCode) || ! preg_match('/^[45689]/', $accCode)) {
                    continue;
                }

                if (str_starts_with($accCode, '4')) {
                    $currentCategory = 'revenue';
                } elseif (str_starts_with($accCode, '5')) {
                    $currentCategory = 'cogs';
                } elseif (str_starts_with($accCode, '6')) {
                    $currentCategory = 'opex';
                } elseif (str_starts_with($accCode, '8')) {
                    $currentCategory = 'other_expense';
                } elseif (str_starts_with($accCode, '9')) {
                    $currentCategory = 'other_income';
                } else {
                    continue;
                }

                foreach ($dateColumns as $colLetter => $period) {
                    $val = $row[$colLetter] ?? 0;
                    if ($val === null || $val === '' || ! is_numeric($val)) {
                        $val = 0;
                    }

                    $batch[] = [
                        'business_unit_code' => 'aqua',
                        'entity_code' => 'MJS',
                        'period' => $period,
                        'report_type' => 'pnl',
                        'category' => $currentCategory,
                        'sub_category' => null,
                        'account_code' => $accCode ?: null,
                        'account_name' => $accName,
                        'amount' => (float) $val,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename ?: 'Laporan Resmi CV Mekar Jaya Sentosa (AQUA)',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if (count($batch) >= 500) {
                        GlobalFinancialRecord::insert($batch);
                        $totalRecords += count($batch);
                        $batch = [];
                    }
                }
            }

            if (! empty($batch)) {
                GlobalFinancialRecord::insert($batch);
                $totalRecords += count($batch);
            }
        }

        // 2. SHEET BS (Neraca CV Mekar Jaya Sentosa)
        $bsSheet = $spreadsheet->getSheetByName('BS') ?: $spreadsheet->getSheetByName('BS Det.');
        if ($bsSheet) {
            $rows = $bsSheet->toArray(null, true, false, true);
            $period = ! empty($dateColumns) ? reset($dateColumns) : '2026-09-01';

            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'aqua')
                ->where('entity_code', 'MJS')
                ->where('report_type', 'balance_sheet')
                ->where('period', $period)
                ->delete();

            $batchBs = [];

            foreach ($rows as $row) {
                // Kolom Kiri: Asset (Col C: Code, Col D: Name, Col G: Amount)
                $codeLeft = trim($row['C'] ?? '');
                $nameLeft = trim($row['D'] ?? '');
                $amountLeft = $row['G'] ?? null;

                if (! empty($nameLeft) && is_numeric($amountLeft)) {
                    $batchBs[] = [
                        'business_unit_code' => 'aqua',
                        'entity_code' => 'MJS',
                        'period' => $period,
                        'report_type' => 'balance_sheet',
                        'category' => 'asset',
                        'sub_category' => $codeLeft ?: null,
                        'account_code' => $codeLeft ?: null,
                        'account_name' => $nameLeft,
                        'amount' => (float) $amountLeft,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename ?: 'Neraca Resmi CV Mekar Jaya Sentosa (AQUA)',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // Kolom Kanan: Liabilities & Equities (Col J: Code, Col K: Name, Col N: Amount)
                $codeRight = trim($row['J'] ?? '');
                $nameRight = trim($row['K'] ?? '');
                $amountRight = $row['N'] ?? null;

                if (! empty($nameRight) && is_numeric($amountRight)) {
                    $category = 'liability';
                    if (str_contains(strtoupper($nameRight), 'EQUITY') || str_contains(strtoupper($nameRight), 'EARNING') || str_contains(strtoupper($nameRight), 'INCOME') || str_contains(strtoupper($nameRight), 'PRIVE') || $codeRight === 'L') {
                        $category = 'equity';
                    }

                    $batchBs[] = [
                        'business_unit_code' => 'aqua',
                        'entity_code' => 'MJS',
                        'period' => $period,
                        'report_type' => 'balance_sheet',
                        'category' => $category,
                        'sub_category' => $codeRight ?: null,
                        'account_code' => $codeRight ?: null,
                        'account_name' => $nameRight,
                        'amount' => (float) $amountRight,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename ?: 'Neraca Resmi CV Mekar Jaya Sentosa (AQUA)',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }

            if (! empty($batchBs)) {
                GlobalFinancialRecord::insert($batchBs);
                $totalRecords += count($batchBs);
            }
        }

        return [
            'success' => true,
            'business_unit' => 'aqua',
            'sheets_processed' => ['PL', 'BS'],
            'records_inserted' => $totalRecords,
            'summary_type' => 'aqua_danone',
        ];
    }

    /**
     * Alias backwards-compatibility untuk laporan CV MJS Pusat.
     */
    protected function ingestMjsSummaryFile(Spreadsheet $spreadsheet, ?string $filename = null): array
    {
        return $this->ingestAquaSummaryFile($spreadsheet, $filename);
    }

    /**
     * Ingest data dari Template Excel Universal Holding untuk unit bisnis apa pun.
     */
    public function ingestUniversalTemplate(string $filePath, string $businessUnitCode, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);

        $sheet = $spreadsheet->getSheetByName('Laporan Keuangan') ?? $spreadsheet->getSheet(0);
        $rows = $sheet->toArray(null, true, false, true);

        if (empty($rows)) {
            throw new \InvalidArgumentException('Sheet data Excel kosong.');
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

        if (! isset($colMap['entity'])) {
            $colMap['entity'] = 'A';
        }
        if (! isset($colMap['period'])) {
            $colMap['period'] = 'B';
        }
        if (! isset($colMap['report_type'])) {
            $colMap['report_type'] = 'C';
        }
        if (! isset($colMap['category'])) {
            $colMap['category'] = 'D';
        }
        if (! isset($colMap['account_code'])) {
            $colMap['account_code'] = 'E';
        }
        if (! isset($colMap['account_name'])) {
            $colMap['account_name'] = 'F';
        }
        if (! isset($colMap['amount'])) {
            $colMap['amount'] = 'G';
        }
        if (! isset($colMap['notes'])) {
            $colMap['notes'] = 'H';
        }

        $startRow = ($headerRowIndex ?? 4) + 1;
        $recordsToInsert = [];
        $scopes = [];
        $totalRecords = 0;
        $insertedEntities = [];
        $insertedPeriods = [];

        $existingEntities = GlobalEntity::pluck('code')->toArray();
        $unit = GlobalBusinessUnit::where('code', $businessUnitCode)->first();

        for ($r = $startRow; $r <= count($rows); $r++) {
            $row = $rows[$r] ?? [];
            $entityCode = strtoupper(trim($row[$colMap['entity']] ?? ''));
            $rawPeriod = trim($row[$colMap['period']] ?? '');
            $rawReportType = strtolower(trim($row[$colMap['report_type']] ?? 'pnl'));
            $rawCategory = strtolower(trim($row[$colMap['category']] ?? 'revenue'));
            $accCode = trim($row[$colMap['account_code']] ?? '');
            $accName = trim($row[$colMap['account_name']] ?? '');
            $rawAmount = $row[$colMap['amount']] ?? 0;

            if (empty($accName) && empty($entityCode) && empty($rawAmount)) {
                continue;
            }

            if (empty($entityCode)) {
                $entityCode = strtoupper($businessUnitCode);
            }

            if (! in_array($entityCode, $existingEntities) && $unit) {
                GlobalEntity::create([
                    'business_unit_id' => $unit->id,
                    'code' => $entityCode,
                    'name' => ucwords(strtolower(str_replace('_', ' ', $entityCode))),
                    'location' => 'Kantor / Cabang '.$entityCode,
                ]);
                $existingEntities[] = $entityCode;
            }

            $period = null;
            if (is_numeric($rawPeriod) && (float) $rawPeriod > 40000 && (float) $rawPeriod < 55000) {
                $period = ExcelDate::excelToDateTimeObject($rawPeriod)->format('Y-m-d');
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawPeriod)) {
                $period = $rawPeriod;
            } elseif (preg_match('/^\d{4}-\d{2}$/', $rawPeriod)) {
                $period = $rawPeriod.'-01';
            } else {
                $period = date('Y-m-01');
            }

            $reportType = str_contains($rawReportType, 'balance') || str_contains($rawReportType, 'neraca') || in_array($rawCategory, ['asset', 'liability', 'equity', 'aktiva', 'pasiva']) ? 'balance_sheet' : 'pnl';

            $category = match ($rawCategory) {
                'revenue', 'pendapatan', 'penjualan' => 'revenue',
                'cogs', 'hpp', 'harga pokok' => 'cogs',
                'opex', 'operasional', 'beban', 'biaya' => 'opex',
                'other_income', 'pendapatan lain', 'pendapatan di luar usaha' => 'other_income',
                'other_expense', 'beban lain', 'beban di luar usaha' => 'other_expense',
                'gross_profit', 'laba kotor' => 'gross_profit',
                'net_profit', 'laba bersih' => 'net_profit',
                'asset', 'aktiva', 'harta' => 'asset',
                'liability', 'kewajiban', 'hutang' => 'liability',
                'equity', 'ekuitas', 'modal' => 'equity',
                default => ($reportType === 'balance_sheet' ? 'asset' : 'opex'),
            };

            $amount = (float) str_replace([',', ' '], '', $rawAmount);

            $recordsToInsert[] = [
                'business_unit_code' => $businessUnitCode,
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
                'category' => $category,
                'sub_category' => null,
                'account_code' => $accCode ?: null,
                'account_name' => $accName,
                'amount' => $amount,
                'status' => 'final',
                'source_type' => 'excel_upload',
                'notes' => $filename,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $scopes["{$entityCode}|{$period}|{$reportType}"] = [
                'entity_code' => $entityCode,
                'period' => $period,
                'report_type' => $reportType,
            ];
            $insertedEntities[$entityCode] = true;
            $insertedPeriods[$period] = true;
        }

        DB::transaction(function () use ($businessUnitCode, $scopes, $recordsToInsert, &$totalRecords): void {
            foreach ($scopes as $scope) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', $businessUnitCode)
                    ->where('entity_code', $scope['entity_code'])
                    ->where('period', $scope['period'])
                    ->where('report_type', $scope['report_type'])
                    ->where(function ($q): void {
                        $q->whereIn('source_type', ['excel_upload', 'excel_temp'])
                            ->orWhere('status', 'running');
                    })
                    ->delete();
            }

            foreach (array_chunk($recordsToInsert, 500) as $chunk) {
                GlobalFinancialRecord::insert($chunk);
                $totalRecords += count($chunk);
            }
        });

        return [
            'success' => true,
            'business_unit' => $businessUnitCode,
            'records_inserted' => $totalRecords,
            'entities' => array_keys($insertedEntities),
            'periods' => array_keys($insertedPeriods),
        ];
    }

    /**
     * Buat berkas Template Excel resmi holding yang siap diunduh untuk unit bisnis tertentu.
     */
    public function generateTemplate(string $businessUnitCode): Spreadsheet
    {
        $unit = GlobalBusinessUnit::with('entities')->where('code', $businessUnitCode)->first();
        $unitName = $unit ? $unit->name : strtoupper($businessUnitCode);
        $entities = $unit ? $unit->entities : collect();

        $spreadsheet = new Spreadsheet;

        // --- SHEET 1: Laporan Keuangan ---
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Keuangan');

        // Header Title
        $sheet->setCellValue('A1', 'TEMPLATE IMPORT LAPORAN KEUANGAN - '.strtoupper($unitName));
        $sheet->setCellValue('A2', 'Holding Mekar Jaya Group | Kode Unit Bisnis: '.strtoupper($businessUnitCode));
        $sheet->mergeCells('A1:H1');
        $sheet->mergeCells('A2:H2');

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('1E293B');
        $sheet->getStyle('A2')->getFont()->setSize(10)->getColor()->setRGB('64748B');

        // Column Headers at Row 4
        $headers = [
            'A' => 'Kode Cabang / Entitas',
            'B' => 'Periode (YYYY-MM-01)',
            'C' => 'Tipe Laporan (pnl / balance_sheet)',
            'D' => 'Kategori Akun',
            'E' => 'Kode Akun (Opsional)',
            'F' => 'Nama Akun / Pos Finansial',
            'G' => 'Nominal (Rp)',
            'H' => 'Catatan (Opsional)',
        ];

        foreach ($headers as $col => $text) {
            $sheet->setCellValue($col.'4', $text);
        }

        // Style Header Row 4
        $headerRange = 'A4:H4';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('10B981');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        // Pre-filled Samples
        $sampleEntity = $entities->first() ? $entities->first()->code : strtoupper($businessUnitCode).'_01';
        $samplePeriod = date('Y-m-01');

        $sampleData = [
            [$sampleEntity, $samplePeriod, 'pnl', 'revenue', '4001', 'Pendapatan Usaha Operasional', 150000000, 'Penjualan / Jasa Utama'],
            [$sampleEntity, $samplePeriod, 'pnl', 'cogs', '5001', 'Harga Pokok Penjualan / Bahan Baku', 85000000, 'HPP'],
            [$sampleEntity, $samplePeriod, 'pnl', 'opex', '6001', 'Beban Gaji & Upah Karyawan', 18000000, 'Gaji & Tunjangan'],
            [$sampleEntity, $samplePeriod, 'pnl', 'opex', '6002', 'Beban Operasional, Listrik & Air', 4500000, 'Utilitas'],
            [$sampleEntity, $samplePeriod, 'pnl', 'other_income', '8001', 'Pendapatan Bunga Bank / Lainnya', 1200000, 'Pendapatan Non Operasional'],
            [$sampleEntity, $samplePeriod, 'balance_sheet', 'asset', '1101', 'Kas & Bank Operasional', 65000000, 'Posisi Kas Akhir Periode'],
            [$sampleEntity, $samplePeriod, 'balance_sheet', 'liability', '2101', 'Hutang Dagang / Operasional', 20000000, 'Kewajiban Lancar'],
            [$sampleEntity, $samplePeriod, 'balance_sheet', 'equity', '3101', 'Modal Saham & Laba Ditahan', 45000000, 'Ekuitas Pemilik'],
        ];

        $rowIdx = 5;
        foreach ($sampleData as $row) {
            foreach ($row as $colIdx => $val) {
                $colLetter = chr(65 + $colIdx);
                $sheet->setCellValue($colLetter.$rowIdx, $val);
            }
            $rowIdx++;
        }

        $sheet->getStyle('G5:G'.($rowIdx - 1))->getNumberFormat()->setFormatCode('#,##0');

        foreach (range('A', 'H') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // --- SHEET 2: Petunjuk & Daftar Cabang ---
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Petunjuk & Cabang');

        $sheet2->setCellValue('A1', 'PETUNJUK PENGISIAN TEMPLATE LAPORAN');
        $sheet2->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $sheet2->setCellValue('A3', '1. Pilihan Tipe Laporan (Kolom C):');
        $sheet2->setCellValue('B4', 'pnl : Laporan Laba Rugi');
        $sheet2->setCellValue('B5', 'balance_sheet : Laporan Neraca Keuangan');

        $sheet2->setCellValue('A7', '2. Pilihan Kategori Akun (Kolom D):');
        $sheet2->setCellValue('B8', 'revenue : Pendapatan / Penjualan');
        $sheet2->setCellValue('B9', 'cogs : Harga Pokok Penjualan (HPP)');
        $sheet2->setCellValue('B10', 'opex : Beban Operasional & Administrasi Umum');
        $sheet2->setCellValue('B11', 'other_income : Pendapatan Lain-lain / Luar Usaha');
        $sheet2->setCellValue('B12', 'other_expense : Beban Lain-lain / Luar Usaha');
        $sheet2->setCellValue('B13', 'asset : Aset / Aktiva (Kas, Piutang, Aset Tetap, dll)');
        $sheet2->setCellValue('B14', 'liability : Kewajiban / Hutang');
        $sheet2->setCellValue('B15', 'equity : Modal / Ekuitas / Laba Ditahan');

        $sheet2->setCellValue('A17', '3. Daftar Entitas / Cabang Terdaftar untuk Unit Usaha Ini:');
        $sheet2->getStyle('A17')->getFont()->setBold(true);

        $sheet2->setCellValue('A18', 'Kode Cabang (Wajib sesuai)');
        $sheet2->setCellValue('B18', 'Nama Cabang / Entitas');
        $sheet2->setCellValue('C18', 'Lokasi Cabang');
        $sheet2->getStyle('A18:C18')->getFont()->setBold(true);

        $eRow = 19;
        foreach ($entities as $entity) {
            $sheet2->setCellValue('A'.$eRow, $entity->code);
            $sheet2->setCellValue('B'.$eRow, $entity->name);
            $sheet2->setCellValue('C'.$eRow, $entity->location ?? '-');
            $eRow++;
        }

        foreach (range('A', 'C') as $col) {
            $sheet2->getColumnDimension($col)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Ingest file Excel Laporan PT Mekar Jaya Kurnia Bersama (MJKB - Kandang Pemalang & Kebumen, serta Neraca).
     */
    public function ingestKandangFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $filename = $filename ?: basename($filePath);
        $spreadsheet = IOFactory::load($filePath);

        // 1. Pastikan Unit Usaha Kandang terdaftar
        $buKandang = GlobalBusinessUnit::firstOrCreate(
            ['code' => 'kandang'],
            [
                'name' => 'Kandang',
                'description' => 'PT Mekar Jaya Kurnia Bersama - Peternakan ayam pedaging (broiler) kandang Pemalang dan Kebumen.',
                'icon' => 'egg',
                'color' => '#D97706',
                'data_source' => 'excel',
                'sort_order' => 7,
                'is_active' => true,
            ]
        );

        // 2. Pastikan entitas-entitas Kandang terdaftar
        $kandangEntities = [
            ['code' => 'KD_PML_1', 'name' => 'Kandang 1 Pemalang', 'location' => 'Pemalang'],
            ['code' => 'KD_PML_2', 'name' => 'Kandang 2 Pemalang', 'location' => 'Pemalang'],
            ['code' => 'KD_KBM', 'name' => 'Kandang Kebumen', 'location' => 'Kebumen'],
        ];

        foreach ($kandangEntities as $idx => $ent) {
            GlobalEntity::updateOrCreate(
                ['code' => $ent['code']],
                [
                    'business_unit_id' => $buKandang->id,
                    'name' => $ent['name'],
                    'location' => $ent['location'],
                    'sort_order' => $idx + 1,
                    'is_active' => true,
                ]
            );
        }

        // 3. Hapus data finansial lama untuk kandang
        GlobalFinancialRecord::query()
            ->where('business_unit_code', 'kandang')
            ->delete();

        $pnlPmlBlocks = [];
        $pnlKbmBlocks = [];
        $neracaBlocks = [];
        $uniquePeriods = [];

        // --- SHEET 1: PNL PEMALANG ---
        $wsPml = $spreadsheet->getSheetByName('pnl pemalang');
        if ($wsPml) {
            $maxColIdx = Coordinate::columnIndexFromString($wsPml->getHighestColumn());
            for ($c = 1; $c <= $maxColIdx; $c++) {
                $title = trim((string) $wsPml->getCell([$c, 2])->getFormattedValue());
                $periodStr = trim((string) $wsPml->getCell([$c, 3])->getFormattedValue());
                if (empty($title) || empty($periodStr)) {
                    continue;
                }

                $pDate = $this->parseKandangPeriod($periodStr);
                if (! $pDate) {
                    continue;
                }

                // Jangan simpan kolom TOTAL untuk mencegah double-counting saat konsolidasi
                if (str_contains(strtoupper($title), 'TOTAL')) {
                    continue;
                }

                $entCode = str_contains(strtoupper($title), 'KANDANG 2') ? 'KD_PML_2' : 'KD_PML_1';
                $uniquePeriods[$pDate] = true;
                $colRecords = [];

                for ($r = 4; $r <= 45; $r++) {
                    $accName = trim((string) $wsPml->getCell([$c, $r])->getFormattedValue());
                    $val = $wsPml->getCell([$c + 1, $r])->getFormattedValue();
                    $amt = $this->cleanKandangAmount($val);

                    if (empty($accName) || $amt == 0.0) {
                        continue;
                    }

                    $uAcc = strtoupper($accName);
                    if (in_array($uAcc, ['TOTAL BIAYA', 'LABA OPS', 'LABA', 'LABA SETELAH PENYUSUTAN', 'POPULASI AYAM', 'BIAYA/EKOR'])) {
                        continue;
                    }

                    $cat = 'opex';
                    $subCat = 'operasional_kandang';
                    $accCode = '6000';

                    if (str_contains($uAcc, 'PENDAPATAN') && ! str_contains($uAcc, 'AFKIR') && ! str_contains($uAcc, 'KARUNG') && ! str_contains($uAcc, 'BUNGA') && ! str_contains($uAcc, 'THR')) {
                        $cat = 'revenue';
                        $subCat = 'penjualan_ayam';
                        $accCode = '4001';
                    } elseif (str_contains($uAcc, 'AFKIR') || str_contains($uAcc, 'KARUNG') || str_contains($uAcc, 'BUNGA') || str_contains($uAcc, 'LEBARAN') || str_contains($uAcc, 'KELEBIHAN ANGGARAN')) {
                        $cat = 'other_income';
                        $subCat = 'pendapatan_lain';
                        $accCode = '9001';
                    } elseif (str_contains($uAcc, 'PENYUSUTAN')) {
                        $cat = 'opex';
                        $subCat = 'penyusutan';
                        $accCode = '6800';
                    } elseif (str_contains($uAcc, 'GAJI') || str_contains($uAcc, 'THR')) {
                        $subCat = 'gaji_dan_upah';
                        $accCode = '6100';
                    } elseif (str_contains($uAcc, 'GAS')) {
                        $subCat = 'gas_pemanas';
                        $accCode = '6200';
                    } elseif (str_contains($uAcc, 'SEKAM')) {
                        $subCat = 'sekam_alas';
                        $accCode = '6300';
                    } elseif (str_contains($uAcc, 'LISTRIK') || str_contains($uAcc, 'GENSET')) {
                        $subCat = 'listrik_dan_energi';
                        $accCode = '6400';
                    } elseif (str_contains($uAcc, 'CATERING')) {
                        $subCat = 'konsumsi_karyawan';
                        $accCode = '6500';
                    } elseif (str_contains($uAcc, 'BM ') || str_contains($uAcc, 'BONGKAR')) {
                        $subCat = 'bongkar_muat';
                        $accCode = '6600';
                    } elseif (str_contains($uAcc, 'INSENTIF')) {
                        $subCat = 'insentif_panen';
                        $accCode = '6700';
                    }

                    $colRecords[] = [
                        'business_unit_code' => 'kandang',
                        'entity_code' => $entCode,
                        'period' => $pDate,
                        'report_type' => 'pnl',
                        'category' => $cat,
                        'sub_category' => $subCat,
                        'account_code' => $accCode,
                        'account_name' => $accName,
                        'amount' => abs($amt),
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // Kolom terbaru di sisi kanan akan menimpa kolom siklus yang sama sebelumnya
                $pnlPmlBlocks[$entCode][$pDate] = $colRecords;
            }
        }

        // --- SHEET 2: PNL KEBUMEN ---
        $wsKbm = $spreadsheet->getSheetByName('pnl kebumen');
        if ($wsKbm) {
            $maxColKbm = Coordinate::columnIndexFromString($wsKbm->getHighestColumn());
            for ($c = 1; $c <= $maxColKbm; $c++) {
                $title = trim((string) $wsKbm->getCell([$c, 2])->getFormattedValue());
                $periodStr = trim((string) $wsKbm->getCell([$c, 3])->getFormattedValue());
                if (empty($title) || empty($periodStr)) {
                    continue;
                }

                $pDate = $this->parseKandangPeriod($periodStr);
                if (! $pDate) {
                    continue;
                }

                $uniquePeriods[$pDate] = true;
                $colRecords = [];

                for ($r = 4; $r <= 35; $r++) {
                    $accName = trim((string) $wsKbm->getCell([$c, $r])->getFormattedValue());
                    $val = $wsKbm->getCell([$c + 1, $r])->getFormattedValue();
                    $amt = $this->cleanKandangAmount($val);

                    if (empty($accName) || $amt == 0.0) {
                        continue;
                    }

                    $uAcc = strtoupper($accName);
                    if (in_array($uAcc, ['TOTAL BIAYA', 'LABA OPS', 'LABA'])) {
                        continue;
                    }

                    $cat = 'opex';
                    $subCat = 'operasional_kandang';
                    $accCode = '6000';

                    if (str_contains($uAcc, 'PENDAPATAN') && ! str_contains($uAcc, 'AFKIR') && ! str_contains($uAcc, 'BUNGA')) {
                        $cat = 'revenue';
                        $subCat = 'penjualan_ayam';
                        $accCode = '4001';
                    } elseif (str_contains($uAcc, 'AFKIR') || str_contains($uAcc, 'BUNGA')) {
                        $cat = 'other_income';
                        $subCat = 'pendapatan_lain';
                        $accCode = '9001';
                    }

                    $colRecords[] = [
                        'business_unit_code' => 'kandang',
                        'entity_code' => 'KD_KBM',
                        'period' => $pDate,
                        'report_type' => 'pnl',
                        'category' => $cat,
                        'sub_category' => $subCat,
                        'account_code' => $accCode,
                        'account_name' => $accName,
                        'amount' => abs($amt),
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                $pnlKbmBlocks[$pDate] = $colRecords;
            }
        }

        // --- SHEET 3: NERACA ---
        $wsNeraca = $spreadsheet->getSheetByName('neraca');
        if ($wsNeraca) {
            $lastRow = $wsNeraca->getHighestRow();

            for ($r = 1; $r <= $lastRow; $r++) {
                $v1 = trim((string) $wsNeraca->getCell([1, $r])->getFormattedValue());
                if (! preg_match('/^PER\s+(.+)$/i', $v1, $m)) {
                    continue;
                }

                $rawDate = $m[1];
                $pDate = $this->parseKandangPeriod($rawDate);
                if (! $pDate) {
                    continue;
                }

                $uniquePeriods[$pDate] = true;

                // Cari baris TOTAL AKTIVA
                $totalRow = null;
                for ($sr = $r + 1; $sr <= min($r + 100, $lastRow); $sr++) {
                    $chk = trim((string) $wsNeraca->getCell([1, $sr])->getFormattedValue());
                    if (str_contains(strtoupper($chk), 'TOTAL AKTIVA')) {
                        $totalRow = $sr;
                        break;
                    }
                }
                if (! $totalRow) {
                    continue;
                }

                $blockRecords = [];

                // 1. Baca Aktiva (Kolom A & C)
                for ($ar = $r + 1; $ar < $totalRow; $ar++) {
                    $aName = trim((string) $wsNeraca->getCell([1, $ar])->getFormattedValue());
                    try {
                        $aVal = $wsNeraca->getCell([3, $ar])->getCalculatedValue();
                    } catch (\Throwable $e) {
                        $aVal = $wsNeraca->getCell([3, $ar])->getValue();
                    }
                    $aAmt = $this->cleanKandangAmount($aVal);

                    if (empty($aName) || strtoupper($aName) === 'AKTIVA' || $aAmt == 0.0) {
                        continue;
                    }

                    $subCat = 'aktiva_lancar';
                    $accCode = '1000';
                    $uAName = strtoupper($aName);

                    if (str_contains($uAName, 'KAS')) {
                        $subCat = 'cash';
                        $accCode = '1001';
                    } elseif (str_contains($uAName, 'BANK') || str_contains($uAName, 'BCA') || str_contains($uAName, 'MANDIRI')) {
                        $subCat = 'cash_and_bank';
                        $accCode = '1002';
                    } elseif (str_contains($uAName, 'INVESTASI')) {
                        $subCat = 'fixed_assets';
                        $accCode = '1500';
                    } elseif (str_contains($uAName, 'JAMINAN')) {
                        $subCat = 'deposits';
                        $accCode = '1300';
                    } elseif (str_contains($uAName, 'SISA')) {
                        $subCat = 'inventory';
                        $accCode = '1200';
                    } elseif (str_contains($uAName, 'PENDAPATAN')) {
                        $subCat = 'accounts_receivable';
                        $accCode = '1100';
                    }

                    $blockRecords[] = [
                        'business_unit_code' => 'kandang',
                        'entity_code' => 'MJKB',
                        'period' => $pDate,
                        'report_type' => 'balance_sheet',
                        'category' => 'asset',
                        'sub_category' => $subCat,
                        'account_code' => $accCode,
                        'account_name' => $aName,
                        'amount' => (float) $aAmt,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // 2. Baca Pasiva (Kolom E & G)
                for ($pr = $r + 1; $pr < $totalRow; $pr++) {
                    $pName = trim((string) $wsNeraca->getCell([5, $pr])->getFormattedValue());
                    try {
                        $pVal = $wsNeraca->getCell([7, $pr])->getCalculatedValue();
                    } catch (\Throwable $e) {
                        $pVal = $wsNeraca->getCell([7, $pr])->getValue();
                    }
                    $pAmt = $this->cleanKandangAmount($pVal);

                    if (empty($pName) || strtoupper($pName) === 'PASIVA' || $pAmt == 0.0) {
                        continue;
                    }

                    $uP = strtoupper($pName);
                    $cat = 'liability';
                    $subCat = 'accounts_payable';
                    $accCode = '2000';

                    if (str_contains($uP, 'MODAL') || str_contains($uP, 'RTO') || str_contains($uP, 'LABA PANEN') || str_contains($uP, 'PENYUSUTAN')) {
                        $cat = 'equity';
                        $subCat = str_contains($uP, 'MODAL') ? 'capital' : (str_contains($uP, 'RTO') ? 'drawings' : 'retained_earnings');
                        $accCode = '3000';
                    }

                    $blockRecords[] = [
                        'business_unit_code' => 'kandang',
                        'entity_code' => 'MJKB',
                        'period' => $pDate,
                        'report_type' => 'balance_sheet',
                        'category' => $cat,
                        'sub_category' => $subCat,
                        'account_code' => $accCode,
                        'account_name' => $pName,
                        'amount' => (float) $pAmt,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $filename,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // Tabel yang muncul belakangan (revisi) akan menimpa tabel sebelumnya untuk periode yang sama
                $neracaBlocks[$pDate] = $blockRecords;
            }
        }

        // Gabungkan semua data dari ketiga sheet
        $allRecords = [];
        foreach ($pnlPmlBlocks as $entCode => $periodsData) {
            foreach ($periodsData as $periodRecords) {
                foreach ($periodRecords as $rec) {
                    $allRecords[] = $rec;
                }
            }
        }
        foreach ($pnlKbmBlocks as $pDate => $periodRecords) {
            foreach ($periodRecords as $rec) {
                $allRecords[] = $rec;
            }
        }
        foreach ($neracaBlocks as $pDate => $periodRecords) {
            foreach ($periodRecords as $rec) {
                $allRecords[] = $rec;
            }
        }

        // Insert in chunks of 500
        $chunks = array_chunk($allRecords, 500);
        foreach ($chunks as $chunk) {
            GlobalFinancialRecord::insert($chunk);
        }

        return [
            'success' => true,
            'business_unit' => 'kandang',
            'records_inserted' => count($allRecords),
            'periods_count' => count($uniquePeriods),
            'periods' => array_keys($uniquePeriods),
        ];
    }

    /**
     * Parse periode siklus kandang atau tanggal neraca ke format YYYY-MM-01.
     */
    public function parseKandangPeriod(string $raw): ?string
    {
        $raw = trim($raw);
        if (empty($raw)) {
            return null;
        }

        if (is_numeric($raw) && (float) $raw > 40000 && (float) $raw < 50000) {
            return ExcelDate::excelToDateTimeObject((float) $raw)->format('Y-m-01');
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return substr($raw, 0, 7).'-01';
        }

        if (preg_match('/^([a-z]+)-(\d{2})$/i', $raw, $m)) {
            $mName = strtolower($m[1]);
            $yr = 2000 + (int) $m[2];
            $monthMap = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7, 'agu' => 8, 'agt' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'des' => 12, 'dec' => 12];
            $mo = $monthMap[substr($mName, 0, 3)] ?? 1;

            return sprintf('%04d-%02d-01', $yr, $mo);
        }

        $year = null;
        if (preg_match_all('/(202\d)/', $raw, $m)) {
            $year = (int) end($m[1]);
        } elseif (preg_match('/[\'\s](\d{2})$/', $raw, $m) || preg_match('/(\d{2})$/', $raw, $m)) {
            $year = 2000 + (int) $m[1];
        }

        if (! $year) {
            return null;
        }

        $monthNames = [
            'januari' => 1, 'jan' => 1,
            'februari' => 2, 'feb' => 2,
            'maret' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'jun' => 6,
            'juli' => 7, 'jul' => 7,
            'agustus' => 8, 'agust' => 8, 'agt' => 8, 'agu' => 8,
            'september' => 9, 'sept' => 9, 'sep' => 9,
            'oktober' => 10, 'okt' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11,
            'desember' => 12, 'des' => 12, 'dec' => 12,
        ];

        $clean = strtolower($raw);
        $cleanWithoutYear = preg_replace('/\d+/', '', $clean);

        $lastPos = -1;
        $foundMonth = null;
        foreach ($monthNames as $mStr => $mNum) {
            $pos = strrpos($cleanWithoutYear, $mStr);
            if ($pos !== false && $pos > $lastPos) {
                $lastPos = $pos;
                $foundMonth = $mNum;
            }
        }

        if ($foundMonth) {
            return sprintf('%04d-%02d-01', $year, $foundMonth);
        }

        return null;
    }

    /**
     * Bersihkan nilai nominal dari format rupiah/teks ke float.
     */
    public function cleanKandangAmount(mixed $val): float
    {
        if (is_numeric($val)) {
            return (float) $val;
        }
        if (empty($val)) {
            return 0.0;
        }
        $str = trim((string) $val);
        $isNegative = false;
        if (str_starts_with($str, '(') && str_ends_with($str, ')')) {
            $isNegative = true;
            $str = substr($str, 1, -1);
        } elseif (str_starts_with($str, '-')) {
            $isNegative = true;
            $str = substr($str, 1);
        }
        $str = str_replace(['Rp', ' ', ','], '', $str);
        $num = (float) $str;

        return $isNegative ? -$num : $num;
    }

    /**
     * Ekstrak tanggal periode (YYYY-MM-01) dari teks header atau nama sheet.
     */
    public function extractPeriodFromSheetOrHeader(string $text): ?string
    {
        $monthMap = [
            'JAN' => '01', 'FEB' => '02', 'MAR' => '03', 'APR' => '04',
            'MEI' => '05', 'MAY' => '05', 'JUN' => '06', 'JUL' => '07',
            'AGU' => '08', 'AUG' => '08', 'AGT' => '08', 'AGS' => '08',
            'SEP' => '09', 'OKT' => '10', 'OCT' => '10',
            'NOV' => '11', 'DES' => '12', 'DEC' => '12',
        ];
        $upper = strtoupper($text);
        if (preg_match('/(JAN|FEB|MAR|APR|MEI|MAY|JUN|JUL|AGU|AUG|AGST|AGT|AGS|SEP|OKT|OCT|NOV|DES|DEC)[A-Z]*\s*(\d{2,4})/i', $upper, $matches)) {
            $key = strtoupper($matches[1]);
            $m = $monthMap[$key] ?? ($monthMap[substr($key, 0, 3)] ?? null);
            $y = $matches[2];
            if (strlen($y) === 2) {
                $y = '20'.$y;
            }
            if ($m && $y) {
                return "{$y}-{$m}-01";
            }
        }

        return null;
    }

    /**
     * Ingest file Excel gabungan multi-unit bisnis (misal MJP, MJS, MJX) dalam satu transaksi database.
     */
    public function ingestUnifiedFile(string $filePath, ?string $filename = null, bool $overwrite = false): array
    {
        $this->ensureMemoryLimit();
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(false);
        $spreadsheet = $reader->load($filePath);
        $sheetNames = $spreadsheet->getSheetNames();
        $upperSheets = array_map('strtoupper', $sheetNames);

        $totalInserted = 0;
        $unitsSummary = [];
        $affectedPeriods = [];

        DB::beginTransaction();
        try {
            // 1. MJP (Unilever - CV Mekar Jaya Perkasa)
            $hasMjp = false;
            foreach ($upperSheets as $s) {
                if (str_contains($s, 'MJP')) {
                    $hasMjp = true;
                    break;
                }
            }
            if ($hasMjp) {
                $resMjp = $this->ingestMjpMonthlySheets($spreadsheet, $filename, $overwrite);
                $totalInserted += $resMjp['records_inserted'];
                $unitsSummary['fmcg'] = $resMjp;
                if (! empty($resMjp['period'])) {
                    $affectedPeriods[] = $resMjp['period'];
                }
            }

            // 2. MJS (Danone AQUA - CV Mekar Jaya Sentosa)
            $hasMjs = false;
            foreach ($upperSheets as $s) {
                if (str_contains($s, 'MJS') && ! str_contains($s, 'MJSM')) {
                    $hasMjs = true;
                    break;
                }
            }
            if ($hasMjs) {
                $resMjs = $this->ingestMjsMonthlySheets($spreadsheet, $filename, $overwrite);
                $totalInserted += $resMjs['records_inserted'];
                $unitsSummary['aqua'] = $resMjs;
                if (! empty($resMjs['period'])) {
                    $affectedPeriods[] = $resMjs['period'];
                }
            }

            // 3. MJX (Xtrans - PT Mekar Jaya Xtrans Jaya)
            $hasMjx = false;
            foreach ($upperSheets as $s) {
                if (str_contains($s, 'MJX')) {
                    $hasMjx = true;
                    break;
                }
            }
            if ($hasMjx) {
                $resMjx = $this->ingestMjxMonthlySheets($spreadsheet, $filename, $overwrite);
                $totalInserted += $resMjx['records_inserted'];
                $unitsSummary['xtrans'] = $resMjx;
                if (! empty($resMjx['period'])) {
                    $affectedPeriods[] = $resMjx['period'];
                }
            }

            // 4. Jika ada file MJSM (ABC + CCOD) baik terpisah maupun gabungan PL Depo + BS
            $hasAbcSheets = false;
            $hasCcodSheets = false;
            $hasPlDepoSheet = false;
            foreach ($upperSheets as $s) {
                if (str_contains($s, 'ABC')) {
                    $hasAbcSheets = true;
                }
                if (str_contains($s, 'CCOD')) {
                    $hasCcodSheets = true;
                }
                if ($this->isMjsmPnlSheetTitle($s)) {
                    $hasPlDepoSheet = true;
                }
            }
            if (($hasAbcSheets && $hasCcodSheets) || ($hasPlDepoSheet && ($this->detectFileType($filePath)['type'] ?? '') === 'mjsm_ccod')) {
                $resMjsm = $this->ingestMjsmCcodFile($filePath, $filename);
                $totalInserted += $resMjsm['records_inserted'];
                $unitsSummary['mjsm_ccod'] = $resMjsm;
            }

            $detectedStandalone = $this->detectFileType($filePath);
            $standaloneType = $detectedStandalone['type'] ?? '';
            if (in_array($standaloneType, ['mohala_pnl', 'sangria_pnl', 'mohala_bs', 'sangria_bs'], true) && $totalInserted === 0) {
                $unitCode = str_starts_with($standaloneType, 'mohala') ? 'mohala' : 'sangria';
                $resStandalone = str_ends_with($standaloneType, '_pnl')
                    ? $this->ingestSangriaMohalaPnlFile($filePath, $unitCode, $filename)
                    : $this->ingestSangriaMohalaBalanceSheetFile($filePath, $unitCode, $filename);

                DB::commit();

                return array_merge($resStandalone, [
                    'summary' => strtoupper($unitCode).": Berhasil mengimpor {$resStandalone['records_inserted']} baris data ".($resStandalone['report_type'] === 'pnl' ? 'Laba Rugi (P&L)' : 'Neraca').'.',
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $unitNames = [];
        if (isset($unitsSummary['fmcg'])) {
            $unitNames[] = 'Unilever ('.$unitsSummary['fmcg']['records_inserted'].' data)';
        }
        if (isset($unitsSummary['aqua'])) {
            $unitNames[] = 'AQUA ('.$unitsSummary['aqua']['records_inserted'].' data)';
        }
        if (isset($unitsSummary['xtrans'])) {
            $unitNames[] = 'Xtrans ('.$unitsSummary['xtrans']['records_inserted'].' data)';
        }
        if (isset($unitsSummary['mjsm_ccod'])) {
            $unitNames[] = 'MJSM ('.$unitsSummary['mjsm_ccod']['records_inserted'].' data)';
        }

        $periodFormatted = ! empty($affectedPeriods) ? Carbon::parse($affectedPeriods[0])->translatedFormat('F Y') : 'Periode Terpilih';
        $summary = "Satu Pintu: Berhasil mengimpor total {$totalInserted} data transaksi periode {$periodFormatted} untuk: ".implode(', ', $unitNames).'.';

        return [
            'success' => true,
            'records_inserted' => $totalInserted,
            'units_processed' => $unitsSummary,
            'periods' => array_values(array_unique($affectedPeriods)),
            'summary' => $summary,
        ];
    }

    /**
     * Ingest lembar kerja bulanan Unilever (CV Mekar Jaya Perkasa - MJP).
     */
    public function ingestMjpMonthlySheets(Spreadsheet $spreadsheet, ?string $filename = null, bool $overwrite = false): array
    {
        $sPl = null;
        $sBs = null;
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $name = strtoupper($sheet->getTitle());
            if (str_contains($name, 'MJP') && (str_contains($name, 'PL') || str_contains($name, 'DEPO'))) {
                $sPl = $sheet;
            }
            if (str_contains($name, 'MJP') && str_contains($name, 'BS')) {
                $sBs = $sheet;
            }
        }

        if (! $sPl && ! $sBs) {
            return ['records_inserted' => 0, 'period' => null];
        }

        $period = $sPl ? $this->extractPeriodFromSheetOrHeader($sPl->getTitle()) : null;
        if (! $period && $sBs) {
            $period = $this->extractPeriodFromSheetOrHeader((string) $sBs->getCell('A3')->getValue() ?: $sBs->getTitle());
        }
        $period = $period ?: '2026-10-01';

        $totalInserted = 0;
        $now = now();

        // 1. P&L Depo MJP
        if ($sPl) {
            $depoMapMjp = [
                'BMG' => 'BMG', 'PWM' => 'PWT', 'PWT' => 'PWT',
                'PMG' => 'PML_GT', 'PMM' => 'PML_MT', 'WLR' => 'WLR',
                'RDK' => 'RDK', 'PWJ' => 'PWJ', 'KBM' => 'KBM',
                'PKL' => 'PKL', 'HO' => 'MJP_HO',
            ];

            $mjpDepoCols = [];
            for ($c = 9; $c <= 18; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c);
                $header = trim((string) $sPl->getCell("{$colLetter}5")->getValue());
                if (isset($depoMapMjp[$header])) {
                    $mjpDepoCols[$colLetter] = $depoMapMjp[$header];
                }
            }

            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'fmcg')
                ->where('period', $period)
                ->where('report_type', 'pnl')
                ->delete();

            $batchPnl = [];
            for ($r = 8; $r <= 95; $r++) {
                $accCode = trim((string) $this->getSafeCalculatedValue($sPl->getCell("A{$r}")));
                $accName = trim((string) (
                    $this->getSafeCalculatedValue($sPl->getCell("F{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("B{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("C{$r}"))
                ));
                if ($accCode === '' || preg_match('/^(total|subtotal|gross profit|net profit|income from operation)\b/i', trim($accName)) || preg_match('/\b(net profit|gross profit)\b/i', trim($accName))) {
                    continue;
                }

                $cat = 'opex';
                if (str_starts_with($accCode, '4')) {
                    $cat = 'revenue';
                } elseif (str_starts_with($accCode, '5')) {
                    $cat = 'cogs';
                } elseif (str_starts_with($accCode, '6')) {
                    $cat = 'opex';
                } elseif (str_starts_with($accCode, '8')) {
                    $cat = 'other_expense';
                } elseif (str_starts_with($accCode, '9')) {
                    $cat = 'other_income';
                }

                foreach ($mjpDepoCols as $col => $ent) {
                    $val = (float) $this->getSafeCalculatedValue($sPl->getCell("{$col}{$r}"));
                    if ($val != 0) {
                        $batchPnl[] = [
                            'business_unit_code' => 'fmcg',
                            'entity_code' => $ent,
                            'period' => $period,
                            'report_type' => 'pnl',
                            'category' => $cat,
                            'sub_category' => null,
                            'account_code' => $accCode,
                            'account_name' => $accName,
                            'amount' => $val,
                            'status' => 'final',
                            'source_type' => 'excel_upload',
                            'notes' => $filename ?: 'PL Depo MJP (Unilever)',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        if (count($batchPnl) >= 500) {
                            GlobalFinancialRecord::insert($batchPnl);
                            $totalInserted += count($batchPnl);
                            $batchPnl = [];
                        }
                    }
                }
            }

            if (! empty($batchPnl)) {
                GlobalFinancialRecord::insert($batchPnl);
                $totalInserted += count($batchPnl);
            }

            $buFmcg = GlobalBusinessUnit::query()->where('code', 'fmcg')->first();
            if ($buFmcg) {
                $sortOrder = ((int) $buFmcg->entities()->max('sort_order')) + 1;
                foreach (array_unique(array_values($mjpDepoCols)) as $entCode) {
                    $created = GlobalEntity::firstOrCreate(
                        ['code' => $entCode],
                        [
                            'business_unit_id' => $buFmcg->id,
                            'name' => $entCode === 'MJP_HO' ? 'Head Office MJP (HO)' : $entCode,
                            'location' => $entCode === 'MJP_HO' ? 'Head Office' : $entCode,
                            'sort_order' => $sortOrder++,
                            'is_active' => true,
                        ]
                    );
                    if ($created->wasRecentlyCreated === false && ! $created->is_active) {
                        $created->update(['is_active' => true]);
                    }
                }
            }
        }

        // 2. Balance Sheet MJP
        if ($sBs) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'fmcg')
                ->where('entity_code', 'MJP')
                ->where('period', $period)
                ->where('report_type', 'balance_sheet')
                ->delete();

            $assets = [];
            $liabs = [];
            $equities = [];

            for ($r = 6; $r <= 16; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("A{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("B{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("D{$r}"));
                if ($name !== '') {
                    $assets[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                }
            }

            for ($r = 6; $r <= 13; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("F{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("G{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("I{$r}"));
                if ($name !== '') {
                    if ($r >= 11 || str_contains(strtoupper($name), 'MODAL') || str_contains(strtoupper($name), 'LABA') || str_contains(strtoupper($name), 'PRIVE')) {
                        $equities[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => 'equity'];
                    } else {
                        $liabs[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                    }
                }
            }

            $sumA = array_sum(array_column($assets, 'amount'));
            $sumL = array_sum(array_column($liabs, 'amount'));
            $sumE = array_sum(array_column($equities, 'amount'));
            $diff = round($sumA - ($sumL + $sumE), 2);

            $batchBs = [];
            foreach ($assets as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'asset',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJP (Unilever)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($liabs as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'liability',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJP (Unilever)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($equities as $idx => $item) {
                $amt = $item['amount'];
                // Seimbangkan pecahan desimal pada ekuitas terakhir jika ada selisih
                if ($idx === count($equities) - 1 && abs($diff) > 0.001) {
                    $amt += $diff;
                }
                $batchBs[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $amt,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJP (Unilever)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (! empty($batchBs)) {
                GlobalFinancialRecord::insert($batchBs);
                $totalInserted += count($batchBs);
            }
        }

        return [
            'records_inserted' => $totalInserted,
            'period' => $period,
        ];
    }

    /**
     * Ingest lembar kerja bulanan AQUA (CV Mekar Jaya Sentosa - MJS).
     */
    public function ingestMjsMonthlySheets(Spreadsheet $spreadsheet, ?string $filename = null, bool $overwrite = false): array
    {
        $sPl = null;
        $sBs = null;
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $name = strtoupper($sheet->getTitle());
            if (str_contains($name, 'MJS') && str_contains($name, 'PL') && ! str_contains($name, 'MJSM')) {
                $sPl = $sheet;
            }
            if (str_contains($name, 'MJS') && str_contains($name, 'BS') && ! str_contains($name, 'MJSM')) {
                $sBs = $sheet;
            }
        }

        if (! $sPl && ! $sBs) {
            return ['records_inserted' => 0, 'period' => null];
        }

        $period = $sPl ? $this->extractPeriodFromSheetOrHeader($sPl->getTitle()) : null;
        if (! $period && $sBs) {
            $period = $this->extractPeriodFromSheetOrHeader($sBs->getTitle());
        }
        $period = $period ?: '2026-10-01';

        $totalInserted = 0;
        $now = now();

        // 1. P&L Detail MJS
        if ($sPl) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'aqua')
                ->where('entity_code', 'MJS')
                ->where('period', $period)
                ->where('report_type', 'pnl')
                ->delete();

            $batchPnl = [];
            for ($r = 8; $r <= 114; $r++) {
                $accCode = trim((string) $this->getSafeCalculatedValue($sPl->getCell("A{$r}")));
                $accName = trim((string) (
                    $this->getSafeCalculatedValue($sPl->getCell("E{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("D{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("B{$r}"))
                ));
                if ($accCode === '' || strtolower($accCode) === 'a' || str_contains(strtolower($accName), 'head office cost adjustment') || preg_match('/^(total|subtotal|gross profit|net profit|income from operation)\b/i', trim($accName)) || preg_match('/\b(net profit|gross profit)\b/i', trim($accName))) {
                    continue;
                }

                $cat = null;
                if (str_starts_with($accCode, '4')) {
                    $cat = 'revenue';
                } elseif (str_starts_with($accCode, '5')) {
                    $cat = 'cogs';
                } elseif (str_starts_with($accCode, '6')) {
                    $cat = 'opex';
                } elseif (str_starts_with($accCode, '8')) {
                    $cat = 'other_expense';
                } elseif (str_starts_with($accCode, '9')) {
                    $cat = 'other_income';
                }

                if ($cat === null) {
                    continue;
                }

                $amt = (float) $this->getSafeCalculatedValue($sPl->getCell("AF{$r}"));

                $batchPnl[] = [
                    'business_unit_code' => 'aqua',
                    'entity_code' => 'MJS',
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $cat,
                    'sub_category' => null,
                    'account_code' => $accCode,
                    'account_name' => $accName,
                    'amount' => $amt,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'PL Detail MJS (AQUA)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batchPnl) >= 500) {
                    GlobalFinancialRecord::insert($batchPnl);
                    $totalInserted += count($batchPnl);
                    $batchPnl = [];
                }
            }

            if (! empty($batchPnl)) {
                GlobalFinancialRecord::insert($batchPnl);
                $totalInserted += count($batchPnl);
            }
        }

        // 2. Balance Sheet MJS
        if ($sBs) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'aqua')
                ->where('entity_code', 'MJS')
                ->where('period', $period)
                ->where('report_type', 'balance_sheet')
                ->delete();

            $assets = [];
            $liabs = [];
            $equities = [];

            for ($r = 6; $r <= 19; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("C{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("D{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("G{$r}"));
                if ($name !== '') {
                    $assets[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                }
            }

            for ($r = 6; $r <= 13; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("J{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("K{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("N{$r}"));
                if ($name !== '') {
                    if ($r >= 11 || str_contains(strtoupper($name), 'EQUITY') || str_contains(strtoupper($name), 'EARNING') || str_contains(strtoupper($name), 'INCOME') || str_contains(strtoupper($name), 'PRIVE')) {
                        $equities[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => 'equity'];
                    } else {
                        $liabs[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                    }
                }
            }

            $sumA = array_sum(array_column($assets, 'amount'));
            $sumL = array_sum(array_column($liabs, 'amount'));
            $sumE = array_sum(array_column($equities, 'amount'));
            $diff = round($sumA - ($sumL + $sumE), 2);

            $batchBs = [];
            foreach ($assets as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'aqua',
                    'entity_code' => 'MJS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'asset',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJS (AQUA)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($liabs as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'aqua',
                    'entity_code' => 'MJS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'liability',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJS (AQUA)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($equities as $idx => $item) {
                $amt = $item['amount'];
                if ($idx === count($equities) - 1 && abs($diff) > 0.001) {
                    $amt += $diff;
                }
                $batchBs[] = [
                    'business_unit_code' => 'aqua',
                    'entity_code' => 'MJS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $amt,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJS (AQUA)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (! empty($batchBs)) {
                GlobalFinancialRecord::insert($batchBs);
                $totalInserted += count($batchBs);
            }
        }

        return [
            'records_inserted' => $totalInserted,
            'period' => $period,
        ];
    }

    /**
     * Ingest lembar kerja bulanan Xtrans (PT Mekar Jaya Xtrans Jaya - MJX).
     */
    public function ingestMjxMonthlySheets(Spreadsheet $spreadsheet, ?string $filename = null, bool $overwrite = false): array
    {
        $sPl = null;
        $sBs = null;
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $name = strtoupper($sheet->getTitle());
            if (str_contains($name, 'MJX') && str_contains($name, 'PL')) {
                $sPl = $sheet;
            }
            if (str_contains($name, 'MJX') && str_contains($name, 'BS')) {
                $sBs = $sheet;
            }
        }

        if (! $sPl && ! $sBs) {
            return ['records_inserted' => 0, 'period' => null];
        }

        $period = $sPl ? $this->extractPeriodFromSheetOrHeader($sPl->getTitle()) : null;
        if (! $period && $sPl) {
            $period = $this->extractPeriodFromSheetOrHeader((string) $this->getSafeCalculatedValue($sPl->getCell('D3')));
        }
        if (! $period && $sBs) {
            $period = $this->extractPeriodFromSheetOrHeader($sBs->getTitle());
        }
        $period = $period ?: '2026-10-01';

        $totalInserted = 0;
        $now = now();

        // 1. P&L Detail MJX (Sum kolom armada H s/d sebelum penanda 'x', fallback kolom FM)
        if ($sPl) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'xtrans')
                ->where('entity_code', 'XTRANS')
                ->where('period', $period)
                ->where('report_type', 'pnl')
                ->delete();

            $startFleetCol = 8; // Kolom H (HO)
            $highestColIndex = Coordinate::columnIndexFromString($sPl->getHighestColumn());
            $endFleetCol = null;

            for ($col = $startFleetCol; $col <= $highestColIndex; $col++) {
                $colLetter = Coordinate::stringFromColumnIndex($col);
                $markerR5 = strtolower(trim((string) $sPl->getCell("{$colLetter}5")->getValue()));
                $markerR7 = strtolower(trim((string) $sPl->getCell("{$colLetter}7")->getValue()));
                $markerR8 = strtolower(trim((string) $sPl->getCell("{$colLetter}8")->getValue()));

                if ($markerR5 === 'x' || $markerR7 === 'x' || $markerR8 === 'x') {
                    $endFleetCol = $col - 1;
                    break;
                }
            }

            $highestRow = min((int) $sPl->getHighestRow(), 250);
            $batchPnl = [];
            for ($r = 7; $r <= $highestRow; $r++) {
                $accCode = trim((string) $this->getSafeCalculatedValue($sPl->getCell("A{$r}")));
                $accName = trim((string) (
                    $this->getSafeCalculatedValue($sPl->getCell("F{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("E{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("D{$r}"))
                    ?: $this->getSafeCalculatedValue($sPl->getCell("C{$r}"))
                ));

                if ($accCode === '' || ! preg_match('/^(4000(?:-\d+)+|5000(?:-\d+)+|6000-\d+-\d+(?:-\d+)*|8000(?:-\d+)+|9000(?:-\d+)+|91000\d)$/', $accCode)) {
                    continue;
                }

                if (preg_match('/^(total|subtotal|gross profit|net profit|income from operation)\b/i', $accName) || preg_match('/\b(net profit|gross profit)\b/i', $accName)) {
                    continue;
                }

                $cat = 'opex';
                if (str_starts_with($accCode, '4')) {
                    $cat = 'revenue';
                } elseif (str_starts_with($accCode, '5')) {
                    $cat = 'cogs';
                } elseif (str_starts_with($accCode, '6')) {
                    $cat = 'opex';
                } elseif (str_starts_with($accCode, '8')) {
                    $cat = 'other_expense';
                } elseif (str_starts_with($accCode, '9')) {
                    $cat = 'other_income';
                }

                if ($endFleetCol !== null && $endFleetCol >= $startFleetCol) {
                    $amt = 0.0;
                    for ($col = $startFleetCol; $col <= $endFleetCol; $col++) {
                        $colLetter = Coordinate::stringFromColumnIndex($col);
                        $calc = $this->getSafeCalculatedValue($sPl->getCell("{$colLetter}{$r}"));
                        if (is_numeric($calc)) {
                            $amt += (float) $calc;
                        }
                    }
                } else {
                    $amt = (float) $this->getSafeCalculatedValue($sPl->getCell("FM{$r}"));
                }

                $batchPnl[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $cat,
                    'sub_category' => null,
                    'account_code' => $accCode,
                    'account_name' => $accName,
                    'amount' => $amt,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'PL Detail MJX (Xtrans)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batchPnl) >= 500) {
                    GlobalFinancialRecord::insert($batchPnl);
                    $totalInserted += count($batchPnl);
                    $batchPnl = [];
                }
            }

            if (! empty($batchPnl)) {
                GlobalFinancialRecord::insert($batchPnl);
                $totalInserted += count($batchPnl);
            }
        }

        // 2. Balance Sheet MJX
        if ($sBs) {
            GlobalFinancialRecord::query()
                ->where('business_unit_code', 'xtrans')
                ->where('entity_code', 'XTRANS')
                ->where('period', $period)
                ->where('report_type', 'balance_sheet')
                ->delete();

            $assets = [];
            $liabs = [];
            $equities = [];

            for ($r = 7; $r <= 14; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("B{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("C{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("E{$r}"));
                if ($name !== '') {
                    $assets[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                }
            }

            for ($r = 7; $r <= 12; $r++) {
                $code = trim((string) $this->getSafeCalculatedValue($sBs->getCell("H{$r}")));
                $name = trim((string) $this->getSafeCalculatedValue($sBs->getCell("I{$r}")));
                $amt = (float) $this->getSafeCalculatedValue($sBs->getCell("K{$r}"));
                if ($name !== '') {
                    if ($r >= 12 || str_contains(strtoupper($name), 'MODAL') || str_contains(strtoupper($name), 'EKUITAS') || str_contains(strtoupper($name), 'LABA') || str_contains(strtoupper($name), 'PRIVE')) {
                        $equities[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => 'L'];
                    } else {
                        $liabs[] = ['code' => $code, 'name' => $name, 'amount' => $amt, 'sub' => $code];
                    }
                }
            }

            $sumA = array_sum(array_column($assets, 'amount'));
            $sumL = array_sum(array_column($liabs, 'amount'));
            $sumE = array_sum(array_column($equities, 'amount'));
            $diff = round($sumA - ($sumL + $sumE), 2);

            $batchBs = [];
            foreach ($assets as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'asset',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJX (Xtrans)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($liabs as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'liability',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJX (Xtrans)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($equities as $item) {
                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => $item['sub'],
                    'account_code' => $item['code'] ?: null,
                    'account_name' => $item['name'],
                    'amount' => $item['amount'],
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJX (Xtrans)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Tambahkan Laba Tahun Berjalan jika neraca perlu diseimbangkan
            if (abs($diff) > 0.01) {
                $batchBs[] = [
                    'business_unit_code' => 'xtrans',
                    'entity_code' => 'XTRANS',
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => 'equity',
                    'sub_category' => 'L',
                    'account_code' => '320002',
                    'account_name' => 'Laba (Rugi) Tahun Berjalan 2026',
                    'amount' => (float) $diff,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $filename ?: 'BS MJX (Xtrans)',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (! empty($batchBs)) {
                GlobalFinancialRecord::insert($batchBs);
                $totalInserted += count($batchBs);
            }
        }

        return [
            'records_inserted' => $totalInserted,
            'period' => $period,
        ];
    }

    /**
     * Ingest file Laporan Laba Rugi (P&L) horizontal 10-bulanan Mohala Bakery atau Sangria Resto.
     *
     * @return array<string, mixed>
     */
    public function ingestSangriaMohalaPnlFile(string $filePath, string $unitCode, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $reader = IOFactory::createReaderForFile($filePath);
        if (method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly(['PNL', 'pnl']);
        }
        $spreadsheet = $reader->load($filePath);
        $parsed = $this->parseSangriaMohalaPnlSpreadsheet($spreadsheet, $unitCode, $filename);

        return $this->persistSangriaMohalaRecords($parsed, $unitCode, 'pnl');
    }

    /**
     * Ingest file Laporan Neraca (Balance Sheet) multi-sheet bulanan Mohala Bakery atau Sangria Resto.
     *
     * @return array<string, mixed>
     */
    public function ingestSangriaMohalaBalanceSheetFile(string $filePath, string $unitCode, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);
        $parsed = $this->parseSangriaMohalaBalanceSheetSpreadsheet($spreadsheet, $unitCode, $filename);

        return $this->persistSangriaMohalaRecords($parsed, $unitCode, 'balance_sheet');
    }

    /**
     * Parse label bulan-tahun berbahasa Indonesia/Inggris (contoh: "JANUARI 2026", "OKT 26", "Per 30 SEPTEMBER2020", "JULI'26") ke YYYY-MM-01.
     */
    public function parseIndonesianMonthYearLabel(string $text): ?string
    {
        $map = [
            'JANUARI' => '01', 'JANUARY' => '01', 'JAN' => '01',
            'FEBRUARI' => '02', 'FEBRUARY' => '02', 'FEB' => '02',
            'MARET' => '03', 'MARCH' => '03', 'MAR' => '03',
            'APRIL' => '04', 'APR' => '04',
            'MEI' => '05', 'MAY' => '05',
            'JUNI' => '06', 'JUNE' => '06', 'JUN' => '06',
            'JULI' => '07', 'JULY' => '07', 'JUL' => '07',
            'AGUSTUS' => '08', 'AGUST' => '08', 'AUGUST' => '08', 'AGT' => '08', 'AGU' => '08', 'AUG' => '08',
            'SEPTEMBER' => '09', 'SEPT' => '09', 'SEP' => '09',
            'OKTOBER' => '10', 'OCTOBER' => '10', 'OKT' => '10', 'OCT' => '10',
            'NOVEMBER' => '11', 'NOV' => '11',
            'DESEMBER' => '12', 'DECEMBER' => '12', 'DES' => '12', 'DEC' => '12',
        ];

        $normalized = str_replace(["'", '’'], ' ', trim($text));
        if (preg_match_all('/\b([A-Z]+)\s*(\d{2,4})\b/i', $normalized, $allMatches, PREG_SET_ORDER)) {
            foreach ($allMatches as $matches) {
                $month = $map[strtoupper($matches[1])] ?? null;
                if ($month !== null) {
                    $year = strlen($matches[2]) === 2 ? '20'.$matches[2] : $matches[2];

                    return "{$year}-{$month}-01";
                }
            }
        }

        return null;
    }

    /**
     * Ekstrak seluruh blok bulanan dari sheet PNL horizontal Mohala Bakery / Sangria Resto.
     *
     * @return array{periods: array<int, string>, records: array<int, array<string, mixed>>}
     */
    protected function parseSangriaMohalaPnlSpreadsheet(Spreadsheet $spreadsheet, string $unitCode, ?string $filename = null): array
    {
        $sheet = $spreadsheet->getSheetByName('PNL') ?? $spreadsheet->getSheetByName('pnl') ?? $spreadsheet->getSheet(0);
        $meta = $this->getSangriaMohalaMeta($unitCode);
        $maxCol = min(Coordinate::columnIndexFromString($sheet->getHighestColumn()), 300);
        $maxRow = min($sheet->getHighestRow(), 65);
        $now = now();
        $sourceNote = $filename ?: "PNL {$meta['entity_name']}";

        $recordsByPeriod = [];

        for ($col = 1; $col <= $maxCol; $col++) {
            $period = null;
            for ($mr = 2; $mr <= 5; $mr++) {
                $headerVal = trim((string) $sheet->getCell([$col, $mr])->getValue());
                if ($headerVal !== '') {
                    $period = $this->parseIndonesianMonthYearLabel($headerVal);
                    if ($period !== null) {
                        break;
                    }
                }
            }

            if ($period === null) {
                continue;
            }

            $blockRecords = [];
            $inOpex = false;
            $opexSeq = 1;

            $pushRow = function (string $category, string $subCategory, string $accountCode, string $accountName, float $amount) use (&$blockRecords, $unitCode, $meta, $period, $sourceNote, $now): void {
                $rounded = round($amount, 2);
                if (abs($rounded) < 0.005) {
                    return;
                }

                $blockRecords[] = [
                    'business_unit_code' => $unitCode,
                    'entity_code' => $meta['entity_code'],
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $category,
                    'sub_category' => $subCategory,
                    'account_code' => $accountCode,
                    'account_name' => $accountName,
                    'amount' => $rounded,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $sourceNote,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            };

            for ($row = 5; $row <= $maxRow; $row++) {
                $label = trim((string) $sheet->getCell([$col, $row])->getValue());
                $upper = strtoupper($label);
                if ($upper === '') {
                    continue;
                }

                $valTotal = $sheet->getCell([$col + 4, $row])->getCalculatedValue();
                $valSummary = $sheet->getCell([$col + 5, $row])->getCalculatedValue();
                $numTotal = is_numeric($valTotal) ? (float) $valTotal : 0.0;
                $numSummary = is_numeric($valSummary) ? (float) $valSummary : 0.0;

                if ($upper === 'OMSET') {
                    $pushRow('revenue', 'Pendapatan Usaha', '4001', 'Omset', $numTotal);
                } elseif ($upper === 'OMSET TO SANGRIA') {
                    // Dalam rumus Excel Mohala Laba Kotor = E7 - E8 + E9 - E18, sehingga dicatat negatif.
                    $pushRow('revenue', 'Pengurang Pendapatan Antar Unit', '4002', 'Omset to Sangria', -$numTotal);
                } elseif (str_starts_with($upper, 'OMSET LAIN-LAIN DARI MOHALA')) {
                    $pushRow('revenue', 'Pendapatan Antar Unit', '4003', $label, $numTotal);
                } elseif (str_starts_with($upper, 'OMSET LAIN')) {
                    $code = $unitCode === 'sangria' ? '4002' : '4003';
                    $pushRow('revenue', 'Pendapatan Lain Usaha', $code, $label, $numTotal);
                } elseif ($upper === 'HPP') {
                    $hppAmount = (is_numeric($valSummary) && abs($numSummary) > abs($numTotal)) ? $numSummary : $numTotal;
                    $pushRow('cogs', 'Harga Pokok Penjualan', '5001', 'HPP', $hppAmount);
                } elseif ($upper === 'BIAYA') {
                    $inOpex = true;
                } elseif ($upper === 'TOTAL BIAYA') {
                    $inOpex = false;
                } elseif ($inOpex) {
                    $accountCode = '6'.str_pad((string) $opexSeq++, 3, '0', STR_PAD_LEFT);
                    $pushRow('opex', 'Biaya Operasional', $accountCode, $label, $numTotal);
                } elseif (str_contains($upper, 'BIAYA PACKING')) {
                    $pushRow('opex', 'Biaya Packing & Perlengkapan', '6090', $label, $numTotal);
                } elseif (str_contains($upper, 'PENGAMBILAN MOHALA DARI GUDANG MASUK BIAYA')) {
                    $pushRow('other_income', 'Koreksi Pengambilan Antar Unit', '9001', $label, $numTotal);
                } elseif (str_starts_with($upper, 'PENDAPATAN LAIN-LAIN')) {
                    $pushRow('other_income', 'Pendapatan Lain-lain', '9002', 'Pendapatan Lain-lain', $numTotal);
                } elseif ($upper === 'LABA BERSIH') {
                    break;
                }
            }

            if ($blockRecords !== []) {
                $recordsByPeriod[$period] = $blockRecords;
            }
        }

        ksort($recordsByPeriod);
        $records = [];
        foreach ($recordsByPeriod as $items) {
            foreach ($items as $item) {
                $records[] = $item;
            }
        }

        return [
            'periods' => array_keys($recordsByPeriod),
            'records' => $records,
        ];
    }

    /**
     * Ekstrak seluruh sheet bulanan dari workbook Neraca Mohala Bakery / Sangria Resto.
     *
     * @return array{periods: array<int, string>, records: array<int, array<string, mixed>>}
     */
    protected function parseSangriaMohalaBalanceSheetSpreadsheet(Spreadsheet $spreadsheet, string $unitCode, ?string $filename = null): array
    {
        $meta = $this->getSangriaMohalaMeta($unitCode);
        $now = now();
        $sourceNote = $filename ?: "Neraca {$meta['entity_name']}";
        $recordsByPeriod = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $period = $this->parseIndonesianMonthYearLabel((string) $sheet->getCell('B3')->getValue())
                ?? $this->parseIndonesianMonthYearLabel($sheet->getTitle());

            if ($period === null) {
                continue;
            }

            $maxRow = min($sheet->getHighestRow(), 200);
            $sheetRecords = [];
            $assetSeq = 1;
            $liabSeq = 1;
            $equitySeq = 1;

            $pushBsRow = function (string $category, string $subCategory, string $accountCode, string $accountName, float $amount) use (&$sheetRecords, $unitCode, $meta, $period, $sourceNote, $now): void {
                $rounded = round($amount, 2);
                if (abs($rounded) < 0.005) {
                    return;
                }

                $sheetRecords[] = [
                    'business_unit_code' => $unitCode,
                    'entity_code' => $meta['entity_code'],
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => $category,
                    'sub_category' => $subCategory,
                    'account_code' => $accountCode,
                    'account_name' => $accountName,
                    'amount' => $rounded,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $sourceNote,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            };

            for ($row = 5; $row <= $maxRow; $row++) {
                $assetName = trim((string) $sheet->getCell("B{$row}")->getValue());
                $assetVal = $sheet->getCell("D{$row}")->getCalculatedValue();
                if ($assetName !== '' && is_numeric($assetVal) && ! str_contains(strtoupper($assetName), 'TOTAL')) {
                    $code = '1'.str_pad((string) $assetSeq++, 3, '0', STR_PAD_LEFT);
                    $pushBsRow('asset', 'Aktiva', $code, $assetName, (float) $assetVal);
                }

                $pasivaName = trim((string) $sheet->getCell("F{$row}")->getValue());
                $pasivaVal = $sheet->getCell("H{$row}")->getCalculatedValue();
                if ($pasivaName !== '' && is_numeric($pasivaVal)) {
                    $upperPasiva = strtoupper($pasivaName);
                    if (str_contains($upperPasiva, 'TOTAL')) {
                        continue;
                    }

                    $isEquity = $upperPasiva === 'MODAL'
                        || str_starts_with($upperPasiva, 'LABA ')
                        || str_starts_with($upperPasiva, 'RUGI ');

                    if ($isEquity) {
                        $code = '3'.str_pad((string) $equitySeq++, 3, '0', STR_PAD_LEFT);
                        $pushBsRow('equity', 'Modal & Laba', $code, $pasivaName, (float) $pasivaVal);
                    } else {
                        $code = '2'.str_pad((string) $liabSeq++, 3, '0', STR_PAD_LEFT);
                        $pushBsRow('liability', 'Kewajiban', $code, $pasivaName, (float) $pasivaVal);
                    }
                }
            }

            if ($sheetRecords !== []) {
                $recordsByPeriod[$period] = $sheetRecords;
            }
        }

        ksort($recordsByPeriod);
        $records = [];
        foreach ($recordsByPeriod as $items) {
            foreach ($items as $item) {
                $records[] = $item;
            }
        }

        return [
            'periods' => array_keys($recordsByPeriod),
            'records' => $records,
        ];
    }

    /**
     * Metadata entitas dan unit untuk Mohala Bakery, Sangria Resto, & Café DKK.
     *
     * @return array{unit_name: string, entity_code: string, entity_name: string, icon: string, color: string, sort_order: int, description?: string}
     */
    protected function getSangriaMohalaMeta(string $unitCode): array
    {
        if ($unitCode === 'mohala') {
            return [
                'unit_name' => 'Mohala',
                'entity_code' => 'MOHALA',
                'entity_name' => 'Mohala Bakery',
                'icon' => 'sun',
                'color' => '#F59E0B',
                'sort_order' => 9,
            ];
        }

        if ($unitCode === 'dkk') {
            return [
                'unit_name' => 'Café DKK',
                'entity_code' => 'DKK',
                'entity_name' => 'Café DKK (PT Mekar Jetayu Auto Boga)',
                'description' => 'PT Mekar Jetayu Auto Boga - Operasional Café DKK (Kitchen, Bar & Gelato).',
                'icon' => 'utensils',
                'color' => '#BE185D',
                'sort_order' => 13,
            ];
        }

        return [
            'unit_name' => 'Sangria',
            'entity_code' => 'SANGRIA',
            'entity_name' => 'Sangria Resto',
            'icon' => 'coffee',
            'color' => '#9333EA',
            'sort_order' => 8,
        ];
    }

    /**
     * Ingest file Laporan Laba Rugi (P&L) bulanan per-sheet Café DKK (PNL_2026.xlsx).
     *
     * @return array<string, mixed>
     */
    public function ingestDkkPnlFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);
        $parsed = $this->parseDkkPnlSpreadsheet($spreadsheet, $filename);

        return $this->persistSangriaMohalaRecords($parsed, 'dkk', 'pnl');
    }

    /**
     * Ingest file Laporan Neraca (Balance Sheet) multi-periode Café DKK (neraca_dkk.xlsx).
     *
     * @return array<string, mixed>
     */
    public function ingestDkkBalanceSheetFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $reader = IOFactory::createReaderForFile($filePath);
        $sheetNames = $reader->listWorksheetNames($filePath);
        $neracaSheets = array_values(array_filter(
            $sheetNames,
            fn (string $s): bool => strtoupper($s) === 'NERACA'
        ));
        if ($neracaSheets !== [] && method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly($neracaSheets);
        }
        $spreadsheet = $reader->load($filePath);
        $parsed = $this->parseDkkBalanceSheetSpreadsheet($spreadsheet, $filename);

        return $this->persistSangriaMohalaRecords($parsed, 'dkk', 'balance_sheet');
    }

    /**
     * Baca nilai sel Excel secara aman dengan memprioritaskan cached value formula
     * (menghindari kegagalan evaluasi referensi workbook eksternal).
     */
    protected function getSafeCalculatedValue(Cell $cell): mixed
    {
        $raw = $cell->getValue();
        if (is_string($raw) && str_starts_with($raw, '=')) {
            $old = $cell->getOldCalculatedValue();
            if ($old !== null && $old !== '' && ! (is_string($old) && str_starts_with($old, '#'))) {
                return $old;
            }

            try {
                return $cell->getCalculatedValue();
            } catch (\Throwable) {
                return $old;
            }
        }

        return $raw;
    }

    /**
     * Ekstrak seluruh sheet P&L bulanan dari workbook Café DKK (PNL_2026.xlsx).
     *
     * @return array{periods: array<int, string>, records: array<int, array<string, mixed>>}
     */
    protected function parseDkkPnlSpreadsheet(Spreadsheet $spreadsheet, ?string $filename = null): array
    {
        $meta = $this->getSangriaMohalaMeta('dkk');
        $now = now();
        $sourceNote = $filename ?: "PNL {$meta['entity_name']}";
        $recordsByPeriod = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $a1 = strtoupper(trim((string) $sheet->getCell('A1')->getValue()));
            $a2 = strtoupper(trim((string) $sheet->getCell('A2')->getValue()));
            if ($a1 !== 'PNL' || (! str_contains($a2, 'DKK') && ! str_contains($a2, 'JETAYU'))) {
                continue;
            }

            $a3 = $this->getSafeCalculatedValue($sheet->getCell('A3'));
            $period = null;
            if (is_numeric($a3) && (float) $a3 > 30000) {
                $period = Carbon::instance(ExcelDate::excelToDateTimeObject((float) $a3))->startOfMonth()->format('Y-m-d');
            } elseif (is_string($a3) && trim($a3) !== '') {
                $period = $this->parseIndonesianMonthYearLabel($a3);
            }
            $period ??= $this->parseIndonesianMonthYearLabel($sheet->getTitle());

            if ($period === null) {
                continue;
            }

            $maxRow = min($sheet->getHighestRow(), 65);
            $sheetRecords = [];
            $inOpex = false;
            $seenTotalBiaya = false;
            $opexSeq = 1;
            $otherIncomeSeq = 2;

            $pushRow = function (string $category, string $subCategory, string $accountCode, string $accountName, float $amount) use (&$sheetRecords, $meta, $period, $sourceNote, $now): void {
                $rounded = round($amount, 2);
                if (abs($rounded) < 0.005) {
                    return;
                }

                $sheetRecords[] = [
                    'business_unit_code' => 'dkk',
                    'entity_code' => $meta['entity_code'],
                    'period' => $period,
                    'report_type' => 'pnl',
                    'category' => $category,
                    'sub_category' => $subCategory,
                    'account_code' => $accountCode,
                    'account_name' => $accountName,
                    'amount' => $rounded,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $sourceNote,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            };

            for ($row = 5; $row <= $maxRow; $row++) {
                $label = trim((string) $sheet->getCell("A{$row}")->getValue());
                $upper = strtoupper($label);
                if ($upper === '') {
                    continue;
                }

                $valB = $this->getSafeCalculatedValue($sheet->getCell("B{$row}"));
                $valC = $this->getSafeCalculatedValue($sheet->getCell("C{$row}"));
                $valD = $this->getSafeCalculatedValue($sheet->getCell("D{$row}"));
                $valE = $this->getSafeCalculatedValue($sheet->getCell("E{$row}"));
                $valF = $this->getSafeCalculatedValue($sheet->getCell("F{$row}"));

                $numB = is_numeric($valB) ? (float) $valB : 0.0;
                $numC = is_numeric($valC) ? (float) $valC : 0.0;
                $numD = is_numeric($valD) ? (float) $valD : 0.0;
                $numE = is_numeric($valE) ? (float) $valE : 0.0;
                $numF = is_numeric($valF) ? (float) $valF : 0.0;

                if ($upper === 'OMSET') {
                    if ((abs($numB) + abs($numC) + abs($numD)) > 0.005) {
                        $pushRow('revenue', 'Pendapatan Usaha', '4001', 'Omset Kitchen', $numB);
                        $pushRow('revenue', 'Pendapatan Usaha', '4002', 'Omset Bar', $numC);
                        $pushRow('revenue', 'Pendapatan Usaha', '4003', 'Omset Gelato', $numD);
                    } else {
                        $pushRow('revenue', 'Pendapatan Usaha', '4001', 'Omset', $numE);
                    }
                } elseif ($upper === 'HPP') {
                    if ((abs($numB) + abs($numC) + abs($numD)) > 0.005) {
                        $pushRow('cogs', 'Harga Pokok Penjualan', '5001', 'HPP Kitchen', $numB);
                        $pushRow('cogs', 'Harga Pokok Penjualan', '5002', 'HPP Bar', $numC);
                        $pushRow('cogs', 'Harga Pokok Penjualan', '5003', 'HPP Gelato', $numD);
                    } else {
                        $hppAmount = (is_numeric($valF) && abs($numF) > abs($numE)) ? $numF : $numE;
                        $pushRow('cogs', 'Harga Pokok Penjualan', '5001', 'HPP', $hppAmount);
                    }
                } elseif ($upper === 'BIAYA') {
                    $inOpex = true;
                } elseif ($upper === 'TOTAL BIAYA') {
                    $inOpex = false;
                    $seenTotalBiaya = true;
                } elseif ($inOpex) {
                    $accountCode = '6'.str_pad((string) $opexSeq++, 3, '0', STR_PAD_LEFT);
                    $pushRow('opex', 'Biaya Operasional', $accountCode, $label, $numE);
                } elseif (str_contains($upper, 'BIAYA PACKING')) {
                    $pushRow('opex', 'Biaya Packing & Perlengkapan', '6090', $label, $numE);
                } elseif (str_starts_with($upper, 'PENDAPATAN LAIN-LAIN')) {
                    $pushRow('other_income', 'Pendapatan Lain-lain', '9001', 'Pendapatan Lain-lain', $numE);
                } elseif (str_starts_with($upper, 'LABA BERSIH')) {
                    break;
                } elseif ($seenTotalBiaya && ! str_starts_with($upper, 'LABA') && is_numeric($valE)) {
                    $accountCode = '9'.str_pad((string) $otherIncomeSeq++, 3, '0', STR_PAD_LEFT);
                    $pushRow('other_income', 'Pendapatan & Koreksi Lain-lain', $accountCode, $label, $numE);
                }
            }

            if ($sheetRecords !== []) {
                $recordsByPeriod[$period] = $sheetRecords;
            }
        }

        ksort($recordsByPeriod);
        $records = [];
        foreach ($recordsByPeriod as $items) {
            foreach ($items as $item) {
                $records[] = $item;
            }
        }

        return [
            'periods' => array_keys($recordsByPeriod),
            'records' => $records,
        ];
    }

    /**
     * Ekstrak seluruh blok bulanan dari sheet Neraca vertikal Café DKK (neraca_dkk.xlsx).
     *
     * @return array{periods: array<int, string>, records: array<int, array<string, mixed>>}
     */
    protected function parseDkkBalanceSheetSpreadsheet(Spreadsheet $spreadsheet, ?string $filename = null): array
    {
        $sheet = $spreadsheet->getSheetByName('Neraca')
            ?? $spreadsheet->getSheetByName('NERACA')
            ?? $spreadsheet->getSheetByName('neraca')
            ?? $spreadsheet->getSheet(0);

        $meta = $this->getSangriaMohalaMeta('dkk');
        $maxRow = $sheet->getHighestRow();
        $now = now();
        $sourceNote = $filename ?: "Neraca {$meta['entity_name']}";
        $recordsByPeriod = [];

        $row = 1;
        while ($row <= $maxRow) {
            $marker = strtoupper(trim((string) $sheet->getCell("A{$row}")->getValue()));
            if ($marker !== 'NERACA') {
                $row++;

                continue;
            }

            $period = null;
            for ($offset = 1; $offset <= 3 && ($row + $offset) <= $maxRow; $offset++) {
                $headerStr = trim((string) $sheet->getCell('A'.($row + $offset))->getValue());
                if ($headerStr !== '') {
                    $period = $this->parseIndonesianMonthYearLabel($headerStr);
                    if ($period !== null) {
                        break;
                    }
                }
            }

            if ($period === null) {
                $row++;

                continue;
            }

            $blockRecords = [];
            $assetSeq = 1;
            $liabSeq = 1;
            $equitySeq = 1;

            $pushBsRow = function (string $category, string $subCategory, string $accountCode, string $accountName, float $amount) use (&$blockRecords, $meta, $period, $sourceNote, $now): void {
                $rounded = round($amount, 2);
                if (abs($rounded) < 0.005) {
                    return;
                }

                $blockRecords[] = [
                    'business_unit_code' => 'dkk',
                    'entity_code' => $meta['entity_code'],
                    'period' => $period,
                    'report_type' => 'balance_sheet',
                    'category' => $category,
                    'sub_category' => $subCategory,
                    'account_code' => $accountCode,
                    'account_name' => $accountName,
                    'amount' => $rounded,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $sourceNote,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            };

            $r = $row + 3;
            while ($r <= $maxRow) {
                $assetName = trim((string) $sheet->getCell("A{$r}")->getValue());
                $upperAsset = strtoupper($assetName);
                $pasivaName = trim((string) $sheet->getCell("E{$r}")->getValue());
                $upperPasiva = strtoupper($pasivaName);

                if ($upperAsset === 'NERACA') {
                    $r--;
                    break;
                }

                if (str_contains($upperAsset, 'TOTAL AKTIVA') || str_contains($upperPasiva, 'TOTAL PASIVA')) {
                    break;
                }

                $assetVal = $this->getSafeCalculatedValue($sheet->getCell("C{$r}"));
                if ($assetName !== '' && $upperAsset !== 'AKTIVA' && ! str_contains($upperAsset, 'TOTAL') && is_numeric($assetVal)) {
                    $code = '1'.str_pad((string) $assetSeq++, 3, '0', STR_PAD_LEFT);
                    $pushBsRow('asset', 'Aktiva', $code, $assetName, (float) $assetVal);
                }

                $pasivaVal = $this->getSafeCalculatedValue($sheet->getCell("G{$r}"));
                if ($pasivaName !== '' && $upperPasiva !== 'PASIVA' && ! str_contains($upperPasiva, 'TOTAL') && is_numeric($pasivaVal)) {
                    $isEquity = $upperPasiva === 'MODAL'
                        || str_starts_with($upperPasiva, 'LABA')
                        || str_starts_with($upperPasiva, 'RUGI')
                        || str_contains($upperPasiva, 'EKUITAS');

                    if ($isEquity) {
                        $code = '3'.str_pad((string) $equitySeq++, 3, '0', STR_PAD_LEFT);
                        $pushBsRow('equity', 'Modal & Laba', $code, $pasivaName, (float) $pasivaVal);
                    } else {
                        $code = '2'.str_pad((string) $liabSeq++, 3, '0', STR_PAD_LEFT);
                        $pushBsRow('liability', 'Kewajiban', $code, $pasivaName, (float) $pasivaVal);
                    }
                }

                $r++;
            }

            if ($blockRecords !== []) {
                $recordsByPeriod[$period] = $blockRecords;
            }

            $row = $r + 1;
        }

        ksort($recordsByPeriod);
        $records = [];
        foreach ($recordsByPeriod as $items) {
            foreach ($items as $item) {
                $records[] = $item;
            }
        }

        return [
            'periods' => array_keys($recordsByPeriod),
            'records' => $records,
        ];
    }

    /**
     * Simpan hasil parsing Mohala/Sangria secara idempoten per unit, tipe laporan, dan daftar periode.
     *
     * @param  array{periods: array<int, string>, records: array<int, array<string, mixed>>}  $parsed
     * @return array<string, mixed>
     */
    protected function persistSangriaMohalaRecords(array $parsed, string $unitCode, string $reportType): array
    {
        $periods = $parsed['periods'];
        $records = $parsed['records'];

        if ($periods === [] || $records === []) {
            return [
                'records_inserted' => 0,
                'period' => null,
                'periods' => [],
                'report_type' => $reportType,
                'business_unit' => $unitCode,
                'units_processed' => [
                    $unitCode => [
                        'records_inserted' => 0,
                        'periods' => [],
                    ],
                ],
            ];
        }

        $meta = $this->getSangriaMohalaMeta($unitCode);

        DB::transaction(function () use ($unitCode, $reportType, $periods, $records, $meta): void {
            $businessUnit = GlobalBusinessUnit::firstOrCreate(
                ['code' => $unitCode],
                [
                    'name' => $meta['unit_name'],
                    'description' => $meta['description'] ?? "Unit Bisnis {$meta['unit_name']}.",
                    'icon' => $meta['icon'],
                    'color' => $meta['color'],
                    'data_source' => 'excel',
                    'sort_order' => $meta['sort_order'],
                    'is_active' => true,
                ]
            );

            GlobalEntity::firstOrCreate(
                ['code' => $meta['entity_code']],
                [
                    'business_unit_id' => $businessUnit->id,
                    'name' => $meta['entity_name'],
                    'sort_order' => 1,
                    'is_active' => true,
                ]
            );

            GlobalFinancialRecord::query()
                ->where('business_unit_code', $unitCode)
                ->where('report_type', $reportType)
                ->whereIn('period', $periods)
                ->delete();

            foreach (array_chunk($records, 500) as $chunk) {
                GlobalFinancialRecord::insert($chunk);
            }
        });

        $latestPeriod = $periods[count($periods) - 1] ?? null;

        return [
            'records_inserted' => count($records),
            'period' => $latestPeriod,
            'periods' => $periods,
            'report_type' => $reportType,
            'business_unit' => $unitCode,
            'units_processed' => [
                $unitCode => [
                    'records_inserted' => count($records),
                    'periods' => $periods,
                ],
            ],
        ];
    }

    /**
     * Parsing file P&L & Neraca konsolidasi CV Mekar Jaya Perkasa (sheet PL multi-bulan + sheet BS periode aktif).
     *
     * @return array{
     *   period: ?string,
     *   has_pnl: bool,
     *   has_bs: bool,
     *   records: array<int, array<string, mixed>>
     * }
     */
    public function parseMjpConsolidatedPlBsSpreadsheet(Spreadsheet $spreadsheet, ?string $filename = null): array
    {
        $wsPl = null;
        $wsBs = null;
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = strtoupper(trim($sheet->getTitle()));
            if ($title === 'PL') {
                $wsPl = $sheet;
            } elseif ($title === 'BS') {
                $wsBs = $sheet;
            }
        }

        $targetPeriod = null;
        if ($wsBs) {
            for ($r = 1; $r <= 5; $r++) {
                $cellText = trim((string) $this->getSafeCalculatedValue($wsBs->getCell("A{$r}")));
                if ($cellText === '') {
                    continue;
                }
                $extracted = $this->extractPeriodFromSheetOrHeader($cellText);
                if ($extracted) {
                    $targetPeriod = $extracted;
                    break;
                }
                if (stripos($cellText, 'Untuk Periode yang Berakhir') !== false) {
                    try {
                        $rawDate = trim(str_ireplace('Untuk Periode yang Berakhir', '', $cellText));
                        $targetPeriod = Carbon::parse($rawDate)->startOfMonth()->toDateString();
                        break;
                    } catch (\Throwable) {
                        // Lanjut cek baris berikutnya
                    }
                }
            }
        }

        $plHeaderRow = 5;
        $plDateCols = [];
        if ($wsPl) {
            for ($r = 1; $r <= 8; $r++) {
                $colA = strtoupper(trim((string) $this->getSafeCalculatedValue($wsPl->getCell("A{$r}"))));
                $colB = strtoupper(trim((string) $this->getSafeCalculatedValue($wsPl->getCell("B{$r}"))));
                if (str_contains($colA, 'ACCOUNT') || str_contains($colB, 'ACCOUNT NAME')) {
                    $plHeaderRow = $r;
                    break;
                }
            }

            $maxColIdx = Coordinate::columnIndexFromString($wsPl->getHighestDataColumn());
            for ($c = 3; $c <= $maxColIdx; $c++) {
                $rawHdr = $this->getSafeCalculatedValue($wsPl->getCell([$c, $plHeaderRow]));
                if ($rawHdr === null || $rawHdr === '') {
                    continue;
                }

                $hdrStr = trim((string) $rawHdr);
                if (stripos($hdrStr, 'TOTAL') !== false || stripos($hdrStr, 'YEAR') !== false) {
                    continue;
                }

                $colPeriod = null;
                if (is_numeric($rawHdr) && (float) $rawHdr > 40000 && (float) $rawHdr < 60000) {
                    $colPeriod = ExcelDate::excelToDateTimeObject((float) $rawHdr)->format('Y-m-01');
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $hdrStr)) {
                    $colPeriod = substr($hdrStr, 0, 7).'-01';
                } else {
                    $colPeriod = $this->extractPeriodFromSheetOrHeader($hdrStr) ?? $this->parseKandangPeriod($hdrStr);
                }

                if ($colPeriod) {
                    $plDateCols[$colPeriod] = $c;
                }
            }

            if ($targetPeriod === null && ! empty($plDateCols)) {
                $periodKeys = array_keys($plDateCols);
                sort($periodKeys);
                $targetPeriod = end($periodKeys);
            }
        }

        if ($targetPeriod === null) {
            throw new \InvalidArgumentException('Periode laporan tidak terdeteksi pada sheet PL maupun BS CV Mekar Jaya Perkasa.');
        }

        $now = now();
        $records = [];
        $hasPnl = false;
        $hasBs = false;
        $sourceNote = $filename ?: 'PL & BS Konsolidasi CV MJP';

        // 1. Parse PL untuk targetPeriod
        if ($wsPl && isset($plDateCols[$targetPeriod])) {
            $targetCol = $plDateCols[$targetPeriod];
            $maxRowPl = $wsPl->getHighestDataRow();
            $currentSection = null;

            for ($r = $plHeaderRow + 1; $r <= $maxRowPl; $r++) {
                $accCode = trim((string) $this->getSafeCalculatedValue($wsPl->getCell("A{$r}")));
                $accName = trim((string) $this->getSafeCalculatedValue($wsPl->getCell("B{$r}")));

                if ($accName === '') {
                    continue;
                }

                $upperName = strtoupper($accName);
                if ($accCode === '') {
                    if ($upperName === 'REVENUE') {
                        $currentSection = 'revenue';
                    } elseif (str_contains($upperName, 'COST OF GOOD') || $upperName === 'COGS') {
                        $currentSection = 'cogs';
                    } elseif (str_contains($upperName, 'OPERATIONAL COST') || str_contains($upperName, 'OPERATING COST') || $upperName === 'OPEX') {
                        $currentSection = 'opex';
                    } elseif ($upperName === 'OTHER INCOME') {
                        $currentSection = 'other_income';
                    } elseif (str_contains($upperName, 'OTHER EXPENSE')) {
                        $currentSection = 'other_expense';
                    }

                    continue;
                }

                if (preg_match('/^(total|subtotal|gross profit|net income|net profit|income from operation)\b/i', $accName)) {
                    continue;
                }

                $rawVal = $this->getSafeCalculatedValue($wsPl->getCell([$targetCol, $r]));
                if (! is_numeric($rawVal)) {
                    continue;
                }

                $amount = round((float) $rawVal, 2);
                if (abs($amount) < 0.01) {
                    continue;
                }

                $category = $currentSection;
                if ($category === null) {
                    $category = match (true) {
                        str_starts_with($accCode, '4') => 'revenue',
                        str_starts_with($accCode, '5') => 'cogs',
                        str_starts_with($accCode, '8') => 'other_expense',
                        str_starts_with($accCode, '9') => 'other_income',
                        default => 'opex',
                    };
                }

                $hasPnl = true;
                $records[] = [
                    'business_unit_code' => 'fmcg',
                    'entity_code' => 'MJP',
                    'period' => $targetPeriod,
                    'report_type' => 'pnl',
                    'category' => $category,
                    'sub_category' => null,
                    'account_code' => $accCode,
                    'account_name' => $accName,
                    'amount' => $amount,
                    'status' => 'final',
                    'source_type' => 'excel_upload',
                    'notes' => $sourceNote,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        // 2. Parse BS untuk targetPeriod
        if ($wsBs) {
            $assets = [];
            $liabs = [];
            $equities = [];
            $inEquity = false;
            $maxRowBs = $wsBs->getHighestDataRow();

            for ($r = 6; $r <= $maxRowBs; $r++) {
                $codeLeft = trim((string) $this->getSafeCalculatedValue($wsBs->getCell("A{$r}")));
                $nameLeft = trim((string) $this->getSafeCalculatedValue($wsBs->getCell("B{$r}")));
                $rawLeft = $this->getSafeCalculatedValue($wsBs->getCell("D{$r}"));

                if ($nameLeft !== '' && strtoupper($nameLeft) !== 'AKTIVA' && is_numeric($rawLeft)) {
                    $subCat = match (true) {
                        str_starts_with($codeLeft, 'A.') => 'cash',
                        str_starts_with($codeLeft, 'B.') => 'accounts_receivable',
                        str_starts_with($codeLeft, 'C.') => 'inventory',
                        str_contains(strtoupper($nameLeft), 'TETAP') => 'fixed_assets',
                        default => 'other_current_assets',
                    };

                    $assets[] = [
                        'code' => $codeLeft ?: '1000',
                        'name' => $nameLeft,
                        'amount' => round((float) $rawLeft, 2),
                        'sub_category' => $subCat,
                    ];
                }

                $codeRight = trim((string) $this->getSafeCalculatedValue($wsBs->getCell("F{$r}")));
                $nameRight = trim((string) $this->getSafeCalculatedValue($wsBs->getCell("G{$r}")));
                $rawRight = $this->getSafeCalculatedValue($wsBs->getCell("I{$r}"));
                $uRight = strtoupper($nameRight);

                if ($nameRight !== '' && $uRight !== 'PASSIVA' && $uRight !== 'PASIVA') {
                    if ($uRight === 'EQUITIES' || strtoupper($codeRight) === 'I') {
                        $inEquity = true;
                        if (! is_numeric($rawRight) || abs((float) $rawRight) < 0.01) {
                            continue;
                        }
                    }

                    if (! is_numeric($rawRight)) {
                        continue;
                    }

                    $amtRight = round((float) $rawRight, 2);
                    $isEquityRow = $inEquity
                        || str_contains($uRight, 'INCOME')
                        || str_contains($uRight, 'PRIVE')
                        || str_contains($uRight, 'RETAINED')
                        || str_contains($uRight, 'EARNING')
                        || str_contains($uRight, 'MODAL')
                        || str_contains($uRight, 'LABA');

                    if ($isEquityRow) {
                        $subCat = match (true) {
                            str_contains($uRight, 'INCOME') => 'current_year_earnings',
                            str_contains($uRight, 'PRIVE') => 'drawings',
                            default => 'retained_earnings',
                        };

                        $equities[] = [
                            'code' => $codeRight ?: null,
                            'name' => $nameRight,
                            'amount' => $amtRight,
                            'sub_category' => $subCat,
                        ];
                    } else {
                        $subCat = match (true) {
                            $codeRight === 'E' || str_contains($uRight, 'DAGANG') => 'accounts_payable',
                            $codeRight === 'F' || str_contains($uRight, 'PAJAK') => 'taxes_payable',
                            $codeRight === 'H' || str_contains($uRight, 'PANJANG') => 'long_term_debt',
                            default => 'other_current_liabilities',
                        };

                        $liabs[] = [
                            'code' => $codeRight ?: '2000',
                            'name' => $nameRight,
                            'amount' => $amtRight,
                            'sub_category' => $subCat,
                        ];
                    }
                }
            }

            if (! empty($assets) || ! empty($liabs) || ! empty($equities)) {
                $hasBs = true;
                $sumA = array_sum(array_column($assets, 'amount'));
                $sumL = array_sum(array_column($liabs, 'amount'));
                $sumE = array_sum(array_column($equities, 'amount'));
                $diff = round($sumA - ($sumL + $sumE), 2);

                foreach ($assets as $item) {
                    $records[] = [
                        'business_unit_code' => 'fmcg',
                        'entity_code' => 'MJP',
                        'period' => $targetPeriod,
                        'report_type' => 'balance_sheet',
                        'category' => 'asset',
                        'sub_category' => $item['sub_category'],
                        'account_code' => $item['code'],
                        'account_name' => $item['name'],
                        'amount' => $item['amount'],
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $sourceNote,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach ($liabs as $item) {
                    $records[] = [
                        'business_unit_code' => 'fmcg',
                        'entity_code' => 'MJP',
                        'period' => $targetPeriod,
                        'report_type' => 'balance_sheet',
                        'category' => 'liability',
                        'sub_category' => $item['sub_category'],
                        'account_code' => $item['code'],
                        'account_name' => $item['name'],
                        'amount' => $item['amount'],
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $sourceNote,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach ($equities as $item) {
                    $amt = $item['amount'];
                    if ($item['sub_category'] === 'retained_earnings' && abs($diff) > 0.001) {
                        $amt = round($amt + $diff, 2);
                    }

                    $records[] = [
                        'business_unit_code' => 'fmcg',
                        'entity_code' => 'MJP',
                        'period' => $targetPeriod,
                        'report_type' => 'balance_sheet',
                        'category' => 'equity',
                        'sub_category' => $item['sub_category'],
                        'account_code' => $item['code'],
                        'account_name' => $item['name'],
                        'amount' => $amt,
                        'status' => 'final',
                        'source_type' => 'excel_upload',
                        'notes' => $sourceNote,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        return [
            'period' => $targetPeriod,
            'has_pnl' => $hasPnl,
            'has_bs' => $hasBs,
            'records' => $records,
        ];
    }

    /**
     * Ingest file P&L & Neraca konsolidasi CV Mekar Jaya Perkasa (Unilever) hanya untuk periode aktif file.
     *
     * @return array<string, mixed>
     */
    public function ingestMjpConsolidatedPlBsFile(string $filePath, ?string $filename = null): array
    {
        $this->ensureMemoryLimit();
        $spreadsheet = IOFactory::load($filePath);
        $parsed = $this->parseMjpConsolidatedPlBsSpreadsheet($spreadsheet, $filename);
        $targetPeriod = $parsed['period'];
        $records = $parsed['records'];

        if (! $targetPeriod || empty($records)) {
            throw new \InvalidArgumentException('Tidak ada data P&L atau Neraca CV Mekar Jaya Perkasa yang terbaca pada periode aktif.');
        }

        DB::transaction(function () use ($parsed, $targetPeriod, $records): void {
            $buFmcg = GlobalBusinessUnit::firstOrCreate(
                ['code' => 'fmcg'],
                [
                    'name' => 'Unilever',
                    'description' => 'Unilever (CV Mekar Jaya Perkasa).',
                    'data_source' => 'excel',
                    'is_active' => true,
                ]
            );

            $entMjp = GlobalEntity::firstOrCreate(
                ['code' => 'MJP'],
                [
                    'business_unit_id' => $buFmcg->id,
                    'name' => 'CV Mekar Jaya Perkasa (IC / Gabungan)',
                    'location' => 'Head Office',
                    'is_active' => true,
                ]
            );
            if (! $entMjp->is_active) {
                $entMjp->update(['is_active' => true]);
            }

            if ($parsed['has_pnl']) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', 'fmcg')
                    ->whereDate('period', $targetPeriod)
                    ->where('report_type', 'pnl')
                    ->delete();
            }

            if ($parsed['has_bs']) {
                GlobalFinancialRecord::query()
                    ->where('business_unit_code', 'fmcg')
                    ->whereDate('period', $targetPeriod)
                    ->where('report_type', 'balance_sheet')
                    ->delete();
            }

            foreach (array_chunk($records, 500) as $chunk) {
                GlobalFinancialRecord::insert($chunk);
            }
        });

        return [
            'success' => true,
            'business_unit' => 'fmcg',
            'records_inserted' => count($records),
            'periods_count' => 1,
            'periods' => [$targetPeriod],
            'units_processed' => [
                'fmcg' => [
                    'records_inserted' => count($records),
                    'period' => $targetPeriod,
                ],
            ],
        ];
    }
}
