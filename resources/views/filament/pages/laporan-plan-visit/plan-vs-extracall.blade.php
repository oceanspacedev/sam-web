@php
    $th = 'px-2 py-2 text-xs font-semibold text-gray-950 dark:text-white';
    $td = 'whitespace-nowrap px-2 py-2.5 text-sm text-gray-950 dark:text-white';
@endphp

{{-- Bleeds to the section edges like a Filament table; the name is cut with an ellipsis (full name in the tooltip). --}}
<div class="-mx-6 -mb-6 max-h-[29rem] overflow-auto border-t border-gray-200 dark:border-white/10">
    <table class="w-full table-fixed divide-y divide-gray-200 dark:divide-white/5">
        <colgroup>
            <col>
            <col class="w-20">
            <col class="w-20">
            <col class="w-20">
        </colgroup>
        <thead class="sticky top-0 z-10 bg-gray-50 dark:bg-gray-800">
            <tr>
                <th class="{{ $th }} ps-6 text-start">Nama</th>
                <th class="{{ $th }} text-center">Plan Tervisit</th>
                <th class="{{ $th }} text-center">Extracall</th>
                <th class="{{ $th }} pe-6 text-center">Porsi Plan</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/5">
            @foreach ($rows as $row)
                <tr wire:key="lpv-porsi-{{ $row['user']['id'] }}" class="hover:bg-gray-50 dark:hover:bg-white/5">
                    <td class="{{ $td }} truncate ps-6" title="{{ $row['user']['nama_lengkap'] }}">{{ $row['user']['nama_lengkap'] }}</td>
                    <td class="{{ $td }} text-center tabular-nums">{{ $row['plan_tervisit'] }}</td>
                    <td class="{{ $td }} text-center tabular-nums">{{ $row['extracall'] }}</td>
                    <td class="{{ $td }} pe-6 text-center">
                        @if ($row['porsi_plan'] === null)
                            <span class="text-gray-400 dark:text-gray-500">–</span>
                        @else
                            <div class="flex justify-center">
                                <x-filament::badge :color="$locked ? ($row['porsi_color'] ?? 'gray') : 'gray'" size="sm">
                                    {{ \App\Filament\Pages\LaporanPlanVisit::formatPercent($row['porsi_plan']) }}
                                </x-filament::badge>
                            </div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
