<?php

namespace App\Filament\Pages;

use App\Exports\PlanVisit\PlanVisitPeriodReportExport;
use App\Models\Cluster;
use App\Models\PlanVisit;
use App\Models\User;
use App\Support\FilamentOrganizationalScope;
use App\Support\PlanVisitReportPeriod;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use App\Support\SalesHierarchy;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\ArrayRecord;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Laporan > Live Visit: weekly plan vs actual per sales, unique per dealer.
 * The numbers come from PlanVisitWeeklyReport, the same aggregation the mobile
 * API (GET /api/planvisit/report[/team]) uses.
 *
 * The page is built from Filament schema components: filter selects, stat
 * cards, sections, and an embedded Filament table over the report rows.
 */
class LaporanPlanVisit extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan';

    protected static ?string $navigationLabel = 'Live Visit';

    protected static ?string $title = 'Laporan Live Visit';

    protected static ?string $slug = 'laporan/plan-visit';

    protected static ?int $navigationSort = 1;

    /** Report day keys => column labels of the "Kunjungan per Hari" group. */
    private const DAYS = ['senin' => 'Senin', 'selasa' => 'Selasa', 'rabu' => 'Rabu', 'kamis' => 'Kamis', 'jumat' => 'Jumat', 'sabtu' => 'Sabtu'];

    #[Url(as: 'week', history: true)]
    public ?int $week = null;

    #[Url(as: 'year', history: true)]
    public ?int $year = null;

    /** Last week of a multi-week report, in the same year; null = only `week`. */
    #[Url(as: 'until', history: true)]
    public ?int $untilWeek = null;

    #[Url(as: 'cluster', history: true)]
    public ?int $clusterId = null;

    /** An ASM/RGM (any user with reports): only their whole team below them. */
    #[Url(as: 'atasan', history: true)]
    public ?int $leaderId = null;

    /** @var array<int> hand-picked sales; empty = everyone left by the other filters */
    #[Url(as: 'sales', history: true)]
    public array $salesIds = [];

    /** Report of the current filters, computed once per request. */
    private ?array $reportCache = null;

    private ?string $reportCacheKey = null;

    /** @var array<int, string>|null */
    private ?array $clusterOptionsCache = null;

    /** @var array<string, array<int, string>>|null role => [user id => name] */
    private ?array $leaderOptionsCache = null;

    /** @var array<string, array<int, string>> filter key => [user id => label] */
    private array $salesOptionsCache = [];

    private ?SalesHierarchy $hierarchy = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('View:LaporanPlanVisit') ?? false;
    }

    /**
     * Runs on every request of the page, the first render and each later
     * Livewire call (filter, export), before anything is queried. Filament
     * itself only checks canAccess() when the page is mounted, so a session
     * that is still open after the permission was revoked would keep working.
     */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->normalizeFilters();
    }

    /** Validates the bound filters; the selects apply on change, this is kept for callers that set them directly. */
    public function applyFilters(): void
    {
        $this->normalizeFilters();
        $this->resetPage();
    }

    /**
     * Any filter change re-validates them all: a week the newly chosen year does
     * not have falls back to its last week, sales outside a newly chosen
     * ASM/RGM's team are dropped, and the table goes back to page 1.
     */
    public function updated(string $property): void
    {
        if (in_array(explode('.', $property)[0], ['year', 'week', 'untilWeek', 'clusterId', 'leaderId', 'salesIds'], true)) {
            $this->applyFilters();
        }
    }

    public function getSubheading(): ?string
    {
        $period = $this->period();

        return 'Minggu '.$period->weekLabel().' · '.$period->rangeLabel()
            .($period->isSingleWeek() ? '' : ' ('.$period->count().' minggu)')
            .' · '.$this->report()['summary']['sales_count'].' sales · '
            .($period->isLocked() ? 'Final' : 'Sementara');
    }

    public function exportExcel(): BinaryFileResponse
    {
        abort_unless(static::canAccess() && $this->canExport(), 403);

        return Excel::download(
            new PlanVisitPeriodReportExport($this->report()),
            PlanVisitPeriodReportExport::fileName($this->period()),
        );
    }

    public function canExport(): bool
    {
        return Gate::allows('export', PlanVisit::class);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('previousWeek')
                ->label('Minggu sebelumnya')
                ->hiddenLabel()
                ->tooltip(fn (): string => $this->period()->isSingleWeek() ? 'Minggu sebelumnya' : $this->period()->count().' minggu sebelumnya')
                ->icon('heroicon-m-chevron-left')
                ->color('gray')
                ->disabled(fn (): bool => $this->shiftedWeek(-1) === null)
                ->action(fn () => $this->goToWeek($this->shiftedWeek(-1))),
            Action::make('currentWeek')
                ->label('Minggu ini')
                ->color('gray')
                ->hidden(fn (): bool => $this->isCurrentWeek())
                ->action(fn () => $this->goToWeek(PlanVisitReportWeek::current(), keepLength: false)),
            Action::make('nextWeek')
                ->label('Minggu berikutnya')
                ->hiddenLabel()
                ->tooltip(fn (): string => $this->period()->isSingleWeek() ? 'Minggu berikutnya' : $this->period()->count().' minggu berikutnya')
                ->icon('heroicon-m-chevron-right')
                ->color('gray')
                ->disabled(fn (): bool => $this->shiftedWeek(1) === null)
                ->action(fn () => $this->goToWeek($this->shiftedWeek(1))),
            Action::make('export')
                ->label('Export Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->visible(fn (): bool => $this->canExport())
                ->action(fn (): BinaryFileResponse => $this->exportExcel()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->filtersSection(),
            $this->statsSection(),
            $this->howItCountsSection(),
            Grid::make(['default' => 1, 'lg' => 5])
                ->visible(fn (): bool => $this->report()['rows'] !== [])
                ->schema([
                    $this->rankingSection()->columnSpan(['lg' => 3]),
                    $this->planVsExtracallSection()->columnSpan(['lg' => 2]),
                ]),
            $this->offPlanSection(),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Detail per Sales')
            ->description(fn (): string => $this->period()->isSingleWeek()
                ? 'Kunjungan unik per toko, Minggu '.$this->period()->weekLabel().'. Klik judul kolom untuk mengurutkan.'
                : 'Jumlah '.$this->period()->count().' minggu (Minggu '.$this->period()->weekLabel().'): tiap minggu dihitung unik per toko lalu dijumlahkan.')
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, array $filters, int $page, int|string $recordsPerPage): LengthAwarePaginator => $this->tableRecords($search, $sortColumn, $sortDirection, $filters, $page, $recordsPerPage))
            ->columns([
                TextColumn::make('nama_lengkap')
                    ->label('Nama Sales')
                    // A sales can hold many clusters: show the first and a count; the full list is the tooltip
                    // (and the hideable Cluster column), so one long list cannot stretch the table.
                    ->description(fn (array $record): string => implode(' · ', array_filter([$record['username'], self::shortClusterList($record['cluster_names'])])))
                    ->tooltip(fn (array $record): ?string => count($record['cluster_names']) > 1 ? implode(', ', $record['cluster_names']) : null)
                    ->weight(FontWeight::Bold)
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('atasan')
                    ->label('Atasan')
                    ->placeholder('–')
                    ->limit(24)
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cluster')
                    ->label('Cluster')
                    ->placeholder('–')
                    ->limit(20)
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                ColumnGroup::make('kunjungan_minggu', [
                    TextColumn::make('total_plan')
                        ->wrapHeader()
                        ->label('Plan')
                        ->numeric()
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('plan_tervisit')
                        ->wrapHeader()
                        ->label('Plan Tervisit')
                        ->numeric()
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('plan_tidak_tervisit')
                        ->wrapHeader()
                        ->label(fn (): string => $this->unvisitedLabel())
                        ->numeric()
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('extracall')
                        ->wrapHeader()
                        ->label('Extracall')
                        ->numeric()
                        ->alignCenter()
                        ->color(fn (array $record): ?string => $record['off_plan'] ? 'warning' : null)
                        ->icon(fn (array $record): ?string => $record['off_plan'] ? 'heroicon-m-exclamation-triangle' : null)
                        ->iconPosition(IconPosition::After)
                        ->tooltip(fn (array $record): ?string => $record['off_plan'] ? 'Extracall melebihi plan tervisit: indikasi jalan di luar plan.' : null)
                        ->sortable(),
                    TextColumn::make('persen_plan_visit')
                        ->wrapHeader()
                        ->label('(%) Plan Visit')
                        ->badge()
                        ->color(fn (array $record): string => $record['status_color'])
                        ->tooltip(fn (array $record): ?string => $record['status_label'])
                        ->formatStateUsing(fn (?int $state): string => self::formatPercent($state))
                        ->placeholder('–')
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('persen_extracall')
                        ->wrapHeader()
                        ->label('(%) Extracall')
                        ->formatStateUsing(fn (?int $state): string => self::formatPercent($state))
                        ->placeholder('–')
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('porsi_plan')
                        ->wrapHeader()
                        ->label('Porsi Plan')
                        ->badge()
                        ->color(fn (array $record): string => $record['porsi_color'])
                        ->formatStateUsing(fn (?int $state): string => self::formatPercent($state))
                        ->placeholder('–')
                        ->alignCenter()
                        ->sortable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    TextColumn::make('total_activities')
                        ->wrapHeader()
                        ->label('Total Aktivitas')
                        ->tooltip('Semua kunjungan valid, terencana dan extracall.')
                        ->numeric()
                        ->alignCenter()
                        ->sortable(),
                    TextColumn::make('unique_outlets')
                        ->wrapHeader()
                        ->label('Toko Terjangkau')
                        ->tooltip('Outlet berbeda yang benar-benar dikunjungi; beberapa gerai satu outlet dihitung satu.')
                        ->numeric()
                        ->alignCenter()
                        ->sortable(),
                ])
                    ->label(fn (): string => 'Kunjungan Minggu '.$this->period()->weekLabel())
                    ->alignment(Alignment::Center),
                ViewColumn::make('per_minggu')
                    ->label('(%) Plan Visit per Minggu')
                    ->view('filament.pages.laporan-plan-visit.per-minggu-column')
                    ->viewData(fn (): array => ['weeks' => $this->report()['period']['weeks']])
                    ->visible(fn (): bool => ! $this->period()->isSingleWeek())
                    ->alignCenter()
                    ->toggleable(),
                ViewColumn::make('per_hari')
                    ->label('Kunjungan per Hari')
                    ->view('filament.pages.laporan-plan-visit.per-hari-column')
                    ->viewData(fn (): array => ['days' => self::DAYS, 'max' => $this->maxVisitsPerDay(), 'weekCount' => $this->period()->count()])
                    ->alignCenter()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => $this->statusOptions()),
                Filter::make('off_plan')
                    ->label('Hanya indikasi di luar plan')
                    ->toggle(),
            ])
            ->striped()
            ->paginated([10, 25, 50, 'all'])
            ->defaultPaginationPageOption(25)
            ->emptyStateIcon('heroicon-o-chart-bar')
            ->emptyStateHeading(fn (): string => $this->report()['rows'] === []
                ? 'Belum ada plan atau kunjungan pada Minggu '.$this->period()->weekLabel().'.'
                : 'Tidak ada sales yang cocok')
            ->emptyStateDescription(fn (): ?string => $this->report()['rows'] === []
                ? 'Pilih minggu, cluster, atasan, atau sales lain.'
                : 'Ubah pencarian atau filter tabel.');
    }

    protected function filtersSection(): Section
    {
        return Section::make()
            ->compact()
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 12])
            ->schema([
                Select::make('year')
                    ->label('Tahun')
                    ->options(fn (): array => $this->yearOptions())
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2]),
                Select::make('week')
                    ->label(fn (): string => $this->untilWeek ? 'Dari minggu' : 'Minggu')
                    ->options(fn (): array => $this->weekOptions())
                    ->selectablePlaceholder(false)
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'lg' => 5]),
                Select::make('untilWeek')
                    ->label('Sampai minggu')
                    ->helperText('Opsional, maksimal '.PlanVisitReportPeriod::MAX_WEEKS.' minggu.')
                    ->options(fn (): array => $this->untilWeekOptions())
                    ->placeholder('Hanya 1 minggu')
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'lg' => 5]),
                Select::make('clusterId')
                    ->label('Cluster')
                    ->options(fn (): array => $this->clusterOptions())
                    ->placeholder('Semua Cluster')
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'lg' => 4]),
                Select::make('leaderId')
                    ->label('Atasan (ASM/RGM)')
                    ->helperText('Menampilkan seluruh tim di bawahnya.')
                    ->options(fn (): array => $this->leaderOptions())
                    ->placeholder('Semua atasan')
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'lg' => 4]),
                Select::make('salesIds')
                    ->label('Sales')
                    ->options(fn (): array => $this->salesOptions())
                    ->placeholder(fn (): string => $this->leaderId ? 'Semua sales di tim ini' : 'Semua sales')
                    ->multiple()
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 4]),
            ]);
    }

    protected function statsSection(): Section
    {
        return Section::make()
            ->contained(false)
            ->gridContainer()
            ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
            ->schema(fn (): array => $this->stats());
    }

    /**
     * @return array<Stat>
     */
    protected function stats(): array
    {
        $report = $this->report();
        $summary = $report['summary'];
        $locked = $this->period()->isLocked();
        $number = fn (int $value): string => number_format($value, 0, ',', '.');

        $percentStat = Stat::make('(%) Plan Visit', self::formatPercent($summary['persen_plan_visit']))
            ->icon('heroicon-o-chart-pie');

        if ($summary['status']) {
            $percentStat
                ->description($summary['status']['label'])
                ->descriptionIcon(match ($summary['status']['color'] ?? null) {
                    'success' => 'heroicon-m-check-circle',
                    'warning' => 'heroicon-m-exclamation-circle',
                    default => 'heroicon-m-x-circle',
                }, IconPosition::Before)
                ->descriptionColor($locked ? ($summary['status']['color'] ?? 'gray') : 'gray');
        } else {
            $percentStat->description('Belum ada plan');
        }

        return [
            Stat::make('Total Plan', $number($summary['total_plan']))
                ->icon('heroicon-o-clipboard-document-list')
                ->description($summary['sales_count'].' sales · toko'),
            Stat::make('Plan Tervisit', $number($summary['plan_tervisit']))
                ->icon('heroicon-o-check-badge')
                ->description(self::formatPercent($summary['persen_plan_visit']).' dari plan')
                ->descriptionColor($locked ? 'success' : 'gray'),
            Stat::make($this->unvisitedLabel(), $number($summary['plan_tidak_tervisit']))
                ->icon('heroicon-o-clock')
                ->description(self::formatPercent(PlanVisitWeeklyReport::percent($summary['plan_tidak_tervisit'], $summary['total_plan'])).' dari plan')
                ->descriptionColor($locked ? 'danger' : 'gray'),
            $percentStat,
            Stat::make('Extracall', $number($summary['extracall']))
                ->icon('heroicon-o-bolt')
                ->description(self::formatPercent($summary['persen_extracall']).' dari plan')
                ->descriptionColor('info'),
            Stat::make('Total Aktivitas', $number($summary['total_activities']))
                ->icon('heroicon-o-map-pin')
                ->description('Kunjungan valid, terencana dan extracall'),
            Stat::make('Toko Terjangkau', $number($summary['unique_outlets']))
                ->icon('heroicon-o-building-storefront')
                ->description('Outlet berbeda yang dikunjungi'),
            Stat::make('Titik Aktif', $number($summary['active_details']))
                ->icon('heroicon-o-map')
                ->description('Gerai yang masih aktif di outlet yang dikunjungi'),
            Stat::make('Prospek Dikunjungi', $number($summary['unique_prospects']))
                ->icon('heroicon-o-user-group')
                ->description('Prospek unik yang belum tertaut ke outlet'),
            Stat::make('Outlet Baru', $number($summary['new_outlets']))
                ->icon('heroicon-o-building-office-2')
                ->description('Pelanggan baru dari NOO yang disetujui'),
            Stat::make('Tambah Titik', $number($summary['added_details']))
                ->icon('heroicon-o-plus-circle')
                ->description('Gerai tambahan yang disetujui'),
        ];
    }

    protected function howItCountsSection(): Section
    {
        return Section::make('Cara menghitung')
            ->icon('heroicon-o-information-circle')
            ->compact()
            ->collapsible()
            ->collapsed()
            ->schema([
                UnorderedList::make([
                    Text::make('Dihitung per toko dan tenaga penjualan, Senin–Minggu.'),
                    Text::make('Kunjungan dibedakan menurut jenisnya: terencana atau dadakan.'),
                    Text::make('Ambang warna status, porsi plan, dan LEAD/NOO diatur per wilayah di System Settings: tiap baris memakai aturan wilayah sales itu, ringkasan memakai aturan wilayah Anda.'),
                    Text::make('Lebih dari satu minggu: tiap minggu dihitung sendiri lalu dijumlahkan. Toko yang di-plan di dua minggu dihitung dua plan, dan plan hanya tervisit oleh kunjungan di minggu yang sama.'),
                    Text::make('Toko Terjangkau dan Prospek Dikunjungi menghitung setiap toko atau prospek satu kali dalam periode yang dipilih, meski dikunjungi beberapa sales atau pada minggu berbeda. Titik Aktif memakai status gerai saat ini.'),
                    Text::make('NOO yang menghasilkan pelanggan baru masuk ke Outlet Baru. Jika NOO dialihkan untuk membuka gerai pelanggan lama, hasilnya masuk ke Tambah Titik. Keduanya dicatat untuk sales pengaju pada tanggal persetujuan akhir.'),
                    Text::make('Filter Atasan menampilkan seluruh tim di bawahnya (semua tingkat, mis. RGM → ASM → sales), tetap terbatas pada wilayah akses Anda.'),
                    Text::make('Minggu yang belum selesai berstatus Sementara dan ditampilkan abu-abu.'),
                ]),
            ]);
    }

    protected function rankingSection(): Section
    {
        return Section::make('Ranking (%) Plan Visit per Sales')
            ->description('Diurutkan dari persentase tertinggi.')
            ->icon('heroicon-o-trophy')
            ->schema([
                View::make('filament.pages.laporan-plan-visit.ranking')
                    ->viewData(fn (): array => [
                        'rows' => $this->report()['rows'],
                        'locked' => $this->period()->isLocked(),
                    ]),
            ]);
    }

    protected function offPlanSection(): Section
    {
        return Section::make('Perlu dicek')
            ->description('Extracall lebih banyak dari plan tervisit: indikasi jalan di luar plan.')
            ->icon('heroicon-o-exclamation-triangle')
            ->iconColor('warning')
            ->afterHeader([
                Action::make('showOffPlanInTable')
                    ->label('Lihat di tabel')
                    ->icon('heroicon-m-arrow-down')
                    ->iconPosition(IconPosition::After)
                    ->link()
                    ->action(function (): void {
                        $this->tableFilters['off_plan']['isActive'] = true;
                        $this->resetPage();
                        $this->js("document.querySelector('.fi-ta')?.scrollIntoView({ behavior: 'smooth' })");
                    }),
            ])
            ->compact()
            ->collapsible()
            ->persistCollapsed()
            ->id('lpv-off-plan')
            ->visible(fn (): bool => $this->offPlanRows() !== [])
            ->schema([
                View::make('filament.pages.laporan-plan-visit.off-plan')
                    ->viewData(fn (): array => ['rows' => $this->offPlanRows()]),
            ]);
    }

    protected function planVsExtracallSection(): Section
    {
        return Section::make('Plan vs Extracall')
            ->description('Porsi plan = plan tervisit ÷ (plan tervisit + extracall).')
            ->icon('heroicon-o-scale')
            ->schema([
                View::make('filament.pages.laporan-plan-visit.plan-vs-extracall')
                    ->viewData(fn (): array => [
                        'rows' => $this->report()['rows'],
                        'locked' => $this->period()->isLocked(),
                    ]),
            ]);
    }

    /**
     * Sales that visited more unplanned dealers than planned ones, the largest
     * gap first. `hint` is the one-line reading, shown as the card's tooltip.
     *
     * @return array<int, array{id: int, name: string, plan_tervisit: int, extracall: int, total_plan: int, gap: int, hint: string}>
     */
    protected function offPlanRows(): array
    {
        return collect($this->report()['rows'])
            ->filter(fn (array $row): bool => $row['extracall'] > $row['plan_tervisit'])
            ->map(fn (array $row): array => [
                'id' => (int) $row['user']['id'],
                'name' => (string) $row['user']['nama_lengkap'],
                'plan_tervisit' => (int) $row['plan_tervisit'],
                'extracall' => (int) $row['extracall'],
                'total_plan' => (int) $row['total_plan'],
                'gap' => (int) $row['extracall'] - (int) $row['plan_tervisit'],
                'hint' => $row['total_plan'] === 0
                    ? $row['user']['nama_lengkap'].' extracall '.$row['extracall'].' tanpa plan → indikasi jalan di luar plan.'
                    : $row['user']['nama_lengkap'].' extracall '.$row['extracall'].' tapi plan cuma tervisit '.$row['plan_tervisit'].' → indikasi jalan di luar plan.',
            ])
            ->sortBy([['gap', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Report rows flattened for the Filament table, searched, filtered, sorted and paginated in memory.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function tableRecords(?string $search, ?string $sortColumn, ?string $sortDirection, array $filters, int $page, int|string $recordsPerPage): LengthAwarePaginator
    {
        $records = $this->tableRows();

        if (filled($search)) {
            $needle = mb_strtolower(trim($search));
            $records = $records->filter(fn (array $record): bool => str_contains(
                mb_strtolower($record['nama_lengkap'].' '.$record['username'].' '.$record['atasan'].' '.$record['cluster']),
                $needle,
            ));
        }

        if (filled($status = $filters['status']['value'] ?? null)) {
            $records = $records->filter(fn (array $record): bool => $record['status_key'] === $status);
        }

        if ($filters['off_plan']['isActive'] ?? false) {
            $records = $records->where('off_plan', true);
        }

        if (filled($sortColumn)) {
            // Rows without a value (no plan) stay last in both directions.
            $records = $records->sort(function (array $a, array $b) use ($sortColumn, $sortDirection): int {
                $left = $a[$sortColumn] ?? null;
                $right = $b[$sortColumn] ?? null;

                if ($left === null || $right === null) {
                    return ($left === null) <=> ($right === null);
                }

                $compare = is_string($left) ? strcasecmp($left, (string) $right) : $left <=> $right;

                return $sortDirection === 'desc' ? -$compare : $compare;
            });
        }

        $records = $records->values();
        $total = $records->count();
        $perPage = $recordsPerPage === 'all' ? max(1, $total) : (int) $recordsPerPage;

        return new LengthAwarePaginator($records->forPage($page, $perPage)->all(), $total, $perPage, $page);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function tableRows(): Collection
    {
        $locked = $this->period()->isLocked();

        return collect($this->report()['rows'])->map(function (array $row) use ($locked): array {
            $record = [
                ArrayRecord::getKeyName() => (string) $row['user']['id'],
                'nama_lengkap' => (string) $row['user']['nama_lengkap'],
                'username' => (string) $row['user']['username'],
                'atasan' => $row['atasan']['nama_lengkap'] ?? null,
                'cluster' => implode(', ', array_column($row['clusters'], 'name')) ?: null,
                'cluster_names' => array_column($row['clusters'], 'name'),
                'total_plan' => (int) $row['total_plan'],
                'plan_tervisit' => (int) $row['plan_tervisit'],
                'plan_tidak_tervisit' => (int) $row['plan_tidak_tervisit'],
                'extracall' => (int) $row['extracall'],
                'total_activities' => (int) $row['total_activities'],
                'unique_outlets' => (int) $row['unique_outlets'],
                'persen_plan_visit' => $row['persen_plan_visit'],
                'persen_extracall' => $row['persen_extracall'],
                'porsi_plan' => $row['porsi_plan'],
                'status_key' => $row['status']['key'] ?? 'none',
                'status_label' => $row['status']['label'] ?? null,
                // Provisional weeks stay gray; otherwise each row uses its own System Settings thresholds.
                'status_color' => $locked ? ($row['status']['color'] ?? 'gray') : 'gray',
                'porsi_color' => $locked ? ($row['porsi_color'] ?? 'gray') : 'gray',
                'off_plan' => $row['extracall'] > $row['plan_tervisit'],
                'per_minggu' => $row['per_minggu'] ?? [],
            ];

            foreach (array_keys(self::DAYS) as $day) {
                $record['per_hari'][$day] = (int) ($row['kunjungan_per_hari'][$day] ?? 0);
            }

            return $record;
        });
    }

    /** Highest distinct-dealer count of any sales on any day: the darkest cell of the per-day heatmap. */
    protected function maxVisitsPerDay(): int
    {
        return max(1, ...$this->tableRows()->map(fn (array $record): int => max($record['per_hari']))->all());
    }

    /**
     * @return array<string, string>
     */
    protected function statusOptions(): array
    {
        return collect($this->report()['rows'])
            ->mapWithKeys(fn (array $row): array => $row['status']
                ? [$row['status']['key'] => $row['status']['label']]
                : ['none' => 'Belum ada plan'])
            ->all();
    }

    protected function unvisitedLabel(): string
    {
        return $this->period()->isLocked() ? 'Tidak Tervisit' : 'Belum Tervisit';
    }

    /**
     * "JABAR2" or "JABAR2 +6 lainnya".
     *
     * @param  array<string>  $names
     */
    protected static function shortClusterList(array $names): ?string
    {
        if ($names === []) {
            return null;
        }

        return $names[0].(count($names) > 1 ? ' +'.(count($names) - 1).' lainnya' : '');
    }

    /** Zero denominator -> "–". The value is already rounded once by PlanVisitWeeklyReport::percent(). */
    public static function formatPercent(?int $value): string
    {
        return $value === null ? '–' : $value.'%';
    }

    protected function isCurrentWeek(): bool
    {
        $current = PlanVisitReportWeek::current();
        $period = $this->period();

        return $period->isSingleWeek() && $period->first()->year() === $current->year() && $period->first()->week() === $current->week();
    }

    /**
     * Start of the period $offset periods away (a 3-week report moves 3 weeks),
     * or null when that start is outside the year filter.
     */
    protected function shiftedWeek(int $offset): ?PlanVisitReportWeek
    {
        $date = $this->period()->first()->start()->addWeeks($offset * $this->period()->count());

        if (! array_key_exists($date->isoWeekYear, $this->yearOptions())) {
            return null;
        }

        return PlanVisitReportWeek::fromIso($date->isoWeekYear, $date->isoWeek);
    }

    /** Moves the report to start at $week, keeping its length unless it would leave that year. */
    protected function goToWeek(?PlanVisitReportWeek $week, bool $keepLength = true): void
    {
        if (! $week) {
            return;
        }

        $length = $keepLength ? $this->period()->count() : 1;

        $this->year = $week->year();
        $this->week = $week->week();
        $this->untilWeek = $length > 1
            ? min($week->week() + $length - 1, PlanVisitReportWeek::weeksInYear($week->year()))
            : null;
        $this->applyFilters();
    }

    /**
     * @return array<string, mixed>
     */
    protected function report(): array
    {
        /** @var User $viewer */
        $viewer = Auth::user();
        $period = $this->period();
        $onlyUserIds = $this->onlyUserIds();
        $key = implode('|', [
            $period->first()->year(), $period->first()->week(), $period->count(),
            $this->clusterId ?: 'all',
            $onlyUserIds === null ? 'all' : implode(',', $onlyUserIds),
        ]);

        if ($this->reportCache === null || $this->reportCacheKey !== $key) {
            $this->reportCache = app(PlanVisitWeeklyReport::class)->forTeamPeriod($viewer, $period, $this->clusterId ?: null, $onlyUserIds);
            $this->reportCacheKey = $key;
        }

        return $this->reportCache;
    }

    protected function period(): PlanVisitReportPeriod
    {
        $this->normalizeFilters();

        return PlanVisitReportPeriod::between(
            PlanVisitReportWeek::fromIso((int) $this->year, (int) $this->week),
            PlanVisitReportWeek::fromIso((int) $this->year, (int) ($this->untilWeek ?: $this->week)),
        );
    }

    /**
     * The users the ASM/RGM and Sales filters leave, or null when neither is set.
     * The report intersects this with the viewer's organizational scope, so a
     * filter can only narrow what the viewer may see.
     *
     * @return array<int>|null
     */
    protected function onlyUserIds(): ?array
    {
        $team = $this->leaderId ? $this->hierarchy()->descendantIds($this->leaderId) : null;

        if ($this->salesIds !== []) {
            $ids = array_map('intval', $this->salesIds);

            return $team === null ? $ids : array_values(array_intersect($ids, $team));
        }

        return $team;
    }

    /** Invalid or missing query values (e.g. ?week=99) fall back to something reportable. */
    protected function normalizeFilters(): void
    {
        $current = PlanVisitReportWeek::current();

        if (! $this->year || ! array_key_exists($this->year, $this->yearOptions())) {
            $this->year = $current->year();
            $this->week = $this->week ?: $current->week();
        }

        if (! $this->week || $this->week < 1) {
            $this->week = $this->year === $current->year() ? $current->week() : 1;
        }

        $lastWeek = PlanVisitReportWeek::weeksInYear($this->year);
        $this->week = min($this->week, $lastWeek);

        // "Sampai minggu": after "Dari minggu", in the same year, at most MAX_WEEKS in all.
        if ($this->untilWeek !== null) {
            $this->untilWeek = (int) $this->untilWeek;
            $this->untilWeek = $this->untilWeek <= $this->week
                ? null
                : min($this->untilWeek, $lastWeek, $this->week + PlanVisitReportPeriod::MAX_WEEKS - 1);
        }

        if ($this->clusterId && ! array_key_exists($this->clusterId, $this->clusterOptions())) {
            $this->clusterId = null;
        }

        if ($this->leaderId && ! $this->isLeaderOption((int) $this->leaderId)) {
            $this->leaderId = null;
        }

        if ($this->salesIds !== []) {
            $this->salesIds = array_values(array_map('intval', array_intersect(
                array_map('intval', $this->salesIds),
                array_keys($this->salesOptions()),
            )));
        }
    }

    /**
     * @return array<int, string> ISO week number => "Minggu 50 · 7 – 13 Des 2026"
     */
    protected function weekOptions(): array
    {
        $options = [];

        for ($week = 1; $week <= PlanVisitReportWeek::weeksInYear((int) $this->year); $week++) {
            $options[$week] = 'Minggu '.$week.' · '.PlanVisitReportWeek::fromIso((int) $this->year, $week)->rangeLabel();
        }

        return $options;
    }

    /**
     * The weeks after "Dari minggu" that still make a period of at most MAX_WEEKS.
     *
     * @return array<int, string>
     */
    protected function untilWeekOptions(): array
    {
        $from = (int) $this->week;
        $last = min(PlanVisitReportWeek::weeksInYear((int) $this->year), $from + PlanVisitReportPeriod::MAX_WEEKS - 1);

        return array_filter(
            $this->weekOptions(),
            fn (int $week): bool => $week > $from && $week <= $last,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Users with a team below them, inside the viewer's scope, grouped by role
     * (RGM and ASM first). In the data an ASM can report to an ASM and sales can
     * report straight to an RGM, so this is "has reports", not a role list.
     *
     * @return array<string, array<int, string>>
     */
    protected function leaderOptions(): array
    {
        if ($this->leaderOptionsCache !== null) {
            return $this->leaderOptionsCache;
        }

        /** @var User|null $viewer */
        $viewer = Auth::user();

        if (! $viewer) {
            return $this->leaderOptionsCache = [];
        }

        $query = User::query()
            ->whereIn('users.id', $this->hierarchy()->leaderIds())
            ->with('role:id,name');
        FilamentOrganizationalScope::applyUserScope($query, $viewer);

        $roleOrder = ['RGM' => 0, 'ASM' => 1];

        return $this->leaderOptionsCache = $query
            ->orderBy('nama_lengkap')
            ->get(['users.id', 'users.nama_lengkap', 'users.role_id'])
            ->groupBy(fn (User $user): string => (string) ($user->role?->name ?? 'Tanpa role'))
            ->sortBy(fn ($users, string $role): string => ($roleOrder[$role] ?? 9).$role)
            ->map(fn ($users): array => $users->mapWithKeys(fn (User $user): array => [(int) $user->id => (string) $user->nama_lengkap])->all())
            ->all();
    }

    protected function isLeaderOption(int $id): bool
    {
        foreach ($this->leaderOptions() as $users) {
            if (array_key_exists($id, $users)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sales the viewer may see that have ever had a plan or a visit, narrowed
     * to the chosen cluster and ASM/RGM team.
     *
     * @return array<int, string> user id => "NAMA (username)"
     */
    protected function salesOptions(): array
    {
        $cacheKey = ($this->clusterId ?: 'all').'|'.($this->leaderId ?: 'all');

        if (array_key_exists($cacheKey, $this->salesOptionsCache)) {
            return $this->salesOptionsCache[$cacheKey];
        }

        /** @var User|null $viewer */
        $viewer = Auth::user();

        if (! $viewer) {
            return $this->salesOptionsCache[$cacheKey] = [];
        }

        $query = User::withTrashed()
            ->where(fn (Builder $active): Builder => $active
                ->whereIn('users.id', DB::table('plan_visits')->select('user_id')->whereNull('deleted_at'))
                ->orWhereIn('users.id', DB::table('visits')->select('user_id')->whereNull('deleted_at')));
        FilamentOrganizationalScope::applyUserScope($query, $viewer);

        if ($this->clusterId) {
            $query->whereIn('users.id', DB::table('user_clusters')->select('user_id')->where('cluster_id', $this->clusterId));
        }

        if ($this->leaderId) {
            $query->whereIn('users.id', $this->hierarchy()->descendantIds((int) $this->leaderId) ?: [0]);
        }

        return $this->salesOptionsCache[$cacheKey] = $query
            ->orderBy('nama_lengkap')
            ->get(['users.id', 'users.nama_lengkap', 'users.username'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => $user->nama_lengkap.' ('.$user->username.')'])
            ->all();
    }

    protected function hierarchy(): SalesHierarchy
    {
        return $this->hierarchy ??= app(SalesHierarchy::class);
    }

    /**
     * @return array<int, string>
     */
    protected function yearOptions(): array
    {
        $currentYear = PlanVisitReportWeek::current()->year();
        $years = range($currentYear - 2, $currentYear + 1);

        return array_combine($years, array_map('strval', $years));
    }

    /**
     * Clusters inside the viewer's organizational scope.
     *
     * @return array<int, string>
     */
    protected function clusterOptions(): array
    {
        /** @var User|null $viewer */
        $viewer = Auth::user();

        if (! $viewer) {
            return [];
        }

        return $this->clusterOptionsCache ??= Cluster::query()
            ->where(function (Builder $query) use ($viewer): void {
                FilamentOrganizationalScope::applyDirectColumns($query, $viewer, 'clusters', [
                    'badanusaha' => 'badanusaha_id',
                    'divisi' => 'divisi_id',
                    'region' => 'region_id',
                    'cluster' => 'id',
                ]);
            })
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
