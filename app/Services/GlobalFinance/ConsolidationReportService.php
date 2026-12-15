<?php

namespace App\Services\GlobalFinance;

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use App\Models\GlobalFinancialRecord;
use App\Models\GlobalPeriodNote;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ConsolidationReportService
{
    public function __construct(
        public IntercompanyEliminationService $eliminationService
    ) {}

    /**
     * Ambil daftar semua periode yang tersedia dalam database, diurutkan dari terbaru.
     * Dapat difilter menurut hak akses unit, tipe laporan, atau unit bisnis spesifik.
     *
     * @param  array<string>|null  $allowedBuCodes
     * @return array<int, string>
     */
    public function getAvailablePeriods(?array $allowedBuCodes = null, ?string $reportType = null, ?string $businessUnitCode = null): array
    {
        if ($allowedBuCodes !== null && empty($allowedBuCodes)) {
            return [];
        }

        if ($businessUnitCode !== null && $allowedBuCodes !== null && ! in_array($businessUnitCode, $allowedBuCodes, true)) {
            return [];
        }

        return GlobalFinancialRecord::query()
            ->when($businessUnitCode !== null, fn ($q) => $q->where('business_unit_code', $businessUnitCode))
            ->when($businessUnitCode === null && $allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->when($reportType !== null, fn ($q) => $q->where('report_type', $reportType))
            ->select('period')
            ->distinct()
            ->orderBy('period', 'desc')
            ->pluck('period')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Pilih periode default terbaik untuk tampilan Global/Konsolidasi:
     * menghindari bulan berjalan yang baru terisi sebagian kecil unit (mis. 1-2 unit DB).
     *
     * @param  array<int, string>  $availablePeriods
     * @param  array<string>|null  $allowedBuCodes
     */
    public function getDefaultConsolidatedPeriod(array $availablePeriods, ?array $allowedBuCodes = null, ?string $reportType = null): ?string
    {
        if (empty($availablePeriods)) {
            return null;
        }

        if (count($availablePeriods) === 1) {
            return $availablePeriods[0];
        }

        $countsByPeriod = GlobalFinancialRecord::query()
            ->when($reportType !== null, fn ($q) => $q->where('report_type', $reportType))
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->whereIn('period', $availablePeriods)
            ->selectRaw('period, COUNT(DISTINCT business_unit_code) as unit_count')
            ->groupBy('period')
            ->pluck('unit_count', 'period')
            ->mapWithKeys(fn ($count, $p) => [Carbon::parse($p)->format('Y-m-d') => (int) $count]);

        $maxUnits = $countsByPeriod->max() ?: 0;
        $threshold = max(1, (int) ceil($maxUnits * 0.5));

        foreach ($availablePeriods as $period) {
            if (($countsByPeriod->get($period) ?? 0) >= $threshold) {
                return $period;
            }
        }

        return $availablePeriods[0];
    }

    /**
     * Ambil daftar kode unit bisnis yang memiliki data pada periode dan tipe laporan tertentu.
     *
     * @param  array<string>|null  $allowedBuCodes
     * @return array<int, string>
     */
    public function getUnitsWithPeriod(string $period, string $reportType, ?array $allowedBuCodes = null): array
    {
        if ($allowedBuCodes !== null && empty($allowedBuCodes)) {
            return [];
        }

        return GlobalFinancialRecord::query()
            ->where('period', $period)
            ->where('report_type', $reportType)
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->distinct()
            ->pluck('business_unit_code')
            ->all();
    }

    /**
     * Susun opsi dropdown periode per konteks unit & role user:
     * - Bulan yang memiliki data finansial selalu tampil dan menjadi default terpilih.
     * - Bulan kosong yang sudah memiliki catatan periode (GlobalPeriodNote) tampil untuk semua user (termasuk Direksi).
     * - Bulan terbaru Global yang masih kosong tanpa catatan hanya tampil untuk FA & Super Admin agar dapat mengisi catatan/data manual.
     *
     * @param  array<string>|null  $allowedBuCodes
     * @return array{
     *     options: array<int, array{period: string, label: string, has_data: bool, has_note: bool}>,
     *     periods: array<int, string>,
     *     default_period: ?string
     * }
     */
    public function getSelectablePeriodOptions(?array $allowedBuCodes, string $reportType, ?string $businessUnitCode, bool $includeEmptyDrafts): array
    {
        $populatedPeriods = $this->getAvailablePeriods($allowedBuCodes, $reportType, $businessUnitCode);
        if (empty($populatedPeriods) && $businessUnitCode === null) {
            $populatedPeriods = $this->getAvailablePeriods($allowedBuCodes);
        }

        $noteBuCode = $businessUnitCode ?: 'all';
        $notedPeriods = GlobalPeriodNote::query()
            ->where('business_unit_code', $noteBuCode)
            ->whereIn('report_type', [$reportType, 'all'])
            ->pluck('period')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();

        $draftPeriods = [];
        if ($includeEmptyDrafts && $businessUnitCode !== null) {
            $globalPeriods = $this->getAvailablePeriods(null, $reportType, null);
            if (empty($globalPeriods)) {
                $globalPeriods = $this->getAvailablePeriods(null);
            }

            if (! empty($populatedPeriods)) {
                $newestPopulated = $populatedPeriods[0];
                $draftPeriods = array_values(array_filter(
                    $globalPeriods,
                    fn (string $p): bool => $p > $newestPopulated
                ));
            } else {
                $draftPeriods = array_slice($globalPeriods, 0, 3);
            }
        }

        $allPeriods = collect($populatedPeriods)
            ->merge($notedPeriods)
            ->merge($draftPeriods)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $populatedLookup = array_flip($populatedPeriods);
        $notedLookup = array_flip($notedPeriods);

        $finalPeriods = [];
        if (! empty($populatedPeriods)) {
            $finalPeriods = GlobalFinancialRecord::query()
                ->when($businessUnitCode !== null, fn ($q) => $q->where('business_unit_code', $businessUnitCode))
                ->when($businessUnitCode === null && $allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
                ->where('report_type', $reportType)
                ->where('source_type', '!=', 'excel_temp')
                ->where(function ($q): void {
                    $q->where('status', '!=', 'running')
                        ->orWhereIn('source_type', ['database_sync', 'api']);
                })
                ->select('period')
                ->distinct()
                ->pluck('period')
                ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
                ->unique()
                ->values()
                ->all();
        }
        $finalLookup = array_flip($finalPeriods);

        $options = array_map(function (string $period) use ($populatedLookup, $notedLookup, $finalLookup): array {
            $hasData = isset($populatedLookup[$period]);
            $hasNote = isset($notedLookup[$period]);
            $isRunningOnly = $hasData && ! isset($finalLookup[$period]);
            $baseLabel = Carbon::parse($period)->translatedFormat('F Y');

            if ($isRunningOnly) {
                $label = $baseLabel.' (Sementara)';
            } elseif ($hasData) {
                $label = $baseLabel;
            } elseif ($hasNote) {
                $label = $baseLabel.' (Ada Catatan)';
            } else {
                $label = $baseLabel.' (Kosong / Catatan)';
            }

            return [
                'period' => $period,
                'label' => $label,
                'has_data' => $hasData,
                'has_note' => $hasNote,
                'is_running' => $isRunningOnly,
            ];
        }, $allPeriods);

        if ($businessUnitCode !== null) {
            $defaultPeriod = $populatedPeriods[0] ?? ($notedPeriods[0] ?? ($allPeriods[0] ?? null));
        } else {
            $defaultPeriod = $this->getDefaultConsolidatedPeriod($populatedPeriods, $allowedBuCodes, $reportType)
                ?? ($allPeriods[0] ?? null);
        }

        return [
            'options' => $options,
            'periods' => $allPeriods,
            'default_period' => $defaultPeriod,
        ];
    }

    /**
     * Ambil metadata semua Unit Bisnis & Entitas untuk filter UI.
     */
    public function getBusinessUnitsWithEntities(): array
    {
        return GlobalBusinessUnit::with(['entities' => function ($q) {
            $q->orderBy('sort_order');
        }])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->toArray();
    }

    /**
     * Dashboard Summary Eksekutif untuk periode tertentu.
     *
     * @param  array<string>|null  $allowedBuCodes
     */
    public function getDashboardSummary(?string $period = null, ?array $allowedBuCodes = null): array
    {
        if (! $period) {
            $latest = GlobalFinancialRecord::query()
                ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
                ->max('period');
            $period = $latest ? Carbon::parse($latest)->format('Y-m-d') : '2026-07-01';
        }

        $records = GlobalFinancialRecord::query()
            ->where('period', $period)
            ->where('report_type', 'pnl')
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->get();

        $revTotal = (float) $records->where('category', 'revenue')->sum('amount');
        $cogsTotal = (float) $records->where('category', 'cogs')->sum('amount');
        $gpTotal = $revTotal - $cogsTotal;
        $opexTotal = (float) $records->where('category', 'opex')->sum('amount');
        $opProfit = $gpTotal - $opexTotal;
        $otherInc = (float) $records->where('category', 'other_income')->sum('amount');
        $otherExp = (float) $records->where('category', 'other_expense')->sum('amount');
        $netProfit = $opProfit + $otherInc - $otherExp;

        $gpMargin = $revTotal > 0 ? round(($gpTotal / $revTotal) * 100, 2) : 0;
        $netMargin = $revTotal > 0 ? round(($netProfit / $revTotal) * 100, 2) : 0;
        $opexRatio = $revTotal > 0 ? round(($opexTotal / $revTotal) * 100, 2) : 0;

        // Breakdown per Unit Bisnis (sembunyikan unit yang belum punya data P&L di periode ini, catat ke missing_business_units)
        $bus = GlobalBusinessUnit::with('entities')
            ->where('is_active', true)
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('code', $allowedBuCodes))
            ->orderBy('sort_order')
            ->get();
        $latestPeriodsByBu = GlobalFinancialRecord::query()
            ->where('report_type', 'pnl')
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->selectRaw('business_unit_code, MAX(period) as latest_period')
            ->groupBy('business_unit_code')
            ->pluck('latest_period', 'business_unit_code');
        $byBusinessUnit = [];
        $missingBusinessUnits = [];

        foreach ($bus as $bu) {
            $buRecs = $records->where('business_unit_code', $bu->code);
            if ($buRecs->isEmpty()) {
                $latestBuPeriod = $latestPeriodsByBu->get($bu->code);
                $missingBusinessUnits[] = [
                    'code' => $bu->code,
                    'name' => $bu->name,
                    'latest_period' => $latestBuPeriod ? Carbon::parse($latestBuPeriod)->format('Y-m-d') : null,
                    'latest_period_label' => $latestBuPeriod ? Carbon::parse($latestBuPeriod)->translatedFormat('M Y') : null,
                    'status_label' => $latestBuPeriod
                        ? 'terakhir '.Carbon::parse($latestBuPeriod)->translatedFormat('M Y')
                        : 'belum ada laporan',
                ];

                continue;
            }

            $bRev = (float) $buRecs->where('category', 'revenue')->sum('amount');
            $bCogs = (float) $buRecs->where('category', 'cogs')->sum('amount');
            $bGp = $bRev - $bCogs;
            $bOpex = (float) $buRecs->where('category', 'opex')->sum('amount');
            $bNet = $bGp - $bOpex + (float) $buRecs->where('category', 'other_income')->sum('amount') - (float) $buRecs->where('category', 'other_expense')->sum('amount');

            $byBusinessUnit[] = [
                'code' => $bu->code,
                'name' => $bu->name,
                'color' => $bu->color,
                'icon' => $bu->icon,
                'revenue' => $bRev,
                'cogs' => $bCogs,
                'gross_profit' => $bGp,
                'gross_margin' => $bRev > 0 ? round(($bGp / $bRev) * 100, 2) : 0,
                'opex' => $bOpex,
                'net_profit' => $bNet,
                'net_margin' => $bRev > 0 ? round(($bNet / $bRev) * 100, 2) : 0,
                'is_running' => $this->hasRunningTempRecords($buRecs),
            ];
        }

        // Tren 12 Bulan Terakhir untuk Grup
        $trendPeriods = GlobalFinancialRecord::query()
            ->where('report_type', 'pnl')
            ->where('period', '<=', $period)
            ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
            ->select('period')
            ->distinct()
            ->orderBy('period', 'desc')
            ->limit(12)
            ->pluck('period')
            ->reverse()
            ->values();

        $monthlyTrends = [];
        foreach ($trendPeriods as $tp) {
            $tpStr = Carbon::parse($tp)->format('Y-m-d');
            $mRecs = GlobalFinancialRecord::query()
                ->where('period', $tpStr)
                ->where('report_type', 'pnl')
                ->when($allowedBuCodes !== null, fn ($q) => $q->whereIn('business_unit_code', $allowedBuCodes))
                ->get();

            $mRev = (float) $mRecs->where('category', 'revenue')->sum('amount');
            $mCogs = (float) $mRecs->where('category', 'cogs')->sum('amount');
            $mOpex = (float) $mRecs->where('category', 'opex')->sum('amount');
            $mOther = (float) $mRecs->where('category', 'other_income')->sum('amount') - (float) $mRecs->where('category', 'other_expense')->sum('amount');
            $mNet = ($mRev - $mCogs) - $mOpex + $mOther;

            $mGp = $mRev - $mCogs;

            $monthlyTrends[] = [
                'period' => $tpStr,
                'label' => Carbon::parse($tp)->translatedFormat('M Y'),
                'revenue' => $mRev,
                'cogs' => $mCogs,
                'gross_profit' => $mGp,
                'opex' => $mOpex,
                'net_profit' => $mNet,
            ];
        }

        // Ranking Entitas/Cabang
        $entityRankings = [];
        $entities = GlobalEntity::with('businessUnit')->where('is_active', true)->get();
        foreach ($entities as $ent) {
            $eRecs = $records->where('entity_code', $ent->code);
            $eRev = (float) $eRecs->where('category', 'revenue')->sum('amount');
            if ($eRev <= 0) {
                continue;
            }

            $eCogs = (float) $eRecs->where('category', 'cogs')->sum('amount');
            $eGp = $eRev - $eCogs;
            $eOpex = (float) $eRecs->where('category', 'opex')->sum('amount');
            $eNet = $eGp - $eOpex + (float) $eRecs->where('category', 'other_income')->sum('amount') - (float) $eRecs->where('category', 'other_expense')->sum('amount');

            $entityRankings[] = [
                'entity_code' => $ent->code,
                'name' => $ent->name,
                'business_unit' => $ent->businessUnit->name ?? '-',
                'revenue' => $eRev,
                'gross_profit' => $eGp,
                'gross_margin' => $eRev > 0 ? round(($eGp / $eRev) * 100, 2) : 0,
                'opex' => $eOpex,
                'net_profit' => $eNet,
                'net_margin' => $eRev > 0 ? round(($eNet / $eRev) * 100, 2) : 0,
            ];
        }

        usort($entityRankings, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        return [
            'period' => $period,
            'period_label' => Carbon::parse($period)->translatedFormat('F Y'),
            'kpis' => [
                'revenue' => $revTotal,
                'cogs' => $cogsTotal,
                'gross_profit' => $gpTotal,
                'gross_margin_percentage' => $gpMargin,
                'opex' => $opexTotal,
                'opex_ratio' => $opexRatio,
                'operating_profit' => $opProfit,
                'net_profit' => $netProfit,
                'net_margin_percentage' => $netMargin,
            ],
            'by_business_unit' => $byBusinessUnit,
            'missing_business_units' => $missingBusinessUnits,
            'monthly_trends' => $monthlyTrends,
            'entity_rankings' => $entityRankings,
        ];
    }

    /**
     * Laporan Laba Rugi Komparatif Lengkap (Consolidated P&L Statement).
     */
    public function getConsolidatedPnl(string $period, ?string $buCode = null, ?string $entityCode = null): array
    {
        $prevPeriod = Carbon::parse($period)->subMonth()->format('Y-m-d');

        $queryCur = GlobalFinancialRecord::query()
            ->whereDate('period', $period)
            ->where('report_type', 'pnl');

        $queryPrev = GlobalFinancialRecord::query()
            ->whereDate('period', $prevPeriod)
            ->where('report_type', 'pnl');

        if ($buCode) {
            $queryCur->where('business_unit_code', $buCode);
            $queryPrev->where('business_unit_code', $buCode);
        }

        if ($entityCode) {
            $queryCur->where('entity_code', $entityCode);
            $queryPrev->where('entity_code', $entityCode);
        }

        $curRecs = $queryCur->get();
        $prevRecs = $queryPrev->get();

        // Bangun Laporan Terstruktur
        $categories = [
            'revenue' => 'PENDAPATAN USAHA (REVENUE)',
            'cogs' => 'HARGA POKOK PENJUALAN (COGS)',
            'opex' => 'BEBAN OPERASIONAL (OPERATING EXPENSES)',
            'other_income' => 'PENDAPATAN DILUAR USAHA',
            'other_expense' => 'BEBAN DILUAR USAHA',
        ];

        $reportSections = [];
        foreach ($categories as $catKey => $catTitle) {
            $items = [];
            // Kelompokkan akun berdasarkan nama yang dinormalisasi (cegah duplikat baris akibat selisih spasi)
            $curCatRecs = $curRecs->where('category', $catKey);
            $prevCatRecs = $prevRecs->where('category', $catKey);
            $curGrouped = $curCatRecs->groupBy(fn ($r): string => $this->normalizeAccountNameKey((string) $r->account_name));
            $prevGrouped = $prevCatRecs->groupBy(fn ($r): string => $this->normalizeAccountNameKey((string) $r->account_name));
            $accountKeys = $curGrouped->keys()->merge($prevGrouped->keys())->unique();

            $subtotalCur = 0;
            $subtotalPrev = 0;

            foreach ($accountKeys as $accKey) {
                $matchedCur = $curGrouped->get($accKey, collect());
                $matchedPrev = $prevGrouped->get($accKey, collect());
                $curAmount = (float) $matchedCur->sum('amount');
                $prevAmount = (float) $matchedPrev->sum('amount');

                $firstRec = $matchedCur->first() ?? $matchedPrev->first();
                $accCode = $firstRec->account_code ?? null;
                $displayName = trim((string) (preg_replace('/\s+/', ' ', (string) ($firstRec->account_name ?? '')) ?? ''));
                $buCodeOfItem = $firstRec->business_unit_code ?? null;

                $variance = $curAmount - $prevAmount;
                $growthPct = $prevAmount != 0 ? round(($variance / abs($prevAmount)) * 100, 2) : ($curAmount != 0 ? 100 : 0);

                $items[] = [
                    'record_id' => $matchedCur->first()?->id,
                    'account_code' => $accCode,
                    'account_name' => $displayName,
                    'category' => $catKey,
                    'business_unit_code' => $buCodeOfItem,
                    'entity_code' => $firstRec?->entity_code,
                    'source_type' => $matchedCur->first()?->source_type,
                    'status' => $matchedCur->first()?->status,
                    'is_running' => $this->hasRunningTempRecords($matchedCur),
                    'current_amount' => $curAmount,
                    'previous_amount' => $prevAmount,
                    'variance' => $variance,
                    'growth_pct' => $growthPct,
                ];

                $subtotalCur += $curAmount;
                $subtotalPrev += $prevAmount;
            }

            usort($items, fn ($a, $b) => $b['current_amount'] <=> $a['current_amount']);

            $subVar = $subtotalCur - $subtotalPrev;
            $subGrowth = $subtotalPrev != 0 ? round(($subVar / abs($subtotalPrev)) * 100, 2) : 0;

            $reportSections[$catKey] = [
                'title' => $catTitle,
                'items' => $items,
                'subtotal_current' => $subtotalCur,
                'subtotal_previous' => $subtotalPrev,
                'variance' => $subVar,
                'growth_pct' => $subGrowth,
            ];
        }

        // Kalkulasi Summary
        $revCur = $reportSections['revenue']['subtotal_current'];
        $revPrev = $reportSections['revenue']['subtotal_previous'];
        $cogsCur = $reportSections['cogs']['subtotal_current'];
        $cogsPrev = $reportSections['cogs']['subtotal_previous'];
        $gpCur = $revCur - $cogsCur;
        $gpPrev = $revPrev - $cogsPrev;
        $opexCur = $reportSections['opex']['subtotal_current'];
        $opexPrev = $reportSections['opex']['subtotal_previous'];
        $opProfitCur = $gpCur - $opexCur;
        $opProfitPrev = $gpPrev - $opexPrev;
        $otherIncCur = $reportSections['other_income']['subtotal_current'];
        $otherIncPrev = $reportSections['other_income']['subtotal_previous'];
        $otherExpCur = $reportSections['other_expense']['subtotal_current'];
        $otherExpPrev = $reportSections['other_expense']['subtotal_previous'];
        $netCur = $opProfitCur + $otherIncCur - $otherExpCur;
        $netPrev = $opProfitPrev + $otherIncPrev - $otherExpPrev;

        // Tren 12 Bulan Terakhir untuk Filter P&L
        $trendPeriods = GlobalFinancialRecord::query()
            ->where('report_type', 'pnl')
            ->where('period', '<=', $period)
            ->select('period')
            ->distinct()
            ->orderBy('period', 'desc')
            ->limit(12)
            ->pluck('period')
            ->reverse()
            ->values();

        $pnlTrends = [];
        foreach ($trendPeriods as $tp) {
            $tpStr = Carbon::parse($tp)->format('Y-m-d');
            $tQuery = GlobalFinancialRecord::query()
                ->where('period', $tpStr)
                ->where('report_type', 'pnl');

            if ($buCode) {
                $tQuery->where('business_unit_code', $buCode);
            }
            if ($entityCode) {
                $tQuery->where('entity_code', $entityCode);
            }
            $tRecs = $tQuery->get();

            $tRev = (float) $tRecs->where('category', 'revenue')->sum('amount');
            $tCogs = (float) $tRecs->where('category', 'cogs')->sum('amount');
            $tOpex = (float) $tRecs->where('category', 'opex')->sum('amount');
            $tNet = ($tRev - $tCogs) - $tOpex;

            $pnlTrends[] = [
                'period' => $tpStr,
                'label' => Carbon::parse($tp)->translatedFormat('M Y'),
                'revenue' => $tRev,
                'cogs' => $tCogs,
                'gross_profit' => $tRev - $tCogs,
                'opex' => $tOpex,
                'net_profit' => $tNet,
            ];
        }

        // Breakdown Kontribusi per Unit Bisnis untuk Periode Ini
        $bus = GlobalBusinessUnit::with('entities')->where('is_active', true)->orderBy('sort_order')->get();
        $byBusinessUnit = [];

        foreach ($bus as $bu) {
            $buRecs = $curRecs->where('business_unit_code', $bu->code);
            $bRev = (float) $buRecs->where('category', 'revenue')->sum('amount');
            $bCogs = (float) $buRecs->where('category', 'cogs')->sum('amount');
            $bGp = $bRev - $bCogs;
            $bOpex = (float) $buRecs->where('category', 'opex')->sum('amount');
            $bOther = (float) $buRecs->where('category', 'other_income')->sum('amount') - (float) $buRecs->where('category', 'other_expense')->sum('amount');
            $bNet = $bGp - $bOpex + $bOther;

            $byBusinessUnit[] = [
                'code' => $bu->code,
                'name' => $bu->name,
                'color' => $bu->color,
                'icon' => $bu->icon,
                'revenue' => $bRev,
                'cogs' => $bCogs,
                'gross_profit' => $bGp,
                'gross_margin' => $bRev > 0 ? round(($bGp / $bRev) * 100, 2) : 0,
                'opex' => $bOpex,
                'net_profit' => $bNet,
                'net_margin' => $bRev > 0 ? round(($bNet / $bRev) * 100, 2) : 0,
                'is_running' => $this->hasRunningTempRecords($buRecs),
            ];
        }

        // Breakdown Kontribusi per Entitas / Cabang jika Unit Bisnis dipilih
        $byEntity = [];
        if ($buCode && empty($entityCode)) {
            $pnlEntityCodes = GlobalFinancialRecord::where('business_unit_code', $buCode)
                ->where('report_type', 'pnl')
                ->distinct()
                ->pluck('entity_code')
                ->all();

            $buEntities = GlobalEntity::whereHas('businessUnit', fn ($q) => $q->where('code', $buCode))
                ->when(! empty($pnlEntityCodes), fn ($q) => $q->whereIn('code', $pnlEntityCodes))
                ->orderBy('sort_order')
                ->get();

            foreach ($buEntities as $ent) {
                $eRecs = $curRecs->where('entity_code', $ent->code);
                $eRev = (float) $eRecs->where('category', 'revenue')->sum('amount');
                $eCogs = (float) $eRecs->where('category', 'cogs')->sum('amount');
                $eGp = $eRev - $eCogs;
                $eOpex = (float) $eRecs->where('category', 'opex')->sum('amount');
                $eOther = (float) $eRecs->where('category', 'other_income')->sum('amount') - (float) $eRecs->where('category', 'other_expense')->sum('amount');
                $eNet = $eGp - $eOpex + $eOther;

                $byEntity[] = [
                    'code' => $ent->code,
                    'name' => $ent->name,
                    'location' => $ent->location,
                    'group' => str_starts_with($ent->code, 'CCOD') ? 'ccod' : 'depo',
                    'color' => $ent->businessUnit->color ?? '#d97706',
                    'revenue' => $eRev,
                    'cogs' => $eCogs,
                    'gross_profit' => $eGp,
                    'gross_margin' => $eRev > 0 ? round(($eGp / $eRev) * 100, 2) : 0,
                    'opex' => $eOpex,
                    'other' => $eOther,
                    'net_profit' => $eNet,
                    'net_margin' => $eRev > 0 ? round(($eNet / $eRev) * 100, 2) : 0,
                    'record_count' => $eRecs->count(),
                ];
            }
        }

        $runningUnits = collect($byBusinessUnit)
            ->filter(fn (array $b): bool => $b['is_running'])
            ->pluck('name')
            ->values()
            ->all();
        $hasRunningData = $this->hasRunningTempRecords($curRecs);

        return [
            'period' => $period,
            'period_label' => Carbon::parse($period)->translatedFormat('F Y'),
            'previous_period_label' => Carbon::parse($prevPeriod)->translatedFormat('F Y'),
            'has_running_data' => $hasRunningData,
            'running_units' => $runningUnits,
            'filters' => [
                'business_unit_code' => $buCode,
                'entity_code' => $entityCode,
            ],
            'sections' => $reportSections,
            'by_business_unit' => $byBusinessUnit,
            'by_entity' => $byEntity,
            'summary' => [
                'gross_profit_current' => $gpCur,
                'gross_profit_previous' => $gpPrev,
                'operating_profit_current' => $opProfitCur,
                'operating_profit_previous' => $opProfitPrev,
                'net_profit_current' => $netCur,
                'net_profit_previous' => $netPrev,
                'net_profit_variance' => $netCur - $netPrev,
                'net_profit_growth' => $netPrev != 0 ? round((($netCur - $netPrev) / abs($netPrev)) * 100, 2) : 0,
            ],
            'monthly_trends' => $pnlTrends,
        ];
    }

    /**
     * Laporan Neraca Konsolidasi (Consolidated Balance Sheet).
     */
    public function getConsolidatedBalanceSheet(string $period, ?string $buCode = null, ?string $entityCode = null): array
    {
        $query = GlobalFinancialRecord::query()
            ->whereDate('period', $period)
            ->where('report_type', 'balance_sheet');

        if ($buCode) {
            if ($buCode === 'ccod') {
                $hasCcodBs = GlobalFinancialRecord::query()
                    ->whereDate('period', $period)
                    ->where('report_type', 'balance_sheet')
                    ->where('business_unit_code', 'ccod')
                    ->exists();

                if (! $hasCcodBs) {
                    $query->where('business_unit_code', 'abc');
                } else {
                    $query->where('business_unit_code', 'ccod');
                }
            } else {
                $query->where('business_unit_code', $buCode);
            }
        }
        if ($entityCode) {
            $query->where('entity_code', $entityCode);
        }

        $records = $query->get();

        $hasOfficialData = $records->contains(fn ($r) => in_array($r->source_type, ['excel_upload', 'database_sync', 'api']) && ($r->status ?? 'final') !== 'running');
        $hasTempData = $this->hasRunningTempRecords($records);
        $hasManualData = $records->contains(fn ($r) => $r->source_type === 'manual');
        $isSkeleton = false;

        // Ambil daftar saran nama akun untuk dropdown / datalist
        $accountSuggestions = GlobalFinancialRecord::query()
            ->where('report_type', 'balance_sheet')
            ->when($buCode, fn ($q) => $q->where('business_unit_code', $buCode))
            ->distinct()
            ->pluck('account_name')
            ->sort()
            ->values()
            ->all();

        $hasFullTempBs = $hasTempData
            && $records->contains('category', 'asset')
            && $records->contains('category', 'liability')
            && $records->contains('category', 'equity');

        // Jika unit bisnis spesifik dipilih dan belum ada Neraca resmi/sementara penuh, tampilkan master template skeleton
        if ($buCode && ! $hasOfficialData && ! $hasFullTempBs) {
            // Ambil semua akun neraca unik yang pernah dicatat oleh unit bisnis ini (abaikan sel rumus lawas yang diawali '=')
            $skeletonAccountsQuery = GlobalFinancialRecord::query()
                ->where('business_unit_code', $buCode)
                ->where('report_type', 'balance_sheet')
                ->where('account_name', 'not like', '=%');

            if ($entityCode) {
                $skeletonAccountsQuery->where('entity_code', $entityCode);
            }

            $skeletonAccounts = $skeletonAccountsQuery
                ->select('category', 'account_name', 'account_code', 'sub_category')
                ->distinct()
                ->orderBy('category')
                ->orderBy('account_code')
                ->orderBy('account_name')
                ->get();

            // Jika belum ada riwayat sama sekali untuk unit ini, sediakan akun standar default
            if ($skeletonAccounts->isEmpty()) {
                $skeletonAccounts = collect([
                    (object) ['category' => 'asset', 'account_code' => '1101', 'account_name' => 'Kas dan Setara Kas', 'sub_category' => 'Aktiva Lancar'],
                    (object) ['category' => 'asset', 'account_code' => '1102', 'account_name' => 'Piutang Usaha', 'sub_category' => 'Aktiva Lancar'],
                    (object) ['category' => 'asset', 'account_code' => '1103', 'account_name' => 'Persediaan Barang', 'sub_category' => 'Aktiva Lancar'],
                    (object) ['category' => 'asset', 'account_code' => '1201', 'account_name' => 'Aktiva Tetap', 'sub_category' => 'Aktiva Tetap'],
                    (object) ['category' => 'liability', 'account_code' => '2101', 'account_name' => 'Hutang Usaha', 'sub_category' => 'Kewajiban Lancar'],
                    (object) ['category' => 'liability', 'account_code' => '2102', 'account_name' => 'Hutang Biaya / Akrual', 'sub_category' => 'Kewajiban Lancar'],
                    (object) ['category' => 'equity', 'account_code' => '3101', 'account_name' => 'Modal Disetor / Saham', 'sub_category' => 'Ekuitas'],
                    (object) ['category' => 'equity', 'account_code' => '3201', 'account_name' => 'Laba Ditahan (Retained Earnings)', 'sub_category' => 'Ekuitas'],
                ]);
            }

            $isSkeleton = $records->isEmpty();
            $existingByName = $records->groupBy(fn ($r): string => strtolower($r->category).'_'.$this->normalizeAccountNameKey((string) $r->account_name));

            $merged = collect();

            foreach ($skeletonAccounts as $skel) {
                $key = strtolower($skel->category).'_'.$this->normalizeAccountNameKey((string) $skel->account_name);
                if ($existingByName->has($key)) {
                    foreach ($existingByName->get($key) as $matchedRec) {
                        $merged->push($matchedRec);
                    }
                    $existingByName->forget($key);
                } else {
                    $merged->push((object) [
                        'id' => null,
                        'period' => $period,
                        'business_unit_code' => $buCode,
                        'entity_code' => $entityCode ?? strtoupper($buCode),
                        'report_type' => 'balance_sheet',
                        'category' => $skel->category,
                        'sub_category' => $skel->sub_category,
                        'account_code' => $skel->account_code,
                        'account_name' => $skel->account_name,
                        'amount' => 0.0,
                        'source_type' => 'skeleton',
                        'is_skeleton' => true,
                    ]);
                }
            }

            // Tambahkan akun manual tambahan yang mungkin dibuat baru oleh user dan belum ada di skeleton historis
            foreach ($existingByName as $unmatchedGroup) {
                foreach ($unmatchedGroup as $extraRec) {
                    $merged->push($extraRec);
                }
            }

            $records = $merged;
        }

        $assetItems = $records->where('category', 'asset')->values();
        $liabilityItems = $records->where('category', 'liability')->values();
        $equityItems = $records->where('category', 'equity')->values();

        $totalAssets = (float) $assetItems->sum('amount');
        $totalLiab = (float) $liabilityItems->sum('amount');
        $totalEquity = (float) $equityItems->sum('amount');

        // Eliminasi Intercompany (Otomatis tersinkronisasi berbasis aturan aktif)
        $eliminations = $this->eliminationService->syncEliminationsForPeriod($period);
        $eliminationAmount = (float) $eliminations->sum('amount');
        $rules = $this->eliminationService->getRules();

        $tempUnitCodes = $records
            ->filter(fn ($r): bool => $this->isRunningTempRecord($r))
            ->pluck('business_unit_code')
            ->unique()
            ->values()
            ->all();
        $runningUnits = ! empty($tempUnitCodes)
            ? GlobalBusinessUnit::query()
                ->whereIn('code', $tempUnitCodes)
                ->orderBy('sort_order')
                ->pluck('name')
                ->values()
                ->all()
            : [];

        return [
            'period' => $period,
            'period_label' => Carbon::parse($period)->translatedFormat('F Y'),
            'has_official_data' => $hasOfficialData,
            'has_temp_data' => $hasTempData,
            'running_units' => $runningUnits,
            'has_manual_data' => $hasManualData,
            'is_skeleton' => $isSkeleton,
            'account_suggestions' => $accountSuggestions,
            'assets' => [
                'items' => $assetItems,
                'total' => $totalAssets,
            ],
            'liabilities' => [
                'items' => $liabilityItems,
                'total' => $totalLiab,
            ],
            'equity' => [
                'items' => $equityItems,
                'total' => $totalEquity,
            ],
            'eliminations' => [
                'items' => $eliminations,
                'total_elimination' => $eliminationAmount,
                'rules' => $rules,
            ],
            'total_liabilities_and_equity' => $totalLiab + $totalEquity,
            'is_balanced' => abs($totalAssets - ($totalLiab + $totalEquity)) < 10.0,
        ];
    }

    /**
     * Cek apakah koleksi baris berisi data sementara dari menu Import Sementara (mengecualikan sync API/database eksternal).
     *
     * @param  Collection<int, mixed>  $records
     */
    protected function hasRunningTempRecords(Collection $records): bool
    {
        return $records->contains(fn ($r): bool => $this->isRunningTempRecord($r));
    }

    /**
     * Cek apakah satu baris record berasal dari data sementara (Import Sementara / status running non-sync).
     */
    protected function isRunningTempRecord(object $r): bool
    {
        $sourceType = (string) ($r->source_type ?? '');
        if ($sourceType === 'excel_temp') {
            return true;
        }

        if (in_array($sourceType, ['database_sync', 'api'], true)) {
            return false;
        }

        return ($r->status ?? 'final') === 'running';
    }

    /**
     * Normalisasi kunci nama akun (spasi ganda & spasi sekitar tanda hubung) untuk pencocokan antar periode.
     */
    protected function normalizeAccountNameKey(string $name): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);
        $normalizedHyphen = preg_replace('/\s*-\s*/', ' - ', $collapsed) ?? $collapsed;

        return strtolower($normalizedHyphen);
    }
}
