@props([
    'data' => [],
])

@php
    $periods = config('traffic.periods', []);
    $payload = [
        'period' => $data['period'] ?? config('traffic.default_period', '24h'),
        'periods' => collect($periods)->mapWithKeys(
            fn ($period, $key) => [$key => $period['label'] ?? $key]
        )->all(),
        'endpoint' => route('admin.traffic-stats'),
        'data' => $data,
    ];
    $metrics = $data['metrics'] ?? ['visitors' => 0, 'requests' => 0, 'server_errors' => 0];
    $meta = $data['meta'] ?? [];
    $sourceFiles = $meta['source_files'] ?? [];
@endphp

<script>
    window.trafficDashboardPayload = @json($payload);
</script>

<div
    x-data="trafficDashboard(window.trafficDashboardPayload)"
    class="grid grid-cols-1 gap-5 sm:gap-8 xl:grid-cols-3"
>
    {{-- ================= LEFT: VISITOR STATISTICS ================= --}}
    <div class="flex h-full flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm transition-all duration-300 hover:shadow-md sm:rounded-3xl xl:col-span-2">
        <div class="border-b border-slate-100 p-4 sm:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-base font-bold text-slate-900 sm:text-xl">
                        Statistik Pengunjung Website
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-500 sm:text-sm">
                        Sumber data:
                        <span x-text="(data.meta && data.meta.source_label) ? data.meta.source_label : 'Access log server'">Access log server</span>
                    </p>
                </div>

                <div class="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1">
                    @foreach($periods as $periodKey => $periodConfig)
                        <button
                            type="button"
                            x-on:click="setPeriod('{{ $periodKey }}')"
                            :disabled="loading"
                            :class="period === '{{ $periodKey }}'
                                ? 'bg-[#AE7C18] text-white shadow-sm'
                                : 'text-slate-500 hover:bg-white hover:text-slate-800'"
                            class="rounded-lg px-2.5 py-1.5 text-[11px] font-semibold transition-all duration-200 disabled:cursor-wait disabled:opacity-70 sm:text-xs"
                        >
                            {{ $periodConfig['label'] ?? $periodKey }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="p-4 sm:p-6">
            {{-- Metrics --}}
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3 sm:gap-3">
                <button
                    type="button"
                    x-on:click="setMetric('visitors')"
                    :class="metric === 'visitors'
                        ? 'border-[#AE7C18] bg-[#AE7C18]/5 ring-1 ring-[#AE7C18]/20'
                        : 'border-slate-200 bg-white hover:border-slate-300'"
                    class="rounded-2xl border p-3 text-left transition-all duration-200"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 sm:text-[11px]">
                            Pengunjung
                        </span>
                        <x-heroicon-o-users class="h-4 w-4 text-[#AE7C18]"/>
                    </div>
                    <p class="mt-1 text-xl font-bold tracking-tight text-slate-900 sm:text-2xl" x-text="formatNumber(metrics.visitors)">
                        {{ number_format((int) ($metrics['visitors'] ?? 0), 0, ',', '.') }}
                    </p>
                    <p class="mt-0.5 text-[10px] text-slate-400">
                        Estimasi IP unik
                    </p>
                </button>

                <button
                    type="button"
                    x-on:click="setMetric('requests')"
                    :class="metric === 'requests'
                        ? 'border-[#AE7C18] bg-[#AE7C18]/5 ring-1 ring-[#AE7C18]/20'
                        : 'border-slate-200 bg-white hover:border-slate-300'"
                    class="rounded-2xl border p-3 text-left transition-all duration-200"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 sm:text-[11px]">
                            Permintaan
                        </span>
                        <x-heroicon-o-arrow-path-rounded-square class="h-4 w-4 text-slate-500"/>
                    </div>
                    <p class="mt-1 text-xl font-bold tracking-tight text-slate-900 sm:text-2xl" x-text="formatNumber(metrics.requests)">
                        {{ number_format((int) ($metrics['requests'] ?? 0), 0, ',', '.') }}
                    </p>
                    <p class="mt-0.5 text-[10px] text-slate-400">
                        Total HTTP request
                    </p>
                </button>

                <button
                    type="button"
                    x-on:click="setMetric('server_errors')"
                    :class="metric === 'server_errors'
                        ? 'border-[#AE7C18] bg-[#AE7C18]/5 ring-1 ring-[#AE7C18]/20'
                        : 'border-slate-200 bg-white hover:border-slate-300'"
                    class="rounded-2xl border p-3 text-left transition-all duration-200"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 sm:text-[11px]">
                            Error server
                        </span>
                        <x-heroicon-o-exclamation-triangle class="h-4 w-4 text-red-500"/>
                    </div>
                    <p class="mt-1 text-xl font-bold tracking-tight text-slate-900 sm:text-2xl" x-text="formatNumber(metrics.server_errors)">
                        {{ number_format((int) ($metrics['server_errors'] ?? 0), 0, ',', '.') }}
                    </p>
                    <p class="mt-0.5 text-[10px] text-slate-400">
                        HTTP status 500–599
                    </p>
                </button>
            </div>

            {{-- Source / limitation notice --}}
            <div
                x-show="data.meta && data.meta.available === false"
                x-cloak
                class="mt-3 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-[11px] text-amber-800"
            >
                <x-heroicon-o-exclamation-circle class="mt-0.5 h-4 w-4 shrink-0"/>
                <span x-text="data.meta ? data.meta.message : 'Access log server belum dapat dibaca.'"></span>
            </div>

            <div
                x-show="data.meta && data.meta.limitation"
                x-cloak
                class="mt-3 flex items-start gap-2 rounded-xl border border-sky-200 bg-sky-50 px-3 py-2.5 text-[11px] text-sky-800"
            >
                <x-heroicon-o-information-circle class="mt-0.5 h-4 w-4 shrink-0"/>
                <span x-text="data.meta ? data.meta.limitation : ''"></span>
            </div>

            <div
                x-show="data.meta && data.meta.truncated"
                x-cloak
                class="mt-3 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-[11px] text-amber-800"
            >
                <x-heroicon-o-exclamation-triangle class="mt-0.5 h-4 w-4 shrink-0"/>
                <span>File log melebihi batas baca. Statistik hanya dihitung dari bagian terbaru log.</span>
            </div>

            {{-- Chart --}}
            <div class="relative mt-4">
                <div class="pointer-events-none absolute right-0 top-0 z-10 rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-semibold text-slate-500">
                    <span x-text="metricLabel"></span>
                </div>

                <div x-ref="trafficChart" class="w-full"></div>

                <div
                    x-show="loading"
                    x-cloak
                    class="absolute inset-0 flex items-center justify-center rounded-xl bg-white/70 backdrop-blur-[1px]"
                >
                    <span class="h-6 w-6 animate-spin rounded-full border-2 border-[#AE7C18]/30 border-t-[#AE7C18]"></span>
                </div>
            </div>

            <p
                x-show="error"
                x-cloak
                class="mt-2 text-[11px] font-medium text-red-600"
                x-text="error"
            ></p>

            <div class="mt-2 flex flex-col gap-1 text-[10px] text-slate-400 sm:flex-row sm:items-center sm:justify-between">
                <span>
                    Pengunjung adalah estimasi berdasarkan jumlah IP unik, bukan jumlah orang.
                </span>
                <span class="shrink-0">Zona waktu: {{ $meta['timezone'] ?? 'Asia/Makassar' }}</span>
            </div>
        </div>
    </div>

    {{-- ================= RIGHT: TOP TRAFFIC ================= --}}
    <div class="flex h-full flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm transition-all duration-300 hover:shadow-md sm:rounded-3xl">
        <div class="border-b border-slate-100 p-4 sm:p-6">
            <h2 class="text-base font-bold text-slate-900 sm:text-xl">
                Trafik Tertinggi
            </h2>
            <p class="mt-0.5 text-xs text-slate-500 sm:text-sm">
                <span x-text="currentPeriodLabel"></span> · berdasarkan jumlah permintaan
            </p>

            <div
                class="mt-4 grid w-full grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1"
                role="tablist"
                aria-label="Kategori trafik tertinggi"
            >
                <button
                    type="button"
                    role="tab"
                    x-on:click="setTab('country')"
                    :class="activeTab === 'country'
                        ? 'bg-white text-slate-900 shadow-sm'
                        : 'text-slate-500 hover:text-slate-800'"
                    :aria-selected="activeTab === 'country'"
                    class="inline-flex w-full min-w-0 items-center justify-center whitespace-nowrap rounded-lg px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    Negara
                </button>
                <button
                    type="button"
                    role="tab"
                    x-on:click="setTab('method')"
                    :class="activeTab === 'method'
                        ? 'bg-white text-slate-900 shadow-sm'
                        : 'text-slate-500 hover:text-slate-800'"
                    :aria-selected="activeTab === 'method'"
                    class="inline-flex w-full min-w-0 items-center justify-center whitespace-nowrap rounded-lg px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    Permintaan
                </button>
                <button
                    type="button"
                    role="tab"
                    x-on:click="setTab('domain')"
                    :class="activeTab === 'domain'
                        ? 'bg-white text-slate-900 shadow-sm'
                        : 'text-slate-500 hover:text-slate-800'"
                    :aria-selected="activeTab === 'domain'"
                    class="inline-flex w-full min-w-0 items-center justify-center whitespace-nowrap rounded-lg px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    Domain
                </button>
            </div>
        </div>

        <div class="relative flex-1 p-3 sm:p-5">
            <div
                x-show="loading"
                x-cloak
                class="absolute inset-0 z-10 flex items-center justify-center rounded-xl bg-white/70 backdrop-blur-[1px]"
            >
                <span class="h-6 w-6 animate-spin rounded-full border-2 border-[#AE7C18]/30 border-t-[#AE7C18]"></span>
            </div>

            <div class="space-y-2.5 sm:space-y-3">
                <template x-for="(row, index) in activeRows" :key="activeTab + '-' + row.label">
                    <div class="group rounded-xl border border-slate-100 bg-slate-50/50 p-3 transition hover:border-[#AE7C18]/40 hover:bg-white hover:shadow-sm sm:rounded-2xl">
                        <div class="flex items-center gap-3">
                            <span
                                class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-[10px] font-bold"
                                :class="index === 0
                                    ? 'bg-[#AE7C18] text-white'
                                    : 'bg-slate-100 text-slate-500'"
                                x-text="index + 1"
                            ></span>

                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span
                                        class="truncate text-xs font-bold text-slate-900 sm:text-sm"
                                        :title="row.label"
                                        x-text="row.label"
                                    ></span>
                                    <span class="shrink-0 text-[11px] font-semibold text-slate-500 sm:text-xs">
                                        <span x-text="formatNumber(row.requests)"></span>
                                        <span class="font-normal text-slate-400">req</span>
                                    </span>
                                </div>

                                <div class="mt-1.5 flex items-center gap-2">
                                    <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-200/60">
                                        <div
                                            class="h-full rounded-full bg-[#AE7C18] transition-all duration-500"
                                            :style="'width: ' + Math.min(100, Number(row.percentage || 0)) + '%'"
                                        ></div>
                                    </div>
                                    <span class="w-11 shrink-0 text-right text-[10px] font-semibold text-slate-400 sm:text-[11px]"
                                          x-text="formatPercent(row.percentage)"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            {{-- Empty state --}}
            <div
                x-show="!loading && activeRows.length === 0"
                x-cloak
                class="flex min-h-[260px] flex-col items-center justify-center px-4 py-8 text-center sm:min-h-[300px]"
            >
                <div class="flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 sm:h-12 sm:w-12">
                    <x-heroicon-o-chart-bar class="h-5 w-5 text-slate-300 sm:h-6 sm:w-6"/>
                </div>
                <p class="mt-3 text-xs font-semibold text-slate-700 sm:text-sm">
                    Belum ada data trafik
                </p>
                <p class="mt-1 max-w-xs text-[11px] leading-relaxed text-slate-400" x-text="emptyMessage()"></p>
            </div>
        </div>

        <div class="border-t border-slate-100 px-4 py-3 text-[10px] text-slate-400 sm:px-5">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <span>
                    Sumber: <span x-text="data.meta ? data.meta.source_label : 'Access log server'"></span>
                    @if($sourceFiles !== [])
                        · {{ implode(', ', array_slice($sourceFiles, 0, 2)) }}{{ count($sourceFiles) > 2 ? ' +' . (count($sourceFiles) - 2) : '' }}
                    @endif
                </span>
                <span>
                    Maks. 10 baris · diurutkan dari permintaan terbanyak
                </span>
            </div>
        </div>
    </div>
</div>
