@props([
    'defaultPeriod' => '24h',
])

@php
    $now = now();

    $periods = [
        '1h' => [
            'label' => 'Sejam Terakhir',
            'labels' => collect(range(11, 0))->map(fn ($i) => $now->copy()->subMinutes($i * 5)->format('H:i'))->all(),
            'base' => ['visitors' => 7, 'requests' => 26, 'server_errors' => 0.25],
            'phase' => 0.4,
        ],
        '24h' => [
            'label' => '24 Jam',
            'labels' => collect(range(11, 0))->map(fn ($i) => $now->copy()->subHours($i * 2)->format('H:00'))->all(),
            'base' => ['visitors' => 107, 'requests' => 405, 'server_errors' => 1.5],
            'phase' => 0.8,
        ],
        '7d' => [
            'label' => '7 Hari',
            'labels' => collect(range(6, 0))->map(fn ($i) => $now->copy()->subDays($i)->format('d/m'))->all(),
            'base' => ['visitors' => 1277, 'requests' => 4630, 'server_errors' => 14],
            'phase' => 1.1,
        ],
        '1mo' => [
            'label' => '1 Bulan',
            'labels' => collect(range(14, 0))->map(fn ($i) => $now->copy()->subDays($i * 2)->format('d/m'))->all(),
            'base' => ['visitors' => 2420, 'requests' => 8560, 'server_errors' => 27],
            'phase' => 1.4,
        ],
    ];

    $buildSeries = function (int $points, float $base, float $phase, int $seed): array {
        $values = [];

        for ($i = 0; $i < $points; $i++) {
            $progress = $points > 1 ? $i / ($points - 1) : 0;
            $wave = sin($progress * M_PI * 2 + $phase);
            $jitter = (sin(($i * 7 + $seed) * 1.37) + 1) / 2;
            $trend = 0.9 + ($progress * 0.18);
            $multiplier = $trend * (1 + 0.26 * $wave) + 0.16 * ($jitter - 0.5);

            $values[] = max(0, (int) round($base * $multiplier));
        }

        return $values;
    };

    $trafficData = [];

    foreach ($periods as $key => $config) {
        $points = count($config['labels']);
        $series = [];
        $totals = [];

        foreach (['visitors', 'requests', 'server_errors'] as $index => $metric) {
            $series[$metric] = $buildSeries(
                $points,
                $config['base'][$metric],
                $config['phase'] + ($index * 0.35),
                $index + 3
            );
            $totals[$metric] = array_sum($series[$metric]);
        }

        $trafficData[$key] = [
            'label' => $config['label'],
            'labels' => $config['labels'],
            'series' => $series,
            'totals' => $totals,
        ];
    }

    $periodKeys = array_keys($trafficData);
    $initialPeriod = in_array($defaultPeriod, $periodKeys, true) ? $defaultPeriod : '24h';
    $initial = $trafficData[$initialPeriod];

    $payload = [
        'defaultPeriod' => $initialPeriod,
        'data' => $trafficData,
    ];
@endphp

<div
    x-data="trafficVisitorStats(@js($payload))"
    class="flex h-full flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm transition-all duration-300 hover:shadow-md sm:rounded-3xl"
