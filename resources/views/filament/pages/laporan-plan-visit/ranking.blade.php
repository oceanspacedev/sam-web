@php
    // Provisional weeks stay gray; otherwise each row carries the colour of its own System Settings thresholds.
    $bars = [
        'success' => 'bg-success-500',
        'warning' => 'bg-warning-500',
        'danger' => 'bg-danger-500',
        'gray' => 'bg-gray-400 dark:bg-gray-500',
    ];
    $colorOf = fn (array $row): string => $locked ? ($row['status']['color'] ?? 'gray') : 'gray';
@endphp

{{-- Fixed height so a team of 90+ sales does not push the rest of the page down. --}}
<ol class="-me-2 max-h-[26rem] space-y-3 overflow-y-auto pe-2">
    @foreach ($rows as $row)
        {{-- Small screens: rank + name and % on one line, the bar full width below. From sm: rank | name | bar | %. --}}
        <li
            class="grid grid-cols-[1.75rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 sm:grid-cols-[1.75rem_11rem_minmax(0,1fr)_3.5rem]"
            wire:key="lpv-rank-{{ $row['user']['id'] }}"
        >
            <span class="text-right text-xs font-medium tabular-nums text-gray-400 dark:text-gray-500">{{ $loop->iteration }}</span>

            <span class="truncate text-sm font-medium text-gray-950 dark:text-white" title="{{ $row['user']['nama_lengkap'] }}">
                {{ $row['user']['nama_lengkap'] }}
            </span>

            <span class="text-right sm:order-4">
                <x-filament::badge :color="$colorOf($row)" size="sm" :tooltip="$row['status']['label'] ?? 'Belum ada plan'">
                    {{ \App\Filament\Pages\LaporanPlanVisit::formatPercent($row['persen_plan_visit']) }}
                </x-filament::badge>
            </span>

            <div
                class="col-span-2 col-start-2 h-2 overflow-hidden rounded-full bg-gray-100 sm:order-3 sm:col-span-1 sm:col-start-auto dark:bg-white/10"
                role="progressbar"
                aria-label="{{ $row['user']['nama_lengkap'] }}"
                aria-valuemin="0"
                aria-valuemax="100"
                aria-valuenow="{{ $row['persen_plan_visit'] ?? 0 }}"
            >
                <div class="h-full rounded-full {{ $bars[$colorOf($row)] ?? $bars['gray'] }}" style="width: {{ min(100, $row['persen_plan_visit'] ?? 0) }}%"></div>
            </div>
        </li>
    @endforeach
</ol>
