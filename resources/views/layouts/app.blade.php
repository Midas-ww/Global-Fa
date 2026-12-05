<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Dashboard Overview') - Global FA Mekar Jaya Group</title>
    
    <!-- Favicon & Icons persis SIR-IQOS & SPBU -->
    <link rel="icon" type="image/png" href="/assets/images/logo.png">
    <link rel="apple-touch-icon" href="/assets/images/logo.png">

    <!-- Fonts: Instrument Sans (Identik 100% dengan SIR-IQOS & API-SPBU) -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet" />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Sans:ital,wght@0,400..700;1,400..700&display=swap" rel="stylesheet">
    
    @fonts

    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Instrument Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif', '"Apple Color Emoji"', '"Segoe UI Emoji"', '"Segoe UI Symbol"', '"Noto Color Emoji"'],
                        mono: ['"Instrument Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        brand: {
                            corn: '#ca8a04',
                            'corn-dark': '#a16207',
                            kernel: '#eab308',
                            husk: '#15803d',
                            silk: '#faf8f0',
                            border: '#e9e5d6',
                            surface: '#ffffff',
                        }
                    }
                }
            }
        }
    </script>
    
    <style>
        /* Standarisasi Typography: Instrument Sans persis SIR-IQOS & API-SPBU */
        body, button, input, select, textarea, table, th, td, h1, h2, h3, h4, h5, h6, p, span, a, div {
            font-family: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
        }

        .font-mono, [class*="font-mono"], .tabular-nums {
            font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif !important;
            font-variant-numeric: tabular-nums;
            font-feature-settings: "tnum";
        }

        /* Skala Fluida Responsif 80% (12.8px) - Identik dengan SIR-IQOS */
        html {
            font-size: 16px;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }
        @media (max-width: 1599px) {
            html {
                font-size: 12.8px;
            }
        }
        @media (max-width: 1359px) {
            html {
                font-size: 12.2px;
            }
        }
        @media (max-width: 1023px) {
            html {
                font-size: 11.8px;
            }
        }
        @media (max-width: 767px) {
            html {
                font-size: 15px;
            }
        }

        /* ==========================================================================
           Custom Scrollbars Ramping & Elegan ala SIR-IQOS & SPBU
           ========================================================================== */
        * {
            scrollbar-width: thin;
            scrollbar-color: #cbd5e1 transparent;
        }

        ::-webkit-scrollbar {
            width: 6px;
            height: 7px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background-color: #cbd5e1;
            border-radius: 9999px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background-color: #ca8a04;
        }

        /* Class spesifik untuk wadah tabel laporan (.custom-scrollbar & .custom-balance-scroll) */
        .custom-scrollbar,
        .custom-balance-scroll {
            scrollbar-width: thin;
            scrollbar-color: #cbd5e1 rgba(241, 245, 249, 0.7);
        }

        .custom-scrollbar::-webkit-scrollbar,
        .custom-balance-scroll::-webkit-scrollbar {
            width: 6px;
            height: 7px;
        }

        .custom-scrollbar::-webkit-scrollbar-track,
        .custom-balance-scroll::-webkit-scrollbar-track {
            background: rgba(241, 245, 249, 0.7);
            border-radius: 9999px;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb,
        .custom-balance-scroll::-webkit-scrollbar-thumb {
            background-color: #cbd5e1;
            border-radius: 9999px;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb:hover,
        .custom-balance-scroll::-webkit-scrollbar-thumb:hover {
            background-color: #ca8a04;
        }

        /* Custom Scrollbar - Hide when explicitly requested */
        .no-scrollbar::-webkit-scrollbar {
            display: none;
        }
        .no-scrollbar {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }
    </style>
    
    <!-- Lucide Icons -->
    <script src="https://unpkg.com/lucide@latest"></script>
    
    <!-- Chart.js CDN & Font Configuration -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        if (typeof Chart !== 'undefined') {
            Chart.defaults.font.family = "'Instrument Sans', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, sans-serif";
        }
    </script>
</head>
<body class="bg-[#faf8f0] text-slate-800 antialiased font-sans flex h-screen overflow-hidden">
    @php
        $userName = auth()->user()->name ?? 'Executive';
        $nameParts = explode(' ', trim($userName));
        $userInitials = count($nameParts) >= 2 
            ? strtoupper(substr($nameParts[0], 0, 1) . substr($nameParts[1], 0, 1))
            : strtoupper(substr($userName, 0, 2));
        $userRole = auth()->user()->role ?? 'HOLDING FINANCE';
        $sidebarItemBase = 'sidebar-item flex items-center text-xs transition-all duration-300 ease-in-out group relative cursor-pointer rounded-tl-[1.2rem] rounded-br-[1.2rem] rounded-tr-none rounded-bl-none hover:rounded-tr-[1.2rem] hover:rounded-bl-[1.2rem] hover:rounded-tl-none hover:rounded-br-none w-full px-3.5 py-2.5 justify-start gap-3';
        $sidebarActiveClass = 'bg-[#ca8a04] text-white shadow-xs font-bold';
        $sidebarInactiveClass = 'text-slate-600 hover:bg-amber-50/80 hover:text-[#ca8a04] font-semibold';
    @endphp

    <!-- MOBILE OVERLAY BACKDROP -->
    <div id="sidebarBackdrop" onclick="toggleSidebar()" class="fixed inset-0 bg-slate-900/40 z-40 hidden lg:hidden transition-opacity"></div>

    <!-- SIDEBAR (Flat Clean Modern Style ala SPBU & IQOS - NO GRADIENT) -->
    <aside id="mainSidebar" class="w-64 bg-white text-slate-700 flex flex-col justify-between border-r border-[#e9e5d6] shrink-0 z-50 transition-all duration-300 ease-in-out fixed lg:static inset-y-0 left-0 -translate-x-full lg:translate-x-0 shadow-xs">
        <div class="flex flex-col flex-1 overflow-hidden">
            <!-- Sidebar Header / Logo (Persis SIR-IQOS & SPBU) -->
            <div class="h-16 flex items-center justify-center border-b border-[#e9e5d6] shrink-0 transition-all px-3 bg-white">
                <a href="{{ route('finance.dashboard') }}" class="flex items-center justify-center w-full overflow-hidden">
                    <!-- Logo Full (Expanded) -->
                    <img src="/assets/images/logo-full.png" alt="Mekar Jaya Group" class="h-11 sm:h-12 w-auto object-contain max-w-[200px] shrink-0 sidebar-logo-full" />
                    <!-- Logo Icon (Collapsed) -->
                    <img src="/assets/images/logo.png" alt="Mekar Jaya Group" class="w-10 h-10 object-contain shrink-0 hidden sidebar-logo-compact" />
                </a>
            </div>

            <!-- Sidebar Search Input (Hidden when collapsed) -->
            <div class="p-3 border-b border-[#e9e5d6] shrink-0 sidebar-search-box">
                <div class="relative flex items-center">
                    <svg class="w-4 h-4 absolute left-3 text-slate-400 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="8" />
                        <path d="m21 21-4.3-4.3" />
                    </svg>
                    <input type="text" id="sidebarSearch" placeholder="Cari menu Global FA..."
                        class="w-full pl-9 pr-8 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-[#ca8a04] focus:bg-white transition-all shadow-2xs"
                        oninput="filterSidebar(this.value)" />
                    <button id="searchClearBtn" onclick="clearSearch()" type="button"
                        class="absolute right-2.5 p-0.5 text-slate-400 hover:text-slate-600 rounded-full hover:bg-slate-200/60 transition-colors cursor-pointer hidden"
                        title="Hapus pencarian">
                        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="18" y1="6" x2="6" y2="18"></line>
                            <line x1="6" y1="6" x2="18" y2="18"></line>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Collapsed Search Button (Muncul saat Sidebar Ditutup ala SPBU & IQOS) -->
            <div class="p-2 border-b border-[#e9e5d6] flex justify-center shrink-0 hidden sidebar-collapsed-search">
                <button type="button" onclick="expandSidebar(); document.getElementById('sidebarSearch').focus();"
                    class="w-10 h-10 rounded-xl flex items-center justify-center text-slate-500 hover:text-slate-900 hover:bg-slate-100 transition-all cursor-pointer relative"
                    title="Cari Menu (Ctrl+K)">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="8" />
                        <path d="m21 21-4.3-4.3" />
                    </svg>
                </button>
            </div>

            <!-- Sidebar Navigation Links (Scrollable Navigation Groups) -->
            <div class="flex-1 overflow-y-auto px-2 py-3 space-y-6 no-scrollbar">
                
                <!-- Category 1: IKHTISAR & LAPORAN -->
                <div class="sidebar-group">
                    <div class="px-3 mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400 sidebar-label">IKHTISAR & LAPORAN</div>
                    <nav class="space-y-1.5">
                        
                        <!-- Overview Link (Persis Dashboard Icon ala SPBU & IQOS) -->
                        <a href="{{ route('finance.dashboard') }}"
                           title="Overview"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.dashboard') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect width="7" height="9" x="3" y="3" rx="1" />
                                <rect width="7" height="5" x="14" y="3" rx="1" />
                                <rect width="7" height="9" x="14" y="12" rx="1" />
                                <rect width="7" height="5" x="3" y="16" rx="1" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Overview</span>
                        </a>

                        <!-- Laba Rugi (P&L) Link (Persis PNL Chart Icon ala SPBU & IQOS) -->
                        <a href="{{ route('finance.pnl') }}"
                           title="Laba Rugi (P&L)"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.pnl') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 17l6-6 4 3 8-9" />
                                <circle cx="3" cy="17" r="1" />
                                <circle cx="9" cy="11" r="1" />
                                <circle cx="13" cy="14" r="1" />
                                <circle cx="21" cy="5" r="1" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Laba Rugi (P&L)</span>
                        </a>

                        <!-- Neraca Keuangan (Balance Sheet) Link (Persis Balance Scale ala SPBU & IQOS) -->
                        <a href="{{ route('finance.balance-sheet') }}"
                           title="Neraca Keuangan"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.balance-sheet') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 3v18" />
                                <path d="M3 7h18" />
                                <path d="M3 7l-2 5h7L6 7" />
                                <path d="M18 7l-2 5h7l-2-5" />
                                <path d="M8 21h8" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Neraca Keuangan</span>
                        </a>
                    </nav>
                </div>

                @if(auth()->user()?->canAccessSyncMenu())
                <!-- Category 2: OPERASIONAL & SYNC -->
                <div class="sidebar-group">
                    <div class="px-3 mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400 sidebar-label">
                        OPERASIONAL & SYNC
                    </div>
                    <nav class="space-y-1.5">
                        <!-- Riwayat & Import Data Link (Persis IQOS) -->
                        <a href="{{ route('finance.sync') }}"
                           title="Riwayat & Import Data"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.sync') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8" />
                                <path d="M21 3v5h-5" />
                                <path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16" />
                                <path d="M8 16H3v5" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Riwayat & Import Data</span>
                        </a>

                        <!-- Menu Import Sementara (Data Mentahan / Running) -->
                        <a href="{{ route('finance.temp-import') }}"
                           title="Import Sementara"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.temp-import*') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                                <polyline points="14 2 14 8 20 8" />
                                <line x1="12" y1="18" x2="12" y2="12" />
                                <line x1="9" y1="15" x2="15" y2="15" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Import Sementara</span>
                        </a>
                    </nav>
                </div>
                @endif

                @if(auth()->user()?->canManageMasterUnits())
                <!-- Category: PENGATURAN & MASTER -->
                <div class="sidebar-group">
                    <div class="px-3 mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400 sidebar-label">PENGATURAN & MASTER</div>
                    <nav class="space-y-1.5">
                        <a href="{{ route('finance.master.units') }}"
                           title="Master Unit Bisnis"
                           class="{{ $sidebarItemBase }} {{ request()->routeIs('finance.master.*') ? $sidebarActiveClass : $sidebarInactiveClass }}">
                            <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect width="16" height="20" x="4" y="2" rx="2" />
                                <path d="M9 22v-4h6v4" />
                                <path d="M8 6h.01" />
                                <path d="M16 6h.01" />
                                <path d="M12 6h.01" />
                                <path d="M12 10h.01" />
                                <path d="M12 14h.01" />
                                <path d="M16 10h.01" />
                                <path d="M16 14h.01" />
                                <path d="M8 10h.01" />
                                <path d="M8 14h.01" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Master Unit Bisnis</span>
                        </a>
                    </nav>
                </div>
                @endif

                @if(auth()->user()?->isSuperAdmin())
                <!-- Category 3: KEPATUHAN & STANDAR -->
                <div class="sidebar-group">
                    <div class="px-3 mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400 sidebar-label">KEPATUHAN & RISIKO</div>
                    <nav class="space-y-1.5">
                        <div class="sidebar-item flex items-center text-xs font-semibold text-slate-400 cursor-default rounded-tl-[1.2rem] rounded-br-[1.2rem] rounded-tr-none rounded-bl-none w-full px-3.5 py-2.5 justify-start gap-3" title="Accounting Standards">
                            <svg class="w-5 h-5 shrink-0 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
                                <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
                            </svg>
                            <span class="truncate flex-1 sidebar-label">Accounting Standards</span>
                        </div>
                    </nav>
                </div>
                @endif

                <!-- Empty state saat menu tidak ditemukan (Persis SPBU & IQOS) -->
                <div id="sidebarEmptyState" class="py-8 px-3 text-center hidden">
                    <div class="w-10 h-10 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center mx-auto mb-2.5">
                        <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                    </div>
                    <p class="text-xs font-bold text-slate-700">Menu tidak ditemukan</p>
                    <p class="text-[11px] text-slate-400 mt-0.5">Coba kata kunci yang lain</p>
                    <button onclick="clearSearch()" type="button" class="mt-3 px-3 py-1 bg-slate-100 hover:bg-slate-200 text-slate-600 text-[11px] font-semibold rounded-lg transition-colors cursor-pointer">
                        Reset
                    </button>
                </div>

            </div>
        </div>

        <!-- Sidebar Footer / User Profile & Logout (Persis SPBU & IQOS) -->
        <div class="p-3 border-t border-[#e9e5d6] shrink-0 bg-slate-50/50 flex items-center transition-all mt-auto justify-between sidebar-footer">
            <div class="flex items-center gap-2.5 overflow-hidden">
                <div class="w-8 h-8 rounded-full bg-[#ca8a04] text-white font-bold text-xs flex items-center justify-center shrink-0 shadow-xs" title="{{ $userName }}">
                    {{ $userInitials }}
                </div>
                <div class="flex flex-col truncate min-w-0 sidebar-label">
                    <span class="text-xs font-bold text-slate-900 truncate" title="{{ $userName }}">{{ $userName }}</span>
                    <span class="text-[10px] text-slate-500 font-semibold truncate uppercase" title="{{ $userRole }}">{{ $userRole }}</span>
                </div>
            </div>

            <form action="{{ route('logout') }}" method="POST" class="sidebar-label">
                @csrf
                <button type="submit" class="p-1.5 text-slate-400 hover:text-[#ca8a04] hover:bg-amber-50 rounded-lg transition-colors cursor-pointer shrink-0" title="Keluar ke SuperApp">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                        <polyline points="16 17 21 12 16 7" />
                        <line x1="21" y1="12" x2="9" y2="12" />
                    </svg>
                </button>
            </form>
        </div>
    </aside>

    <!-- MAIN CONTENT AREA -->
    <div class="flex-1 flex flex-col overflow-hidden bg-[#faf8f0]">
        
        <!-- TOPBAR (Identik & Serasi dengan SIR-IQOS & SPBU) -->
        <header class="h-16 bg-white border-b border-slate-200/90 px-4 sm:px-6 flex items-center justify-between sticky top-0 z-30 shrink-0 shadow-xs">
            <!-- Left Section: Sidebar Toggle & Breadcrumb -->
            <div class="flex items-center gap-3 sm:gap-4 min-w-0">
                <!-- Toggle Mobile (Mobile Only) -->
                <button
                    type="button"
                    onclick="toggleSidebar()"
                    class="p-2 -ml-2 text-slate-500 hover:text-slate-800 hover:bg-slate-100 rounded-lg lg:hidden cursor-pointer transition-colors"
                    aria-label="Buka Menu"
                    title="Buka Menu"
                >
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="3" y1="12" x2="21" y2="12"></line>
                        <line x1="3" y1="6" x2="21" y2="6"></line>
                        <line x1="3" y1="18" x2="21" y2="18"></line>
                    </svg>
                </button>

                <!-- Toggle Desktop Collapse (Desktop Only) -->
                <button
                    type="button"
                    onclick="toggleSidebar()"
                    class="hidden lg:flex p-1.5 text-slate-500 hover:text-slate-800 hover:bg-slate-100 rounded-lg cursor-pointer transition-colors"
                    title="Toggle Sidebar (Ctrl+B)"
                >
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect width="18" height="18" x="3" y="3" rx="2" />
                        <path d="M9 3v18" />
                    </svg>
                </button>

                <!-- Breadcrumb Navigation ala SIR-IQOS -->
                <nav class="flex items-center gap-1 sm:gap-1.5 text-xs text-slate-500 font-medium whitespace-nowrap min-w-0">
                    <span class="hidden sm:inline">Mekarjaya Group</span>
                    <span class="inline sm:hidden font-semibold">MJG</span>
                    <span>/</span>
                    <span class="text-slate-900 font-bold shrink-0 text-[#ca8a04]">
                        Global FA
                    </span>
                    <span>/</span>
                    <span class="text-slate-900 font-semibold shrink-0">@yield('title', 'Dashboard Overview')</span>
                </nav>
            </div>

            <!-- Right Section: Date Display & Profile Dropdown (Persis SIR-IQOS) -->
            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <!-- Date Display (Desktop only ala SIR-IQOS) -->
                <div class="hidden lg:block text-xs font-medium text-slate-600 select-none">
                    {{ \Carbon\Carbon::now()->locale('id')->translatedFormat('l, d F Y') }}
                </div>

                <!-- Vertical Divider -->
                <div class="hidden lg:block h-5 w-px bg-slate-200"></div>

                <!-- Profile Dropdown Component (Identik SIR-IQOS) -->
                <div class="relative user-profile-dropdown" id="userProfileDropdown">
                    <button
                        type="button"
                        onclick="toggleProfileDropdown()"
                        class="flex items-center gap-2.5 hover:bg-slate-100/90 p-1 sm:px-2 sm:py-1 rounded-xl transition-all cursor-pointer select-none border border-transparent hover:border-slate-200"
                    >
                        <!-- Avatar Circle -->
                        <div class="relative shrink-0">
                            <div class="w-8 h-8 rounded-full bg-[#ca8a04] text-white font-bold text-xs flex items-center justify-center shadow-xs">
                                {{ $userInitials }}
                            </div>
                        </div>

                        <!-- Nama & Role (Desktop Only, Hidden on Mobile) -->
                        <div class="hidden sm:flex flex-col text-left">
                            <div class="flex items-center gap-1">
                                <span class="text-xs font-bold text-slate-900 leading-tight">{{ $userName }}</span>
                                <svg id="profileChevron" class="w-3.5 h-3.5 text-slate-400 transition-transform duration-200" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </div>
                            <span class="text-[10px] text-slate-500 font-semibold uppercase">{{ $userRole }}</span>
                        </div>
                    </button>

                    <!-- Dropdown Menu Box -->
                    <div
                        id="profileDropdownMenu"
                        class="hidden absolute right-0 mt-2 w-52 bg-white border border-slate-200/90 rounded-2xl shadow-xl p-1.5 z-50 transition-all duration-200 overflow-hidden"
                    >
                        <!-- Header Info (Mobile Only) -->
                        <div class="block sm:hidden px-3.5 py-2 mb-1 border-b border-slate-100 bg-slate-50/70 rounded-xl">
                            <p class="text-xs font-bold text-slate-900">{{ $userName }}</p>
                            <p class="text-[10px] text-slate-500 font-medium mt-0.5 uppercase">{{ $userRole }}</p>
                        </div>

                        <!-- Portal Link -->
                        <a
                            href="{{ route('sso.portal') }}"
                            title="Buka Portal Mekar Jaya Super App"
                            class="flex items-center justify-between gap-2.5 px-3.5 py-2.5 text-xs font-semibold text-slate-700 hover:bg-[#fef9c3] hover:text-[#ca8a04] active:bg-[#fef08a] rounded-xl transition-all cursor-pointer group"
                        >
                            <div class="flex items-center gap-2.5 min-w-0">
                                <svg class="w-4 h-4 text-slate-500 group-hover:text-[#ca8a04] shrink-0 transition-colors" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect width="7" height="7" x="3" y="3" rx="1"></rect>
                                    <rect width="7" height="7" x="14" y="3" rx="1"></rect>
                                    <rect width="7" height="7" x="14" y="14" rx="1"></rect>
                                    <rect width="7" height="7" x="3" y="14" rx="1"></rect>
                                </svg>
                                <span class="truncate">Portal Super App</span>
                            </div>
                            <svg class="w-3.5 h-3.5 text-slate-400 group-hover:text-[#ca8a04] shrink-0 opacity-70" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>
                                <polyline points="15 3 21 3 21 9"></polyline>
                                <line x1="21" y1="3" x2="14" y2="10"></line>
                            </svg>
                        </a>

                        <div class="border-t border-slate-100 my-1 mx-1"></div>

                        <!-- Logout Link -->
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button
                                type="submit"
                                class="w-full flex items-center gap-2.5 px-3.5 py-2.5 text-xs font-semibold text-rose-600 hover:bg-rose-50 active:bg-rose-100 rounded-xl transition-all cursor-pointer"
                            >
                                <svg class="w-4 h-4 text-rose-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                                    <polyline points="16 17 21 12 16 7" />
                                    <line x1="21" y1="12" x2="9" y2="12" />
                                </svg>
                                <span>Logout</span>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <!-- FLASH NOTIFICATIONS -->
        <div class="px-4 sm:px-8 pt-4">
            @if(session('success'))
            <div class="p-3 mb-3 text-xs text-[#713f12] rounded-xl bg-[#fef9c3] border border-[#fde047] flex items-center gap-2.5 shadow-2xs">
                <i data-lucide="check-circle-2" class="w-4 h-4 text-[#ca8a04] shrink-0"></i>
                <div class="font-medium">{{ session('success') }}</div>
            </div>
            @endif

            @if(session('error'))
            <div class="p-3 mb-3 text-xs text-rose-900 rounded-xl bg-rose-50 border border-rose-200 flex items-center gap-2.5">
                <i data-lucide="alert-circle" class="w-4 h-4 text-rose-600 shrink-0"></i>
                <div class="font-medium">{{ session('error') }}</div>
            </div>
            @endif
        </div>

        <!-- VIEW BODY -->
        <main id="mainContentArea" class="flex-1 overflow-y-auto px-4 sm:px-8 py-5 custom-scrollbar relative">
            @yield('content')
        </main>

        <!-- FIXED HORIZONTAL SCROLLBAR TRACK ALA SIR-IQOS (Otomatis Tampil Saat Tabel Laporan Overflow Horizontal) -->
        <div id="fixedHorizontalScrollbar"
             class="hidden bg-white/95 backdrop-blur-xs border-t border-slate-200/90 py-1.5 px-4 shrink-0 transition-all duration-200 flex items-center gap-2 select-none shadow-xs print:hidden z-30"
             title="Klik atau seret scrollbar untuk menggeser kolom tabel (ala SIR-IQOS)">
            <!-- Left Arrow Button ◄ -->
            <button type="button"
                    onclick="scrollActiveReportTable(-250)"
                    class="w-6 h-6 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-600 hover:text-slate-900 flex items-center justify-center shrink-0 cursor-pointer transition-colors shadow-2xs"
                    aria-label="Scroll left">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="15 18 9 12 15 6"></polyline>
                </svg>
            </button>

            <!-- Scrollbar Track Area -->
            <div id="tableScrollTrack" onclick="onTableScrollTrackClick(event)" class="relative flex-1 h-3.5 bg-slate-100 hover:bg-slate-200/70 rounded-full flex items-center px-1 cursor-pointer transition-colors">
                <!-- Draggable Scrollbar Thumb -->
                <div id="tableScrollThumb"
                     onmousedown="onTableThumbMouseDown(event)"
                     ontouchstart="onTableThumbTouchStart(event)"
                     class="h-2 rounded-full bg-slate-400 hover:bg-[#ca8a04] active:bg-[#a16207] cursor-grab active:cursor-grabbing transition-colors duration-150 shadow-2xs"
                     style="width: 48px; transform: translateX(0px);">
                </div>
            </div>

            <!-- Right Arrow Button ► -->
            <button type="button"
                    onclick="scrollActiveReportTable(250)"
                    class="w-6 h-6 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-600 hover:text-slate-900 flex items-center justify-center shrink-0 cursor-pointer transition-colors shadow-2xs"
                    aria-label="Scroll right">
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
            </button>

            <span class="text-[10px] text-slate-400 font-mono font-medium hidden sm:inline whitespace-nowrap pl-1">
                Scrollbar Tabel &bull; SIR-IQOS Sync
            </span>
        </div>
    </div>

    <!-- Sidebar & Filter Scripts (Identik SPBU & IQOS) -->
    <script>
        lucide.createIcons();

        function filterSidebar(query) {
            const items = document.querySelectorAll('.sidebar-item');
            const clearBtn = document.getElementById('searchClearBtn');
            const emptyState = document.getElementById('sidebarEmptyState');
            const q = query.toLowerCase().trim();
            
            if (clearBtn) {
                if (q.length > 0) clearBtn.classList.remove('hidden');
                else clearBtn.classList.add('hidden');
            }
            
            let visibleCount = 0;
            items.forEach(el => {
                const text = el.innerText.toLowerCase();
                const matches = text.includes(q);
                el.style.display = matches ? 'flex' : 'none';
                if (matches) visibleCount++;
            });

            // Sembunyikan judul kategori jika tidak ada menu yang cocok
            document.querySelectorAll('.sidebar-group').forEach(grp => {
                const groupItems = grp.querySelectorAll('.sidebar-item');
                const hasVisible = Array.from(groupItems).some(i => i.style.display !== 'none');
                grp.style.display = hasVisible ? 'block' : 'none';
            });

            if (emptyState) {
                if (visibleCount === 0 && q.length > 0) {
                    emptyState.classList.remove('hidden');
                } else {
                    emptyState.classList.add('hidden');
                }
            }
        }

        function clearSearch() {
            const input = document.getElementById('sidebarSearch');
            if (input) {
                input.value = '';
                filterSidebar('');
                input.focus();
            }
        }

        // User Profile Dropdown Functions (Identik SIR-IQOS)
        function toggleProfileDropdown() {
            const menu = document.getElementById('profileDropdownMenu');
            const chevron = document.getElementById('profileChevron');
            if (!menu) return;
            const isHidden = menu.classList.contains('hidden');
            if (isHidden) {
                menu.classList.remove('hidden');
                if (chevron) chevron.classList.add('rotate-180');
            } else {
                menu.classList.add('hidden');
                if (chevron) chevron.classList.remove('rotate-180');
            }
        }

        document.addEventListener('click', function(e) {
            const dropdown = document.getElementById('userProfileDropdown');
            const menu = document.getElementById('profileDropdownMenu');
            const chevron = document.getElementById('profileChevron');
            if (dropdown && !dropdown.contains(e.target)) {
                if (menu) menu.classList.add('hidden');
                if (chevron) chevron.classList.remove('rotate-180');
            }
        });

        // Sidebar Toggle Functions
        function toggleSidebar() {
            const isMobile = window.innerWidth < 1024;
            const sidebar = document.getElementById('mainSidebar');
            const backdrop = document.getElementById('sidebarBackdrop');
            
            if (isMobile) {
                const isClosed = sidebar.classList.contains('-translate-x-full');
                if (isClosed) {
                    sidebar.classList.remove('-translate-x-full');
                    backdrop.classList.remove('hidden');
                } else {
                    closeMobileSidebar();
                }
            } else {
                const isCollapsed = sidebar.classList.contains('sidebar-collapsed');
                if (isCollapsed) {
                    expandSidebar();
                } else {
                    collapseSidebar();
                }
            }
        }

        function closeMobileSidebar() {
            const sidebar = document.getElementById('mainSidebar');
            const backdrop = document.getElementById('sidebarBackdrop');
            if (sidebar) sidebar.classList.add('-translate-x-full');
            if (backdrop) backdrop.classList.add('hidden');
        }

        function collapseSidebar() {
            const sidebar = document.getElementById('mainSidebar');
            if (!sidebar) return;
            sidebar.classList.remove('w-64');
            sidebar.classList.add('w-16', 'sidebar-collapsed');
            
            document.querySelectorAll('.sidebar-label').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.sidebar-logo-full').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.sidebar-logo-compact').forEach(el => el.classList.remove('hidden'));
            document.querySelectorAll('.sidebar-search-box').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.sidebar-collapsed-search').forEach(el => el.classList.remove('hidden'));
            document.querySelectorAll('.sidebar-item').forEach(el => {
                el.classList.remove('w-full', 'px-3.5', 'py-2.5', 'justify-start', 'gap-3');
                el.classList.add('w-10', 'h-10', 'mx-auto', 'justify-center');
            });
            const footer = document.querySelector('.sidebar-footer');
            if (footer) {
                footer.classList.remove('justify-between');
                footer.classList.add('justify-center');
            }
            
            localStorage.setItem('sidebar_collapsed', 'true');
            lucide.createIcons();
        }

        function expandSidebar() {
            const sidebar = document.getElementById('mainSidebar');
            if (!sidebar) return;
            sidebar.classList.remove('w-16', 'sidebar-collapsed');
            sidebar.classList.add('w-64');
            
            document.querySelectorAll('.sidebar-label').forEach(el => el.classList.remove('hidden'));
            document.querySelectorAll('.sidebar-logo-full').forEach(el => el.classList.remove('hidden'));
            document.querySelectorAll('.sidebar-logo-compact').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.sidebar-search-box').forEach(el => el.classList.remove('hidden'));
            document.querySelectorAll('.sidebar-collapsed-search').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.sidebar-item').forEach(el => {
                el.classList.remove('w-10', 'h-10', 'mx-auto', 'justify-center');
                el.classList.add('w-full', 'px-3.5', 'py-2.5', 'justify-start', 'gap-3');
            });
            const footer = document.querySelector('.sidebar-footer');
            if (footer) {
                footer.classList.remove('justify-center');
                footer.classList.add('justify-between');
            }
            
            localStorage.setItem('sidebar_collapsed', 'false');
            lucide.createIcons();
        }

        // Restore saved preference on page load (desktop only)
        document.addEventListener('DOMContentLoaded', () => {
            if (window.innerWidth >= 1024 && localStorage.getItem('sidebar_collapsed') === 'true') {
                collapseSidebar();
            }

            // Close mobile sidebar on item click
            document.querySelectorAll('.sidebar-item').forEach(el => {
                el.addEventListener('click', () => {
                    if (window.innerWidth < 1024) closeMobileSidebar();
                });
            });

            // Keyboard shortcut Ctrl+B / Cmd+B to toggle sidebar & Ctrl+K to search
            window.addEventListener('keydown', (e) => {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'b') {
                    e.preventDefault();
                    toggleSidebar();
                }
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    if (document.getElementById('mainSidebar').classList.contains('sidebar-collapsed')) {
                        expandSidebar();
                    }
                    const searchInput = document.getElementById('sidebarSearch');
                    if (searchInput) searchInput.focus();
                }
            });

            // Inisialisasi Sinkronisasi Scrollbar Horisontal ala SIR-IQOS
            initReportTableScrollbar();
        });

        // =========================================================================
        // SINKRONISASI SCROLLBAR TABEL LAPORAN (ALA SIR-IQOS & SPBU)
        // =========================================================================
        let activeScrollableTable = null;
        let isDraggingTableThumb = false;
        let thumbDragStartX = 0;
        let thumbInitialScrollLeft = 0;

        function getActiveReportTable() {
            const containers = document.querySelectorAll('main .overflow-x-auto, main .custom-scrollbar, main .custom-balance-scroll');
            for (const el of containers) {
                if (el.scrollWidth > el.clientWidth + 2 && el.offsetParent !== null) {
                    return el;
                }
            }
            return null;
        }

        function updateHorizontalScrollbarMetrics() {
            const bar = document.getElementById('fixedHorizontalScrollbar');
            const track = document.getElementById('tableScrollTrack');
            const thumb = document.getElementById('tableScrollThumb');
            if (!bar || !track || !thumb) return;

            activeScrollableTable = getActiveReportTable();
            if (!activeScrollableTable) {
                bar.classList.add('hidden');
                return;
            }

            bar.classList.remove('hidden');

            const clientW = activeScrollableTable.clientWidth || 1;
            const scrollW = activeScrollableTable.scrollWidth || 1;
            const scrollL = activeScrollableTable.scrollLeft || 0;
            const trackW = track.clientWidth || 1;

            const minThumbW = 40;
            const ratio = clientW / scrollW;
            const thumbW = Math.max(minThumbW, Math.min(trackW * ratio, trackW));
            const maxTrack = trackW - thumbW;
            const maxScroll = scrollW - clientW;

            const thumbLeftPos = maxScroll > 0 ? (scrollL / maxScroll) * maxTrack : 0;

            thumb.style.width = Math.round(thumbW) + 'px';
            thumb.style.transform = `translateX(${Math.round(thumbLeftPos)}px)`;
        }

        function scrollActiveReportTable(offset) {
            if (!activeScrollableTable) activeScrollableTable = getActiveReportTable();
            if (activeScrollableTable) {
                activeScrollableTable.scrollBy({ left: offset, behavior: 'smooth' });
            }
        }

        function onTableScrollTrackClick(e) {
            if (isDraggingTableThumb || !activeScrollableTable) return;
            const track = document.getElementById('tableScrollTrack');
            const thumb = document.getElementById('tableScrollThumb');
            if (!track || !thumb) return;

            const rect = track.getBoundingClientRect();
            const clickX = e.clientX - rect.left;
            const trackW = track.clientWidth || 1;
            const thumbW = parseFloat(thumb.style.width) || 40;
            const maxTrack = trackW - thumbW;
            const maxScroll = activeScrollableTable.scrollWidth - activeScrollableTable.clientWidth;

            if (maxTrack > 0 && maxScroll > 0) {
                const targetThumbLeft = Math.max(0, Math.min(clickX - (thumbW / 2), maxTrack));
                const targetScroll = (targetThumbLeft / maxTrack) * maxScroll;
                activeScrollableTable.scrollTo({ left: targetScroll, behavior: 'smooth' });
            }
        }

        function onTableThumbMouseDown(e) {
            e.preventDefault();
            if (!activeScrollableTable) activeScrollableTable = getActiveReportTable();
            if (!activeScrollableTable) return;

            isDraggingTableThumb = true;
            thumbDragStartX = e.clientX;
            thumbInitialScrollLeft = activeScrollableTable.scrollLeft;

            window.addEventListener('mousemove', onTableThumbMouseMove);
            window.addEventListener('mouseup', onTableThumbMouseUp);
            document.body.style.userSelect = 'none';
        }

        function onTableThumbMouseMove(e) {
            if (!isDraggingTableThumb || !activeScrollableTable) return;
            const track = document.getElementById('tableScrollTrack');
            const thumb = document.getElementById('tableScrollThumb');
            if (!track || !thumb) return;

            const deltaX = e.clientX - thumbDragStartX;
            const trackW = track.clientWidth || 1;
            const thumbW = parseFloat(thumb.style.width) || 40;
            const maxTrack = trackW - thumbW;
            const maxScroll = activeScrollableTable.scrollWidth - activeScrollableTable.clientWidth;
            if (maxTrack <= 0 || maxScroll <= 0) return;

            const scrollDelta = (deltaX / maxTrack) * maxScroll;
            activeScrollableTable.scrollLeft = Math.max(0, Math.min(thumbInitialScrollLeft + scrollDelta, maxScroll));
            updateHorizontalScrollbarMetrics();
        }

        function onTableThumbMouseUp() {
            isDraggingTableThumb = false;
            window.removeEventListener('mousemove', onTableThumbMouseMove);
            window.removeEventListener('mouseup', onTableThumbMouseUp);
            document.body.style.userSelect = '';
        }

        function onTableThumbTouchStart(e) {
            if (!e.touches[0]) return;
            if (!activeScrollableTable) activeScrollableTable = getActiveReportTable();
            if (!activeScrollableTable) return;

            isDraggingTableThumb = true;
            thumbDragStartX = e.touches[0].clientX;
            thumbInitialScrollLeft = activeScrollableTable.scrollLeft;

            window.addEventListener('touchmove', onTableThumbTouchMove, { passive: false });
            window.addEventListener('touchend', onTableThumbTouchEnd);
        }

        function onTableThumbTouchMove(e) {
            if (!isDraggingTableThumb || !activeScrollableTable || !e.touches[0]) return;
            e.preventDefault();
            const track = document.getElementById('tableScrollTrack');
            const thumb = document.getElementById('tableScrollThumb');
            if (!track || !thumb) return;

            const deltaX = e.touches[0].clientX - thumbDragStartX;
            const trackW = track.clientWidth || 1;
            const thumbW = parseFloat(thumb.style.width) || 40;
            const maxTrack = trackW - thumbW;
            const maxScroll = activeScrollableTable.scrollWidth - activeScrollableTable.clientWidth;
            if (maxTrack <= 0 || maxScroll <= 0) return;

            const scrollDelta = (deltaX / maxTrack) * maxScroll;
            activeScrollableTable.scrollLeft = Math.max(0, Math.min(thumbInitialScrollLeft + scrollDelta, maxScroll));
            updateHorizontalScrollbarMetrics();
        }

        function onTableThumbTouchEnd() {
            isDraggingTableThumb = false;
            window.removeEventListener('touchmove', onTableThumbTouchMove);
            window.removeEventListener('touchend', onTableThumbTouchEnd);
        }

        function initReportTableScrollbar() {
            updateHorizontalScrollbarMetrics();
            document.querySelectorAll('main .overflow-x-auto, main .custom-scrollbar, main .custom-balance-scroll').forEach(el => {
                el.addEventListener('scroll', updateHorizontalScrollbarMetrics);
            });
            window.addEventListener('resize', updateHorizontalScrollbarMetrics);
            const mainEl = document.getElementById('mainContentArea');
            if (mainEl) mainEl.addEventListener('scroll', updateHorizontalScrollbarMetrics);
        }

        window.EXCEL_CHUNK_THRESHOLD_BYTES = 10 * 1024 * 1024;
        window.EXCEL_CHUNK_SIZE_BYTES = 5 * 1024 * 1024;

        window.generateUploadUuid = function () {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                const r = Math.random() * 16 | 0;
                const v = c === 'x' ? r : (r & 0x3 | 0x8);
                return v.toString(16);
            });
        };

        window.uploadExcelInChunks = async function (file, { chunkUrl, csrfToken, onProgress }) {
            const uploadId = window.generateUploadUuid();
            const chunkSize = window.EXCEL_CHUNK_SIZE_BYTES;
            const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));

            for (let i = 0; i < totalChunks; i++) {
                const start = i * chunkSize;
                const end = Math.min(file.size, start + chunkSize);
                const blob = file.slice(start, end);

                let lastError = null;
                let completedResult = null;
                for (let attempt = 1; attempt <= 3; attempt++) {
                    try {
                        const fd = new FormData();
                        fd.append('upload_id', uploadId);
                        fd.append('filename', file.name);
                        fd.append('chunk_index', String(i));
                        fd.append('total_chunks', String(totalChunks));
                        fd.append('total_size', String(file.size));
                        fd.append('chunk', blob, file.name + '.part');

                        const res = await fetch(chunkUrl, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: fd
                        });
                        const data = await res.json();
                        if (!res.ok || !data.success) {
                            throw new Error(data.message || `Gagal mengunggah potongan ${i + 1}/${totalChunks}.`);
                        }
                        completedResult = data;
                        lastError = null;
                        break;
                    } catch (err) {
                        lastError = err;
                        if (attempt < 3) {
                            await new Promise(r => setTimeout(r, 600 * attempt));
                        }
                    }
                }

                if (lastError) {
                    throw lastError;
                }

                if (typeof onProgress === 'function') {
                    const pct = Math.round(((i + 1) / totalChunks) * 100);
                    onProgress({
                        percent: pct,
                        chunkIndex: i + 1,
                        totalChunks: totalChunks,
                        fileName: file.name,
                        completed: Boolean(completedResult && completedResult.completed)
                    });
                }
            }

            return uploadId;
        };
    </script>
    @yield('scripts')
</body>
</html>
