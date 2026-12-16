import Alpine from 'alpinejs';
import intersect from '@alpinejs/intersect';
import collapse from '@alpinejs/collapse';

window.Alpine = Alpine;

Alpine.plugin(intersect);
Alpine.plugin(collapse);

Alpine.data('quickView', () => ({
    open: false,

    title: '',
    series: '',
    image: '',
    price: '',

    // State untuk Drag to Dismiss
    startY: 0,
    offsetY: 0,
    isDragging: false,

    show(product) {

        this.title = product.title;
        this.series = product.series;
        this.image = product.image;
        this.price = product.price;

        this.offsetY = 0;
        this.open = true;

        // Kunci scroll background
        document.body.style.overflow = 'hidden';

    },

    close() {

        this.open = false;
        this.offsetY = 0;
        this.isDragging = false;

        // Buka kembali scroll
        document.body.style.overflow = '';

    },

    startDrag(e) {

        // Abaikan jika klik tombol
        if (e.target.closest('button')) return;

        this.isDragging = true;
        this.startY = e.touches
            ? e.touches[0].clientY
            : e.clientY;

    },

    onDrag(e) {

        if (!this.isDragging) return;

        if (e.cancelable) {
            e.preventDefault();
        }

        const current = e.touches
            ? e.touches[0].clientY
            : e.clientY;

        const delta = current - this.startY;

        // Hanya drag ke bawah
        if (delta > 0) {
            this.offsetY = delta;
        }

    },

    endDrag() {

        if (!this.isDragging) return;

        this.isDragging = false;

        if (this.offsetY > 100) {

            this.close();

        } else {

            this.offsetY = 0;

        }

    }

}));

