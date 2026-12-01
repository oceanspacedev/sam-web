@php
    // Two kinds of "off plan": sales that had a plan but visited more unplanned
    // dealers (a bar shows the split), and sales with no plan at all (chips).
    $withPlan = array_values(array_filter($rows, fn (array $row): bool => $row['total_plan'] > 0));
    $withoutPlan = array_values(array_filter($rows, fn (array $row): bool => $row['total_plan'] === 0));
    $groupHeading = 'mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
@endphp

<div class="space-y-5">
    @if ($withPlan !== [])
        <div>
            <p class="{{ $groupHeading }}">
                Ada plan, tapi extracall lebih banyak
                <x-filament::badge color="warning" size="sm">{{ count($withPlan) }}</x-filament::badge>
            </p>

            <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                @foreach ($withPlan as $row)
                    @php $visited = max(1, $row['plan_tervisit'] + $row['extracall']); @endphp
                    <li
                        class="flex flex-col gap-2.5 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10"
                        title="{{ $row['hint'] }}"
                        wire:key="lpv-off-plan-{{ $row['id'] }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="min-w-0 truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                            <span class="shrink-0">
                                <x-filament::badge color="warning" size="sm">+{{ $row['gap'] }}</x-filament::badge>
                            </span>
                        </div>

                        <div class="flex h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10" aria-hidden="true">
                            <div class="h-full bg-success-500" style="width: {{ round(100 * $row['plan_tervisit'] / $visited, 1) }}%"></div>
                            <div class="h-full bg-warning-500" style="width: {{ round(100 * $row['extracall'] / $visited, 1) }}%"></div>
                        </div>

                        <dl class="flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                            <div class="flex items-center gap-1.5">
                                <span class="size-2 rounded-full bg-success-500"></span>
                                <dt>Plan tervisit</dt>
                                <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $row['plan_tervisit'] }}<span class="font-normal text-gray-400 dark:text-gray-500">/{{ $row['total_plan'] }}</span></dd>
                            </div>
                            <div class="flex items-center gap-1.5">
                                <span class="size-2 rounded-full bg-warning-500"></span>
                                <dt>Extracall</dt>
                                <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $row['extracall'] }}</dd>
                            </div>
                        </dl>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($withoutPlan !== [])
        <div>
            <p class="{{ $groupHeading }}">
                Tanpa plan sama sekali
                <x-filament::badge color="danger" size="sm">{{ count($withoutPlan) }}</x-filament::badge>
            </p>

            {{-- Name and how many dealers they visited without any plan. --}}
            <ul class="flex flex-wrap gap-2">
                @foreach ($withoutPlan as $row)
                    <li
                        class="inline-flex items-center gap-2 rounded-lg bg-gray-50 py-1 pe-1 ps-2.5 text-sm ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10"
                        title="{{ $row['hint'] }}"
                        wire:key="lpv-off-plan-{{ $row['id'] }}"
                    >
                        <span class="font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                        <x-filament::badge color="danger" size="sm">{{ $row['extracall'] }} extracall</x-filament::badge>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
