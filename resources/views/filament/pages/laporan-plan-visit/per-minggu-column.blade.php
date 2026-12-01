@php
    // One small badge per week of the period: that week's % plan visit, coloured by its own status once the week is final.
    $perWeek = $getRecord()['per_minggu'] ?? [];
@endphp

<div class="flex flex-wrap justify-center gap-1 px-3 py-2">
    @foreach ($weeks as $index => $week)
        @php
            $numbers = $perWeek[$index] ?? null;
            $color = $numbers && $week['locked'] ? ($numbers['status']['color'] ?? 'gray') : 'gray';
            $tooltip = 'Minggu '.$week['week'].': '.($numbers
                ? $numbers['plan_tervisit'].'/'.$numbers['total_plan'].' plan tervisit, extracall '.$numbers['extracall']
                : 'tidak ada plan atau kunjungan');
        @endphp
        <div class="flex flex-col items-center gap-0.5" title="{{ $tooltip }}">
            <span class="text-[10px] font-medium leading-none text-gray-400 dark:text-gray-500">W{{ $week['week'] }}</span>
            <x-filament::badge :color="$color" size="sm">
                {{ $numbers ? \App\Filament\Pages\LaporanPlanVisit::formatPercent($numbers['persen_plan_visit']) : '·' }}
            </x-filament::badge>
        </div>
    @endforeach
</div>