Alpine.data('trafficDashboard', (payload = {}) => ({
    period: payload.period || '24h',
    metric: 'visitors',
    activeTab: 'country',
    data: payload.data || {},
    endpoint: payload.endpoint || '',
    periods: payload.periods || {},
    loading: false,
    error: '',
    chart: null,

    init() {
        this.$nextTick(() => this.renderChart());
    },

    get metrics() {
        return this.data.metrics || {
            visitors: 0,
            requests: 0,
            server_errors: 0,
        };
    },

    get chartData() {
        return this.data.chart || {
            labels: [],
            full_labels: [],
            series: {
                visitors: [],
                requests: [],
                server_errors: [],
            },
        };
    },

    get activeRows() {
        return (this.data.top && this.data.top[this.activeTab]) || [];
    },

    get currentPeriodLabel() {
        return this.periods[this.period] || this.period;
    },

    get hasTraffic() {
        return Number(this.metrics.requests || 0) > 0;
    },

    get metricLabel() {
        return {
            visitors: 'Pengunjung',
            requests: 'Permintaan',
            server_errors: 'Error server',
        }[this.metric] || 'Permintaan';
    },

    get metricColor() {
        return {
            visitors: '#AE7C18',
            requests: '#334155',
            server_errors: '#DC2626',
        }[this.metric] || '#AE7C18';
    },

    setPeriod(period) {
        if (!Object.prototype.hasOwnProperty.call(this.periods, period) || this.loading) {
            return;
        }

        this.period = period;
        this.load();
    },

    setMetric(metric) {
        if (!['visitors', 'requests', 'server_errors'].includes(metric)) {
            return;
        }

        this.metric = metric;
        this.renderChart();
    },

    setTab(tab) {
        if (!['country', 'ip', 'path', 'domain'].includes(tab)) {
            return;
        }

        this.activeTab = tab;
    },

    async load() {
        if (!this.endpoint) {
            return;
        }

        this.loading = true;
        this.error = '';
        const previousPeriod = this.data.period || this.period;

        try {
            const response = await fetch(
                this.endpoint + '?period=' + encodeURIComponent(this.period),
                {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                    },
                }
            );

            if (!response.ok) {
                throw new Error('Gagal memuat statistik trafik.');
            }

            const data = await response.json();
            this.data = data;
            this.period = data.period || this.period;
            this.$nextTick(() => this.renderChart());
        } catch (error) {
            this.period = previousPeriod;
            this.error = error instanceof Error ? error.message : 'Gagal memuat statistik trafik.';
        } finally {
            this.loading = false;
        }
    },

    emptyMessage() {
        const meta = this.data.meta || {};

        if (meta.available === false) {
            return meta.message || 'Access log server belum dapat dibaca.';
        }

        if (this.activeTab === 'country' && meta.geoip_available === false) {
            return 'Database GeoIP lokal belum tersedia, sehingga data negara belum dapat ditampilkan.';
        }

        if (this.activeTab === 'ip') {
            return 'Belum ada alamat IP pada periode ini.';
        }

        if (this.activeTab === 'domain' && meta.domain_supported === false) {
            return 'Format access log ini tidak menyediakan informasi hostname/domain.';
        }

        if (!this.hasTraffic) {
            return 'Belum ada permintaan pada periode ini.';
        }

        if (this.activeTab === 'ip') {
            return 'Belum ada alamat IP pada periode ini.';
        }

        if (this.activeTab === 'country') {
            return 'Tidak ada IP pada periode ini yang cocok dengan database GeoIP lokal.';
        }

        if (this.activeTab === 'domain') {
            return 'Tidak ada informasi hostname/domain pada periode ini.';
        }

        return 'Belum ada data untuk tab ini pada periode terpilih.';
    },

    formatNumber(value) {
        return Number(value || 0).toLocaleString('id-ID');
    },

    formatPercent(value) {
        const percentage = Number(value || 0);

        if (percentage > 0 && percentage < 1) {
            return '<1%';
        }

        return percentage.toLocaleString('id-ID', {
            minimumFractionDigits: percentage % 1 === 0 ? 0 : 1,
            maximumFractionDigits: 1,
        }) + '%';
    },

    loadApexCharts() {
        if (typeof window.ApexCharts !== 'undefined') {
            return Promise.resolve();
        }

        if (!window.__eazywearTrafficApexPromise) {
            window.__eazywearTrafficApexPromise = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'https://cdn.jsdelivr.net/npm/apexcharts';
                script.async = true;
                script.onload = () => resolve();
                script.onerror = () => reject(new Error('Grafik tidak dapat dimuat saat ini.'));
                document.head.appendChild(script);
            });
        }

        return window.__eazywearTrafficApexPromise;
    },

    renderChart() {
        const element = this.$refs.trafficChart;

        if (!element) {
            return;
        }

        if (typeof window.ApexCharts === 'undefined') {
            this.loadApexCharts()
                .then(() => this.renderChart())
                .catch((error) => {
                    this.error = error instanceof Error
                        ? error.message
                        : 'Grafik tidak dapat dimuat saat ini.';
                });

            return;
        }

        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }

        const isMobile = window.innerWidth < 640;
        const labels = this.chartData.labels || [];
        const fullLabels = this.chartData.full_labels || [];
        const series = (this.chartData.series && this.chartData.series[this.metric]) || [];
        const meta = this.data.meta || {};
        const chartEmptyMessage = meta.available === false
            ? (meta.message || 'Access log server belum dapat dibaca.')
            : 'Belum ada permintaan pada periode ini.';

        const options = {
            chart: {
                type: 'area',
                height: isMobile ? 240 : 280,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
                animations: { enabled: true, speed: 350 },
            },
            series: [{
                name: this.metricLabel,
                data: series,
            }],
            xaxis: {
                categories: labels,
                labels: {
                    rotate: -45,
                    rotateAlways: false,
                    hideOverlappingLabels: true,
                    trim: true,
                    style: {
                        colors: '#94A3B8',
                        fontSize: isMobile ? '9px' : '10px',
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
                        fontSize: isMobile ? '9px' : '10px',
                    },
                    formatter: (value) => Number(Math.round(value)).toLocaleString('id-ID'),
                },
            },
            stroke: {
                curve: 'smooth',
                width: isMobile ? 2 : 2.5,
            },
            colors: [this.metricColor],
            fill: {
                type: 'gradient',
                gradient: {
                    shadeIntensity: 1,
                    opacityFrom: 0.32,
                    opacityTo: 0.03,
                    stops: [0, 100],
                },
            },
            grid: {
                borderColor: '#F1F5F9',
                strokeDashArray: 5,
                padding: {
                    left: isMobile ? 0 : 8,
                    right: isMobile ? 0 : 8,
                },
            },
            markers: {
                size: isMobile ? 2.5 : 3.5,
                hover: { size: 6 },
            },
            tooltip: {
                theme: 'light',
                x: {
                    formatter: (value, options) => {
                        const index = options && typeof options.dataPointIndex === 'number'
                            ? options.dataPointIndex
                            : -1;

                        return fullLabels[index] || value;
                    },
                },
                y: {
                    formatter: (value) => {
                        const suffix = this.metric === 'visitors'
                            ? ' pengunjung'
                            : (this.metric === 'server_errors' ? ' error server' : ' permintaan');

                        return Number(value || 0).toLocaleString('id-ID') + suffix;
                    },
                },
            },
            dataLabels: { enabled: false },
            legend: { show: false },
            noData: {
                text: chartEmptyMessage,
                align: 'center',
                verticalAlign: 'middle',
                style: {
                    color: '#94A3B8',
                    fontSize: isMobile ? '11px' : '12px',
                },
            },
        };

        this.chart = new window.ApexCharts(element, options);
        this.chart.render();
    },
}));

Alpine.store('theme', {
    dark: document.documentElement.classList.contains('dark'),
    transitionTimeout: null,

    init() {
        this.dark = document.documentElement.classList.contains('dark');
    },

    toggle() {
        const root = document.documentElement;
        const next = !this.dark;
        const theme = next ? 'dark' : 'light';

        this.dark = next;

        root.classList.add('theme-transition');
        root.classList.toggle('dark', next);
        root.setAttribute('data-theme', theme);
        root.style.colorScheme = theme;

        try {
            window.localStorage.setItem('eazywear-theme', theme);
        } catch (error) {
            // Storage can be unavailable in private mode; the theme still applies for this page.
        }

        window.clearTimeout(this.transitionTimeout);
        this.transitionTimeout = window.setTimeout(() => {
            root.classList.remove('theme-transition');
        }, 420);
    },
});

Alpine.start();