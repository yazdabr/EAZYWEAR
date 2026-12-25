<style>
    [x-cloak] {
        display: none !important;
    }
</style>

<div
    x-data="{
        open: @json($errors->has('percentage') || $errors->has('enabled')),
        toggleBodyScroll() {
            document.body.classList.toggle('overflow-hidden', this.open);
        }
    }"
    x-init="if (open) toggleBodyScroll()"
    x-cloak
    x-on:open-shipping-discount-modal.window="open = true; toggleBodyScroll()"
    @keydown.escape.window="if(open) { open = false; toggleBodyScroll(); }"
>
    {{-- OVERLAY --}}
    <div
        x-show="open"
        x-cloak
        x-transition:enter="transition-opacity duration-200 ease-out"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition-opacity duration-150 ease-in"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        @click="open = false; toggleBodyScroll()"
        class="fixed inset-0 z-[200] bg-black/50 backdrop-blur-sm"
    ></div>

    {{-- MODAL --}}
    <div
        x-show="open"
        x-cloak
        x-transition:enter="transition duration-200 ease-out"
        x-transition:enter-start="opacity-0 scale-95 translate-y-2 sm:scale-90 sm:translate-y-0"
        x-transition:enter-end="opacity-100 scale-100 translate-y-0"
        x-transition:leave="transition duration-150 ease-in"
        x-transition:leave-start="opacity-100 scale-100 translate-y-0"
        x-transition:leave-end="opacity-0 scale-95 translate-y-2 sm:scale-90 sm:translate-y-0"
        @click="open = false; toggleBodyScroll()"
        class="fixed inset-0 z-[201] flex items-center justify-center p-4 sm:p-6"
    >
        <div
            @click.stop
            class="w-full max-w-lg max-h-[90dvh] overflow-y-auto rounded-2xl sm:rounded-3xl bg-white p-5 sm:p-7 shadow-2xl"
        >
            <form method="POST" action="{{ route('admin.transactions.shipping-discount.update') }}">
                @csrf
                @method('PUT')

                @php
                    $isEnabled = (string) old('enabled', $shippingDiscount->is_enabled ? '1' : '0') === '1';
                @endphp

                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">Diskon Ongkir</h3>
                        <p class="mt-1 text-sm text-slate-500">Atur potongan ongkir yang berlaku untuk seluruh checkout pelanggan.</p>
                    </div>
                    <button type="button" @click="open = false; toggleBodyScroll()" class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Tutup">
                        <x-heroicon-o-x-mark class="h-5 w-5"/>
                    </button>
                </div>

                <div class="mt-5 space-y-4">
                    <input type="hidden" name="enabled" value="0">
                    <label class="flex cursor-pointer items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3.5 text-sm text-slate-700 hover:bg-slate-50">
                        <span>
                            <span class="block font-semibold text-slate-800">Aktifkan Diskon Ongkir</span>
                            <span class="mt-0.5 block text-xs text-slate-500">Jika nonaktif, pelanggan membayar ongkir sesuai tarif Biteship.</span>
                        </span>
                        <input
                            type="checkbox"
                            name="enabled"
                            value="1"
                            @checked($isEnabled)
                            class="h-5 w-5 rounded border-slate-300 text-[#AE7C18] focus:ring-[#AE7C18]"
                        >
                    </label>

                    <div>
                        <label for="shipping-discount-percentage" class="mb-1.5 block text-sm font-semibold text-slate-700">
                            Persentase Diskon Ongkir
                        </label>
                        <div class="relative">
                            <input
                                id="shipping-discount-percentage"
                                type="number"
                                name="percentage"
                                value="{{ old('percentage', (float) $shippingDiscount->percentage) }}"
                                min="0"
                                max="100"
                                step="0.01"
                                required
                                class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 pr-10 text-sm text-slate-800 outline-none transition focus:border-[#AE7C18] focus:ring-2 focus:ring-[#AE7C18]/20"
                            >
                            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-4 text-sm font-semibold text-slate-400">%</span>
                        </div>
                        <p class="mt-1.5 text-xs text-slate-400">Masukkan angka 0 sampai 100. Persentase ini berlaku global untuk semua pelanggan.</p>
                        @error('percentage')
                            <p class="mt-1.5 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                        @error('enabled')
                            <p class="mt-1.5 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="rounded-xl border border-[#AE7C18]/20 bg-[#AE7C18]/5 px-3.5 py-3 text-xs leading-relaxed text-[#8A6110]">
                        Contoh: tarif Biteship Rp10.000 dengan diskon 10%, pelanggan membayar Rp9.000 dan Eazywear menanggung subsidi ongkir Rp1.000.
                    </div>
                </div>

                <div class="mt-5 grid grid-cols-2 gap-2">
                    <button type="button" @click="open = false; toggleBodyScroll()" class="rounded-xl border border-slate-200 px-4 py-3 text-sm font-semibold text-slate-600 hover:bg-slate-50">Batal</button>
                    <button type="submit" class="rounded-xl bg-[#AE7C18] px-4 py-3 text-sm font-semibold text-white hover:bg-[#96690F]">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>
