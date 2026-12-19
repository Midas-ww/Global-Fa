@extends('layouts.app')

@section('title', 'Import Sementara (Running)')

@section('content')
<div class="space-y-6 pb-12">

    <!-- HEADER BANNER -->
    <div class="bg-white rounded-2xl border border-[#e9e5d6] p-5 sm:p-6 shadow-xs flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="space-y-1">
            <div class="flex items-center gap-2.5 flex-wrap">
                <h2 class="text-lg font-black text-slate-900 tracking-tight">Menu Import Sementara (Data Mentahan / Running)</h2>
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold bg-[#fef9c3] text-[#713f12] border border-[#fde047] uppercase tracking-wider">
                    Pra-Closing
                </span>
            </div>
            <p class="text-xs text-slate-500 max-w-3xl">
                Rekap otomatis file mentahan (Kandang 5 file, AQUA DBE/BKUBTU, Unilever Data Extract, Café DKK Kas Kasir) atau Template Universal ke laporan P&amp;L/Neraca dengan status <strong>Sementara (Running)</strong>. Data akan otomatis tergantikan saat file Closing Resmi diunggah di menu Riwayat &amp; Import Data.
            </p>
        </div>
        <div class="flex items-center gap-2.5 flex-wrap shrink-0">
            <div class="flex items-center gap-1.5 bg-[#faf8f0] border border-[#e9e5d6] rounded-xl p-1.5">
                <select id="downloadTemplateUnitSelect" class="text-xs font-bold text-slate-800 bg-transparent px-2 py-1 focus:outline-none cursor-pointer">
                    @foreach($excelUnits as $eu)
                        <option value="{{ $eu->code }}">Template {{ $eu->name }}</option>
                    @endforeach
                </select>
                <button type="button" onclick="downloadSelectedTemplate()"
                    class="px-3 py-1.5 rounded-lg bg-white hover:bg-slate-50 text-slate-800 border border-slate-200 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer shadow-2xs">
                    <i data-lucide="download" class="w-3.5 h-3.5 text-[#ca8a04]"></i>
                    <span>Unduh Template</span>
                </button>
            </div>

            <a href="{{ route('finance.sync') }}" class="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 text-xs font-bold transition flex items-center gap-1.5 shadow-2xs">
                <i data-lucide="lock" class="w-3.5 h-3.5 text-emerald-600"></i>
                <span>Ke Import Closing (/sync)</span>
            </a>
        </div>
    </div>

    @if(session('success'))
    <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-xs font-semibold text-emerald-900 flex items-center gap-2.5">
        <i data-lucide="check-circle" class="w-4 h-4 text-emerald-600 shrink-0"></i>
        <span>{{ session('success') }}</span>
    </div>
    @endif

    @if(session('error'))
    <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-xs font-semibold text-rose-900 flex items-center gap-2.5">
        <i data-lucide="alert-circle" class="w-4 h-4 text-rose-600 shrink-0"></i>
        <span>{{ session('error') }}</span>
    </div>
    @endif

    <!-- STEP 1: PILIH SUMBER MENTAHAN -->
    <div class="bg-white rounded-2xl border border-[#e9e5d6] p-5 sm:p-6 shadow-xs space-y-5">
        <div class="flex items-center justify-between flex-wrap gap-2">
            <div>
                <h3 class="text-sm font-black text-slate-900 flex items-center gap-2">
                    <span class="w-6 h-6 rounded-full bg-[#ca8a04] text-white text-xs font-black flex items-center justify-center">1</span>
                    <span>Pilih Sumber Data Mentahan &amp; Periode Target</span>
                </h3>
                <p class="text-xs text-slate-500 mt-0.5 ml-8">Klik salah satu sumber di bawah sesuai file mentah yang tersedia</p>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3" id="modeCardsGrid">
            @foreach($modes as $mKey => $mInfo)
            <button type="button" onclick="selectTempMode('{{ $mKey }}')" data-mode="{{ $mKey }}"
                class="mode-card text-left p-4 rounded-xl border transition-all cursor-pointer flex flex-col justify-between gap-2 {{ $loop->first ? 'border-[#ca8a04] bg-[#fef9c3]/40 ring-2 ring-[#ca8a04]/25' : 'border-slate-200 bg-white hover:border-[#ca8a04]/60 hover:bg-[#faf8f0]' }}">
                <div class="space-y-1">
                    <div class="flex items-center justify-between gap-2">
                        <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-slate-100 text-slate-700 border border-slate-200">
                            {{ $mInfo['badge'] ?? ($mInfo['business_unit_code'] ? strtoupper($mInfo['business_unit_code']) : 'ALL EXCEL') }}
                        </span>
                        <i data-lucide="{{ $mKey === 'universal' ? 'file-spreadsheet' : 'layers' }}" class="w-4 h-4 text-[#ca8a04]"></i>
                    </div>
                    <h4 class="text-xs font-black text-slate-900 pt-1">{{ $mInfo['title'] }}</h4>
                    <p class="text-[11px] text-slate-500 leading-relaxed">{{ $mInfo['subtitle'] }}</p>
                </div>
            </button>
            @endforeach
        </div>

        <!-- FORM UPLOAD & PARAMETER -->
        <form id="tempPreviewForm" class="pt-4 border-t border-[#e9e5d6] space-y-4">
            <input type="hidden" name="mode" id="tempModeInput" value="kandang">

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <!-- Unit Bisnis (Hanya wajib dipilih manual saat mode universal) -->
                <div id="universalUnitWrapper" class="hidden">
                    <label for="tempBuSelect" class="block text-xs font-bold text-slate-700 mb-1.5">Unit Bisnis Tujuan</label>
                    <select name="business_unit_code" id="tempBuSelect" class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-800 bg-[#faf8f0] focus:outline-none focus:border-[#ca8a04]">
                        @foreach($excelUnits as $eu)
                            <option value="{{ $eu->code }}">{{ $eu->name }} ({{ strtoupper($eu->code) }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="tempPeriodInput" class="block text-xs font-bold text-slate-700 mb-1.5">Periode Target P&amp;L (Bulan)</label>
                    <input type="month" name="period" id="tempPeriodInput" value="{{ now()->subMonth()->format('Y-m') }}" required
                        class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-bold font-mono text-slate-900 bg-[#faf8f0] focus:outline-none focus:border-[#ca8a04]">
                </div>

                <!-- Opsi Rentang Tanggal khusus Kandang -->
                <div id="kandangRangeWrapper" class="md:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="tempDateFrom" class="block text-xs font-bold text-slate-700 mb-1.5">Tanggal Mulai Transaksi</label>
                        <input type="date" name="date_from" id="tempDateFrom" value="2026-10-01"
                            class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold font-mono text-slate-800 bg-[#faf8f0] focus:outline-none focus:border-[#ca8a04]">
                    </div>
                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <label for="tempDateTo" class="block text-xs font-bold text-slate-700">Tanggal Akhir Transaksi</label>
                            <button type="button" onclick="applyKandangCyclePreset()" class="text-[10px] font-bold text-[#ca8a04] hover:underline cursor-pointer">
                                Preset Siklus Okt–1 Des
                            </button>
                        </div>
                        <input type="date" name="date_to" id="tempDateTo" value="2026-12-05"
                            class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-xs font-semibold font-mono text-slate-800 bg-[#faf8f0] focus:outline-none focus:border-[#ca8a04]">
                    </div>
                </div>

                <!-- Opsi Filter Periode untuk DBE / Data Extract -->
                <div id="filterPeriodWrapper" class="hidden md:col-span-2 flex items-end pb-1">
                    <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer select-none bg-[#faf8f0] px-3.5 py-2 rounded-xl border border-[#e9e5d6]">
                        <input type="checkbox" name="filter_period" id="tempFilterPeriod" value="1" class="w-4 h-4 rounded border-slate-300 text-[#ca8a04] focus:ring-[#ca8a04]">
                        <span>Saring baris agar hanya mengambil tanggal pada Periode Target di atas</span>
                    </label>
                </div>
            </div>

            <!-- File Upload: Switch Mode (Biasa vs Basket POV Samping) -->
            <div class="space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <label class="block text-xs font-bold text-slate-700" id="fileDropLabel">
                        Unggah File Mentahan (bisa pilih sekaligus hingga 5 file untuk Kandang)
                    </label>
                    <div class="inline-flex items-center gap-1 rounded-xl bg-[#faf8f0] p-1 border border-[#e9e5d6] self-start">
                        <button type="button" id="btnSwitchModeNormal" onclick="switchUploadMode('normal')"
                            class="px-3 py-1.5 rounded-lg text-[11px] font-black transition cursor-pointer bg-white text-slate-900 shadow-xs border border-[#e9e5d6]">
                            Mode Import Biasa
                        </button>
                        <button type="button" id="btnSwitchModeBasket" onclick="switchUploadMode('basket')"
                            class="px-3 py-1.5 rounded-lg text-[11px] font-bold transition cursor-pointer text-slate-600 hover:text-slate-900">
                            🏀
                        </button>
                    </div>
                </div>

                <!-- Hidden native picker dipakai bersama oleh Mode Biasa & Mode Basket -->
                <input type="file" id="tempFilesInput" name="files[]" accept=".xlsx,.xls,.xlsm,.csv,.zip" multiple class="hidden"
                    onchange="handleIncomingTempFiles(this.files)">

                <!-- PANEL 1: MODE IMPORT BIASA -->
                <div id="normalUploadPanel" class="space-y-3">
                    <div onclick="document.getElementById('tempFilesInput').click()"
                        ondragover="event.preventDefault(); this.classList.add('border-[#ca8a04]', 'bg-[#fef9c3]/30')"
                        ondragleave="this.classList.remove('border-[#ca8a04]', 'bg-[#fef9c3]/30')"
                        ondrop="event.preventDefault(); this.classList.remove('border-[#ca8a04]', 'bg-[#fef9c3]/30'); handleIncomingTempFiles(event.dataTransfer.files)"
                        class="relative border-2 border-dashed border-slate-300 hover:border-[#ca8a04] rounded-2xl p-6 text-center bg-[#faf8f0]/60 transition cursor-pointer">
                        <div class="space-y-1.5 pointer-events-none">
                            <i data-lucide="upload-cloud" class="w-8 h-8 text-[#ca8a04] mx-auto"></i>
                            <p class="text-xs font-bold text-slate-800" id="tempDropHeadline">
                                Klik atau seret berkas Excel mentahan ke sini (.xlsx / .xls)
                            </p>
                            <p class="text-[11px] text-slate-500" id="tempDropHint">
                                Contoh: Mutasi kandang ayam.xlsx + Biaya Period 32 &amp; 33 + Pemakaian Gas + Tabel Sekam
                            </p>
                        </div>
                    </div>
                    <div id="selectedFilesList" class="flex flex-wrap gap-2"></div>

                    <div class="flex items-center justify-between flex-wrap gap-3 pt-1">
                        <span class="text-[11px] text-slate-500 flex items-center gap-1.5">
                            <i data-lucide="shield-check" class="w-4 h-4 text-emerald-600"></i>
                            <span>Aman: tahap ini baru membuat <strong>Pratinjau</strong>, belum langsung disimpan ke database.</span>
                        </span>
                        <button type="submit" id="btnRunTempPreview"
                            class="px-5 py-2.5 rounded-xl bg-[#ca8a04] hover:bg-[#a16207] text-white text-xs font-black transition flex items-center gap-2 shadow-xs cursor-pointer">
                            <i data-lucide="search-check" class="w-4 h-4"></i>
                            <span>Proses &amp; Pratinjau Data Sementara</span>
                        </button>
                    </div>
                </div>

                <!-- PANEL 2: MODE IMPORT BASKET (POV SAMPING AGAR SEDIKIT JAUH) -->
                <div id="basketUploadPanel" class="hidden space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 bg-[#faf8f0] border border-[#e9e5d6] rounded-xl px-3.5 py-2.5">
                        <div class="flex items-center gap-2 flex-wrap">
                            <button type="button" onclick="document.getElementById('tempFilesInput').click()"
                                class="px-3 py-1.5 rounded-lg bg-[#ca8a04] hover:bg-[#a16207] text-white text-xs font-black transition flex items-center gap-1.5 cursor-pointer shadow-2xs">
                                <i data-lucide="plus-circle" class="w-3.5 h-3.5"></i>
                                <span>Pilih File Excel untuk Dilempar</span>
                            </button>
                            <span class="text-[11px] text-slate-600 font-medium hidden sm:inline">
                                Pilih file dulu → <strong>tarik ke kiri-bawah</strong> (katapel) ATAU <strong>ayun langsung ke arah ring kanan</strong>!
                            </span>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" id="hoop-sound-toggle" data-enabled="true" title="Aktifkan/Matikan Suara Basket"
                                class="inline-flex h-7 w-7 items-center justify-center rounded-lg border border-[#e9e5d6] bg-white text-slate-700 hover:bg-slate-50 transition cursor-pointer">
                                <i data-lucide="volume-2" class="w-3.5 h-3.5"></i>
                            </button>
                            <span class="px-2.5 py-1 rounded-lg bg-white border border-[#e9e5d6] text-[11px] font-bold text-slate-700">
                                Di Lapangan: <span id="hoopStagedCount" class="font-mono text-[#ca8a04]">0</span>
                            </span>
                            <span class="px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-[11px] font-bold text-emerald-800">
                                Masuk Ring: <span id="hoopScoredCount" class="font-mono">0</span>
                            </span>
                        </div>
                    </div>

                    <!-- Lapangan Basket POV Samping (Shooter Jauh di Kiri, Ring di Kanan) -->
                    <div id="hoop-stage" class="relative h-[375px] sm:h-[400px] w-full select-none overflow-visible rounded-2xl border border-[#e9e5d6] bg-gradient-to-b from-[#fffdf7] via-[#faf8f0] to-[#f4efe0] shadow-inner">
                        <!-- Garis Lapangan Halus & Lantai (overflow-hidden hanya pada dekorasi latar agar kartu bisa ditarik leluasa) -->
                        <div class="pointer-events-none absolute inset-0 overflow-hidden rounded-2xl">
                            <svg class="absolute inset-0 h-full w-full" preserveAspectRatio="none" viewBox="0 0 800 400">
                                <!-- Busur garis 3 angka area shooter di kiri -->
                                <path d="M 18 356 A 185 115 0 0 1 230 356" fill="none" stroke="#e2d9be" stroke-width="2" stroke-dasharray="6 5" />
                                <!-- Key / paint area di bawah ring kanan -->
                                <rect x="625" y="348" width="145" height="8" rx="2" fill="#e2d9be" opacity="0.6" />
                            </svg>

                            <!-- Lantai Court -->
                            <div class="absolute inset-x-0 bottom-0 h-[44px] bg-[#eadfbe]/75 border-t-2 border-[#d4c79c] flex items-center justify-between px-4">
                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Zona Shooter (Tarik belakang/bawah atau lempar ke kanan)</span>
                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 hidden sm:inline">Ring Target (Pantul Papan atau Swish)</span>
                            </div>
                        </div>

                        <!-- Trajectory Dots Overlay -->
                        <svg id="hoop-trajectory-svg" class="pointer-events-none absolute inset-0 z-20 h-full w-full overflow-visible"></svg>

                        <!-- Confetti Layer -->
                        <div id="hoop-particles-layer" class="pointer-events-none absolute inset-0 z-40 overflow-visible"></div>

                        <!-- Prompt kosong saat belum ada file dipilih -->
                        <div id="hoop-bench-area" class="absolute inset-0 z-10 flex items-center justify-start pl-6 sm:pl-12 pb-10 pointer-events-none">
                            <div class="max-w-xs rounded-2xl border border-dashed border-[#d4c79c] bg-white/80 backdrop-blur-xs p-4 text-left shadow-2xs pointer-events-auto cursor-pointer hover:border-[#ca8a04] transition"
                                onclick="document.getElementById('tempFilesInput').click()">
                                <p class="text-xs font-black text-slate-800 flex items-center gap-1.5">
                                    <span>🏀 Pilih File Excel Dulu</span>
                                </p>
                                <p class="text-[11px] text-slate-500 mt-1 leading-relaxed">
                                    Klik kotak ini atau tombol <strong>Pilih File Excel</strong> di atas (atau seret file ke lapangan). Kartu file akan muncul di sini siap dilempar ke ring kanan.
                                </p>
                            </div>
                        </div>

                        <!-- Tiang Ring & Papan Pantul POV Samping di Sisi Kanan -->
                        <div class="pointer-events-none absolute inset-y-0 right-0 w-[180px] z-20">
                            <!-- Tapak Base Tiang -->
                            <div class="absolute right-[16px] bottom-[34px] w-[42px] h-[11px] rounded bg-slate-800 shadow-xs"></div>
                            <!-- Tiang Utama -->
                            <div class="absolute right-[32px] bottom-[44px] w-[8px] h-[238px] rounded-t bg-gradient-to-r from-slate-700 to-slate-600 shadow-xs"></div>
                            <!-- Lengan Penopang Papan -->
                            <div class="absolute right-[36px] top-[98px] w-[22px] h-[6px] rounded-l bg-slate-600"></div>
                            <div class="absolute right-[34px] top-[116px] w-[24px] h-[4px] -rotate-25 bg-slate-500"></div>

                            <!-- Papan Pantul Samping (Menghadap ke kiri) -->
                            <div id="hoop-side-backboard"
                                class="absolute right-[54px] top-[62px] w-[10px] h-[90px] rounded-sm border-2 border-slate-400 bg-white shadow-sm transition-colors duration-150 flex flex-col justify-end pb-2">
                                <div class="w-full h-[22px] bg-orange-500/85"></div>
                            </div>

                            <!-- Bracket + Ring Sisi Samping -->
                            <div id="hoop-side-rim"
                                class="absolute right-[64px] top-[128px] w-[64px] h-[7px] rounded-full bg-gradient-to-b from-orange-500 to-orange-600 shadow-[0_2px_6px_rgba(234,88,12,0.45)] transition-all duration-150 z-30">
                                <div class="absolute -left-1 -top-[1px] w-[9px] h-[9px] rounded-full bg-orange-600 border border-orange-300"></div>
                                <div class="absolute right-0 top-0 w-[6px] h-[7px] bg-slate-500 rounded-r"></div>
                            </div>

                            <!-- Jaring Basket Dinamis POV Samping -->
                            <svg id="hoop-side-net-svg" viewBox="0 0 64 56"
                                class="absolute right-[64px] top-[134px] w-[64px] h-[56px] overflow-visible z-20"></svg>
                        </div>
                    </div>

                    <!-- Daftar File yang Sudah Masuk Ring -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 pt-0.5">
                        <div id="hoopScoredTray" class="flex flex-wrap items-center gap-2 min-h-[28px]">
                            <span class="text-[11px] text-slate-400 italic">Belum ada file yang masuk ring.</span>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button type="button" onclick="resetBasketArena()"
                                class="px-3 py-2 rounded-xl bg-white hover:bg-slate-50 text-slate-600 border border-slate-200 text-xs font-bold transition cursor-pointer">
                                Reset Lapangan
                            </button>
                            <button type="button" id="btnHoopTestFiles" onclick="openHoopModalForCurrentScored()" disabled
                                class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 disabled:cursor-not-allowed text-white text-xs font-black transition flex items-center gap-1.5 shadow-xs cursor-pointer">
                                <i data-lucide="file-check" class="w-4 h-4"></i>
                                <span>Tes &amp; Baca File Masuk Ring</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <div id="tempUploadProgressWrap" class="hidden rounded-xl border border-[#e9e5d6] bg-[#faf8f0] p-3.5 space-y-2">
            <div class="flex items-center justify-between text-xs font-bold text-slate-800">
                <span id="tempUploadProgressText">Mengunggah file ke server...</span>
                <span id="tempUploadProgressPct" class="font-mono text-[#ca8a04]">0%</span>
            </div>
            <div class="w-full h-2 rounded-full bg-slate-200 overflow-hidden">
                <div id="tempUploadProgressBar" class="h-full bg-[#ca8a04] transition-all duration-150" style="width: 0%"></div>
            </div>
        </div>

        <div id="tempPreviewError" class="hidden rounded-xl border border-rose-200 bg-rose-50 p-3.5 text-xs font-semibold text-rose-800"></div>
    </div>

    <!-- MODAL TES & BACA FILE SAAT MASUK RING BASKET (tanpa overlay gelap agar tidak memusingkan) -->
    <div id="hoopVerifyModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-transparent pointer-events-none p-4">
        <div class="pointer-events-auto w-full max-w-lg rounded-2xl border-2 border-[#ca8a04]/45 bg-white shadow-[0_24px_64px_rgba(15,23,42,0.22)] overflow-hidden">
            <div class="flex items-center justify-between gap-3 border-b border-[#e9e5d6] bg-[#faf8f0] px-5 py-4">
                <div class="flex items-center gap-2.5">
                    <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-100 text-lg">🏀</div>
                    <div>
                        <h3 class="text-sm font-black text-slate-900" id="hoopModalTitle">SWISH! File Masuk Ring</h3>
                        <p class="text-[11px] text-slate-500" id="hoopModalSubtitle">Pengujian &amp; pembacaan struktur file Excel sementara</p>
                    </div>
                </div>
                <button type="button" onclick="closeHoopVerifyModal()" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-200/60 hover:text-slate-700 cursor-pointer">
                    <i data-lucide="x" class="w-4 h-4"></i>
                </button>
            </div>

            <div class="p-5 space-y-4">
                <div class="space-y-1.5">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">File di Dalam Ring:</span>
                    <div id="hoopModalFilesList" class="flex flex-wrap gap-1.5"></div>
                </div>

                <!-- State 1: Masih ada file di lapangan yang belum dilempar -->
                <div id="hoopModalWaitMore" class="hidden space-y-3">
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 font-semibold" id="hoopModalRemainingMsg"></div>
                    <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                        <button type="button" onclick="closeHoopVerifyModal()"
                            class="px-4 py-2 rounded-xl bg-[#ca8a04] hover:bg-[#a16207] text-white text-xs font-black cursor-pointer">
                            🏀 Lempar File Berikutnya
                        </button>
                        <button type="button" onclick="runHoopModalFileTest()"
                            class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black cursor-pointer">
                            🔍 Tes &amp; Baca File Ini Sekarang
                        </button>
                    </div>
                </div>

                <!-- State 2: Sedang Upload Bertahap & Tes Baca di Server -->
                <div id="hoopModalTesting" class="hidden space-y-3 py-2">
                    <div class="flex items-center gap-3">
                        <div class="h-6 w-6 shrink-0 rounded-full border-2 border-[#e9e5d6] border-t-[#ca8a04] animate-spin"></div>
                        <span class="text-xs font-bold text-slate-800" id="hoopModalProgText">Menguji &amp; membaca file Excel...</span>
                        <span class="ml-auto font-mono text-xs font-black text-[#ca8a04]" id="hoopModalProgPct"></span>
                    </div>
                    <div id="hoopModalProgBarWrap" class="hidden w-full h-2 rounded-full bg-slate-200 overflow-hidden">
                        <div id="hoopModalProgBar" class="h-full bg-[#ca8a04] transition-all duration-150" style="width: 0%"></div>
                    </div>
                </div>

                <!-- State 3: Hasil Tes Berhasil -->
                <div id="hoopModalResultOk" class="hidden space-y-3">
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-bold text-emerald-900 flex items-center gap-2">
                        <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-600 shrink-0"></i>
                        <span id="hoopModalOkBanner">File berhasil diuji dan terbaca rapi!</span>
                    </div>
                    <div class="grid grid-cols-2 gap-2.5" id="hoopModalKpiGrid"></div>
                    <div id="hoopModalWarnings" class="space-y-1.5 max-h-28 overflow-y-auto"></div>
                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                        <button type="button" onclick="closeHoopVerifyModal()"
                            class="px-3.5 py-2 rounded-xl bg-white border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 cursor-pointer">
                            Tutup
                        </button>
                        <button type="button" onclick="applyHoopPreviewToStep2()"
                            class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black shadow-xs cursor-pointer">
                            ✓ Lanjut ke Pratinjau &amp; Simpan
                        </button>
                    </div>
                </div>

                <!-- State 4: Gagal Baca File -->
                <div id="hoopModalResultErr" class="hidden space-y-3">
                    <div class="rounded-xl border border-rose-200 bg-rose-50 p-3.5 text-xs font-semibold text-rose-800" id="hoopModalErrMsg"></div>
                    <div class="flex justify-end gap-2">
                        <button type="button" onclick="closeHoopVerifyModal()"
                            class="px-4 py-2 rounded-xl bg-slate-800 text-white text-xs font-bold cursor-pointer">
                            Tutup &amp; Cek File
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 2: PRATINJAU & KONFIRMASI SEBELUM SIMPAN -->
    <div id="tempPreviewContainer" class="hidden bg-white rounded-2xl border border-[#e9e5d6] p-5 sm:p-6 shadow-xs space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-[#e9e5d6] pb-4">
            <div>
                <h3 class="text-sm font-black text-slate-900 flex items-center gap-2">
                    <span class="w-6 h-6 rounded-full bg-emerald-600 text-white text-xs font-black flex items-center justify-center">2</span>
                    <span>Pratinjau Hasil Rekap Sementara (Siap Koreksi Sebelum Simpan)</span>
                </h3>
                <p class="text-xs text-slate-500 mt-0.5 ml-8" id="previewMetaText"></p>
            </div>
            <button type="button" onclick="addBlankTempPreviewRow()"
                class="px-3 py-1.5 rounded-xl bg-[#faf8f0] hover:bg-[#fef9c3] text-slate-800 border border-[#e9e5d6] text-xs font-bold transition flex items-center gap-1.5 cursor-pointer">
                <i data-lucide="plus" class="w-3.5 h-3.5 text-[#ca8a04]"></i>
                <span>+ Tambah Baris Manual (Misal Estimasi HPP / Insentif)</span>
            </button>
        </div>

        <!-- Ringkasan KPI Sementara -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3" id="previewKpiCards"></div>

        <!-- Peringatan & Catatan -->
        <div id="previewMessagesBox" class="space-y-2"></div>

        <!-- Tabel Baris Akun Sementara (Editable & Selectable) -->
        <div class="overflow-x-auto border border-[#e9e5d6] rounded-xl">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="bg-[#faf8f0] text-slate-500 font-bold uppercase text-[10px] border-b border-[#e9e5d6]">
                        <th class="p-3 w-10 text-center">Pakai</th>
                        <th class="p-3 w-28">Entitas</th>
                        <th class="p-3 w-28">Periode</th>
                        <th class="p-3 w-24">Tipe</th>
                        <th class="p-3 w-28">Kategori</th>
                        <th class="p-3 w-24">Kode</th>
                        <th class="p-3">Nama Akun</th>
                        <th class="p-3 text-right w-44">Nominal (Rp)</th>
                    </tr>
                </thead>
                <tbody id="previewTableBody" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2">
            <div class="text-xs text-slate-500">
                Setiap baris tercentang akan disimpan sebagai <span class="px-2 py-0.5 rounded bg-[#fef9c3] text-[#713f12] border border-[#fde047] font-bold text-[10px]">status: running (Sementara)</span>.
            </div>
            <button type="button" id="btnCommitTempImport" onclick="commitTempPreview()"
                class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black transition flex items-center gap-2 shadow-xs cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                <i data-lucide="save" class="w-4 h-4"></i>
                <span>Simpan Data Sementara ke P&amp;L / Neraca</span>
            </button>
        </div>

        <div id="tempCommitFeedback" class="hidden rounded-xl p-3.5 text-xs font-semibold"></div>
    </div>

    <!-- DATA SEMENTARA AKTIF & RIWAYAT -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <div class="lg:col-span-5 bg-white rounded-2xl border border-[#e9e5d6] p-5 shadow-xs space-y-3">
            <h3 class="text-sm font-black text-slate-900 flex items-center gap-2">
                <i data-lucide="clock" class="w-4 h-4 text-[#ca8a04]"></i>
                <span>Periode Berstatus Sementara Saat Ini</span>
            </h3>
            @forelse($activeTempPeriods as $atp)
            <div class="p-3 rounded-xl border border-[#fde047] bg-[#fef9c3]/40 flex items-center justify-between gap-3">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="font-black text-xs text-slate-900 uppercase">{{ $atp->business_unit_code }}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-white text-[#713f12] border border-[#fde047] uppercase">
                            {{ $atp->report_type === 'balance_sheet' ? 'Neraca' : 'P&L' }}
                        </span>
                    </div>
                    <p class="text-[11px] text-slate-600 mt-0.5">
                        {{ \Carbon\Carbon::parse($atp->period)->translatedFormat('F Y') }} • {{ $atp->row_count }} baris • Omset Rp {{ number_format($atp->revenue_total, 0, ',', '.') }}
                    </p>
                </div>
                <a href="{{ route($atp->report_type === 'balance_sheet' ? 'finance.balance-sheet' : 'finance.pnl', ['business_unit' => $atp->business_unit_code, 'period' => \Carbon\Carbon::parse($atp->period)->format('Y-m-d')]) }}"
                   class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-50 text-slate-800 border border-slate-200 text-[11px] font-bold shrink-0">
                    Buka
                </a>
            </div>
            @empty
            <p class="text-xs text-slate-400 italic py-4 text-center">Belum ada data sementara (running) dari Excel saat ini.</p>
            @endforelse
        </div>

        <div class="lg:col-span-7 bg-white rounded-2xl border border-[#e9e5d6] p-5 shadow-xs space-y-3">
            <h3 class="text-sm font-black text-slate-900 flex items-center gap-2">
                <i data-lucide="history" class="w-4 h-4 text-[#ca8a04]"></i>
                <span>Riwayat Import Sementara &amp; Rollback</span>
            </h3>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="text-slate-400 font-bold uppercase text-[10px] border-b border-slate-200">
                            <th class="py-2">Waktu</th>
                            <th class="py-2">Unit</th>
                            <th class="py-2">Sumber File</th>
                            <th class="py-2 text-right">Baris</th>
                            <th class="py-2 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse($tempLogs as $tLog)
                        <tr>
                            <td class="py-2.5 font-mono text-[11px] text-slate-500">{{ $tLog->created_at->format('d/m/Y H:i') }}</td>
                            <td class="py-2.5 font-bold uppercase text-slate-800">{{ $tLog->business_unit_code }}</td>
                            <td class="py-2.5 text-slate-700">{{ $tLog->filename }}</td>
                            <td class="py-2.5 text-right font-mono font-bold text-slate-900">{{ $tLog->records_count }}</td>
                            <td class="py-2.5 text-center">
                                <form action="{{ route('finance.sync.delete-log', $tLog->id) }}" method="POST" onsubmit="return confirm('Hapus riwayat dan seluruh baris data sementara dari log ini?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="px-2 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-[10px] font-bold cursor-pointer">
                                        Hapus / Rollback
                                    </button>
                                </form>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="5" class="py-6 text-center text-slate-400 italic">Belum ada riwayat import sementara.</td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<script>
const TEMP_MODE_HINTS = {
    kandang: {
        multi: true,
        headline: 'Pilih atau seret hingga 5 file Kandang Mba Siska (.xlsx)',
        hint: 'Contoh: Mutasi kandang ayam.xlsx + Biaya Period 32 & 33 + Pemakaian Gas + Tabel Sekam'
    },
    aqua: {
        multi: true,
        headline: 'Pilih file DBE (Omset), BKUBTU MJS (Biaya), & Daftar Harga HPP (.xlsx)',
        hint: 'Unggah DBE + BKU-BTU + HARGA BARU bersamaan agar Omset, Biaya, Estimasi HPP, & Neraca Sementara terhitung sekaligus'
    },
    fmcg: {
        multi: true,
        headline: 'Pilih file UID Extract dan/atau LAPORAN BIAYA MJP Unilever (.xlsx)',
        hint: 'Contoh: gabung 7 file UID Extract per depo dan/atau file LAPORAN BIAYA NOV MJP.xlsx sekaligus (PML, RDK, BMG, PWT, WLR, PWJ, PKL, KBM)'
    },
    dkk: {
        multi: true,
        headline: 'Pilih file Café DKK (Kas Kasir, Kas Besar, Belanja Daily, Gudang Besar, Bank, Audit)',
        hint: 'Bisa unggah semua file folder Mba Siska DKK sekaligus — otomatis hitung Omset, HPP, Biaya, & cegah dobel hutang bulan lalu'
    },
    mohala: {
        multi: true,
        headline: 'Pilih KAS BESAR HO MOHALA BAKERY.xlsx + MUTASI REKENING gabungan Mba Vio',
        hint: 'Mengambil omset PENDAPATAN, biaya KAS BESAR, serta Omset Lain-lain/Belanja/Biaya Bank/MDR Mohala (otomatis filter unit Mohala & skip Sangria/IQOS)'
    },
    sangria: {
        multi: true,
        headline: 'Pilih KAS BESAR HO SANGRIA RESTO.xlsx + MUTASI REKENING gabungan Mba Vio',
        hint: 'Mengambil omset PENDAPATAN, belanja Gudang/Mba Ulil (COGS), & biaya Bank/BPJS/THR/MDR Sangria (otomatis skip 100% IQOS & Mohala)'
    },
    mjsm: {
        multi: true,
        headline: 'Pilih PL ABC (.xlsx), PL Accurate CCOD (.xls), dan/atau Bank + .zip Data Master + Klaim',
        hint: 'Bisa upload parsial salah satu saja (mis. hanya ABC → hanya ABC terupdate, hanya CCOD → hanya CCOD terupdate) atau upload gabungan + Bank sekaligus untuk P&L ABC + P&L CCOD + Neraca CCOD × ABC'
    },
    abc: {
        multi: true,
        headline: 'Pilih PL NOVEMBER 2026 (.xlsx), + opsional Bank, Rekap Klaim, & .zip Data Master untuk Neraca Sementara CCOD x ABC',
        hint: 'Upload PL NOVEMBER 2026.xlsx saja jika hanya butuh P&L ABC; tambahkan ALL BANK MJSM + BCA 7788 + SINARMAS 2203 + .zip Data Master + Rekap Klaim (pastikan CCOD sudah diupload/disertakan) untuk membentuk Neraca Sementara CCOD x ABC'
    },
    ccod: {
        multi: true,
        headline: 'Pilih PL ACCURATE CCOD (.xls) [P&L lengkap + OPEX], atau .zip Data Master & HPP CCOD',
        hint: 'Jika sudah punya file PL ACCURATE CCOD (.xls), cukup upload file itu saja; kalau belum, gabung .zip Data Master + HPP CCOD (.xls)'
    },
    xtrans: {
        multi: true,
        headline: 'Pilih 4 file Xtrans (+ opsional MUTASI BANK TAMBAHAN .xlsx)',
        hint: 'Unggah OA Galon, OA SPS, LAP KAS BRI, LAP KAS KECIL (+ file rekap BRI 3309/8504/BNI 8659 bila ada)'
    },
    universal: {
        multi: false,
        headline: 'Pilih 1 file Template Universal Holding (.xlsx)',
        hint: 'Unduh template di kanan atas, isi angka sementara, lalu unggah di sini'
    }
};

let currentPreviewPayload = null;
let currentPreviewFilenames = [];
let selectedTempFiles = [];
let activeUploadUiMode = 'normal';
let pendingHoopPreview = null;
let hoopUploader = null;

function downloadSelectedTemplate() {
    const code = document.getElementById('downloadTemplateUnitSelect').value;
    window.location.href = `/master/units/${encodeURIComponent(code)}/template`;
}

function applyKandangCyclePreset() {
    document.getElementById('tempPeriodInput').value = '2026-11';
    document.getElementById('tempDateFrom').value = '2026-10-01';
    document.getElementById('tempDateTo').value = '2026-12-05';
}

function selectTempMode(mode) {
    document.getElementById('tempModeInput').value = mode;
    document.querySelectorAll('.mode-card').forEach(card => {
        const isActive = card.dataset.mode === mode;
        card.className = isActive
            ? 'mode-card text-left p-4 rounded-xl border transition-all cursor-pointer flex flex-col justify-between gap-2 border-[#ca8a04] bg-[#fef9c3]/40 ring-2 ring-[#ca8a04]/25'
            : 'mode-card text-left p-4 rounded-xl border transition-all cursor-pointer flex flex-col justify-between gap-2 border-slate-200 bg-white hover:border-[#ca8a04]/60 hover:bg-[#faf8f0]';
    });

    document.getElementById('universalUnitWrapper').classList.toggle('hidden', mode !== 'universal');
    document.getElementById('kandangRangeWrapper').classList.toggle('hidden', mode !== 'kandang');
    document.getElementById('filterPeriodWrapper').classList.toggle('hidden', !['aqua', 'fmcg', 'xtrans'].includes(mode));

    const cfg = TEMP_MODE_HINTS[mode] || TEMP_MODE_HINTS.universal;
    const fileInput = document.getElementById('tempFilesInput');
    fileInput.multiple = cfg.multi;
    fileInput.value = '';
    selectedTempFiles = [];
    renderSelectedTempFiles();
    if (hoopUploader) {
        hoopUploader.resetAll();
    }
    document.getElementById('tempDropHeadline').innerText = cfg.headline;
    document.getElementById('tempDropHint').innerText = cfg.hint;
    document.getElementById('tempPreviewError').classList.add('hidden');
}

function switchUploadMode(uiMode) {
    activeUploadUiMode = uiMode === 'basket' ? 'basket' : 'normal';
    const isBasket = activeUploadUiMode === 'basket';

    document.getElementById('normalUploadPanel').classList.toggle('hidden', isBasket);
    document.getElementById('basketUploadPanel').classList.toggle('hidden', !isBasket);

    const btnNorm = document.getElementById('btnSwitchModeNormal');
    const btnBask = document.getElementById('btnSwitchModeBasket');
    btnNorm.className = !isBasket
        ? 'px-3 py-1.5 rounded-lg text-[11px] font-black transition cursor-pointer bg-white text-slate-900 shadow-xs border border-[#e9e5d6]'
        : 'px-3 py-1.5 rounded-lg text-[11px] font-bold transition cursor-pointer text-slate-600 hover:text-slate-900';
    btnBask.className = isBasket
        ? 'px-3 py-1.5 rounded-lg text-[11px] font-black transition cursor-pointer bg-white text-slate-900 shadow-xs border border-[#fde047] ring-1 ring-[#ca8a04]/30'
        : 'px-3 py-1.5 rounded-lg text-[11px] font-bold transition cursor-pointer text-slate-600 hover:text-slate-900';

    if (isBasket && hoopUploader) {
        if (
            selectedTempFiles.length > 0 &&
            hoopUploader.getStagedFiles().length === 0 &&
            hoopUploader.getScoredFiles().length === 0
        ) {
            hoopUploader.addFiles(selectedTempFiles, true);
        }
        requestAnimationFrame(() => hoopUploader.relayout());
    }
}

function handleIncomingTempFiles(fileList) {
    const mode = document.getElementById('tempModeInput').value;
    const cfg = TEMP_MODE_HINTS[mode] || TEMP_MODE_HINTS.universal;
    const incoming = Array.from(fileList || []);
    if (incoming.length === 0) {
        return;
    }

    if (activeUploadUiMode === 'basket' && hoopUploader) {
        hoopUploader.addFiles(incoming, !cfg.multi);
        document.getElementById('tempFilesInput').value = '';
        return;
    }

    if (!cfg.multi) {
        selectedTempFiles = [incoming[0]];
    } else {
        incoming.forEach(file => {
            const exists = selectedTempFiles.some(
                f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified
            );
            if (!exists) {
                selectedTempFiles.push(file);
            }
        });
    }

    document.getElementById('tempFilesInput').value = '';
    renderSelectedTempFiles();
}

function removeSelectedTempFile(index) {
    selectedTempFiles.splice(index, 1);
    renderSelectedTempFiles();
}

function renderSelectedTempFiles() {
    const box = document.getElementById('selectedFilesList');
    box.innerHTML = '';
    selectedTempFiles.forEach((file, idx) => {
        const mb = (file.size / (1024 * 1024)).toFixed(2);
        const span = document.createElement('span');
        span.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-[#faf8f0] border border-[#e9e5d6] text-[11px] font-bold text-slate-700';

        const label = document.createElement('span');
        label.innerText = `${file.name} (${mb} MB)`;

        const rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.className = 'ml-1 text-slate-400 hover:text-rose-600 font-black cursor-pointer';
        rmBtn.innerText = '×';
        rmBtn.title = 'Hapus file ini';
        rmBtn.onclick = () => removeSelectedTempFile(idx);

        span.appendChild(label);
        span.appendChild(rmBtn);
        box.appendChild(span);
    });
}

function resetBasketArena() {
    if (hoopUploader) {
        hoopUploader.resetAll();
    }
}

function updateHoopTrayUi({ staged, scored }) {
    const stagedEl = document.getElementById('hoopStagedCount');
    const scoredEl = document.getElementById('hoopScoredCount');
    const tray = document.getElementById('hoopScoredTray');
    const testBtn = document.getElementById('btnHoopTestFiles');

    if (stagedEl) stagedEl.innerText = String(staged.length);
    if (scoredEl) scoredEl.innerText = String(scored.length);
    if (testBtn) testBtn.disabled = scored.length === 0;

    if (!tray) return;
    tray.innerHTML = '';
    if (scored.length === 0) {
        tray.innerHTML = '<span class="text-[11px] text-slate-400 italic">Belum ada file yang masuk ring.</span>';
        return;
    }

    scored.forEach((file, idx) => {
        const mb = (file.size / (1024 * 1024)).toFixed(2);
        const chip = document.createElement('span');
        chip.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-[11px] font-bold text-emerald-900';

        const txt = document.createElement('span');
        txt.innerText = `✓ ${file.name} (${mb} MB)`;

        const rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'ml-1 text-emerald-500 hover:text-rose-600 font-black cursor-pointer';
        rm.innerText = '×';
        rm.onclick = () => hoopUploader && hoopUploader.removeScoredFileAt(idx);

        chip.appendChild(txt);
        chip.appendChild(rm);
        tray.appendChild(chip);
    });
}

async function executeTempPreviewPipeline(filesToProcess, { onProgress, onStageText } = {}) {
    const formData = new FormData();
    const modeVal = document.getElementById('tempModeInput').value;
    const buSelect = document.getElementById('tempBuSelect');
    formData.append('mode', modeVal);
    formData.append('business_unit_code', buSelect ? (buSelect.value || '') : '');
    formData.append('period', document.getElementById('tempPeriodInput').value);
    if (modeVal === 'kandang') {
        formData.append('date_from', document.getElementById('tempDateFrom').value || '');
        formData.append('date_to', document.getElementById('tempDateTo').value || '');
    }
    if (document.getElementById('tempFilterPeriod').checked) {
        formData.append('filter_period', '1');
    }

    let directBytes = 0;
    const largeLimit = window.EXCEL_CHUNK_THRESHOLD_BYTES || (10 * 1024 * 1024);

    for (const file of filesToProcess) {
        const shouldChunk = file.size >= largeLimit || (directBytes + file.size) >= (25 * 1024 * 1024);
        if (shouldChunk) {
            if (typeof onStageText === 'function') {
                onStageText(`Mengunggah bertahap: ${file.name}...`);
            }
            const uploadId = await window.uploadExcelInChunks(file, {
                chunkUrl: "{{ route('finance.uploads.chunk', [], false) }}",
                csrfToken: '{{ csrf_token() }}',
                onProgress: (info) => {
                    if (typeof onProgress === 'function') onProgress(info);
                }
            });
            formData.append('chunked_upload_ids[]', uploadId);
        } else {
            directBytes += file.size;
            formData.append('files[]', file, file.name);
        }
    }

    if (typeof onStageText === 'function') {
        onStageText('Upload 100% — Sedang membaca & merangkum isi Excel di server...');
    }

    const res = await fetch("{{ route('finance.temp-import.preview', [], false) }}", {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: formData
    });
    const rawBody = await res.text();
    let json = null;
    try {
        json = JSON.parse(rawBody);
    } catch (_) {
        throw new Error(`Server mengembalikan respon HTTP ${res.status} (bukan JSON). Coba perkecil jumlah file atau cek log server.`);
    }
    if (!res.ok || !json.success) {
        throw new Error(json.message || 'Gagal memproses file mentahan.');
    }

    currentPreviewFilenames = filesToProcess.map(f => f.name);
    return json.preview;
}

function setHoopModalView(state) {
    ['hoopModalWaitMore', 'hoopModalTesting', 'hoopModalResultOk', 'hoopModalResultErr'].forEach(id => {
        document.getElementById(id).classList.toggle('hidden', id !== state);
    });
}

function renderHoopModalFiles(files) {
    const box = document.getElementById('hoopModalFilesList');
    box.innerHTML = '';
    files.forEach(file => {
        const mb = (file.size / (1024 * 1024)).toFixed(2);
        const span = document.createElement('span');
        span.className = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-[#faf8f0] border border-[#e9e5d6] text-[11px] font-bold text-slate-700';
        span.innerText = `✓ ${file.name} (${mb} MB)`;
        box.appendChild(span);
    });
}

function openHoopModalForCurrentScored() {
    if (!hoopUploader) return;
    const scored = hoopUploader.getScoredFiles();
    const staged = hoopUploader.getStagedFiles();
    if (scored.length === 0) return;

    const modal = document.getElementById('hoopVerifyModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    renderHoopModalFiles(scored);

    if (staged.length > 0) {
        document.getElementById('hoopModalTitle').innerText = 'SWISH! File Masuk Ring';
        document.getElementById('hoopModalSubtitle').innerText = `${scored.length} file masuk ring • ${staged.length} file masih di lapangan`;
        document.getElementById('hoopModalRemainingMsg').innerText =
            `Masih ada ${staged.length} file menunggu di zona lempar kiri. Lempar sisanya dulu agar terbaca sekaligus, atau langsung tes baca file yang sudah masuk.`;
        setHoopModalView('hoopModalWaitMore');
    } else {
        runHoopModalFileTest();
    }
}

async function runHoopModalFileTest() {
    if (!hoopUploader) return;
    const scored = hoopUploader.getScoredFiles();
    if (scored.length === 0) return;

    pendingHoopPreview = null;
    document.getElementById('hoopModalTitle').innerText = 'Menguji & Membaca File...';
    document.getElementById('hoopModalSubtitle').innerText = `${scored.length} file masuk ring sedang dianalisis server`;
    document.getElementById('hoopModalProgBarWrap').classList.add('hidden');
    document.getElementById('hoopModalProgPct').innerText = '';
    document.getElementById('hoopModalProgText').innerText = 'Mengirim & membaca isi file Excel...';
    setHoopModalView('hoopModalTesting');

    try {
        const preview = await executeTempPreviewPipeline(scored, {
            onStageText: (txt) => {
                document.getElementById('hoopModalProgText').innerText = txt;
            },
            onProgress: ({ percent, chunkIndex, totalChunks, fileName }) => {
                document.getElementById('hoopModalProgBarWrap').classList.remove('hidden');
                document.getElementById('hoopModalProgText').innerText = `Mengunggah ${fileName} (potongan ${chunkIndex}/${totalChunks})...`;
                document.getElementById('hoopModalProgPct').innerText = `${percent}%`;
                document.getElementById('hoopModalProgBar').style.width = `${percent}%`;
            }
        });

        pendingHoopPreview = preview;
        const s = preview.summary || {};
        document.getElementById('hoopModalTitle').innerText = 'Tes Baca File Berhasil';
        document.getElementById('hoopModalSubtitle').innerText = `${(preview.records || []).length} baris akun siap direview sebelum simpan`;
        document.getElementById('hoopModalOkBanner').innerText = (preview.files_summary || []).join(' | ') || 'File valid & siap dipratinjau.';

        document.getElementById('hoopModalKpiGrid').innerHTML = `
            <div class="p-2.5 rounded-xl bg-[#faf8f0] border border-[#e9e5d6]">
                <div class="text-[10px] font-bold uppercase text-slate-400">Pendapatan</div>
                <div class="text-xs font-black font-mono text-slate-900 mt-0.5">${formatRp(s.revenue)}</div>
            </div>
            <div class="p-2.5 rounded-xl bg-[#faf8f0] border border-[#e9e5d6]">
                <div class="text-[10px] font-bold uppercase text-slate-400">HPP + Beban Ops</div>
                <div class="text-xs font-black font-mono text-slate-900 mt-0.5">${formatRp((s.cogs || 0) + (s.opex || 0))}</div>
            </div>
        `;

        const warnBox = document.getElementById('hoopModalWarnings');
        warnBox.innerHTML = '';
        (preview.warnings || []).forEach(w => {
            warnBox.innerHTML += `<div class="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] font-medium text-amber-900">${w}</div>`;
        });

        setHoopModalView('hoopModalResultOk');
        if (typeof lucide !== 'undefined') lucide.createIcons();
    } catch (err) {
        document.getElementById('hoopModalTitle').innerText = 'Gagal Membaca File';
        document.getElementById('hoopModalErrMsg').innerText = err.message;
        setHoopModalView('hoopModalResultErr');
    }
}

function closeHoopVerifyModal() {
    const modal = document.getElementById('hoopVerifyModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function applyHoopPreviewToStep2() {
    if (!pendingHoopPreview) return;
    currentPreviewPayload = pendingHoopPreview;
    closeHoopVerifyModal();
    renderTempPreview(pendingHoopPreview);
}

document.getElementById('tempPreviewForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const errBox = document.getElementById('tempPreviewError');
    const progWrap = document.getElementById('tempUploadProgressWrap');
    const progText = document.getElementById('tempUploadProgressText');
    const progPct = document.getElementById('tempUploadProgressPct');
    const progBar = document.getElementById('tempUploadProgressBar');
    const btn = document.getElementById('btnRunTempPreview');
    errBox.classList.add('hidden');
    progWrap.classList.add('hidden');
    document.getElementById('tempCommitFeedback').classList.add('hidden');

    const selectedFiles = selectedTempFiles.slice();
    if (selectedFiles.length === 0) {
        errBox.innerText = 'Silakan pilih minimal satu file Excel terlebih dahulu.';
        errBox.classList.remove('hidden');
        return;
    }

    btn.disabled = true;
    btn.querySelector('span').innerText = 'Memproses File Mentah...';

    try {
        const preview = await executeTempPreviewPipeline(selectedFiles, {
            onStageText: (txt) => {
                progWrap.classList.remove('hidden');
                progText.innerText = txt;
                progPct.innerText = 'Memproses...';
                progBar.style.width = '100%';
                progBar.classList.add('animate-pulse');
            },
            onProgress: ({ percent, chunkIndex, totalChunks, fileName }) => {
                progWrap.classList.remove('hidden');
                progBar.classList.remove('animate-pulse');
                progText.innerText = `Mengunggah ${fileName} (potongan ${chunkIndex}/${totalChunks})...`;
                progPct.innerText = `${percent}%`;
                progBar.style.width = `${percent}%`;
            }
        });

        currentPreviewPayload = preview;
        renderTempPreview(preview);
    } catch (err) {
        errBox.innerText = err.message;
        errBox.classList.remove('hidden');
    } finally {
        progWrap.classList.add('hidden');
        btn.disabled = false;
        btn.querySelector('span').innerText = 'Proses & Pratinjau Data Sementara';
    }
});

function formatRp(num) {
    return 'Rp ' + Math.round(Number(num || 0)).toLocaleString('id-ID');
}

function renderTempPreview(preview) {
    const container = document.getElementById('tempPreviewContainer');
    container.classList.remove('hidden');

    const filesLabel = (preview.files_summary || []).join(' | ');
    document.getElementById('previewMetaText').innerText = `Unit: ${preview.business_unit_code.toUpperCase()} • ${filesLabel}`;

    const s = preview.summary || {};
    const hasBsSummary = Math.abs(s.asset || 0) > 0.01 || Math.abs(s.liability || 0) > 0.01 || Math.abs(s.equity || 0) > 0.01;
    const bsPasiva = (s.liability || 0) + (s.equity || 0);
    const bsDiff = Math.abs((s.asset || 0) - bsPasiva);
    document.getElementById('previewKpiCards').innerHTML = `
        <div class="p-3.5 rounded-xl bg-[#faf8f0] border border-[#e9e5d6]">
            <span class="text-[10px] font-bold uppercase text-slate-400">Pendapatan</span>
            <div class="text-sm font-black font-mono text-slate-900 mt-1">${formatRp(s.revenue)}</div>
        </div>
        <div class="p-3.5 rounded-xl bg-[#faf8f0] border border-[#e9e5d6]">
            <span class="text-[10px] font-bold uppercase text-slate-400">HPP (COGS)</span>
            <div class="text-sm font-black font-mono text-slate-900 mt-1">${formatRp(s.cogs)}</div>
        </div>
        <div class="p-3.5 rounded-xl bg-[#faf8f0] border border-[#e9e5d6]">
            <span class="text-[10px] font-bold uppercase text-slate-400">Beban Operasional</span>
            <div class="text-sm font-black font-mono text-slate-900 mt-1">${formatRp(s.opex)}</div>
        </div>
        <div class="p-3.5 rounded-xl bg-[#fef9c3]/60 border border-[#fde047]">
            <span class="text-[10px] font-bold uppercase text-[#713f12]">Estimasi Laba/Rugi Bersih</span>
            <div class="text-sm font-black font-mono ${Number(s.net_profit || 0) >= 0 ? 'text-[#713f12]' : 'text-rose-600'} mt-1">${formatRp(s.net_profit)}</div>
        </div>
        ${hasBsSummary ? `
        <div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200">
            <span class="text-[10px] font-bold uppercase text-emerald-700">Total Aktiva (Neraca)</span>
            <div class="text-sm font-black font-mono text-emerald-950 mt-1">${formatRp(s.asset)}</div>
        </div>
        <div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200">
            <span class="text-[10px] font-bold uppercase text-emerald-700">Total Kewajiban</span>
            <div class="text-sm font-black font-mono text-emerald-950 mt-1">${formatRp(s.liability)}</div>
        </div>
        <div class="p-3.5 rounded-xl bg-emerald-50/70 border border-emerald-200">
            <span class="text-[10px] font-bold uppercase text-emerald-700">Total Ekuitas</span>
            <div class="text-sm font-black font-mono text-emerald-950 mt-1">${formatRp(s.equity)}</div>
        </div>
        <div class="p-3.5 rounded-xl ${bsDiff < 10 ? 'bg-emerald-50 border-emerald-300' : 'bg-amber-50 border-amber-300'} border">
            <span class="text-[10px] font-bold uppercase ${bsDiff < 10 ? 'text-emerald-700' : 'text-amber-700'}">Status Neraca</span>
            <div class="text-sm font-black font-mono ${bsDiff < 10 ? 'text-emerald-900' : 'text-amber-900'} mt-1">${bsDiff < 10 ? 'SEIMBANG (Selisih Rp 0)' : 'Selisih ' + formatRp((s.asset || 0) - bsPasiva)}</div>
        </div>` : ''}
    `;

    const msgBox = document.getElementById('previewMessagesBox');
    msgBox.innerHTML = '';

    const hasLocked = (preview.locked_periods || []).length > 0;
    document.getElementById('btnCommitTempImport').disabled = hasLocked;

    if (hasLocked) {
        const lockedText = preview.locked_periods.map(l => `${l.entity_code} (${l.period})`).join(', ');
        msgBox.innerHTML += `<div class="p-3 rounded-xl border border-rose-300 bg-rose-50 text-xs font-bold text-rose-800">TERKUNCI FINAL: Periode ${lockedText} sudah memiliki data Closing Resmi. Simpan sementara dinonaktifkan agar tidak menimpa data resmi.</div>`;
    }
    (preview.warnings || []).forEach(w => {
        msgBox.innerHTML += `<div class="p-3 rounded-xl border border-amber-200 bg-amber-50 text-xs font-semibold text-amber-900">${w}</div>`;
    });
    (preview.info || []).forEach(i => {
        msgBox.innerHTML += `<div class="p-3 rounded-xl border border-sky-200 bg-sky-50 text-xs font-semibold text-sky-900">${i}</div>`;
    });

    const tbody = document.getElementById('previewTableBody');
    tbody.innerHTML = '';
    (preview.records || []).forEach(rec => appendTempPreviewRow(rec));

    container.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function appendTempPreviewRow(rec) {
    const tbody = document.getElementById('previewTableBody');
    const tr = document.createElement('tr');
    tr.className = 'hover:bg-[#fef9c3]/30';
    tr.dataset.bu = rec.business_unit_code || '';
    tr.innerHTML = `
        <td class="p-2.5 text-center">
            <input type="checkbox" class="row-include w-4 h-4 rounded border-slate-300 text-emerald-600 cursor-pointer" checked>
        </td>
        <td class="p-2"><input type="text" class="row-entity w-full px-2 py-1 rounded border border-slate-200 font-mono text-[11px] uppercase" value="${rec.entity_code || ''}"></td>
        <td class="p-2"><input type="text" class="row-period w-full px-2 py-1 rounded border border-slate-200 font-mono text-[11px]" value="${rec.period || ''}"></td>
        <td class="p-2">
            <select class="row-report-type w-full px-2 py-1 rounded border border-slate-200 text-[11px]">
                <option value="pnl" ${rec.report_type !== 'balance_sheet' ? 'selected' : ''}>pnl</option>
                <option value="balance_sheet" ${rec.report_type === 'balance_sheet' ? 'selected' : ''}>balance_sheet</option>
            </select>
        </td>
        <td class="p-2">
            <select class="row-category w-full px-2 py-1 rounded border border-slate-200 text-[11px]">
                ${['revenue', 'cogs', 'opex', 'other_income', 'other_expense', 'asset', 'liability', 'equity'].map(c => `<option value="${c}" ${rec.category === c ? 'selected' : ''}>${c}</option>`).join('')}
            </select>
        </td>
        <td class="p-2"><input type="text" class="row-code w-full px-2 py-1 rounded border border-slate-200 font-mono text-[11px]" value="${rec.account_code || ''}"></td>
        <td class="p-2">
            <input type="text" class="row-name w-full px-2 py-1 rounded border border-slate-200 text-[11px] font-semibold" value="${String(rec.account_name || '').replace(/"/g, '&quot;')}">
            <input type="hidden" class="row-notes" value="${String(rec.notes || '').replace(/"/g, '&quot;')}">
        </td>
        <td class="p-2"><input type="number" step="0.01" class="row-amount w-full px-2 py-1 rounded border border-slate-200 font-mono text-[11px] text-right font-bold" value="${Number(rec.amount || 0).toFixed(2)}"></td>
    `;
    tbody.appendChild(tr);
}

function addBlankTempPreviewRow() {
    if (!currentPreviewPayload) return;
    const defaultBu = currentPreviewPayload.records[0]?.business_unit_code || currentPreviewPayload.business_unit_code;
    const defaultEnt = (currentPreviewPayload.records[0]?.entity_code) || defaultBu.toUpperCase();
    appendTempPreviewRow({
        business_unit_code: defaultBu,
        entity_code: defaultEnt,
        period: currentPreviewPayload.period,
        report_type: 'pnl',
        category: 'cogs',
        account_code: '5000-01',
        account_name: 'Estimasi HPP / Penyesuaian Manual',
        amount: 0,
        notes: 'Tambahan manual saat preview sementara'
    });
}

async function commitTempPreview() {
    if (!currentPreviewPayload) return;
    const btn = document.getElementById('btnCommitTempImport');
    const feedback = document.getElementById('tempCommitFeedback');
    feedback.classList.add('hidden');

    const rows = [];
    document.querySelectorAll('#previewTableBody tr').forEach(tr => {
        if (!tr.querySelector('.row-include').checked) return;
        const amt = parseFloat(tr.querySelector('.row-amount').value || '0');
        const name = tr.querySelector('.row-name').value.trim();
        if (!name || Math.abs(amt) < 0.01) return;
        rows.push({
            business_unit_code: tr.dataset.bu || currentPreviewPayload.business_unit_code,
            entity_code: tr.querySelector('.row-entity').value.trim().toUpperCase(),
            period: tr.querySelector('.row-period').value.trim(),
            report_type: tr.querySelector('.row-report-type').value,
            category: tr.querySelector('.row-category').value,
            account_code: tr.querySelector('.row-code').value.trim(),
            account_name: name,
            amount: amt,
            notes: tr.querySelector('.row-notes').value.trim()
        });
    });

    if (rows.length === 0) {
        feedback.className = 'rounded-xl p-3.5 text-xs font-semibold border border-rose-200 bg-rose-50 text-rose-800';
        feedback.innerText = 'Minimal satu baris bernilai non-nol harus dicentang untuk disimpan.';
        feedback.classList.remove('hidden');
        return;
    }

    const rawNamesList = currentPreviewFilenames.length > 0
        ? currentPreviewFilenames
        : selectedTempFiles.map(f => f.name);
    let fileNames = rawNamesList.join(', ') || 'Import Sementara';
    if (fileNames.length > 240 && rawNamesList.length > 1) {
        const suffix = ` (+${rawNamesList.length - 1} file lainnya)`;
        fileNames = rawNamesList[0].slice(0, 240 - suffix.length) + suffix;
    }

    btn.disabled = true;
    btn.querySelector('span').innerText = 'Menyimpan Data Sementara...';

    try {
        const res = await fetch("{{ route('finance.temp-import.commit', [], false) }}", {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                business_unit_code: currentPreviewPayload.business_unit_code,
                filename_label: fileNames,
                mode: currentPreviewPayload.mode,
                records: rows
            })
        });
        const json = await res.json();
        if (!res.ok || !json.success) {
            throw new Error(json.message || 'Gagal menyimpan data sementara.');
        }

        feedback.className = 'rounded-xl p-3.5 text-xs font-bold border border-emerald-200 bg-emerald-50 text-emerald-900';
        feedback.innerText = json.message + ' Memuat ulang halaman...';
        feedback.classList.remove('hidden');
        setTimeout(() => window.location.reload(), 900);
    } catch (err) {
        feedback.className = 'rounded-xl p-3.5 text-xs font-semibold border border-rose-200 bg-rose-50 text-rose-800';
        feedback.innerText = err.message;
        feedback.classList.remove('hidden');
    } finally {
        btn.disabled = false;
        btn.querySelector('span').innerText = 'Simpan Data Sementara ke P&L / Neraca';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    if (typeof window.createSideHoopUploader === 'function') {
        hoopUploader = window.createSideHoopUploader({
            onStateChange: updateHoopTrayUi,
            onFileScored: () => {
                openHoopModalForCurrentScored();
            }
        });
    }
});
</script>
<script src="{{ asset('assets/js/hoop-temp-uploader.js') }}?v={{ filemtime(public_path('assets/js/hoop-temp-uploader.js')) }}"></script>
@endsection