>
    {{-- Panel Header --}}
    <div class="border-b border-slate-100 p-4 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-slate-900 sm:text-xl">
                    Statistik Pengunjung Website
                </h2>
                <p class="mt-0.5 text-xs text-slate-500 sm:text-sm">
                    Ringkasan kunjungan dan permintaan website
                </p>
            </div>

            <x-admin.traffic.simulation-badge />
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-2">
            <div class="inline-flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1" role="group" aria-label="Filter periode trafik">
                @foreach($trafficData as $periodKey => $period)
                    <button
                        type="button"
                        x-on:click="setPeriod('{{ $periodKey }}')"
                        :class="period === '{{ $periodKey }}'
                            ? 'bg-white text-[#AE7C18] shadow-sm'
                            : 'text-slate-500 hover:bg-white/70 hover:text-slate-700'"
                        :aria-pressed="period === '{{ $periodKey }}'"
                        class="rounded-lg px-2.5 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-3 sm:text-xs"
                    >
                        {{ $period['label'] }}
                    </button>
                @endforeach
            </div>
            <span class="ml-auto hidden text-[10px] font-medium text-slate-400 sm:inline">
                Periode tampilan
            </span>
        </div>
    </div>

    {{-- Panel Body --}}
    <div class="flex flex-1 flex-col p-4 sm:p-6">
        {{-- Summary Cards --}}
        <div class="grid grid-cols-3 gap-2 sm:gap-3">
            <x-admin.traffic.summary-card title="Pengunjung" hint="Pengunjung unik">
                <x-slot:icon>
                    <x-heroicon-o-users class="h-4 w-4 sm:h-5 sm:w-5" />
                </x-slot:icon>

                <span x-text="formatNumber(totals.visitors)">{{ number_format($initial['totals']['visitors'], 0, ',', '.') }}</span>
            </x-admin.traffic.summary-card>

            <x-admin.traffic.summary-card
                title="Permintaan"
                hint="Total request"
                iconBg="bg-slate-100"
                iconColor="text-slate-600"
            >
                <x-slot:icon>
                    <x-heroicon-o-arrow-path-rounded-square class="h-4 w-4 sm:h-5 sm:w-5" />
                </x-slot:icon>

                <span x-text="formatNumber(totals.requests)">{{ number_format($initial['totals']['requests'], 0, ',', '.') }}</span>
            </x-admin.traffic.summary-card>

            <x-admin.traffic.summary-card
                title="Error Server"
                hint="Status 5xx"
                iconBg="bg-amber-50"
                iconColor="text-[#AE7C18]"
            >
                <x-slot:icon>
                    <x-heroicon-o-exclamation-triangle class="h-4 w-4 sm:h-5 sm:w-5" />
                </x-slot:icon>

                <span x-text="formatNumber(totals.server_errors)">{{ number_format($initial['totals']['server_errors'], 0, ',', '.') }}</span>
            </x-admin.traffic.summary-card>
        </div>

        {{-- Chart Header & Metric Selector --}}
        <div class="mt-5 flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-xs font-bold text-slate-800 sm:text-sm" x-text="metricLabel + ' · ' + periodLabel">
                    Pengunjung · {{ $initial['label'] }}
                </p>
                <p class="mt-0.5 text-[11px] text-slate-400">
                    Grafik trafik berdasarkan waktu
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Pilih metrik grafik">
                <button
                    type="button"
                    x-on:click="setMetric('visitors')"
                    :class="metric === 'visitors'
                        ? 'border-[#E7D3A8] bg-[#FDF8EE] text-[#AE7C18]'
                        : 'border-slate-200 bg-white text-slate-500 hover:border-slate-300 hover:text-slate-700'"
                    :aria-pressed="metric === 'visitors'"
                    class="inline-flex items-center gap-1.5 rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    <span class="h-2 w-2 rounded-full" :class="metric === 'visitors' ? 'bg-[#AE7C18]' : 'bg-slate-300'"></span>
                    Pengunjung
                </button>

                <button
                    type="button"
                    x-on:click="setMetric('requests')"
                    :class="metric === 'requests'
                        ? 'border-slate-300 bg-slate-50 text-slate-800'
                        : 'border-slate-200 bg-white text-slate-500 hover:border-slate-300 hover:text-slate-700'"
                    :aria-pressed="metric === 'requests'"
                    class="inline-flex items-center gap-1.5 rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    <span class="h-2 w-2 rounded-full" :class="metric === 'requests' ? 'bg-slate-600' : 'bg-slate-300'"></span>
                    Permintaan
                </button>

                <button
                    type="button"
                    x-on:click="setMetric('server_errors')"
                    :class="metric === 'server_errors'
                        ? 'border-[#E7D3A8] bg-[#FDF8EE] text-[#AE7C18]'
                        : 'border-slate-200 bg-white text-slate-500 hover:border-slate-300 hover:text-slate-700'"
                    :aria-pressed="metric === 'server_errors'"
                    class="inline-flex items-center gap-1.5 rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2.5 sm:text-xs"
                >
                    <span class="h-2 w-2 rounded-full" :class="metric === 'server_errors' ? 'bg-[#C4902C]' : 'bg-slate-300'"></span>
                    Error Server
                </button>
            </div>
        </div>

        {{-- Traffic Chart --}}
        <div class="relative mt-3 min-h-[250px] flex-1 sm:min-h-[280px]">
            <div x-ref="chart" class="w-full"></div>

            <div
                x-show="chartError"
                x-cloak
                class="absolute inset-0 flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-4 text-center text-xs text-slate-500"
            >
                <x-heroicon-o-chart-bar class="h-6 w-6 text-slate-300" />
                Grafik tidak dapat dimuat saat ini.
            </div>
        </div>
    </div>

    <div class="border-t border-slate-100 px-4 py-3 text-[10px] leading-relaxed text-slate-400 sm:px-6">
        Data simulasi untuk pratinjau UI dan belum terhubung ke access log server.
    </div>
</div>

