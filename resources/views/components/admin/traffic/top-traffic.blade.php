@php
    $tabs = [
        'country' => [
            'label' => 'Negara',
            'icon' => 'heroicon-o-globe-alt',
            'items' => [
                ['name' => 'Indonesia', 'requests' => 2148, 'percentage' => 44.2],
                ['name' => 'Singapura', 'requests' => 964, 'percentage' => 19.8],
                ['name' => 'Malaysia', 'requests' => 612, 'percentage' => 12.6],
                ['name' => 'Australia', 'requests' => 398, 'percentage' => 8.2],
                ['name' => 'Amerika Serikat', 'requests' => 241, 'percentage' => 5.0],
            ],
        ],
        'method' => [
            'label' => 'Permintaan',
            'icon' => 'heroicon-o-cursor-arrow-rays',
            'items' => [
                ['name' => 'GET', 'requests' => 3560, 'percentage' => 73.2],
                ['name' => 'POST', 'requests' => 742, 'percentage' => 15.3],
                ['name' => 'PUT', 'requests' => 281, 'percentage' => 5.8],
                ['name' => 'PATCH', 'requests' => 196, 'percentage' => 4.0],
                ['name' => 'DELETE', 'requests' => 83, 'percentage' => 1.7],
            ],
        ],
        'domain' => [
            'label' => 'Domain',
            'icon' => 'heroicon-o-link',
            'items' => [
                ['name' => 'eazywear.id', 'requests' => 2284, 'percentage' => 47.0],
                ['name' => 'www.eazywear.id', 'requests' => 1466, 'percentage' => 30.2],
                ['name' => 'cdn.eazywear.id', 'requests' => 624, 'percentage' => 12.8],
                ['name' => 'api.eazywear.id', 'requests' => 318, 'percentage' => 6.5],
                ['name' => 'admin.eazywear.id', 'requests' => 170, 'percentage' => 3.5],
            ],
        ],
    ];

    $methodClasses = [
        'GET' => 'border-[#E7D3A8] bg-[#FDF8EE] text-[#AE7C18]',
        'POST' => 'border-slate-900 bg-slate-900 text-white',
        'PUT' => 'border-slate-200 bg-slate-100 text-slate-700',
        'PATCH' => 'border-amber-200 bg-amber-50 text-[#8A620F]',
        'DELETE' => 'border-slate-200 bg-slate-100 text-slate-500',
    ];
@endphp

<div
    x-data="{ activeTab: 'country' }"
    class="flex h-full flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm transition-all duration-300 hover:shadow-md sm:rounded-3xl"
>
    {{-- Panel Header --}}
    <div class="border-b border-slate-100 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
            <h2 class="text-base font-bold text-slate-900 sm:text-xl">
                Trafik Tertinggi
            </h2>

            <x-admin.traffic.simulation-badge />
        </div>

        <p class="mt-0.5 text-xs text-slate-500 sm:text-sm">
            Sumber permintaan terbanyak berdasarkan kategori
        </p>

        <div
            class="mt-4 grid w-full grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1"
            role="tablist"
            aria-label="Kategori trafik tertinggi"
        >
            @foreach($tabs as $tabKey => $tab)
                <button
                    type="button"
                    role="tab"
                    id="traffic-tab-{{ $tabKey }}"
                    aria-controls="traffic-panel-{{ $tabKey }}"
                    x-on:click="activeTab = '{{ $tabKey }}'"
                    :class="activeTab === '{{ $tabKey }}'
                        ? 'bg-white text-[#AE7C18] shadow-sm'
                        : 'text-slate-500 hover:bg-white/60 hover:text-slate-700'"
                    :aria-selected="activeTab === '{{ $tabKey }}'"
                    class="inline-flex w-full min-w-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg px-1.5 py-1.5 text-[11px] font-semibold transition-all duration-200 sm:px-2 xl:text-xs"
                >
                    <x-dynamic-component :component="$tab['icon']" class="hidden h-3.5 w-3.5 shrink-0 xl:block" />
                    <span class="truncate">{{ $tab['label'] }}</span>
                </button>
            @endforeach
        </div>
    </div>

    {{-- Tab Panels --}}
    <div class="relative flex-1 p-3 sm:p-5">
        @foreach($tabs as $tabKey => $tab)
            @php
                $maxRequests = max(array_column($tab['items'], 'requests')) ?: 1;
            @endphp

            <div
                x-show="activeTab === '{{ $tabKey }}'"
                x-cloak
                role="tabpanel"
                id="traffic-panel-{{ $tabKey }}"
                aria-labelledby="traffic-tab-{{ $tabKey }}"
                class="space-y-2.5 sm:space-y-3"
            >
                @foreach($tab['items'] as $item)
                    <div class="group rounded-xl border border-slate-100 bg-slate-50/50 p-2.5 transition hover:border-[#AE7C18]/40 hover:bg-white hover:shadow-sm sm:rounded-2xl sm:p-3.5">
                        <div class="flex items-center gap-2.5 sm:gap-3">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-[10px] font-bold sm:h-8 sm:w-8 sm:text-[11px] {{ $loop->first ? 'bg-[#AE7C18] text-white' : 'border border-slate-200/80 bg-white text-slate-500' }}">
                                #{{ $loop->iteration }}
                            </span>

                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    @if($tabKey === 'method')
                                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-[10px] font-bold tracking-wide sm:text-[11px] {{ $methodClasses[$item['name']] ?? 'border-slate-200 bg-slate-100 text-slate-600' }}">
                                            {{ $item['name'] }}
                                        </span>
                                    @else
                                        <span
                                            class="truncate text-xs font-bold text-slate-900 sm:text-sm"
                                            title="{{ $item['name'] }}"
                                        >
                                            {{ $item['name'] }}
                                        </span>
                                    @endif

                                    <span class="shrink-0 text-right text-xs font-bold text-[#AE7C18] sm:text-sm">
                                        {{ number_format($item['requests'], 0, ',', '.') }}
                                        <span class="text-[10px] font-medium text-slate-400">req</span>
                                    </span>
                                </div>

                                <div class="mt-1.5 flex items-center gap-2">
                                    <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-200/60">
                                        <div
                                            class="h-full rounded-full transition-all duration-500 {{ $loop->first ? 'bg-[#AE7C18]' : 'bg-[#C9A85C]' }}"
                                            style="width: {{ ($item['requests'] / $maxRequests) * 100 }}%"
                                        ></div>
                                    </div>

                                    <span class="w-10 shrink-0 text-right text-[10px] font-medium text-slate-400">
                                        {{ number_format($item['percentage'], 1, ',', '.') }}%
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>

    <div class="border-t border-slate-100 px-4 py-3 text-[10px] leading-relaxed text-slate-400 sm:px-6">
        Menampilkan 5 kategori teratas, diurutkan berdasarkan jumlah permintaan.
    </div>
</div>
