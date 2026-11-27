<x-filament-panels::page>
    @php
        $week = $report['week'];
        $summary = $report['summary'];
        $rows = $report['rows'];

        $cardWrap = 'p-1 bg-gray-50 dark:bg-gray-950 rounded-xl ring-1 ring-gray-200 dark:ring-white/10 overflow-hidden';
        $cardInner = 'h-full rounded-lg bg-white p-4 ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10';
        $sectionHead = 'font-sans text-base font-semibold text-gray-900 dark:text-white';
        $select = 'rounded-lg border border-gray-300 bg-white py-1.5 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-gray-900 dark:text-white';
        // The detail table is wide (15 columns): tight cells and wrapping headers keep Senin–Sabtu on a 1440px screen.
        // Headers may wrap onto two lines; the cells stay on one.
        $thTight = 'px-1.5 py-2 align-bottom text-[10px] font-semibold uppercase leading-tight tracking-wide text-gray-500 dark:text-gray-400';
        $tdTight = 'whitespace-nowrap px-1.5 py-3 text-sm text-gray-900 dark:text-white';

        // Status colour (config plan_visit.report.status_thresholds) -> classes.
        $tones = [
            'success' => ['bar' => 'bg-success-500', 'text' => 'text-success-600 dark:text-success-400', 'badge' => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-400/30'],
            'warning' => ['bar' => 'bg-warning-500', 'text' => 'text-warning-600 dark:text-warning-400', 'badge' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-400/30'],
            'danger' => ['bar' => 'bg-danger-500', 'text' => 'text-danger-600 dark:text-danger-400', 'badge' => 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-500/10 dark:text-danger-300 dark:ring-danger-400/30'],
            'gray' => ['bar' => 'bg-gray-400', 'text' => 'text-gray-500 dark:text-gray-400', 'badge' => 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300 dark:ring-white/20'],
        ];
        $toneOf = fn (?int $percent): array => $tones[\App\Support\PlanVisitWeeklyReport::statusColorFor($percent)] ?? $tones['gray'];
        // Porsi plan has its own thresholds (config plan_visit.report.porsi_thresholds).
        $porsiToneOf = fn (?int $percent): array => $tones[\App\Support\PlanVisitWeeklyReport::porsiColorFor($percent)] ?? $tones['gray'];
        $badge = 'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset';

        // Zero denominator -> "–". The value is already a whole number, rounded once
        // from the exact ratio by PlanVisitWeeklyReport::percent(); never round it again here.
        $pct = fn (?int $value): string => $value === null ? '–' : $value.'%';

        $days = ['senin' => 'Senin', 'selasa' => 'Selasa', 'rabu' => 'Rabu', 'kamis' => 'Kamis', 'jumat' => 'Jumat', 'sabtu' => 'Sabtu'];
        // Sticky first column of the detail table: it needs its own background to cover the cells scrolling under it.
        $stickyHead = 'sticky left-0 z-10 border-r border-gray-200 bg-gray-50 pr-3 dark:border-white/10 dark:bg-gray-800';
        $stickyCell = 'sticky left-0 z-10 border-r border-gray-200 bg-white pr-3 dark:border-white/10 dark:bg-gray-900';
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
            @if ($week['locked'])
                <span class="font-semibold text-gray-700 dark:text-gray-200">Final.</span>
                Plan dikunci {{ $lockLabel }}: yang dihitung hanya plan yang aktif saat itu. Plan yang dibuat sesudahnya tidak dihitung, plan yang dihapus sesudahnya tetap dihitung.
            @else
                <span class="font-semibold text-warning-600 dark:text-warning-400">Sementara.</span>
                Plan minggu ini dikunci {{ $lockLabel }}; sampai saat itu jumlah plan masih bisa berubah.
            @endif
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
                                {{-- Small screens: name and % on one line, the bar full width below. From sm: name | bar | %. --}}
                                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 sm:grid-cols-[10rem_minmax(0,1fr)_3rem]" wire:key="lpv-rank-{{ $row['user']['id'] }}">
                                    <span class="truncate text-sm font-semibold text-gray-900 dark:text-white" title="{{ $row['user']['nama_lengkap'] }}">{{ $row['user']['nama_lengkap'] }}</span>
                                    <span class="text-right text-sm font-bold text-gray-900 sm:order-3 dark:text-white">{{ $pct($row['persen_plan_visit']) }}</span>
                                    <div class="col-span-2 h-2.5 overflow-hidden rounded-full bg-gray-100 sm:order-2 sm:col-span-1 dark:bg-white/10">
                                        <div class="h-full rounded-full {{ $toneOf($row['persen_plan_visit'])['bar'] }}" style="width: {{ min(100, $row['persen_plan_visit'] ?? 0) }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        @foreach ($offPlan as $row)
                            <p class="mt-4 rounded-lg bg-gray-100 px-3 py-2 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300" wire:key="lpv-hint-{{ $row['user']['id'] }}">
                                @if ($row['total_plan'] === 0)
                                    💡 {{ $row['user']['nama_lengkap'] }} extracall {{ $row['extracall'] }} tanpa plan → indikasi jalan di luar plan. Perlu dicek.
                                @else
                                    💡 {{ $row['user']['nama_lengkap'] }} extracall {{ $row['extracall'] }} tapi plan cuma tervisit {{ $row['plan_tervisit'] }} → indikasi jalan di luar plan. Perlu dicek.
                                @endif
                            </p>
                        @endforeach
                    </div>
                </div>

                {{-- Plan vs Extracall --}}
                <div class="{{ $cardWrap }} lg:col-span-2">
                    <div class="{{ $cardInner }}">
                        <h2 class="{{ $sectionHead }}">Plan vs Extracall</h2>
                        <div class="mt-3 overflow-x-auto">
                            {{-- The name takes the remaining width and is cut with an ellipsis (full name in the tooltip); the number headers may wrap. --}}
                            <table class="w-full table-fixed">
                                <colgroup>
                                    <col>
                                    <col class="w-14 sm:w-20">
                                    <col class="w-16 sm:w-20">
                                    <col class="w-14 sm:w-16">
                                </colgroup>
                                <thead>
                                    <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                        <th class="{{ $thTight }} text-left">Nama</th>
                                        <th class="{{ $thTight }} text-center">Plan Tervisit</th>
                                        <th class="{{ $thTight }} text-center">Extracall</th>
                                        <th class="{{ $thTight }} text-center">Porsi Plan</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach ($rows as $row)
                                        <tr wire:key="lpv-porsi-{{ $row['user']['id'] }}">
                                            <td class="{{ $tdTight }} truncate" title="{{ $row['user']['nama_lengkap'] }}">{{ $row['user']['nama_lengkap'] }}</td>
                                            <td class="{{ $tdTight }} text-center">{{ $row['plan_tervisit'] }}</td>
                                            <td class="{{ $tdTight }} text-center">{{ $row['extracall'] }}</td>
                                            <td class="{{ $tdTight }} text-center">
                                                @if ($row['porsi_plan'] === null)
                                                    –
                                                @else
                                                    <span class="{{ $badge }} {{ $porsiToneOf($row['porsi_plan'])['badge'] }}">{{ $pct($row['porsi_plan']) }}</span>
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
                        <table class="w-full">
                            <thead>
                                <tr class="bg-gray-50 dark:bg-white/5">
                                    <th class="{{ $stickyHead }}"></th>
                                    <th colspan="2"></th>
                                    <th colspan="6" class="{{ $thTight }} border-l border-gray-200 text-center text-primary-600 dark:border-white/10 dark:text-primary-400">Live Visit Week {{ $week['week'] }}</th>
                                    <th colspan="{{ count($days) }}" class="{{ $thTight }} border-l border-gray-200 text-center text-primary-600 dark:border-white/10 dark:text-primary-400">Kunjungan per Hari</th>
                                </tr>
                                <tr class="border-b border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                                    <th class="{{ $thTight }} {{ $stickyHead }} text-left">Nama Sales</th>
                                    <th class="{{ $thTight }} text-left">Atasan</th>
                                    <th class="{{ $thTight }} text-left">Cluster</th>
                                    <th class="{{ $thTight }} border-l border-gray-200 text-center dark:border-white/10">Plan Week {{ $week['week'] }}</th>
                                    <th class="{{ $thTight }} text-center">Plan Tervisit</th>
                                    <th class="{{ $thTight }} text-center">Plan Tidak Tervisit</th>
                                    <th class="{{ $thTight }} text-center">Extracall</th>
                                    <th class="{{ $thTight }} text-center">(%) Plan Visit</th>
                                    <th class="{{ $thTight }} text-center">(%) Extracall</th>
                                    @foreach ($days as $dayKey => $dayLabel)
                                        <th @class([$thTight, 'text-center', 'border-l border-gray-200 dark:border-white/10' => $loop->first]) title="{{ $dayLabel }}">
                                            {{-- Three letters until the screen is wide enough for the full name. --}}
                                            <span class="2xl:hidden">{{ mb_substr($dayLabel, 0, 3) }}</span><span class="hidden 2xl:inline">{{ $dayLabel }}</span>
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($rows as $row)
                                    <tr wire:key="lpv-detail-{{ $row['user']['id'] }}">
                                        <td class="{{ $tdTight }} {{ $stickyCell }}">
                                            <span class="block max-w-[11rem] truncate font-bold uppercase" title="{{ $row['user']['nama_lengkap'] }}">{{ $row['user']['nama_lengkap'] }}</span>
                                            <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $row['user']['username'] }}</span>
                                        </td>
                                        @php $clusterNames = implode(', ', array_column($row['clusters'], 'name')); @endphp
                                        <td class="{{ $tdTight }}"><span class="block max-w-[9rem] truncate" title="{{ $row['atasan']['nama_lengkap'] ?? '' }}">{{ $row['atasan']['nama_lengkap'] ?? '–' }}</span></td>
                                        <td class="{{ $tdTight }}"><span class="block max-w-[7rem] truncate" title="{{ $clusterNames }}">{{ $clusterNames ?: '–' }}</span></td>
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
