<x-filament-panels::page>
    @php
        $week = $report['week'];
        $summary = $report['summary'];
        $rows = $report['rows'];

        $cardWrap = 'p-1 bg-gray-50 dark:bg-gray-950 rounded-xl ring-1 ring-gray-200 dark:ring-white/10 overflow-hidden';
        $cardInner = 'h-full rounded-lg bg-white p-4 ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10';
        $sectionHead = 'font-sans text-base font-semibold text-gray-900 dark:text-white';
        $select = 'rounded-lg border border-gray-300 bg-white py-1.5 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-gray-900 dark:text-white';
        $th = 'px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
        $td = 'px-3 py-3 text-sm text-gray-900 dark:text-white';
        // The detail table is wide (15 columns): tighter cells keep Senin–Sabtu on screen.
        $thTight = 'px-2 py-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
        $tdTight = 'px-2 py-3 text-sm text-gray-900 dark:text-white';

        // Status colour (config plan_visit.report.status_thresholds) -> classes.
        $tones = [
            'success' => ['bar' => 'bg-success-500', 'text' => 'text-success-600 dark:text-success-400', 'badge' => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-400/30'],
            'warning' => ['bar' => 'bg-warning-500', 'text' => 'text-warning-600 dark:text-warning-400', 'badge' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-400/30'],
            'danger' => ['bar' => 'bg-danger-500', 'text' => 'text-danger-600 dark:text-danger-400', 'badge' => 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-500/10 dark:text-danger-300 dark:ring-danger-400/30'],
            'gray' => ['bar' => 'bg-gray-400', 'text' => 'text-gray-500 dark:text-gray-400', 'badge' => 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300 dark:ring-white/20'],
        ];
        $toneOf = fn (?float $percent): array => $tones[\App\Support\PlanVisitWeeklyReport::statusColorFor($percent)] ?? $tones['gray'];
        $badge = 'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset';

        // Zero denominator -> "–"; otherwise a whole percentage.
        $pct = fn (?float $value): string => $value === null ? '–' : round($value).'%';

        $days = ['senin' => 'Senin', 'selasa' => 'Selasa', 'rabu' => 'Rabu', 'kamis' => 'Kamis', 'jumat' => 'Jumat', 'sabtu' => 'Sabtu'];
        $maxPerDay = max(1, ...array_map(fn (array $row): int => max(array_intersect_key($row['kunjungan_per_hari'], $days) ?: [0]), $rows ?: [['kunjungan_per_hari' => []]]));

        // Sales that visited more unplanned dealers than planned ones.
        $offPlan = array_values(array_filter($rows, fn (array $row): bool => $row['extracall'] > $row['plan_tervisit']));
    @endphp

    <div class="space-y-6">

        {{-- Filter: week + cluster --}}
        <div class="flex flex-wrap items-center justify-end gap-2">
            <label class="sr-only" for="lpv-year">Tahun</label>
            <select id="lpv-year" wire:model.live="year" class="{{ $select }}">
                @foreach ($yearOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>

            <label class="sr-only" for="lpv-week">Minggu</label>
            <select id="lpv-week" wire:model="week" class="{{ $select }}">
                @foreach ($weekOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>

            <label class="sr-only" for="lpv-cluster">Cluster</label>
            <select id="lpv-cluster" wire:model="clusterId" class="{{ $select }}">
                <option value="">Semua Cluster</option>
                @foreach ($clusterOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>

            <button type="button" wire:click="applyFilters" class="rounded-lg bg-primary-600 px-4 py-1.5 text-sm font-semibold uppercase tracking-wide text-white shadow-sm transition hover:bg-primary-500">
                Filter
            </button>
        </div>

        {{-- Summary cards --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Total Plan</p>
                    <p class="mt-1 font-sans text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($summary['total_plan'], 0, ',', '.') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">toko</p>
                </div>
            </div>

            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Plan Tervisit</p>
                    <p class="mt-1 font-sans text-3xl font-bold text-success-600 dark:text-success-400">{{ number_format($summary['plan_tervisit'], 0, ',', '.') }}</p>
                    <div class="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                        <div class="h-full rounded-full bg-success-500" style="width: {{ min(100, $summary['persen_plan_visit'] ?? 0) }}%"></div>
                    </div>
                </div>
            </div>

            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Plan Tidak Tervisit</p>
                    <p class="mt-1 font-sans text-3xl font-bold text-danger-600 dark:text-danger-400">{{ number_format($summary['plan_tidak_tervisit'], 0, ',', '.') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ $pct(\App\Support\PlanVisitWeeklyReport::percent($summary['plan_tidak_tervisit'], $summary['total_plan'])) }} dari plan
                    </p>
                </div>
            </div>

            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">(%) Plan Visit</p>
                    <p class="mt-1 font-sans text-3xl font-bold text-gray-900 dark:text-white">{{ $pct($summary['persen_plan_visit']) }}</p>
                    @if ($summary['status'])
                        <span class="mt-1 {{ $badge }} {{ $toneOf($summary['persen_plan_visit'])['badge'] }}">{{ $summary['status']['label'] }}</span>
                    @else
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Belum ada plan</p>
                    @endif
                </div>
            </div>

            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Extracall</p>
                    <p class="mt-1 font-sans text-3xl font-bold" style="color: #2563eb">{{ number_format($summary['extracall'], 0, ',', '.') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $pct($summary['persen_extracall']) }} dari plan</p>
                </div>
            </div>
        </div>

        {{-- How it counts --}}
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Dihitung unik per toko per sales per minggu (Senin–Minggu): toko yang dikunjungi lebih dari sekali tetap dihitung 1,
            dan kunjungan di hari apa pun dalam minggu itu memenuhi plan. Extracall = toko yang dikunjungi tanpa plan di minggu tersebut.
        </p>

        @if ($rows === [])
            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <div class="flex flex-col items-center justify-center px-6 py-10 text-center">
                        <x-filament::icon icon="heroicon-o-chart-bar" class="size-8 text-gray-300 dark:text-gray-600" />
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Belum ada plan atau kunjungan pada {{ $week['label'] }}.</p>
                    </div>
                </div>
            </div>
        @else
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">

                {{-- Ranking --}}
                <div class="{{ $cardWrap }} lg:col-span-3">
                    <div class="{{ $cardInner }}">
                        <h2 class="{{ $sectionHead }}">Ranking (%) Plan Visit per Sales</h2>
                        <div class="mt-4 space-y-3">
                            @foreach ($rows as $row)
                                <div class="flex items-center gap-3" wire:key="lpv-rank-{{ $row['user']['id'] }}">
                                    <span class="w-40 shrink-0 truncate text-sm font-semibold text-gray-900 dark:text-white">{{ $row['user']['nama_lengkap'] }}</span>
                                    <div class="h-2.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                        <div class="h-full rounded-full {{ $toneOf($row['persen_plan_visit'])['bar'] }}" style="width: {{ min(100, $row['persen_plan_visit'] ?? 0) }}%"></div>
                                    </div>
                                    <span class="w-12 shrink-0 text-right text-sm font-bold text-gray-900 dark:text-white">{{ $pct($row['persen_plan_visit']) }}</span>
                                </div>
                            @endforeach
                        </div>

                        @foreach ($offPlan as $row)
                            <p class="mt-4 rounded-lg bg-gray-100 px-3 py-2 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300" wire:key="lpv-hint-{{ $row['user']['id'] }}">
                                💡 {{ $row['user']['nama_lengkap'] }} extracall {{ $row['extracall'] }} tapi plan cuma tervisit {{ $row['plan_tervisit'] }} → indikasi jalan di luar plan. Perlu dicek.
                            </p>
                        @endforeach
                    </div>
                </div>

                {{-- Plan vs Extracall --}}
                <div class="{{ $cardWrap }} lg:col-span-2">
                    <div class="{{ $cardInner }}">
                        <h2 class="{{ $sectionHead }}">Plan vs Extracall</h2>
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full">
                                <thead>
                                    <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                        <th class="{{ $th }} text-left">Nama</th>
                                        <th class="{{ $th }} text-center">Plan Tervisit</th>
                                        <th class="{{ $th }} text-center">Extracall</th>
                                        <th class="{{ $th }} text-center">Porsi Plan</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach ($rows as $row)
                                        <tr wire:key="lpv-porsi-{{ $row['user']['id'] }}">
                                            <td class="{{ $td }}">{{ $row['user']['nama_lengkap'] }}</td>
                                            <td class="{{ $td }} text-center">{{ $row['plan_tervisit'] }}</td>
                                            <td class="{{ $td }} text-center">{{ $row['extracall'] }}</td>
                                            <td class="{{ $td }} text-center">
                                                @if ($row['porsi_plan'] === null)
                                                    –
                                                @else
                                                    <span class="{{ $badge }} {{ $toneOf($row['porsi_plan'])['badge'] }}">{{ $pct($row['porsi_plan']) }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Detail per Sales --}}
            <div class="{{ $cardWrap }}">
                <div class="{{ $cardInner }}">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="{{ $sectionHead }}">Detail per Sales</h2>
                        @if ($canExport)
                            <button type="button" wire:click="exportExcel" wire:loading.attr="disabled" class="inline-flex items-center gap-1 text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">
                                <x-filament::icon icon="heroicon-o-document-arrow-down" class="size-4" />
                                Export Excel
                            </button>
                        @endif
                    </div>

                    <div class="mt-3 overflow-x-auto">
                        <table class="w-full whitespace-nowrap">
                            <thead>
                                <tr class="bg-gray-50 dark:bg-white/5">
                                    <th colspan="3"></th>
                                    <th colspan="6" class="{{ $thTight }} border-l border-gray-200 text-center text-primary-600 dark:border-white/10 dark:text-primary-400">Plan Visit Week {{ $week['week'] }}</th>
                                    <th colspan="{{ count($days) }}" class="{{ $thTight }} border-l border-gray-200 text-center text-primary-600 dark:border-white/10 dark:text-primary-400">Kunjungan per Hari</th>
                                </tr>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="{{ $thTight }} text-left">Nama Sales</th>
                                    <th class="{{ $thTight }} text-left">Atasan</th>
                                    <th class="{{ $thTight }} text-left">Cluster</th>
                                    <th class="{{ $thTight }} border-l border-gray-200 text-center dark:border-white/10">Plan Week {{ $week['week'] }}</th>
                                    <th class="{{ $thTight }} text-center">Plan Tervisit</th>
                                    <th class="{{ $thTight }} text-center">Plan Tidak Tervisit</th>
                                    <th class="{{ $thTight }} text-center">Extracall</th>
                                    <th class="{{ $thTight }} text-center">(%) Plan Visit</th>
                                    <th class="{{ $thTight }} text-center">(%) Extracall</th>
                                    @foreach ($days as $dayKey => $dayLabel)
                                        <th @class([$thTight, 'text-center', 'border-l border-gray-200 dark:border-white/10' => $loop->first])>{{ $dayLabel }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($rows as $row)
                                    <tr wire:key="lpv-detail-{{ $row['user']['id'] }}">
                                        <td class="{{ $tdTight }}">
                                            <span class="block font-bold uppercase">{{ $row['user']['nama_lengkap'] }}</span>
                                            <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $row['user']['username'] }}</span>
                                        </td>
                                        <td class="{{ $tdTight }}">{{ $row['atasan']['nama_lengkap'] ?? '–' }}</td>
                                        <td class="{{ $tdTight }}">{{ implode(', ', array_column($row['clusters'], 'name')) ?: '–' }}</td>
                                        <td class="{{ $tdTight }} border-l border-gray-200 text-center dark:border-white/10">{{ $row['total_plan'] }}</td>
                                        <td class="{{ $tdTight }} text-center">{{ $row['plan_tervisit'] }}</td>
                                        <td class="{{ $tdTight }} text-center">{{ $row['plan_tidak_tervisit'] }}</td>
                                        <td class="{{ $tdTight }} text-center">{{ $row['extracall'] }}</td>
                                        <td class="{{ $tdTight }} text-center">
                                            @if ($row['persen_plan_visit'] === null)
                                                –
                                            @else
                                                <span class="{{ $badge }} {{ $toneOf($row['persen_plan_visit'])['badge'] }}" title="{{ $row['status']['label'] ?? '' }}">{{ $pct($row['persen_plan_visit']) }}</span>
                                            @endif
                                        </td>
                                        <td class="{{ $tdTight }} text-center">{{ $pct($row['persen_extracall']) }}</td>
                                        @foreach ($days as $dayKey => $dayLabel)
                                            @php $count = (int) ($row['kunjungan_per_hari'][$dayKey] ?? 0); @endphp
                                            <td @class([$tdTight, 'text-center', 'border-l border-gray-200 dark:border-white/10' => $loop->first])>
                                                <span class="inline-flex size-7 items-center justify-center rounded-lg text-sm font-semibold text-gray-900 dark:text-white" style="background-color: rgba(59, 130, 246, {{ $count > 0 ? round(0.12 + 0.48 * $count / $maxPerDay, 2) : 0.04 }})">{{ $count }}</span>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
