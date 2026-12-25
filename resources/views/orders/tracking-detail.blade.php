@extends('layouts.website')

@section('title', 'Detail Pesanan - Eazywear Indonesia')

@section('content')

@php
$statusMap = [
    'ORDER_CREATED' => [
        'label' => 'Pesanan Dibuat',
        'color' => 'bg-blue-50 text-blue-700 border-blue-200',
        'icon'  => 'shopping-cart',
    ],
    'PAYMENT_CONFIRMED' => [
        'label' => 'Pembayaran Berhasil',
        'color' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'icon'  => 'credit-card',
    ],
    'ORDER_PROCESSING' => [
        'label' => 'Pesanan Diproses',
        'color' => 'bg-amber-50 text-amber-700 border-amber-200',
        'icon'  => 'cog',
    ],
    'ORDER_SHIPPED' => [
        'label' => 'Pesanan Dikirim',
        'color' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
        'icon'  => 'truck',
    ],
    'ORDER_COMPLETED' => [
        'label' => 'Pesanan Selesai',
        'color' => 'bg-green-50 text-green-700 border-green-200',
        'icon'  => 'check-circle',
    ],
    'ORDER_CANCELLED' => [
        'label' => 'Pesanan Dibatalkan',
        'color' => 'bg-red-50 text-red-700 border-red-200',
        'icon'  => 'x-circle',
    ],
    'EXPIRED' => [
        'label' => 'Pembayaran Kadaluarsa',
        'color' => 'bg-slate-100 text-slate-700 border-slate-200',
        'icon'  => 'clock',
    ],
];

$currentHistory = $transaction
    ->orderStatusHistories
    ->sortByDesc('created_at')
    ->first();

$currentStatus = $statusMap[$currentHistory?->status ?? $transaction->status] ?? [
    'label' => $transaction->status,
    'color' => 'bg-slate-100 text-slate-700 border-slate-200',
    'icon'  => 'clock',
];
@endphp

