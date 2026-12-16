@props([
    'title',
    'hint' => null,
    'iconBg' => 'bg-[#FDF8EE]',
    'iconColor' => 'text-[#AE7C18]',
])

<div {{ $attributes->merge([
    'class' => 'rounded-xl border border-slate-100 bg-slate-50/50 p-2.5 transition-colors duration-200 sm:rounded-2xl sm:p-4',
]) }}>
    <div class="flex h-7 w-7 items-center justify-center rounded-lg sm:h-9 sm:w-9 sm:rounded-xl {{ $iconBg }} {{ $iconColor }}">
        {{ $icon }}
    </div>

    <p class="mt-2 text-[9px] font-bold uppercase tracking-wider text-slate-400 sm:mt-3 sm:text-[11px]">
        {{ $title }}
    </p>

    <p class="mt-0.5 whitespace-nowrap text-sm font-bold tracking-tight text-slate-900 sm:mt-1 sm:text-2xl">
        {{ $slot }}
    </p>

    @if($hint)
        <p class="mt-0.5 hidden text-[10px] text-slate-400 sm:block">
            {{ $hint }}
        </p>
    @endif
</div>
