<?php

namespace App\Http\Controllers;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\GlobalIngestionLog;
use App\Models\GlobalPeriodNote;
use App\Services\GlobalFinance\ChunkedUploadService;
use App\Services\GlobalFinance\ConsolidationReportService;
use App\Services\GlobalFinance\ExcelIngestionService;
use App\Services\GlobalFinance\IntercompanyEliminationService;
use App\Services\GlobalFinance\IqosSyncService;
use App\Services\GlobalFinance\OnBoldSyncService;
use App\Services\GlobalFinance\SpbuSyncService;
use App\Services\GlobalFinance\TempImportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class GlobalFinanceController extends Controller
{
    public function __construct(
        protected ConsolidationReportService $reportService,
        protected IntercompanyEliminationService $eliminationService,
        protected TempImportService $tempImportService,
        protected ChunkedUploadService $chunkedUploadService
    ) {}

    /**
     * Dashboard Konsolidasi Finansial Holding.
     */
    public function dashboard(Request $request): View
    {
        $user = $request->user();
        $allowedCodes = $user?->accessibleBusinessUnitCodes();

        $availablePeriods = $this->reportService->getAvailablePeriods($allowedCodes, 'pnl');
        if (empty($availablePeriods)) {
            $availablePeriods = $this->reportService->getAvailablePeriods($allowedCodes);
        }

        $selectedPeriod = $request->query('period');
        if (! $selectedPeriod || ! in_array($selectedPeriod, $availablePeriods, true)) {
            $selectedPeriod = $this->reportService->getDefaultConsolidatedPeriod($availablePeriods, $allowedCodes, 'pnl') ?? '2026-07-01';
        }

        $summary = $this->reportService->getDashboardSummary($selectedPeriod, $allowedCodes);
        $businessUnits = $this->reportService->getBusinessUnitsWithEntities();
        if ($allowedCodes !== null) {
            $businessUnits = array_values(array_filter($businessUnits, fn ($b) => in_array($b['code'], $allowedCodes)));
        }

        return view('finance.dashboard', [
            'summary' => $summary,
            'selectedPeriod' => $selectedPeriod,
            'availablePeriods' => $availablePeriods,
            'businessUnits' => $businessUnits,
        ]);
    }

    /**
     * Laporan Laba Rugi (P&L) Terkonsolidasi Holding.
     */
    public function pnl(Request $request): View
    {
        $user = $request->user();
        $allowedCodes = $user?->accessibleBusinessUnitCodes();
        $isUnrestricted = $user?->isUnrestrictedFinance() ?? true;

        $selectedBu = $request->query('business_unit');
        $selectedEntity = $request->query('entity');

        // Scoping unit usaha sesuai hak akses user
        $businessUnits = $this->reportService->getBusinessUnitsWithEntities();
        if ($allowedCodes !== null) {
            $businessUnits = array_values(array_filter($businessUnits, fn ($b) => in_array($b['code'], $allowedCodes)));
            if (empty($selectedBu) || ! in_array($selectedBu, $allowedCodes)) {
                $selectedBu = $allowedCodes[0] ?? null;
            }
        }

        $includeEmptyDrafts = $user?->canEditPeriodNotes() ?? false;
        $periodInfo = $this->reportService->getSelectablePeriodOptions($allowedCodes, 'pnl', $selectedBu ?: null, $includeEmptyDrafts);
        $availablePeriods = $periodInfo['periods'];
        $periodOptions = $periodInfo['options'];

        $selectedPeriod = $request->query('period');
        if (! $selectedPeriod || ! in_array($selectedPeriod, $availablePeriods, true)) {
            $selectedPeriod = $periodInfo['default_period'] ?? '2026-07-01';
        }

        $canEdit = $selectedBu ? ($user?->canEditBusinessUnit($selectedBu) ?? false) : false;

        $pnlData = $this->reportService->getConsolidatedPnl($selectedPeriod, $selectedBu, $selectedEntity);
        $unitsWithSelectedPeriod = $this->reportService->getUnitsWithPeriod($selectedPeriod, 'pnl', $allowedCodes);

        $buCode = $selectedBu ?: 'all';
        $periodDate = Carbon::parse($selectedPeriod)->format('Y-m-d');
        $periodNote = GlobalPeriodNote::whereDate('period', $periodDate)
            ->where('business_unit_code', $buCode)
            ->whereIn('report_type', ['pnl', 'all'])
            ->orderByRaw("CASE WHEN report_type = 'pnl' THEN 1 ELSE 2 END")
            ->first();

        return view('finance.pnl', [
            'pnl' => $pnlData,
            'selectedPeriod' => $selectedPeriod,
            'selectedBu' => $selectedBu,
            'selectedEntity' => $selectedEntity,
            'availablePeriods' => $availablePeriods,
            'periodOptions' => $periodOptions,
            'unitsWithSelectedPeriod' => $unitsWithSelectedPeriod,
            'businessUnits' => $businessUnits,
            'canEdit' => $canEdit,
            'isUnrestricted' => $isUnrestricted,
            'periodNote' => $periodNote,
            'canEditNote' => $user?->canEditPeriodNotes() ?? false,
        ]);
    }

    /**
     * Laporan Neraca (Balance Sheet) Terkonsolidasi Holding.
     */
    public function balanceSheet(Request $request): View
    {
        $user = $request->user();
        $allowedCodes = $user?->accessibleBusinessUnitCodes();
        $isUnrestricted = $user?->isUnrestrictedFinance() ?? true;

        $selectedBu = $request->query('business_unit');
        $selectedEntity = $request->query('entity');

        // Jika user memilih ccod pada halaman neraca, arahkan ke abc (CCOD x ABC)
        if ($selectedBu === 'ccod') {
            $selectedBu = 'abc';
        }

        // Scoping unit usaha sesuai hak akses user
        $rawBusinessUnits = $this->reportService->getBusinessUnitsWithEntities();
        if ($allowedCodes !== null) {
            $rawBusinessUnits = array_values(array_filter($rawBusinessUnits, fn ($b) => in_array($b['code'], $allowedCodes)));
            if (empty($selectedBu) || ! in_array($selectedBu, $allowedCodes)) {
                $selectedBu = $allowedCodes[0] ?? null;
            }
        }

        // Khusus Neraca: CCOD dihapus (digabung) dan ABC diganti nama menjadi CCOD x ABC
        $businessUnits = [];
        foreach ($rawBusinessUnits as $bu) {
            if ($bu['code'] === 'ccod') {
                continue; // Hapus CCOD dari tab Neraca
            }
            if ($bu['code'] === 'abc') {
                $bu['name'] = 'CCOD x ABC';
                $bu['description'] = 'PT Mekar Jaya Sentosa Multikarya - Neraca Gabungan CCOD x ABC';
                $bu['entities'] = []; // Neraca digabung satu kesatuan tingkat PT, tidak dipecah per cabang
            }
            $businessUnits[] = $bu;
        }

        $includeEmptyDrafts = $user?->canEditPeriodNotes() ?? false;
        $periodInfo = $this->reportService->getSelectablePeriodOptions($allowedCodes, 'balance_sheet', $selectedBu ?: null, $includeEmptyDrafts);
        $availablePeriods = $periodInfo['periods'];
        $periodOptions = $periodInfo['options'];

        $requestedPeriod = $request->query('period');
        $isExplicitValidDate = is_string($requestedPeriod) && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedPeriod);

        if ($requestedPeriod && in_array($requestedPeriod, $availablePeriods, true)) {
            $selectedPeriod = $requestedPeriod;
        } elseif ($selectedBu && $isExplicitValidDate) {
            // Tetap izinkan membuka periode kosong secara eksplisit untuk input skeleton Neraca manual
            $selectedPeriod = $requestedPeriod;
        } else {
            $selectedPeriod = $periodInfo['default_period'] ?? '2026-07-01';
        }

        $canEdit = $selectedBu ? ($user?->canEditBusinessUnit($selectedBu) ?? false) : false;

        $balanceSheetData = $this->reportService->getConsolidatedBalanceSheet($selectedPeriod, $selectedBu, $selectedEntity);
        $unitsWithSelectedPeriod = $this->reportService->getUnitsWithPeriod($selectedPeriod, 'balance_sheet', $allowedCodes);

        $hasEntitySpecificBs = false;
        if ($selectedBu && ! empty($businessUnits)) {
            $curBu = collect($businessUnits)->firstWhere('code', $selectedBu);
            $codes = collect($curBu['entities'] ?? [])->pluck('code');
            $hasEntitySpecificBs = GlobalFinancialRecord::where('business_unit_code', $selectedBu)
                ->whereIn('entity_code', $codes)
                ->where('report_type', 'balance_sheet')
                ->exists();
        }

        $buCode = $selectedBu ?: 'all';
        $periodDate = Carbon::parse($selectedPeriod)->format('Y-m-d');
        $periodNote = GlobalPeriodNote::whereDate('period', $periodDate)
            ->where('business_unit_code', $buCode)
            ->whereIn('report_type', ['balance_sheet', 'all'])
            ->orderByRaw("CASE WHEN report_type = 'balance_sheet' THEN 1 ELSE 2 END")
            ->first();

        return view('finance.balance-sheet', [
            'bs' => $balanceSheetData,
            'selectedPeriod' => $selectedPeriod,
            'selectedBu' => $selectedBu,
            'selectedEntity' => $selectedEntity,
            'availablePeriods' => $availablePeriods,
            'periodOptions' => $periodOptions,
            'unitsWithSelectedPeriod' => $unitsWithSelectedPeriod,
            'businessUnits' => $businessUnits,
            'hasEntitySpecificBs' => $hasEntitySpecificBs,
            'canEdit' => $canEdit,
            'isUnrestricted' => $isUnrestricted,
            'periodNote' => $periodNote,
            'canEditNote' => $user?->canEditPeriodNotes() ?? false,
        ]);
    }

    /**
     * Halaman Hub Sinkronisasi Database & Import Excel.
     */
    public function syncView(Request $request): View
    {
        $user = $request->user();

        if (! ($user?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak: Menu Riwayat & Import Data tidak diperuntukkan bagi Direksi / Management.');
        }

        $allowedCodes = $user?->accessibleBusinessUnitCodes();
        $isUnrestricted = $user?->isUnrestrictedFinance() ?? true;

        $availablePeriods = $this->reportService->getAvailablePeriods();
        $businessUnits = $this->reportService->getBusinessUnitsWithEntities();

        if ($allowedCodes !== null) {
            $businessUnits = array_values(array_filter($businessUnits, fn ($b) => in_array($b['code'], $allowedCodes)));
        }

        $logsQuery = GlobalIngestionLog::query()->orderBy('created_at', 'desc');
        if ($allowedCodes !== null) {
            $logsQuery->whereIn('business_unit_code', $allowedCodes);
        }
        $logs = $logsQuery->limit(50)->get();

        $stats = [
            'total_records' => $allowedCodes !== null ? GlobalFinancialRecord::whereIn('business_unit_code', $allowedCodes)->count() : GlobalFinancialRecord::count(),
            'total_entities' => GlobalEntity::count(),
            'total_business_units' => count($businessUnits),
            'last_sync' => $allowedCodes !== null ? GlobalFinancialRecord::whereIn('business_unit_code', $allowedCodes)->max('updated_at') : GlobalFinancialRecord::max('updated_at'),
        ];

        return view('finance.sync', [
            'availablePeriods' => $availablePeriods,
            'businessUnits' => $businessUnits,
            'logs' => $logs,
            'stats' => $stats,
            'isUnrestricted' => $isUnrestricted,
        ]);
    }

    /**
     * Trigger Sinkronisasi Database Otomatis (SPBU & IQOS).
     */
    public function triggerDbSync(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! ($user?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak: Fitur sinkronisasi tidak diperuntukkan bagi Direksi / Management.');
        }

        $target = $request->input('target', 'all');
        $period = $request->input('period', '2026-07');

        if ($target === 'all') {
            if (! $user?->isUnrestrictedFinance()) {
                return back()->with('warning', 'Hanya administrator atau direksi yang dapat menjalankan sinkronisasi seluruh database unit holding.');
            }
        } elseif (! ($user?->canAccessBusinessUnit($target) ?? false)) {
            return back()->with('warning', 'Anda tidak memiliki hak akses untuk sinkronisasi database unit '.$target);
        }

        $results = [];
        $errors = [];

        if ($target === 'all' || $target === 'iqos') {
            try {
                $iqos = new IqosSyncService;
                $resIqos = $iqos->sync();
                $sourceLabel = ($resIqos['source'] ?? 'database') === 'api' ? 'via API SIR-IQOS' : 'dari database SIR-IQOS';
                $results[] = 'Retail Store: '.($resIqos['count'] ?? 0)." periode disinkronkan ({$sourceLabel}).";

                GlobalIngestionLog::create([
                    'business_unit_code' => 'iqos',
                    'source_type' => 'database_sync',
                    'filename' => ($resIqos['source'] ?? 'database') === 'api' ? 'sir_iqos.api (/api/global-fa/reports)' : 'sir_iqos.iqos_monthly_reports',
                    'records_count' => $resIqos['count'] ?? 0,
                    'status' => 'success',
                    'details' => json_encode($resIqos),
                ]);
            } catch (\Throwable $e) {
                $errors[] = 'IQOS: '.$e->getMessage();
                GlobalIngestionLog::create([
                    'business_unit_code' => 'iqos',
                    'source_type' => 'database_sync',
                    'filename' => 'sir_iqos_error',
                    'records_count' => 0,
                    'status' => 'failed',
                    'details' => $e->getMessage(),
                ]);
            }
        }

        if ($target === 'all' || $target === 'spbu') {
            try {
                $spbu = new SpbuSyncService;
                if ($period === 'all') {
                    $resSpbu = $spbu->syncAll();
                    $results[] = "SPBU: Seluruh periode ({$resSpbu['periods_synced']} bulan) disinkronkan ({$resSpbu['total_records']} record tersimpan).";
                    GlobalIngestionLog::create([
                        'business_unit_code' => 'spbu',
                        'source_type' => 'database_sync',
                        'filename' => 'api_air.shift_sales (all)',
                        'records_count' => $resSpbu['total_records'] ?? 0,
                        'status' => 'success',
                        'details' => json_encode($resSpbu),
                    ]);
                } else {
                    $resSpbu = $spbu->sync($period);
                    $isReconciled = $resSpbu['reconciled'] ?? true;
                    $statusLog = $isReconciled ? 'success' : 'warning';
                    $reconcileNote = $isReconciled ? ' (Rekonsiliasi 100% Cocok)' : ' (Perhatian: Selisih Rekonsiliasi Rp '.number_format((float) ($resSpbu['variance'] ?? 0), 2, ',', '.').')';
                    $results[] = "SPBU ({$period}): {$resSpbu['records_count']} akun finansial diserap (Omzet: Rp ".number_format($resSpbu['revenue_total'], 0, ',', '.')."){$reconcileNote}.";

                    GlobalIngestionLog::create([
                        'business_unit_code' => 'spbu',
                        'source_type' => 'database_sync',
                        'filename' => "api_air.shift_sales ({$period})",
                        'records_count' => $resSpbu['records_count'] ?? 0,
                        'status' => $statusLog,
                        'details' => json_encode($resSpbu),
                    ]);
                }
            } catch (\Throwable $e) {
                $errors[] = 'SPBU: '.$e->getMessage();
                GlobalIngestionLog::create([
                    'business_unit_code' => 'spbu',
                    'source_type' => 'database_sync',
                    'filename' => 'spbu_error',
                    'records_count' => 0,
                    'status' => 'failed',
                    'details' => $e->getMessage(),
                ]);
            }
        }

        if ($target === 'all' || $target === 'onbold') {
            try {
                $onBold = new OnBoldSyncService;
                $resOnBold = $onBold->sync();
                $results[] = 'On Bold: '.($resOnBold['count'] ?? 0).' periode disinkronkan ('.($resOnBold['records_count'] ?? 0).' akun tersimpan).';

                GlobalIngestionLog::create([
                    'business_unit_code' => 'onbold',
                    'source_type' => 'database_sync',
                    'filename' => 'dash_onbold_db.cost_pnl_records & balance_sheet_records',
                    'records_count' => $resOnBold['records_count'] ?? 0,
                    'status' => 'success',
                    'details' => json_encode($resOnBold),
                ]);
            } catch (\Throwable $e) {
                $errors[] = 'On Bold: '.$e->getMessage();
                GlobalIngestionLog::create([
                    'business_unit_code' => 'onbold',
                    'source_type' => 'database_sync',
                    'filename' => 'onbold_error',
                    'records_count' => 0,
                    'status' => 'failed',
                    'details' => $e->getMessage(),
                ]);
            }
        }

        // Otomatis sinkronkan eliminasi intercompany setelah sync database
        try {
            $this->eliminationService->syncAllPeriods();
        } catch (\Throwable) {
        }

        if (! empty($errors) && empty($results)) {
            return back()->with('error', 'Gagal sinkronisasi: '.implode(' | ', $errors));
        }

        if (! empty($errors)) {
            return back()->with('warning', 'Sinkronisasi sebagian berhasil: '.implode(' | ', $results).'. Namun ada kendala pada: '.implode(' | ', $errors));
        }

        return back()->with('success', 'Sinkronisasi Database Berhasil: '.implode(' | ', $results));
    }

    /**
     * Pratinjau dan analisis file Excel sebelum konfirmasi import (mirip SIR-IQOS).
     */
    public function previewExcel(Request $request): JsonResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Fitur import data tidak diperuntukkan bagi Direksi / Management.',
            ], 403);
        }

        $request->validate([
            'file' => 'required_without:chunked_upload_id|file|extensions:xlsx,xls,xlsm,csv|mimes:xlsx,xls,xlsm,csv,xml,html,txt|max:51200',
            'chunked_upload_id' => 'required_without:file|uuid',
            'type' => 'required|string',
        ]);

        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $source = $this->resolveSyncExcelSource($request);
        $type = $request->input('type');

        if ($type === 'auto') {
            if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Anda tidak memiliki hak akses untuk fitur import data.',
                ], 403);
            }
        } elseif ($type === 'abc' || $type === 'ccod') {
            $hasAccess = ($request->user()?->canAccessBusinessUnit('abc') ?? false) || ($request->user()?->canAccessBusinessUnit('ccod') ?? false);
            if (! $hasAccess) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk unit bisnis ini.',
                ], 403);
            }
        } elseif ($type === 'mohala_sangria') {
            $hasAccess = ($request->user()?->canAccessBusinessUnit('mohala') ?? false) || ($request->user()?->canAccessBusinessUnit('sangria') ?? false);
            if (! $hasAccess) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk unit Mohala maupun Sangria.',
                ], 403);
            }
        } elseif ($type === 'ferdinand_satu_pintu') {
            $hasAccess = ($request->user()?->canAccessBusinessUnit('fmcg') ?? false)
                || ($request->user()?->canAccessBusinessUnit('aqua') ?? false)
                || ($request->user()?->canAccessBusinessUnit('xtrans') ?? false)
                || ($request->user()?->canAccessBusinessUnit('abc') ?? false)
                || ($request->user()?->canAccessBusinessUnit('ccod') ?? false);
            if (! $hasAccess) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk unit Ferdinand Winoto.',
                ], 403);
            }
        } elseif (! ($request->user()?->canAccessBusinessUnit($type) ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk unit bisnis ini.',
            ], 403);
        }

        try {
            $service = new ExcelIngestionService;
            $preview = $service->previewFile($source['full_path'], $type, $source['filename']);

            return response()->json($preview);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal membaca file: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Upload & Ingest File Excel (FMCG 9 Depo atau Ekspedisi Xtrans).
     */
    public function uploadExcel(Request $request): RedirectResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak: Fitur import data tidak diperuntukkan bagi Direksi / Management.');
        }

        $request->validate([
            'file' => 'required_without:chunked_upload_id|file|extensions:xlsx,xls,xlsm,csv|mimes:xlsx,xls,xlsm,csv,xml,html,txt|max:51200', // max 50MB
            'chunked_upload_id' => 'required_without:file|uuid',
            'type' => 'required|string',
            'overwrite' => 'nullable|boolean',
        ]);

        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $type = $request->input('type');

        if ($type === 'auto') {
            if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
                return back()->with('error', 'Akses ditolak: Anda tidak memiliki izin untuk fitur import data.');
            }
        } elseif ($type === 'abc' || $type === 'ccod') {
            $hasAccess = ($request->user()?->canEditBusinessUnit('abc') ?? false) || ($request->user()?->canEditBusinessUnit('ccod') ?? false);
            if (! $hasAccess) {
                return back()->with('error', 'Akses ditolak: Anda tidak memiliki izin edit untuk unit CCOD x ABC.');
            }
        } elseif ($type === 'mohala_sangria') {
            $hasAccess = ($request->user()?->canEditBusinessUnit('mohala') ?? false) || ($request->user()?->canEditBusinessUnit('sangria') ?? false);
            if (! $hasAccess) {
                return back()->with('error', 'Akses ditolak: Anda tidak memiliki izin edit untuk unit Mohala x Sangria.');
            }
        } elseif ($type === 'ferdinand_satu_pintu') {
            $hasAccess = ($request->user()?->canEditBusinessUnit('fmcg') ?? false)
                || ($request->user()?->canEditBusinessUnit('aqua') ?? false)
                || ($request->user()?->canEditBusinessUnit('xtrans') ?? false)
                || ($request->user()?->canEditBusinessUnit('abc') ?? false)
                || ($request->user()?->canEditBusinessUnit('ccod') ?? false);
            if (! $hasAccess) {
                return back()->with('error', 'Akses ditolak: Anda tidak memiliki izin edit untuk unit Ferdinand Winoto.');
            }
        } elseif (! ($request->user()?->canEditBusinessUnit($type) ?? false)) {
            return back()->with('error', 'Akses ditolak: Unit usaha ini bersumber dari database otomatis atau Anda tidak memiliki izin edit.');
        }

        $source = $this->resolveSyncExcelSource($request);
        $filename = $source['filename'];
        $overwrite = $request->boolean('overwrite');
        $fileHash = hash_file('sha256', $source['full_path']);

        // 1. Deteksi apakah file Excel ini sudah pernah diimpor sebelumnya
        if (! $overwrite) {
            $duplicate = ExcelIngestionService::findDuplicateUploadInfo($type, $filename, $fileHash);
            if ($duplicate) {
                return back()->with('error', $duplicate['upload_error']);
            }
        }

        $path = 'imports/'.time().'_'.$filename;
        if ($source['is_chunked']) {
            $stream = fopen($source['full_path'], 'rb');
            if ($stream !== false) {
                Storage::writeStream($path, $stream);
                fclose($stream);
            }
            $this->chunkedUploadService->cleanupUpload((int) ($request->user()?->id ?? 0), (string) $source['chunk_id']);
        } else {
            $path = $request->file('file')->storeAs('imports', time().'_'.$filename);
        }
        $fullPath = Storage::path($path);

        $service = new ExcelIngestionService;

        try {
            // 2. Deteksi & Validasi apakah file Excel sesuai dengan tipe usaha yang dipilih
            $service->validateBusinessUnit($fullPath, $type);

            // 3. Proses Ingest Data
            $detected = $service->detectFileType($fullPath);
            $detectedType = $detected['type'] ?? '';
            if ($detectedType === 'unified_multi_unit' || $type === 'auto') {
                $res = $service->ingestUnifiedFile($fullPath, $filename, $overwrite);
                $msg = $res['summary'] ?? "Satu Pintu: Berhasil mengimpor {$res['records_inserted']} data transaksi dari berkas gabungan multi-unit.";
            } elseif ($type === 'ferdinand_satu_pintu') {
                if ($detectedType === 'fmcg_mjp_pl_bs') {
                    $res = $service->ingestMjpConsolidatedPlBsFile($fullPath, $filename);
                    $msg = "Ferdinand — Unilever: Berhasil mengimpor {$res['records_inserted']} data P&L & Neraca Konsolidasi CV MJP.";
                } elseif ($detectedType === 'fmcg_bs') {
                    $res = $service->ingestFmcgBalanceSheetFile($fullPath, $filename);
                    $msg = "Ferdinand — Unilever: Berhasil mengimpor {$res['records_inserted']} data Neraca Konsolidasi CV MJP ({$res['periods_count']} periode).";
                } elseif ($detectedType === 'fmcg') {
                    $res = $service->ingestFmcgFile($fullPath, $filename);
                    $msg = "Ferdinand — Unilever: Berhasil mengimpor {$res['records_inserted']} data transaksi finansial.";
                } elseif (in_array($detectedType, ['aqua', 'mjs_summary'], true)) {
                    $res = $service->ingestAquaFile($fullPath, $filename);
                    $msg = "Ferdinand — AQUA: Berhasil mengimpor {$res['records_inserted']} data transaksi finansial.";
                } elseif ($detectedType === 'xtrans') {
                    $res = $service->ingestXtransFile($fullPath, $filename);
                    $msg = "Ferdinand — Xtrans: Berhasil mengimpor {$res['records_inserted']} data transaksi finansial.";
                } elseif (in_array($detectedType, ['mjsm_ccod', 'ccod'], true)) {
                    $res = $service->ingestMjsmCcodFile($fullPath, $filename);
                    $msg = "Ferdinand — CCOD x ABC: Berhasil mengimpor {$res['records_inserted']} data P&L termasuk {$res['prorate_count']} baris HO Cost Prorate.";
                } else {
                    $res = $service->ingestUnifiedFile($fullPath, $filename, $overwrite);
                    $msg = $res['summary'] ?? "Ferdinand — Satu Pintu: Berhasil mengimpor {$res['records_inserted']} data transaksi.";
                }
            } elseif ($detectedType === 'universal_template') {
                $res = $service->ingestUniversalTemplate($fullPath, $type, $filename);
                $unitName = GlobalBusinessUnit::where('code', $type)->value('name') ?? strtoupper($type);
                $msg = "{$unitName}: Berhasil mengimpor {$res['records_inserted']} data transaksi via Template Universal Holding.";
            } elseif ($type === 'fmcg') {
                if (($detected['type'] ?? '') === 'fmcg_mjp_pl_bs') {
                    $res = $service->ingestMjpConsolidatedPlBsFile($fullPath, $filename);
                    $msg = "Unilever: Berhasil mengimpor {$res['records_inserted']} data P&L & Neraca Konsolidasi CV Mekar Jaya Perkasa.";
                } elseif (($detected['type'] ?? '') === 'fmcg_bs') {
                    $res = $service->ingestFmcgBalanceSheetFile($fullPath, $filename);
                    $msg = "Unilever: Berhasil mengimpor {$res['records_inserted']} data Neraca Konsolidasi CV Mekar Jaya Perkasa ({$res['periods_count']} periode).";
                } else {
                    $res = $service->ingestFmcgFile($fullPath, $filename);
                    $msg = "Unilever: Berhasil mengimpor {$res['records_inserted']} data transaksi dari ".count($res['sheets_processed'] ?? []).' lembar kerja (sheets).';
                }
            } elseif ($type === 'aqua') {
                $res = $service->ingestAquaFile($fullPath, $filename);
                $msg = "AQUA: Berhasil mengimpor {$res['records_inserted']} data transaksi P&L dan Neraca Danone AQUA.";
            } elseif ($type === 'ccod' || $type === 'abc') {
                if (($detected['type'] ?? '') === 'mjsm_ccod' || str_contains(strtoupper($filename), 'MJSM')) {
                    $res = $service->ingestMjsmCcodFile($fullPath, $filename);
                    $msg = "MJSM (ABC & CCOD): Berhasil mengimpor {$res['records_inserted']} data P&L terpisah dan Neraca Gabungan PT MJSM ({$res['periods_count']} periode).";
                } elseif (($detected['type'] ?? '') === 'ccod' || $type === 'ccod') {
                    $res = $service->ingestFmcgDepartmentFile($fullPath, $filename);
                    $msg = "CCOD: Berhasil mengimpor {$res['records_inserted']} data transaksi dari ".($res['departments_count'] ?? 12).' cabang.';
                } else {
                    $res = $service->ingestUniversalTemplate($fullPath, $type, $filename);
                    $msg = "ABC: Berhasil mengimpor {$res['records_inserted']} data transaksi.";
                }
            } elseif ($type === 'xtrans') {
                $res = $service->ingestXtransFile($fullPath, $filename);
                $msg = "Xtrans: Berhasil mengimpor {$res['records_inserted']} data P&L dan Neraca armada Xtrans.";
            } elseif ($type === 'kandang') {
                $res = $service->ingestKandangFile($fullPath, $filename);
                $msg = "Kandang: Berhasil mengimpor {$res['records_inserted']} data P&L dan Neraca PT Mekar Jaya Kurnia Bersama.";
            } elseif (in_array($detected['type'] ?? '', ['mohala_pnl', 'sangria_pnl', 'mohala_bs', 'sangria_bs'], true)) {
                $detectedType = $detected['type'];
                $unitCode = str_starts_with($detectedType, 'mohala') ? 'mohala' : 'sangria';
                if (! ($request->user()?->canEditBusinessUnit($unitCode) ?? true)) {
                    throw new \InvalidArgumentException("Anda tidak memiliki izin edit untuk unit usaha {$unitCode}.");
                }
                $unitLabel = $unitCode === 'mohala' ? 'Mohala Bakery' : 'Sangria Resto';

                if (str_ends_with($detectedType, '_pnl')) {
                    $res = $service->ingestSangriaMohalaPnlFile($fullPath, $unitCode, $filename);
                    $msg = "{$unitLabel}: Berhasil mengimpor {$res['records_inserted']} baris data Laba Rugi (P&L).";
                } else {
                    $res = $service->ingestSangriaMohalaBalanceSheetFile($fullPath, $unitCode, $filename);
                    $msg = "{$unitLabel}: Berhasil mengimpor {$res['records_inserted']} baris data Neraca (Balance Sheet).";
                }
            } elseif (in_array($detectedType, ['dkk_pnl', 'dkk_bs'], true)) {
                if (! ($request->user()?->canEditBusinessUnit('dkk') ?? true)) {
                    throw new \InvalidArgumentException('Anda tidak memiliki izin edit untuk unit usaha Café DKK.');
                }

                if ($detectedType === 'dkk_pnl') {
                    $res = $service->ingestDkkPnlFile($fullPath, $filename);
                    $msg = "Café DKK: Berhasil mengimpor {$res['records_inserted']} baris data Laba Rugi (P&L) dari ".count($res['periods'] ?? []).' periode.';
                } else {
                    $res = $service->ingestDkkBalanceSheetFile($fullPath, $filename);
                    $msg = "Café DKK: Berhasil mengimpor {$res['records_inserted']} baris data Neraca (Balance Sheet) dari ".count($res['periods'] ?? []).' periode.';
                }
            } else {
                $res = $service->ingestUniversalTemplate($fullPath, $type, $filename);
                $unitName = GlobalBusinessUnit::where('code', $type)->value('name') ?? strtoupper($type);
                $msg = "{$unitName}: Berhasil mengimpor {$res['records_inserted']} data transaksi finansial.";
            }

            $loggedUnits = ! empty($res['units_processed']) && is_array($res['units_processed'])
                ? array_keys($res['units_processed'])
                : [$type];

            foreach ($loggedUnits as $lu) {
                GlobalIngestionLog::create([
                    'business_unit_code' => $lu,
                    'source_type' => 'excel_upload',
                    'filename' => $filename,
                    'records_count' => $res['units_processed'][$lu]['records_inserted'] ?? ($res['records_inserted'] ?? 0),
                    'status' => 'success',
                    'details' => json_encode(array_merge($res, [
                        'file_hash' => $fileHash,
                        'overwrite' => $overwrite,
                    ])),
                ]);
            }

            // Otomatis bersihkan data manual draft sebelumnya untuk unit dan periode yang tercover di file ini
            $insertedPeriods = $res['periods'] ?? [];
            if (empty($insertedPeriods) && ! empty($res['period'])) {
                $insertedPeriods = [$res['period']];
            }

            if (! empty($insertedPeriods)) {
                foreach ($loggedUnits as $lu) {
                    GlobalFinancialRecord::query()
                        ->where('business_unit_code', $lu)
                        ->whereIn('period', $insertedPeriods)
                        ->when(! empty($res['report_type']), fn ($q) => $q->where('report_type', $res['report_type']))
                        ->where('source_type', 'manual')
                        ->delete();
                }
            }

            // Otomatis sinkronkan eliminasi intercompany setelah import baru
            $this->eliminationService->syncAllPeriods();

            return back()->with('success', $msg);
        } catch (\Throwable $e) {
            if (file_exists($fullPath)) {
                @unlink($fullPath);
            }

            GlobalIngestionLog::create([
                'business_unit_code' => $type,
                'source_type' => 'excel_upload',
                'filename' => $filename,
                'records_count' => 0,
                'status' => 'failed',
                'details' => $e->getMessage(),
            ]);

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Hapus beberapa riwayat import/sinkronisasi sekaligus beserta data finansial terkait.
     */
    public function bulkDeleteIngestionLogs(Request $request): RedirectResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak.');
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:global_ingestion_logs,id',
        ]);

        $ids = $validated['ids'];
        $logs = GlobalIngestionLog::whereIn('id', $ids)->get();

        if ($logs->isEmpty()) {
            return back()->with('error', 'Tidak ada riwayat yang dipilih untuk dihapus.');
        }

        foreach ($logs as $log) {
            if (! ($request->user()?->canAccessBusinessUnit($log->business_unit_code) ?? false)) {
                abort(403, 'Akses Ditolak: Anda tidak memiliki wewenang untuk menghapus riwayat unit '.$log->business_unit_code);
            }
        }

        $totalDeletedRecords = 0;
        $deletedLogsCount = $logs->count();

        $deletedIds = $logs->pluck('id')->all();
        DB::transaction(function () use ($logs, $deletedIds, &$totalDeletedRecords) {
            foreach ($logs as $log) {
                $hasOtherActiveLog = false;
                if ($log->source_type !== 'excel_temp') {
                    $hasOtherActiveLog = GlobalIngestionLog::whereNotIn('id', $deletedIds)
                        ->where('business_unit_code', $log->business_unit_code)
                        ->where('filename', $log->filename)
                        ->where('status', 'success')
                        ->exists();
                }

                $totalDeletedRecords += $this->cleanupIngestionLogRecords($log, $hasOtherActiveLog, $deletedIds);
                $log->delete();
            }
        });

        return back()->with('success', "Berhasil menghapus {$deletedLogsCount} riwayat import/sinkronisasi dan membersihkan ".number_format($totalDeletedRecords, 0, ',', '.').' baris data transaksi finansial terkait dari sistem.');
    }

    /**
     * Hapus riwayat import / sinkronisasi beserta data finansial terkait.
     */
    public function deleteIngestionLog(Request $request, int $id): RedirectResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak.');
        }

        $log = GlobalIngestionLog::findOrFail($id);

        if (! ($request->user()?->canAccessBusinessUnit($log->business_unit_code) ?? false)) {
            abort(403, 'Akses Ditolak: Anda tidak memiliki wewenang untuk menghapus log unit ini.');
        }

        $businessUnit = strtoupper($log->business_unit_code);
        $filename = $log->filename;
        $deletedRecordsCount = 0;

        DB::transaction(function () use ($log, &$deletedRecordsCount) {
            $hasOtherActiveLog = false;
            if ($log->source_type !== 'excel_temp') {
                $hasOtherActiveLog = GlobalIngestionLog::where('id', '!=', $log->id)
                    ->where('business_unit_code', $log->business_unit_code)
                    ->where('filename', $log->filename)
                    ->where('status', 'success')
                    ->exists();
            }

            $deletedRecordsCount = $this->cleanupIngestionLogRecords($log, $hasOtherActiveLog, [$log->id]);

            $log->delete();
        });

        if (in_array($log->source_type, ['excel_upload', 'excel_temp'], true)) {
            return back()->with('success', "Riwayat import '{$filename}' ({$businessUnit}) berhasil dihapus beserta ".number_format($deletedRecordsCount, 0, ',', '.').' baris data finansial terkait.');
        }

        return back()->with('success', "Riwayat sinkronisasi database untuk unit {$businessUnit} ({$filename}) berhasil dihapus.");
    }

    /**
     * Bersihkan baris GlobalFinancialRecord yang terikat pada log upload/sementara Excel.
     *
     * @param  array<int, int>  $excludedLogIds
     */
    protected function cleanupIngestionLogRecords(GlobalIngestionLog $log, bool $hasOtherActiveLog, array $excludedLogIds = []): int
    {
        if ($log->source_type === 'excel_temp') {
            return $this->cleanupTempImportLogRecords($log, $excludedLogIds);
        }

        if ($hasOtherActiveLog) {
            return 0;
        }

        if ($log->source_type !== 'excel_upload') {
            return 0;
        }

        $query = GlobalFinancialRecord::query()
            ->where('source_type', 'excel_upload');

        if ($log->business_unit_code === 'abc') {
            $query->whereIn('business_unit_code', ['abc', 'ccod'])
                ->where(function ($q) use ($log) {
                    $q->where('notes', $log->filename)
                        ->orWhere('notes', 'like', '%PL Depo ABC%')
                        ->orWhere('notes', 'like', '%PL Depo CCOD%')
                        ->orWhere('notes', 'like', '%Neraca Gabungan PT MJSM%');
                });
        } else {
            $query->where('business_unit_code', $log->business_unit_code)
                ->where(function ($q) use ($log) {
                    $q->where('notes', $log->filename)
                        ->orWhereNull('notes');
                });
        }

        return $query->delete();
    }

    /**
     * Bersihkan baris excel_temp milik satu log tanpa menghapus kategori lain atau upload yang lebih baru.
     *
     * @param  array<int, int>  $excludedLogIds
     */
    protected function cleanupTempImportLogRecords(GlobalIngestionLog $log, array $excludedLogIds = []): int
    {
        $details = is_string($log->details) ? (json_decode($log->details, true) ?: []) : [];
        $periods = is_array($details['periods'] ?? null) ? array_values(array_filter($details['periods'])) : [];
        $entities = is_array($details['entities'] ?? null) ? array_values(array_filter($details['entities'])) : [];
        $categories = is_array($details['categories'] ?? null) ? array_values(array_filter($details['categories'])) : [];
        $reportTypes = is_array($details['report_types'] ?? null) ? array_values(array_filter($details['report_types'])) : [];

        $excluded = array_values(array_unique(array_merge([$log->id], $excludedLogIds)));
        $newerLogs = GlobalIngestionLog::query()
            ->where('business_unit_code', $log->business_unit_code)
            ->where('source_type', 'excel_temp')
            ->where('status', 'success')
            ->where('id', '>', $log->id)
            ->whereNotIn('id', $excluded)
            ->get(['id', 'details']);

        $supersededCategoriesByScope = [];
        $supersededWholeScopes = [];

        foreach ($newerLogs as $newerLog) {
            $newerDetails = is_string($newerLog->details) ? (json_decode($newerLog->details, true) ?: []) : [];
            $newerPeriods = is_array($newerDetails['periods'] ?? null) ? array_values(array_filter($newerDetails['periods'])) : [];
            $newerEntities = is_array($newerDetails['entities'] ?? null) ? array_values(array_filter($newerDetails['entities'])) : [];
            $newerCategories = is_array($newerDetails['categories'] ?? null) ? array_values(array_filter($newerDetails['categories'])) : [];

            if (empty($newerPeriods) || empty($newerEntities)) {
                return 0;
            }

            foreach ($newerPeriods as $np) {
                foreach ($newerEntities as $ne) {
                    $peKey = "{$np}|{$ne}";
                    if (empty($newerCategories)) {
                        $supersededWholeScopes[$peKey] = true;
                    } else {
                        foreach ($newerCategories as $nc) {
                            $supersededCategoriesByScope[$peKey][$nc] = true;
                        }
                    }
                }
            }
        }

        if (empty($periods) || empty($entities)) {
            if ($newerLogs->isNotEmpty()) {
                return 0;
            }

            return GlobalFinancialRecord::query()
                ->where('business_unit_code', $log->business_unit_code)
                ->where('source_type', 'excel_temp')
                ->when(! empty($categories), fn ($q) => $q->whereIn('category', $categories))
                ->when(! empty($reportTypes), fn ($q) => $q->whereIn('report_type', $reportTypes))
                ->delete();
        }

        $deletedCount = 0;

        foreach ($periods as $period) {
            foreach ($entities as $entity) {
                $peKey = "{$period}|{$entity}";
                if (isset($supersededWholeScopes[$peKey])) {
                    continue;
                }

                $blockedCategories = array_keys($supersededCategoriesByScope[$peKey] ?? []);
                $query = GlobalFinancialRecord::query()
                    ->where('business_unit_code', $log->business_unit_code)
                    ->where('source_type', 'excel_temp')
                    ->whereDate('period', $period)
                    ->where('entity_code', $entity)
                    ->when(! empty($reportTypes), fn ($q) => $q->whereIn('report_type', $reportTypes));

                if (! empty($categories)) {
                    $targetCategories = array_values(array_diff($categories, $blockedCategories));
                    if (empty($targetCategories)) {
                        continue;
                    }
                    $query->whereIn('category', $targetCategories);
                } elseif (! empty($blockedCategories)) {
                    $query->whereNotIn('category', $blockedCategories);
                }

                $deletedCount += $query->delete();
            }
        }

        return $deletedCount;
    }

    /**
     * Jalankan sinkronisasi ulang seluruh jurnal eliminasi intercompany otomatis.
     */
    public function syncEliminations(Request $request): RedirectResponse
    {
        if (! ($request->user()?->canManageEliminations() ?? false)) {
            abort(403, 'Akses ditolak: Hanya Super Admin yang dapat mensinkronkan aturan eliminasi.');
        }

        $res = $this->eliminationService->syncAllPeriods();

        return back()->with('success', "Berhasil mensinkronkan {$res['total_eliminations_active']} transaksi eliminasi otomatis di {$res['periods_processed']} periode finansial.");
    }

    /**
     * Aktifkan atau nonaktifkan aturan eliminasi intercompany tertentu.
     */
    public function toggleEliminationRule(Request $request, int $id): RedirectResponse
    {
        if (! ($request->user()?->canManageEliminations() ?? false)) {
            abort(403, 'Akses ditolak: Hanya Super Admin yang dapat mengubah aturan eliminasi.');
        }

        $isActive = $this->eliminationService->toggleRule($id);
        $statusText = $isActive ? 'diaktifkan' : 'dinonaktifkan';

        return back()->with('success', "Aturan eliminasi intercompany berhasil {$statusText} dan seluruh periode telah disinkronkan ulang.");
    }

    /**
     * Simpan / Tambah / Update data akun finansial manual (Hanya unit bersumber Excel).
     */
    public function saveFinancialRecord(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer|exists:global_financial_records,id',
            'business_unit_code' => 'required|string|exists:global_business_units,code',
            'period' => 'required|date',
            'report_type' => 'required|string|in:pnl,balance_sheet',
            'category' => 'required|string|max:50',
            'account_name' => 'required|string|max:255',
            'account_code' => 'nullable|string|max:50',
            'amount' => 'required|numeric',
            'entity_code' => 'nullable|string|max:50',
            'sub_category' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $buCode = $validated['business_unit_code'];
        if (! ($request->user()?->canEditBusinessUnit($buCode) ?? false)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Unit usaha ini bersumber dari database otomatis atau Anda tidak memiliki izin edit.',
                ], 403);
            }

            return back()->with('error', 'Akses ditolak: Unit usaha ini bersumber dari database otomatis atau Anda tidak memiliki izin edit.');
        }

        $formattedPeriod = Carbon::parse($validated['period'])->startOfMonth()->format('Y-m-d');

        if (! empty($validated['id'])) {
            $record = GlobalFinancialRecord::findOrFail($validated['id']);
            if (! ($request->user()?->canEditBusinessUnit($record->business_unit_code) ?? false)) {
                abort(403, 'Akses ditolak.');
            }

            $record->update([
                'amount' => $validated['amount'],
                'account_name' => trim($validated['account_name']),
                'account_code' => $validated['account_code'] ?? $record->account_code,
                'category' => $validated['category'] ?? $record->category,
                'sub_category' => $validated['sub_category'] ?? $record->sub_category,
                'notes' => $validated['notes'] ?? $record->notes,
                'status' => 'active',
            ]);
        } else {
            $entityCode = $validated['entity_code'] ?? null;
            if (! $entityCode) {
                $bu = GlobalBusinessUnit::with('entities')->where('code', $buCode)->first();
                $entityCode = $bu?->entities->first()?->code ?? strtoupper($buCode);
            }

            $record = GlobalFinancialRecord::updateOrCreate(
                [
                    'business_unit_code' => $buCode,
                    'entity_code' => $entityCode,
                    'period' => $formattedPeriod,
                    'report_type' => $validated['report_type'],
                    'category' => $validated['category'],
                    'account_name' => trim($validated['account_name']),
                ],
                [
                    'account_code' => $validated['account_code'] ?? null,
                    'amount' => $validated['amount'],
                    'sub_category' => $validated['sub_category'] ?? null,
                    'source_type' => 'manual',
                    'status' => 'active',
                    'notes' => $validated['notes'] ?? 'Input manual staff FA',
                ]
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Akun finansial berhasil disimpan.',
                'record' => $record,
            ]);
        }

        return back()->with('success', "Akun '{$record->account_name}' berhasil disimpan.");
    }

    /**
     * Hapus baris data akun finansial manual.
     */
    public function deleteFinancialRecord(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $record = GlobalFinancialRecord::findOrFail($id);

        if (! ($request->user()?->canEditBusinessUnit($record->business_unit_code) ?? false)) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
            }

            return back()->with('error', 'Akses ditolak.');
        }

        $accName = $record->account_name;
        $record->delete();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Akun '{$accName}' berhasil dihapus.",
            ]);
        }

        return back()->with('success', "Akun '{$accName}' berhasil dihapus.");
    }

    /**
     * Simpan / Perbarui status penutupan buku (closing) dan catatan periode.
     */
    public function savePeriodNote(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (! ($user?->canEditPeriodNotes() ?? false)) {
            $msg = 'Akses ditolak: Akun Anda hanya memiliki hak akses untuk melihat catatan.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }

            return back()->with('error', $msg);
        }

        $validated = $request->validate([
            'period' => 'required|date',
            'business_unit_code' => 'nullable|string',
            'report_type' => 'required|in:all,pnl,balance_sheet',
            'closing_status' => 'required|in:unclosed,closed,draft',
            'notes' => 'nullable|string|max:5000',
        ]);

        $buCode = $validated['business_unit_code'] ?: 'all';
        $hasNoteAccess = $buCode === 'all'
            ? ($user?->accessibleBusinessUnitCodes() === null)
            : ($user?->canAccessBusinessUnit($buCode) ?? false);

        if (! $hasNoteAccess) {
            $msg = 'Akses ditolak: Anda tidak memiliki wewenang untuk mengubah catatan unit ini.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }

            return back()->with('error', $msg);
        }

        $periodDate = Carbon::parse($validated['period'])->format('Y-m-d');
        $note = GlobalPeriodNote::whereDate('period', $periodDate)
            ->where('business_unit_code', $buCode)
            ->where('report_type', $validated['report_type'])
            ->first();

        if (! $note) {
            $note = new GlobalPeriodNote;
            $note->period = $periodDate;
            $note->business_unit_code = $buCode;
            $note->report_type = $validated['report_type'];
        }

        $note->closing_status = $validated['closing_status'];
        $note->notes = $validated['notes'];
        $note->user_id = $user?->id;
        $note->user_name = $user?->name ?? 'Pengguna';
        $note->save();

        $statusLabel = $note->closing_status_label;
        $msg = "Catatan & status closing periode ({$statusLabel}) berhasil disimpan.";

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'note' => $note,
            ]);
        }

        return back()->with('success', $msg);
    }

    /**
     * Hapus catatan closing periode dan kembalikan ke default strip (-).
     */
    public function deletePeriodNote(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if (! ($user?->canEditPeriodNotes() ?? false)) {
            $msg = 'Akses ditolak: Akun Anda hanya memiliki hak akses untuk melihat catatan.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }

            return back()->with('error', $msg);
        }

        $note = GlobalPeriodNote::findOrFail($id);

        $hasNoteAccess = $note->business_unit_code === 'all'
            ? ($user?->accessibleBusinessUnitCodes() === null)
            : ($user?->canAccessBusinessUnit($note->business_unit_code) ?? false);

        if (! $hasNoteAccess) {
            $msg = 'Akses ditolak: Anda tidak memiliki wewenang untuk menghapus catatan unit ini.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }

            return back()->with('error', $msg);
        }

        $note->delete();
        $msg = 'Catatan periode berhasil dihapus dan dikembalikan ke default (-).';

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $msg]);
        }

        return back()->with('success', $msg);
    }

    /**
     * Halaman Menu Import Sementara (Data Mentahan / Template Universal Running sebelum Closing).
     */
    public function tempImportView(Request $request): View
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            abort(403, 'Akses Ditolak: Fitur import sementara hanya diperuntukkan bagi Super Admin / Developer.');
        }

        $modes = $this->tempImportService->getSupportedModes();
        $excelUnits = GlobalBusinessUnit::with('entities')
            ->where('is_active', true)
            ->where('data_source', 'excel')
            ->orderBy('sort_order')
            ->get();

        $tempLogs = GlobalIngestionLog::query()
            ->where('source_type', 'excel_temp')
            ->latest()
            ->take(25)
            ->get();

        $activeTempPeriods = GlobalFinancialRecord::query()
            ->where(function ($q): void {
                $q->where('source_type', 'excel_temp')
                    ->orWhere(function ($q2): void {
                        $q2->where('status', 'running')
                            ->whereNotIn('source_type', ['database_sync', 'api']);
                    });
            })
            ->selectRaw('business_unit_code, period, report_type, COUNT(*) as row_count, SUM(CASE WHEN category = "revenue" THEN amount ELSE 0 END) as revenue_total')
            ->groupBy('business_unit_code', 'period', 'report_type')
            ->orderByDesc('period')
            ->get();

        return view('finance.temp-import', [
            'modes' => $modes,
            'excelUnits' => $excelUnits,
            'tempLogs' => $tempLogs,
            'activeTempPeriods' => $activeTempPeriods,
        ]);
    }

    /**
     * Terima potongan file Excel berukuran besar secara bertahap (chunked upload).
     */
    public function uploadChunk(Request $request): JsonResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'upload_id' => 'required|uuid',
            'filename' => 'required|string|max:255',
            'chunk_index' => 'required|integer|min:0|max:2000',
            'total_chunks' => 'required|integer|min:1|max:2000',
            'total_size' => 'required|integer|min:1|max:'.ChunkedUploadService::MAX_TOTAL_BYTES,
            'chunk' => 'required|file|max:16384',
        ]);

        try {
            $result = $this->chunkedUploadService->handleChunk(
                (int) ($request->user()?->id ?? 0),
                $validated['upload_id'],
                $validated['filename'],
                (int) $validated['chunk_index'],
                (int) $validated['total_chunks'],
                (int) $validated['total_size'],
                $request->file('chunk')
            );

            return response()->json(array_merge(['success' => true], $result));
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Ambil sumber file Excel untuk endpoint /sync (baik upload langsung maupun hasil chunked upload).
     *
     * @return array{full_path: string, filename: string, is_chunked: bool, chunk_id: ?string}
     */
    protected function resolveSyncExcelSource(Request $request): array
    {
        $chunkId = $request->input('chunked_upload_id');
        if (is_string($chunkId) && $chunkId !== '') {
            $resolved = $this->chunkedUploadService->resolveAssembledFile(
                (int) ($request->user()?->id ?? 0),
                $chunkId
            );

            return [
                'full_path' => $resolved['path'],
                'filename' => $resolved['name'],
                'is_chunked' => true,
                'chunk_id' => $chunkId,
            ];
        }

        $file = $request->file('file');

        return [
            'full_path' => $file->getRealPath(),
            'filename' => $file->getClientOriginalName(),
            'is_chunked' => false,
            'chunk_id' => null,
        ];
    }

    /**
     * Pratinjau & agregasi file mentahan / Template Universal menjadi baris akun sementara tanpa menyimpan ke DB.
     */
    public function previewTempImport(Request $request): JsonResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'mode' => 'required|string|in:kandang,aqua,fmcg,dkk,mohala,sangria,abc,ccod,mjsm,xtrans,universal',
            'business_unit_code' => 'nullable|string|exists:global_business_units,code',
            'period' => 'required|date_format:Y-m',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'filter_period' => 'nullable|boolean',
            'files' => 'required_without:chunked_upload_ids|array',
            'files.*' => 'required|file|extensions:xlsx,xls,xlsm,csv,zip|mimes:xlsx,xls,xlsm,csv,zip,xml,html,txt|max:153600',
            'chunked_upload_ids' => 'required_without:files|array',
            'chunked_upload_ids.*' => 'required|uuid',
        ]);

        @ini_set('memory_limit', '1024M');
        @set_time_limit(300);

        $userId = (int) ($request->user()?->id ?? 0);
        $storedFiles = [];
        $chunkedIds = [];
        try {
            foreach ($request->file('files', []) as $uploaded) {
                $origName = $uploaded->getClientOriginalName();
                $relPath = $uploaded->storeAs('temp_imports', time().'_'.uniqid().'_'.$origName);
                $storedFiles[] = [
                    'rel' => $relPath,
                    'path' => Storage::path($relPath),
                    'name' => $origName,
                ];
            }

            foreach ((array) ($validated['chunked_upload_ids'] ?? []) as $uid) {
                $resolved = $this->chunkedUploadService->resolveAssembledFile($userId, (string) $uid);
                $chunkedIds[] = (string) $uid;
                $storedFiles[] = [
                    'rel' => null,
                    'path' => $resolved['path'],
                    'name' => $resolved['name'],
                ];
            }

            if (empty($storedFiles)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Minimal satu berkas Excel harus dipilih.',
                ], 422);
            }

            $preview = $this->tempImportService->previewTempImport(
                $validated['mode'],
                array_map(fn (array $f): array => ['path' => $f['path'], 'name' => $f['name']], $storedFiles),
                [
                    'business_unit_code' => $validated['business_unit_code'] ?? '',
                    'period' => $validated['period'],
                    'date_from' => $validated['date_from'] ?? null,
                    'date_to' => $validated['date_to'] ?? null,
                    'filter_period' => $request->boolean('filter_period', false),
                ]
            );

            return response()->json([
                'success' => true,
                'preview' => $preview,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } finally {
            foreach ($storedFiles as $sf) {
                if (! empty($sf['rel'])) {
                    Storage::delete($sf['rel']);
                }
            }
            foreach ($chunkedIds as $uid) {
                $this->chunkedUploadService->cleanupUpload($userId, $uid);
            }
        }
    }

    /**
     * Simpan baris pratinjau sementara ke database sebagai status 'running'.
     */
    public function commitTempImport(Request $request): JsonResponse
    {
        if (! ($request->user()?->canAccessSyncMenu() ?? true)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'business_unit_code' => 'required|string|exists:global_business_units,code',
            'filename_label' => 'required|string|max:2000',
            'mode' => 'nullable|string|max:50',
            'records' => 'required|array|min:1',
            'records.*.business_unit_code' => 'nullable|string|exists:global_business_units,code',
            'records.*.entity_code' => 'required|string|max:50',
            'records.*.period' => 'required|date',
            'records.*.report_type' => 'required|string|in:pnl,balance_sheet',
            'records.*.category' => 'required|string|max:50',
            'records.*.account_code' => 'nullable|string|max:50',
            'records.*.account_name' => 'required|string|max:255',
            'records.*.amount' => 'required|numeric',
            'records.*.notes' => 'nullable|string|max:500',
        ]);

        try {
            $res = $this->tempImportService->commitTempRecords(
                $validated['business_unit_code'],
                $validated['records'],
                $validated['filename_label'],
                ['mode' => $validated['mode'] ?? 'temp']
            );

            return response()->json([
                'success' => true,
                'message' => "Berhasil menyimpan {$res['records_inserted']} akun sementara (status: running) untuk unit ".strtoupper($validated['business_unit_code']).'.',
                'result' => $res,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
