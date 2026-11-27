<?php

namespace App\Filament\Pages;

use App\Exports\PlanVisit\PlanVisitWeeklyReportExport;
use App\Models\Cluster;
use App\Models\PlanVisit;
use App\Models\User;
use App\Support\FilamentOrganizationalScope;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Laporan > Live Visit: weekly plan vs actual per sales, unique per dealer.
 * The numbers come from PlanVisitWeeklyReport, the same aggregation the mobile
 * API (GET /api/planvisit/report[/team]) uses.
 */
class LaporanPlanVisit extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected string $view = 'filament.pages.laporan-plan-visit';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan';

    protected static ?string $navigationLabel = 'Live Visit';

    protected static ?string $title = 'Laporan Live Visit';

    protected static ?string $slug = 'laporan/plan-visit';

    protected static ?int $navigationSort = 1;

    #[Url(as: 'week', history: true)]
    public ?int $week = null;

    #[Url(as: 'year', history: true)]
    public ?int $year = null;

    #[Url(as: 'cluster', history: true)]
    public ?int $clusterId = null;

    /** Report of the current filters, computed once per request. */
    private ?array $reportCache = null;

    private ?string $reportCacheKey = null;

    /** @var array<int, string>|null */
    private ?array $clusterOptionsCache = null;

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

    /** The FILTER button: the selects are already bound, this only validates them. */
    public function applyFilters(): void
    {
        $this->normalizeFilters();
    }

    /** A week that the newly chosen year does not have falls back to its last week. */
    public function updatedYear(): void
    {
        $this->normalizeFilters();
    }

    public function getSubheading(): ?string
    {
        $report = $this->report();

        return 'Minggu '.$report['week']['week'].' · '.$this->selectedWeek()->rangeLabel().' · '.$report['summary']['sales_count'].' sales · '
            .($report['week']['locked'] ? 'Final' : 'Sementara');
    }

    public function exportExcel(): BinaryFileResponse
    {
        abort_unless(static::canAccess() && $this->canExport(), 403);

        $report = $this->report();

        return Excel::download(
            new PlanVisitWeeklyReportExport($report),
            PlanVisitWeeklyReportExport::fileName($report['week']['year'], $report['week']['week'], $report['week']['locked']),
        );
    }

    public function canExport(): bool
    {
        return Gate::allows('export', PlanVisit::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'report' => $this->report(),
            'weekOptions' => $this->weekOptions(),
            'yearOptions' => $this->yearOptions(),
            'clusterOptions' => $this->clusterOptions(),
            'canExport' => $this->canExport(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function report(): array
    {
        /** @var User $viewer */
        $viewer = Auth::user();
        $week = $this->selectedWeek();
        $key = $week->year().'-'.$week->week().'-'.($this->clusterId ?: 'all');

        if ($this->reportCache === null || $this->reportCacheKey !== $key) {
            $this->reportCache = app(PlanVisitWeeklyReport::class)->forTeam($viewer, $week, $this->clusterId ?: null);
            $this->reportCacheKey = $key;
        }

        return $this->reportCache;
    }

    protected function selectedWeek(): PlanVisitReportWeek
    {
        $this->normalizeFilters();

        return PlanVisitReportWeek::fromIso((int) $this->year, (int) $this->week);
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

        $this->week = min($this->week, PlanVisitReportWeek::weeksInYear($this->year));

        if ($this->clusterId && ! array_key_exists($this->clusterId, $this->clusterOptions())) {
            $this->clusterId = null;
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