@push('scripts')
<script>
window.trafficVisitorStats = function (payload) {
    const metricMeta = {
        visitors: { label: 'Pengunjung', color: '#AE7C18' },
        requests: { label: 'Permintaan', color: '#475569' },
        server_errors: { label: 'Error Server', color: '#C4902C' },
    };

    const toLocaleNumber = (value) => Number(value || 0).toLocaleString('id-ID');

    const toCompactNumber = (value) => {
        if (value >= 1000000) {
            return (value / 1000000).toFixed(1).replace('.', ',') + ' Jt';
        }
        if (value >= 1000) {
            return Math.round(value / 1000) + ' Rb';
        }
        return String(value);
    };

    const loadApexCharts = () => {
        if (typeof window.ApexCharts !== 'undefined') {
            return Promise.resolve(window.ApexCharts);
        }

        if (!window.__eazywearApexChartsPromise) {
            window.__eazywearApexChartsPromise = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'https://cdn.jsdelivr.net/npm/apexcharts';
                script.async = true;
                script.onload = () => resolve(window.ApexCharts);
                script.onerror = () => reject(new Error('ApexCharts gagal dimuat.'));
                document.head.appendChild(script);
            });
        }

        return window.__eazywearApexChartsPromise;
    };

    return {
        period: payload.defaultPeriod || '24h',
        metric: 'visitors',
        data: payload.data || {},
        metricMeta,
        chart: null,
        chartError: false,

        init() {
            this.$nextTick(() => this.renderChart());
        },

        get current() {
            return this.data[this.period] || {
                label: this.period,
                labels: [],
                series: { visitors: [], requests: [], server_errors: [] },
                totals: { visitors: 0, requests: 0, server_errors: 0 },
            };
        },

        get totals() {
            return this.current.totals || { visitors: 0, requests: 0, server_errors: 0 };
        },

        get periodLabel() {
            return this.current.label || this.period;
        },

        get metricLabel() {
            return (this.metricMeta[this.metric] || this.metricMeta.visitors).label;
        },

        setPeriod(period) {
            if (!this.data[period] || this.period === period) {
                return;
            }

            this.period = period;
            this.updateChart();
        },

        setMetric(metric) {
            if (!this.metricMeta[metric] || this.metric === metric) {
                return;
            }

            this.metric = metric;
            this.updateChart();
        },

        formatNumber(value) {
            return toLocaleNumber(value);
        },

        chartOptions() {
            const isMobile = window.innerWidth < 640;
            const meta = this.metricMeta[this.metric] || this.metricMeta.visitors;
            const series = (this.current.series && this.current.series[this.metric]) || [];

            return {
                chart: {
                    type: 'area',
                    height: isMobile ? 240 : 280,
                    toolbar: { show: false },
                    zoom: { enabled: false },
                    fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
                    animations: { enabled: true, speed: 350 },
                },
                series: [{
                    name: meta.label,
                    data: series,
                }],
                xaxis: {
                    categories: this.current.labels || [],
                    labels: {
                        rotate: 0,
                        hideOverlappingLabels: true,
                        trim: true,
                        style: {
                            colors: '#94A3B8',
                            fontSize: isMobile ? '10px' : '11px',
                        },
                    },
                    axisBorder: { show: false },
                    axisTicks: { show: false },
                    tooltip: { enabled: false },
                },
                yaxis: {
                    labels: {
                        style: {
                            colors: '#94A3B8',
                            fontSize: isMobile ? '10px' : '11px',
                        },
                        formatter: (value) => toCompactNumber(value),
                    },
                },
                stroke: {
                    curve: 'smooth',
                    width: isMobile ? 2.5 : 3,
                },
                colors: [meta.color],
                fill: {
                    type: 'gradient',
                    gradient: {
                        shadeIntensity: 1,
                        opacityFrom: 0.35,
                        opacityTo: 0.04,
                        stops: [0, 100],
                    },
                },
                grid: {
                    borderColor: '#F1F5F9',
                    strokeDashArray: 5,
                    padding: {
                        left: isMobile ? 0 : 6,
                        right: isMobile ? 0 : 6,
                    },
                },
                markers: {
                    size: 0,
                    hover: { size: 5 },
                    strokeColors: '#FFFFFF',
                    strokeWidth: 2,
                },
                tooltip: {
                    theme: 'light',
                    y: {
                        formatter: (value) => toLocaleNumber(value),
                    },
                },
                dataLabels: { enabled: false },
                legend: { show: false },
            };
        },

        renderChart() {
            if (this.chart) {
                return;
            }

            loadApexCharts()
                .then((ApexCharts) => {
                    if (!this.$refs.chart || typeof ApexCharts === 'undefined') {
                        this.chartError = true;
                        return;
                    }

                    this.chart = new ApexCharts(this.$refs.chart, this.chartOptions());
                    this.chart.render();
                    this.chartError = false;
                })
                .catch(() => {
                    this.chartError = true;
                });
        },

        updateChart() {
            if (!this.chart) {
                return;
            }

            const options = this.chartOptions();

            this.chart.updateOptions({
                xaxis: options.xaxis,
                colors: options.colors,
            }, false, false);

            this.chart.updateSeries(options.series, true);
        },
    };
};
</script>
@endpush
