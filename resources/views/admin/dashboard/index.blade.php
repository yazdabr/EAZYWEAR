@extends('admin.layouts.app')

@section('title', 'Dashboard')
@section('page-title', 'Dashboard')

@section('content')
<div class="space-y-5 sm:space-y-8">
    {{-- Stat Cards Grid --}}
    <div class="grid grid-cols-2 gap-3 sm:gap-5 xl:grid-cols-5">

        {{-- Produk --}}
        <x-admin.stat-card
            title="Produk"
            value="{{ number_format($totalProducts, 0, ',', '.') }}"
            iconBg="bg-amber-50"
            iconColor="text-[#AE7C18]"
        >
            <x-slot:icon>
                <x-heroicon-o-cube class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card>

        {{-- Kategori --}}
        <x-admin.stat-card
            title="Kategori"
            value="{{ number_format($totalCategories, 0, ',', '.') }}"
            iconBg="bg-blue-50"
            iconColor="text-blue-600"
        >
            <x-slot:icon>
                <x-heroicon-o-tag class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card>

        {{-- Pesanan Selesai --}}
        <x-admin.stat-card
            title="Total Transaksi"
            value="{{ number_format($totalOrders, 0, ',', '.') }}"
            iconBg="bg-emerald-50"
            iconColor="text-emerald-600"
        >
            <x-slot:icon>
                <x-heroicon-o-check-circle class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card>

        {{-- Pesanan Pending --}}
        {{-- <x-admin.stat-card
            title="Transaksi Pending"
            value="{{ number_format($pendingOrders, 0, ',', '.') }}"
            iconBg="bg-orange-50"
            iconColor="text-orange-600"
        >
            <x-slot:icon>
                <x-heroicon-o-clock class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card> --}}

        {{-- Pelanggan --}}
        <x-admin.stat-card
            title="Pelanggan"
            value="{{ number_format($totalCustomers, 0, ',', '.') }}"
            iconBg="bg-rose-50"
            iconColor="text-rose-600"
        >
            <x-slot:icon>
                <x-heroicon-o-users class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card>

        {{-- Pendapatan --}}
        <x-admin.stat-card
            title="Pendapatan"
            value="Rp {{ number_format($totalRevenue, 0, ',', '.') }}"
            iconBg="bg-violet-50"
            iconColor="text-violet-600"
        >
            <x-slot:icon>
                <x-heroicon-o-banknotes class="h-5 w-5 sm:h-6 sm:w-6"/>
            </x-slot:icon>
        </x-admin.stat-card>

    </div>

    {{-- Chart & Top Products Grid --}}
    <div class="grid grid-cols-1 gap-5 sm:gap-8 xl:grid-cols-3">
        <div class="xl:col-span-2">
            <x-admin.chart-card
                title="Ringkasan Penjualan"
                subtitle="Performa penjualan bulanan"
                chartId="salesChart"
                height="320"
                :data="$salesChart"
            />
        </div>

        <div class="relative">
            <div class="h-full xl:absolute xl:inset-0">
                <x-admin.top-products
                    :products="$topProducts"
                    :top-products-max="$topProductsMax"
                />
            </div>
        </div>
    </div>

    {{-- Website traffic panels --}}
    <x-admin.traffic-stats :data="$trafficStats" />
</div>
@endsection