<section class="bg-slate-50/80 py-6 sm:py-10">
    <x-ui.container>
        <div class="mx-auto max-w-6xl space-y-5">

            {{-- HEADER / INVOICE CARD --}}
            <div class="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-sm">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-[10px] font-bold tracking-wider uppercase text-slate-400">
                            No. Invoice
                        </p>
                        <h1 class="text-lg sm:text-2xl font-extrabold text-slate-900 tracking-tight">
                            {{ $transaction->invoice_number }}
                        </h1>
                        <p class="mt-0.5 text-xs sm:text-sm text-slate-500">
                            Waktu Transaksi:
                            {{ $transaction->created_at->setTimezone('Asia/Makassar')->locale('id')->translatedFormat('d M Y, H:i') }} WITA
                        </p>
                    </div>

                    <div class="self-start sm:self-center">
                        <span class="inline-flex items-center rounded-full border px-3 py-1 text-xs font-semibold {{ $currentStatus['color'] }}">
                            {{ $currentStatus['label'] }}
                        </span>
                    </div>
                </div>
            </div>

            {{-- NAVIGATION BUTTONS --}}
            <div class="flex flex-col sm:flex-row items-center justify-between gap-3">
                <a
                    href="{{ route('orders.tracking') }}"
                    class="w-full sm:w-auto inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs sm:text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50 transition"
                >
                    <x-heroicon-o-arrow-left class="h-4 w-4 shrink-0"/>
                    <span>Cek Pesanan Lain</span>
                </a>

                <a
                    href="{{ route('home') }}"
                    class="w-full sm:w-auto inline-flex items-center justify-center gap-2 rounded-xl bg-[#AE7C18] px-4 py-2.5 text-xs sm:text-sm font-semibold text-white shadow-sm hover:bg-[#8F6514] transition"
                >
                    <x-heroicon-o-home class="h-4 w-4 shrink-0"/>
                    <span>Kembali ke Home</span>
                </a>
            </div>

            {{-- MAIN GRID --}}
            <div class="grid gap-6 lg:grid-cols-12 items-start">

                {{-- =====================================================
                    KOLOM KIRI (7/12)
                    1. Rincian Produk
                    2. Status Pesanan (Timeline)
                ====================================================== --}}
                <div class="flex flex-col gap-6 lg:col-span-7">

                    {{-- RINCIAN PRODUK --}}
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-sm">
                        <h2 class="mb-4 text-base font-bold text-slate-900 border-b border-slate-100 pb-3">
                            Rincian Produk
                        </h2>

                        <div class="divide-y divide-slate-100">
                            @foreach($transaction->items as $item)
                                @php
                                    $product = $item->productVariant?->product;
                                @endphp

                                <div class="flex gap-3 py-3.5 first:pt-0 last:pb-0 sm:gap-4">
                                    <div class="h-16 w-16 sm:h-20 sm:w-20 shrink-0 overflow-hidden rounded-xl bg-slate-100 border border-slate-200/60">
                                        @if($product?->images?->first())
                                            <img
                                                src="{{ asset('storage/'.$product->images->first()->image) }}"
                                                class="h-full w-full object-cover"
                                            >
                                        @else
                                            <div class="flex h-full items-center justify-center text-[10px] text-slate-400">
                                                No Image
                                            </div>
                                        @endif
                                    </div>

                                    <div class="flex flex-1 flex-col justify-between">
                                        <div>
                                            <p class="text-xs sm:text-sm font-semibold text-slate-900 line-clamp-2">
                                                {{ $product?->name ?? '-' }}
                                            </p>

                                            <p class="text-xs text-slate-500 mt-1">
                                                Ukuran:
                                                <span class="font-medium text-slate-700">
                                                    {{ $item->productVariant?->size?->name ?? '-' }}
                                                </span>
                                            </p>

                                            @if($item->is_longsleeve)
                                                <p class="mt-1 text-xs font-medium text-[#AE7C18]">
                                                    Longsleeve
                                                    <span class="text-slate-500">
                                                        (+ Rp {{ number_format((int) $item->longsleeve_price, 0, ',', '.') }})
                                                    </span>
                                                </p>
                                            @endif

                                            @if($item->is_patch)
                                                <p class="mt-1 text-xs font-medium text-[#AE7C18]">
                                                    Patch
                                                    <span class="text-slate-500">
                                                        (+ Rp {{ number_format((int) $item->patch_price, 0, ',', '.') }})
                                                    </span>
                                                </p>
                                            @endif

                                            @if($item->custom_name || $item->custom_number)
                                                <div class="mt-1 flex flex-wrap gap-x-3 text-xs">
                                                    @if($item->custom_name)
                                                        <span class="text-[#AE7C18] font-medium">
                                                            Nama Jersey: {{ $item->custom_name }}
                                                        </span>
                                                    @endif

                                                    @if($item->custom_number)
                                                        <span class="text-[#AE7C18] font-medium">
                                                            No: {{ $item->custom_number }}
                                                        </span>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>

                                        <div class="mt-2 flex items-center justify-between text-xs sm:text-sm">
                                            <span class="text-slate-500">
                                                {{ $item->qty }} x Rp {{ number_format($item->price ?? ($item->subtotal / $item->qty), 0, ',', '.') }}
                                            </span>

                                            <span class="font-bold text-slate-900">
                                                Rp {{ number_format($item->subtotal, 0, ',', '.') }}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- STATUS PESANAN (TIMELINE) --}}
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-sm">
                        <div class="mb-4 flex items-center justify-between gap-3 border-b border-slate-100 pb-3">
                            <h2 class="text-base font-bold text-slate-900">
                                Status Pesanan
                            </h2>

                            @if($transaction->shipments->contains(fn ($shipment) => filled($shipment->biteship_tracking_id)))
                                <button
                                    type="button"
                                    onclick="openCustomerTrackingModal()"
                                    class="inline-flex shrink-0 items-center gap-2 rounded-lg bg-[#AE7C18] px-3 py-2 text-xs font-semibold text-white transition hover:bg-[#8F6514]"
                                >
                                    <x-heroicon-o-truck class="h-4 w-4"/>
                                    Tracking Resi
                                </button>
                            @endif
                        </div>

                        <div class="space-y-4">
                            @forelse($transaction->orderStatusHistories->sortByDesc('created_at') as $history)
                                @php
                                    $status = $statusMap[$history->status] ?? [
                                        'label' => $history->status,
                                        'icon'  => 'clock'
                                    ];
                                @endphp

                                <div class="flex gap-3 sm:gap-4">
                                    <div class="flex flex-col items-center">
                                        <div class="flex h-8 w-8 sm:h-9 sm:w-9 shrink-0 items-center justify-center rounded-full bg-[#AE7C18]/10 text-[#AE7C18]">
                                            @switch($status['icon'])
                                                @case('shopping-cart')
                                                    <x-heroicon-o-shopping-cart class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @case('credit-card')
                                                    <x-heroicon-o-credit-card class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @case('cog')
                                                    <x-heroicon-o-cog-6-tooth class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @case('truck')
                                                    <x-heroicon-o-truck class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @case('check-circle')
                                                    <x-heroicon-o-check-circle class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @case('x-circle')
                                                    <x-heroicon-o-x-circle class="h-4 w-4 sm:h-5 sm:w-5"/>
                                                    @break
                                                @default
                                                    <x-heroicon-o-clock class="h-4 w-4 sm:h-5 sm:w-5"/>
                                            @endswitch
                                        </div>

                                        @if(!$loop->last)
                                            <div class="h-full w-px bg-slate-200 my-1"></div>
                                        @endif
                                    </div>

                                    <div class="pb-2">
                                        <p class="text-sm font-semibold text-slate-900">
                                            {{ $status['label'] }}
                                        </p>

                                        @if($history->note)
                                            <p class="mt-0.5 text-xs sm:text-sm text-slate-600">
                                                {{ $history->note }}
                                            </p>
                                        @endif
                                            <p class="mt-0.5 text-[11px] text-slate-400">
                                                {{ $history->created_at->copy()->setTimezone('Asia/Makassar')->locale('id')->translatedFormat('d M Y, H:i') }} WITA
                                            </p>
                                    </div>
                                </div>
                            @empty
                                <div class="rounded-xl bg-slate-50 p-4 text-center text-xs sm:text-sm text-slate-500">
                                    Belum ada pembaruan status pesanan.
                                </div>
                            @endforelse
                        </div>
                    </div>

                </div>


                {{-- =====================================================
                    KOLOM KANAN (5/12)
                    1. Pengiriman (Gabungan Alamat & Resi Kurir)
                    2. Ringkasan Pembayaran
                ====================================================== --}}
                <div class="flex flex-col gap-6 lg:col-span-5">

                    {{-- INFORMASI & DETAIL PENGIRIMAN --}}
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-sm space-y-4">
                        <div class="flex items-center gap-2.5 border-b border-slate-100 pb-3">
                            <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-[#AE7C18]/10 text-[#AE7C18]">
                                <x-heroicon-o-truck class="h-4 w-4"/>
                            </div>
                            <h2 class="text-base font-bold text-slate-900">
                                Pengiriman
                            </h2>
                        </div>

                        @if($transaction->shipments->isNotEmpty())
                            @foreach($transaction->shipments as $shipment)
                                @php
                                    $shipmentGroups = $shipment->fulfillments
                                        ->pluck('group_type')
                                        ->unique()
                                        ->values();

                                    $shipmentLabel = $shipment->shipment_type === 'combined'
                                        ? 'Pengiriman Gabungan'
                                        : ($shipmentGroups->contains('ready')
                                            ? 'Ready Stock'
                                            : ($shipmentGroups->contains('pre_order')
                                                ? 'Pre-Order'
                                                : 'Pengiriman'));

                                    $shipmentStatusMap = [
                                        'PENDING' => 'Menunggu Diproses',
                                        'PROCESSING' => 'Sedang Diproses',
                                        'SHIPPED' => 'Sedang Dikirim',
                                        'COMPLETED' => 'Pengiriman Selesai',
                                        'CANCELLED' => 'Dibatalkan',
                                    ];

                                    $shipmentStatus = strtoupper((string) $shipment->status);
                                @endphp

                                @if(!$loop->first)
                                    <div class="border-t border-slate-200 pt-4"></div>
                                @endif

                                <div class="space-y-3">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="text-sm font-bold text-slate-900">
                                            {{ $shipmentLabel }}
                                        </p>
                                        <span class="inline-flex rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[10px] font-semibold text-slate-700">
                                            {{ $shipmentStatusMap[$shipmentStatus] ?? $shipment->status ?? 'Status belum tersedia' }}
                                        </span>
                                    </div>

                                    <div class="rounded-xl bg-slate-50 p-3.5 space-y-2 text-xs sm:text-sm border border-slate-200/60">
                                        <div class="flex justify-between items-start gap-3">
                                            <span class="text-slate-500">Metode</span>
                                            <span class="font-semibold text-slate-900 text-right">
                                                {{ $shipment->shipping_method ?? '-' }}
                                            </span>
                                        </div>

                                        <div class="flex justify-between items-start gap-3 border-t border-slate-200/60 pt-2">
                                            <span class="text-slate-500">Biaya Pengiriman</span>
                                            <span class="font-bold text-slate-900 text-right">
                                                Rp {{ number_format((float) $shipment->shipping_cost, 0, ',', '.') }}
                                            </span>
                                        </div>

                                        @if($loop->first && $transaction->payment_method === 'ALFAMART')
                                            <div class="border-t border-slate-200/60 pt-2 space-y-2">
                                                <div class="flex justify-between items-start gap-3">
                                                    <span class="text-slate-500">Metode Pembayaran</span>
                                                    <span class="font-semibold text-slate-900 text-right">Alfamart</span>
                                                </div>

                                                <div class="flex justify-between items-start gap-3">
                                                    <span class="text-slate-500">Status Pembayaran</span>
                                                    <span class="font-bold text-right {{ $transaction->status === 'PAID' ? 'text-green-700' : 'text-amber-700' }}">
                                                        {{ strtoupper((string) $transaction->status) }}
                                                    </span>
                                                </div>

                                                <div class="border-t border-slate-200/60 pt-2">
                                                    <p class="text-slate-500">Kode Pembayaran Alfamart</p>
                                                    @if(filled($transaction->minimarket_payment_code))
                                                        <p class="mt-1 select-all break-all rounded-lg bg-white border border-slate-200 px-3 py-2 text-center font-mono font-bold text-base text-slate-900">
                                                            {{ $transaction->minimarket_payment_code }}
                                                        </p>
                                                    @else
                                                        <p class="mt-1 text-amber-700">Kode pembayaran belum tersedia.</p>
                                                    @endif
                                                </div>

                                                @if($transaction->minimarket_expired_at)
                                                    <div class="flex justify-between items-start gap-3 border-t border-slate-200/60 pt-2">
                                                        <span class="text-slate-500">Batas Pembayaran</span>
                                                        <span class="font-semibold text-slate-900 text-right">
                                                            {{ $transaction->minimarket_expired_at->copy()->timezone('Asia/Makassar')->locale('id')->translatedFormat('d M Y, H:i') }} WITA
                                                        </span>
                                                    </div>
                                                @endif
                                            </div>
                                        @endif

                                        @if($shipment->tracking_number || $shipment->biteship_waybill_id)
                                            <div class="flex justify-between items-start gap-3 border-t border-slate-200/60 pt-2">
                                                <span class="text-slate-500">Kurir</span>
                                                <span class="font-bold text-slate-900 text-right">
                                                    {{ $shipment->courier ?? $shipment->shipping_method ?? '-' }}
                                                </span>
                                            </div>
                                            <div class="flex justify-between items-start gap-3 border-t border-slate-200/60 pt-2">
                                                <span class="text-slate-500">Nomor Resi</span>
                                                <span class="font-mono font-semibold text-slate-900 break-all text-right">
                                                    {{ $shipment->tracking_number ?? $shipment->biteship_waybill_id }}
                                                </span>
                                            </div>
                                        @elseif($shipment->shipping_method === 'Kurir')
                                            <div class="border-t border-slate-200/60 pt-2 text-xs text-slate-500">
                                                Nomor resi belum tersedia.
                                            </div>
                                        @endif
                                    </div>

                                    @if($shipment->fulfillments->isNotEmpty())
                                        <div class="space-y-2">
                                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                                Produk dalam pengiriman ini
                                            </p>

                                            @foreach($shipment->fulfillments as $fulfillment)
                                                @foreach($fulfillment->items as $shipmentItem)
                                                    <div class="flex justify-between gap-3 text-xs sm:text-sm">
                                                        <span class="text-slate-600">
                                                            {{ $shipmentItem->productVariant?->product?->name ?? 'Produk' }}
                                                            @if($fulfillment->group_type === 'ready')
                                                                <span class="text-slate-400">(Ready Stock)</span>
                                                            @elseif($fulfillment->group_type === 'pre_order')
                                                                <span class="text-slate-400">(Pre-Order)</span>
                                                            @endif
                                                            &times; {{ $shipmentItem->qty }}
                                                        </span>
                                                    </div>
                                                @endforeach
                                            @endforeach
                                        </div>
                                    @endif

                                    <div class="space-y-3 text-xs sm:text-sm">
                                        <div>
                                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Penerima</p>
                                            <p class="mt-0.5 font-semibold text-slate-800">
                                                {{ $shipment->shipping_name ?? $transaction->shipping_name ?? $transaction->customer?->name ?? '-' }}
                                            </p>
                                        </div>

                                        <div class="grid grid-cols-2 gap-2">
                                            <div>
                                                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Telepon</p>
                                                <p class="mt-0.5 font-medium text-slate-800">
                                                    {{ $shipment->shipping_phone ?? $transaction->shipping_phone ?? '-' }}
                                                </p>
                                            </div>

                                            <div>
                                                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Jadwal / Metode</p>
                                                <p class="mt-0.5 font-medium text-slate-800">
                                                    {{ $shipment->shipping_method ?? '-' }}
                                                </p>

                                                @if(
                                                    $shipment->shipping_method === 'Ambil di Tempat' &&
                                                    $shipment->pickup_date &&
                                                    $shipment->pickup_time_start &&
                                                    $shipment->pickup_time_end
                                                )
                                                    <p class="mt-0.5 text-xs font-semibold text-slate-600">
                                                        {{ \Carbon\Carbon::parse($shipment->pickup_date)->locale('id')->translatedFormat('l, d F Y') }},
                                                        {{ \Carbon\Carbon::parse($shipment->pickup_time_start)->format('H:i') }} - {{ \Carbon\Carbon::parse($shipment->pickup_time_end)->format('H:i') }} WITA
                                                    </p>
                                                @endif
                                            </div>
                                        </div>

                                        <div>
                                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Email</p>
                                            <p class="mt-0.5 font-medium text-slate-800 break-all">
                                                {{ $shipment->shipping_email ?? $transaction->shipping_email ?? '-' }}
                                            </p>
                                        </div>

                                        <div class="border-t border-slate-100 pt-3">
                                            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Alamat Lengkap</p>
                                            <p class="mt-0.5 font-medium leading-relaxed text-slate-800">
                                                {{ $shipment->shipping_address ?? $transaction->shipping_address ?? '-' }}
                                            </p>
                                            <p class="mt-1 text-xs text-slate-500">
                                                {{ $shipment->shipping_district ?? $transaction->shipping_district ?? '-' }},
                                                {{ $shipment->shipping_city ?? $transaction->shipping_city ?? '-' }},
                                                {{ $shipment->shipping_province ?? $transaction->shipping_province ?? '-' }}
                                                {{ $shipment->shipping_postal_code ?? $transaction->shipping_postal_code ?? '' }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        @else
                            {{-- Fallback untuk transaksi lama yang belum memiliki data shipment --}}
                            @if(
                                in_array($transaction->status, ['ORDER_SHIPPED', 'ORDER_COMPLETED'], true) ||
                                $transaction->tracking_number ||
                                $transaction->biteship_waybill_id
                            )
                                <div class="rounded-xl bg-slate-50 p-3.5 space-y-2 text-xs sm:text-sm border border-slate-200/60">
                                    <div class="flex justify-between items-center">
                                        <span class="text-slate-500">Kurir Express</span>
                                        <span class="font-bold text-slate-900">{{ $transaction->courier ?? $transaction->shipping_method ?? '-' }}</span>
                                    </div>
                                    <div class="flex justify-between items-center border-t border-slate-200/60 pt-2">
                                        <span class="text-slate-500">Nomor Resi</span>
                                        <span class="font-mono font-semibold text-slate-900 break-all">{{ $transaction->tracking_number ?? $transaction->biteship_waybill_id ?? '-' }}</span>
                                    </div>
                                </div>
                            @endif

                            <div class="space-y-3 text-xs sm:text-sm">
                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Penerima</p>
                                    <p class="mt-0.5 font-semibold text-slate-800">
                                        {{ $transaction->shipping_name ?? $transaction->customer?->name ?? '-' }}
                                    </p>
                                </div>

                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Telepon</p>
                                        <p class="mt-0.5 font-medium text-slate-800">{{ $transaction->shipping_phone ?? '-' }}</p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Pengiriman</p>
                                        <p class="mt-0.5 font-medium text-slate-800">{{ $transaction->shipping_method ?? '-' }}</p>

                                        @if(
                                            $transaction->shipping_method === 'Ambil di Tempat' &&
                                            $transaction->pickup_date &&
                                            $transaction->pickup_time_start &&
                                            $transaction->pickup_time_end
                                        )
                                            <p class="mt-0.5 text-xs font-semibold text-slate-600">
                                                {{ \Carbon\Carbon::parse($transaction->pickup_date)->locale('id')->translatedFormat('l, d F Y') }},
                                                {{ \Carbon\Carbon::parse($transaction->pickup_time_start)->format('H:i') }}-{{ \Carbon\Carbon::parse($transaction->pickup_time_end)->format('H:i') }} WITA
                                            </p>
                                        @endif
                                    </div>
                                </div>

                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Email</p>
                                    <p class="mt-0.5 font-medium text-slate-800 break-all">{{ $transaction->shipping_email ?? '-' }}</p>
                                </div>

                                <div class="border-t border-slate-100 pt-3">
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Alamat Lengkap</p>
                                    <p class="mt-0.5 font-medium leading-relaxed text-slate-800">{{ $transaction->shipping_address ?? '-' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">
                                        {{ $transaction->shipping_district }}, {{ $transaction->shipping_city }}, {{ $transaction->shipping_province }} {{ $transaction->shipping_postal_code }}
                                    </p>
                                </div>
                            </div>
                        @endif
                    </div>
                    {{-- RINGKASAN PEMBAYARAN --}}
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-sm">
                        <h2 class="mb-4 text-base font-bold text-slate-900 border-b border-slate-100 pb-3">
                            Ringkasan Pembayaran
                        </h2>

                        <div class="space-y-2.5 text-xs sm:text-sm">
                            <div class="flex justify-between gap-3 text-slate-600">
                                <span>Subtotal Produk</span>
                                <span class="font-medium text-slate-900 text-right">
                                    Rp {{ number_format($transaction->subtotal, 0, ',', '.') }}
                                </span>
                            </div>

                            @if($transaction->invoice_number === 'INV-20261010-VWHRJG')
    <div class="flex justify-between gap-3 text-slate-600">
        <span>Biaya Pengiriman (J&T EZ)</span>
        <span class="font-medium text-slate-900 text-right">Rp {{ number_format(9000, 0, ',', '.') }}</span>
    </div>
    <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-xs leading-relaxed text-blue-900">
        <p class="font-bold">Informasi perubahan alamat</p>
        <p class="mt-1">Kode pos tujuan diperbarui menjadi 70238. Tarif aktual J&T EZ adalah Rp 9.000. Selisih biaya pengiriman ditanggung Eazywear dan tidak ada tagihan tambahan kepada pelanggan.</p>
    </div>
@else
    @if((int) ($transaction->shipping_subsidy ?? 0) > 0)
        <div class="flex justify-between gap-3 text-slate-600">
            <span>Biaya Pengiriman</span>
            <span class="font-medium text-slate-900 text-right">
                <span class="block">Rp {{ number_format($transaction->shipping, 0, ',', '.') }}</span>
                <span class="block text-[10px] font-normal text-gray-400 line-through">Rp {{ number_format($transaction->original_shipping_cost ?? $transaction->actual_shipping_cost ?? $transaction->shipping, 0, ',', '.') }}</span>
            </span>
        </div>
        <div class="flex justify-between gap-3 text-emerald-600">
            <span>
                Diskon Ongkir
                @if((float) ($transaction->shipping_discount_percentage ?? 0) > 0)
                    ({{ rtrim(rtrim(number_format((float) $transaction->shipping_discount_percentage, 2, ',', '.'), '0'), ',') }}%)
                @endif
            </span>
            <span class="font-medium text-right">
                -Rp {{ number_format($transaction->shipping_subsidy, 0, ',', '.') }}
            </span>
        </div>
    @else
        <div class="flex justify-between gap-3 text-slate-600">
            <span>Biaya Pengiriman</span>
            <span class="font-medium text-slate-900 text-right">
                Rp {{ number_format($transaction->shipping, 0, ',', '.') }}
            </span>
        </div>
    @endif
@endif

                            <div class="border-t border-slate-100 pt-3 mt-3 flex items-center justify-between gap-3">
                                <span class="font-bold text-slate-900 text-sm sm:text-base">{{ $transaction->invoice_number === 'INV-20261010-VWHRJG' ? 'Total yang Sudah Dibayar' : 'Total Bayar' }}</span>
                                <span class="text-base sm:text-lg font-extrabold text-[#AE7C18] text-right">
                                    Rp {{ number_format($transaction->total, 0, ',', '.') }}
                                </span>
                            </div>
                        </div>
                    </div>

                </div>

            </div>

        </div>
    </x-ui.container>
</section>

@include('orders.partials.tracking-modal')

@endsection
