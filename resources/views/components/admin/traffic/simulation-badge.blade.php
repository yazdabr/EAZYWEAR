@props([
    'label' => 'Data simulasi · Belum aktual',
])

<span
    title="Data pada panel ini hanya simulasi untuk pratinjau UI dan belum terhubung ke data trafik aktual."
    {{ $attributes->merge([
        'class' => 'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-amber-200/80 bg-amber-50 px-2.5 py-1 text-[10px] font-semibold leading-none text-[#8A620F] sm:text-[11px]',
    ]) }}
>
    <x-heroicon-o-beaker class="h-3.5 w-3.5 shrink-0" />
    <span>{{ $label }}</span>
</span>
