@php
    // Heatmap of distinct dealers visited per day: the darker the cell, the closer to the team's busiest day.
    $counts = $getRecord()['per_hari'] ?? [];
@endphp

<div class="flex justify-center gap-1 px-3 py-2">
    @foreach ($days as $key => $label)
        @php $count = (int) ($counts[$key] ?? 0); @endphp
        <div class="flex w-7 flex-col items-center gap-0.5" title="{{ $label }}: {{ $count }} toko{{ ($weekCount ?? 1) > 1 ? ' (jumlah '.$weekCount.' minggu)' : '' }}">
            <span class="text-[10px] font-medium leading-none text-gray-400 dark:text-gray-500">{{ mb_substr($label, 0, 3) }}</span>
            <span
                @class([
                    'inline-flex size-7 items-center justify-center rounded-md text-xs font-semibold tabular-nums',
                    'text-gray-400 dark:text-gray-500' => $count === 0,
                    'text-gray-950 dark:text-white' => $count > 0,
                ])
                style="background-color: color-mix(in oklab, var(--info-500) {{ $count > 0 ? round(12 + 48 * $count / $max) : 4 }}%, transparent)"
            >{{ $count }}</span>
        </div>
    @endforeach
</div>
