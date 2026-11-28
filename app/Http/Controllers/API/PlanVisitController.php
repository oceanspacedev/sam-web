<?php

namespace App\Http\Controllers\API;

use App\Exceptions\Api\BadRequestException;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Exceptions\PlanVisitRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\StoreBulkPlanVisitRequest;
use App\Http\Requests\API\StorePlanVisitRequest;
use App\Http\Resources\PlanVisit\PlanVisitCompactResource;
use App\Http\Resources\PlanVisit\PlanVisitResource;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\User;
use App\Services\RegisterAttributeService;
use App\Services\SystemSettingResolver;
use App\Support\PlanVisitWeeklyCutoff;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PlanVisitController extends Controller
{
    public function __construct(protected SystemSettingResolver $systemSettings) {}

    public function fetch(Request $request): JsonResponse
    {
        $request->validate([
            'compact' => ['sometimes', 'boolean'],
            'period' => ['sometimes', 'string', 'in:today,day,week,month'],
            'date' => ['sometimes', 'date'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'bulan' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'tahun' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'week' => ['sometimes', 'integer', 'min:1', 'max:53'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $compact = $request->boolean('compact', true);

        $baseRelations = $compact
            ? [
                'visitable' => function (MorphTo $morphTo): void {
                    $morphTo->constrain([
                        Outlet::class => function (Builder $query): void {
                            $query->select([
                                'id',
                                'kode_outlet',
                                'nama_outlet',
                                'distric',
                                'latlong',
                                'alamat_outlet',
                                'radius',
                                'badanusaha_id',
                                'divisi_id',
                                'region_id',
                                'cluster_id',
                            ]);
                        },
                        Register::class => function (Builder $query): void {
                            $query->select([
                                'id',
                                'kode_outlet',
                                'nama_outlet',
                                'distric',
                                'latlong',
                                'alamat_outlet',
                                'type',
                                'badanusaha_id',
                                'divisi_id',
                                'region_id',
                                'cluster_id',
                            ]);
                        },
                    ]);
                },
                'user:id,nama_lengkap',
                'creator:id,nama_lengkap',
            ]
            : [
                'creator:id,nama_lengkap',
                'visitable.badanusaha',
                'visitable.region',
                'visitable.divisi',
                'visitable.cluster',
                'user.badanUsahas',
                'user.regions',
                'user.divisis',
                'user.clusters',
                'user.role',
            ];

        $query = PlanVisit::with($baseRelations)
            ->where('user_id', Auth::id())
            ->unrealized();

        if ($compact) {
            $query->select([
                'id',
                'user_id',
                'created_by',
                'source',
                'visitable_type',
                'visitable_id',
                'schedule_scope',
                'period_start',
                'period_end',
                'schedule_week',
                'schedule_year',
                'tanggal_visit',
                'realized_at',
                'realized_visit_id',
                'created_at',
                'updated_at',
            ]);
        }

        $month = $request->integer('bulan') ?: $request->integer('month');
        $year = $request->integer('tahun') ?: $request->integer('year');

        // Priority 1: Legacy bulan/tahun filter and month/year aliases.
        if ($month && $year && ! $request->filled('week')) {
            $rangeStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $rangeEnd = $rangeStart->copy()->endOfMonth();

            return $this->respondWithPlanCollection(
                $query
                    ->where(function (Builder $builder) use ($rangeStart, $rangeEnd): void {
                        $builder
                            ->where(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                                $this->wherePlanPeriodRange(
                                    $sub->where('schedule_scope', 'daily'),
                                    $rangeStart,
                                    $rangeEnd
                                );
                            })
                            ->orWhere(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                                $sub->where('schedule_scope', 'weekly')
                                    ->where('period_start', '<=', $rangeEnd->toDateString())
                                    ->where('period_end', '>=', $rangeStart->toDateString());
                            });
                    })
                    ->orderBy('period_start'),
                $request,
                $compact,
                'berhasil'
            );
        }

        // Priority 2: Custom date range filter
        if ($request->filled(['date_from', 'date_to'])) {
            $dateFrom = Carbon::parse($request->date_from)->startOfDay();
            $dateTo = Carbon::parse($request->date_to)->endOfDay();

            return $this->respondWithPlanCollection(
                $query->where(function (Builder $builder) use ($dateFrom, $dateTo): void {
                    $builder
                        ->where(function (Builder $sub) use ($dateFrom, $dateTo): void {
                            $this->wherePlanPeriodRange(
                                $sub->where('schedule_scope', 'daily'),
                                $dateFrom,
                                $dateTo
                            );
                        })
                        ->orWhere(function (Builder $sub) use ($dateFrom, $dateTo): void {
                            $sub->where('schedule_scope', 'weekly')
                                ->where('period_start', '<=', $dateTo->toDateString())
                                ->where('period_end', '>=', $dateFrom->toDateString());
                        });
                })->orderBy('period_start'),
                $request,
                $compact,
                'berhasil'
            );
        }

        // Priority 3: Period-based filtering
        $period = $request->input('period', 'today');

        switch ($period) {
            case 'week':
                [$rangeStart, $rangeEnd] = $this->resolveWeeklyRange($request);

                $query->where(function (Builder $builder) use ($rangeStart, $rangeEnd): void {
                    $builder
                        ->where(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                            $this->wherePlanPeriodRange(
                                $sub->where('schedule_scope', 'daily'),
                                $rangeStart,
                                $rangeEnd
                            );
                        })
                        ->orWhere(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                            $sub->where('schedule_scope', 'weekly')
                                ->where('period_start', '<=', $rangeEnd->toDateString())
                                ->where('period_end', '>=', $rangeStart->toDateString());
                        });
                });
                break;

            case 'month':
                // Current month, or the month containing the provided anchor date.
                $monthAnchor = $request->filled('date') ? Carbon::parse($request->date) : now();
                $rangeStart = $monthAnchor->copy()->startOfMonth();
                $rangeEnd = $monthAnchor->copy()->endOfMonth();

                $query->where(function (Builder $builder) use ($rangeStart, $rangeEnd): void {
                    $builder
                        ->where(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                            $this->wherePlanPeriodRange(
                                $sub->where('schedule_scope', 'daily'),
                                $rangeStart,
                                $rangeEnd
                            );
                        })
                        ->orWhere(function (Builder $sub) use ($rangeStart, $rangeEnd): void {
                            $sub->where('schedule_scope', 'weekly')
                                ->where('period_start', '<=', $rangeEnd->toDateString())
                                ->where('period_end', '>=', $rangeStart->toDateString());
                        });
                });
                break;

            case 'day':
            case 'today':
            default:
                // Today's plan visits by default, or the provided historical day.
                $today = $request->filled('date')
                    ? Carbon::parse($request->date)->startOfDay()
                    : now()->startOfDay();

                $query->where(function (Builder $builder) use ($today): void {
                    $builder
                        ->where(function (Builder $sub) use ($today): void {
                            $this->wherePlanPeriodRange(
                                $sub->where('schedule_scope', 'daily'),
                                $today,
                                $today
                            );
                        })
                        ->orWhere(function (Builder $sub) use ($today): void {
                            $sub->where('schedule_scope', 'weekly')
                                ->where('period_start', '<=', $today->toDateString())
                                ->where('period_end', '>=', $today->toDateString());
                        });
                });
                break;
        }

        return $this->respondWithPlanCollection(
            $query->orderBy('period_start'),
            $request,
            $compact,
            'ok'
        );
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveWeeklyRange(Request $request): array
    {
        // The mobile app sends the year as `tahun` (like the month filter); `year` stays supported.
        $year = $request->integer('year') ?: $request->integer('tahun');

        if ($year && $request->filled('week')) {
            $start = Carbon::now()
                ->setISODate($year, $request->integer('week'))
                ->startOfDay();

            return [$start, $start->copy()->addDays(6)];
        }

        $anchor = $request->filled('date') ? Carbon::parse($request->date) : now();
        $start = $anchor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();

        return [$start, $start->copy()->addDays(6)];
    }

    private function wherePlanPeriodRange(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query
            ->where('period_start', '>=', $start->copy()->startOfDay()->toDateString())
            ->where('period_start', '<', $end->copy()->addDay()->startOfDay()->toDateString());
    }

    private function respondWithPlanCollection(
        Builder $query,
        Request $request,
        bool $compact,
        string $message
    ): JsonResponse {
        $resourceClass = $compact ? PlanVisitCompactResource::class : PlanVisitResource::class;
        $perPage = min((int) $request->input('per_page', 100), 100);

        $plan = $query->paginate($perPage);

        return $resourceClass::collection($plan)->additional([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => $message,
                'pagination' => [
                    'current_page' => $plan->currentPage(),
                    'per_page' => $plan->perPage(),
                    'total' => $plan->total(),
                    'last_page' => $plan->lastPage(),
                    'has_more_pages' => $plan->hasMorePages(),
                ],
            ],
            'errors' => null,
        ])->response();
    }

    public function store(StorePlanVisitRequest $request): JsonResponse
    {
        $user = Auth::user();

        Log::channel('planvisit')->info('Plan visit add initiated', [
            'user_id' => $user->id,
            'payload' => [
                'tanggal_visit' => $request->tanggal_visit,
                'schedule_scope' => $request->scheduleScope(),
                'outlet_id' => $request->outlet_id,
                'register_id' => $request->register_id,
            ],
        ]);

        if ($request->filled('outlet_id')) {
            $visitableType = Outlet::class;
            $targetId = (int) $request->outlet_id;
            $target = Outlet::visibleTo($user)->find($targetId);
        } else {
            $visitableType = Register::class;
            $targetId = (int) $request->register_id;
            $target = Register::visibleTo($user)->find($targetId);
        }

        $addPlan = $this->createPlanForTarget(
            $user,
            $visitableType,
            $targetId,
            $target,
            Carbon::parse($request->tanggal_visit)->startOfDay(),
            $request->scheduleScope()
        );

        return (new PlanVisitResource($addPlan->fresh()))->additional([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
            ],
            'errors' => null,
        ])->response();
    }

    /**
     * Create daily plan visits for many targets on one date.
     *
     * Best-effort: every target is validated with exactly the same rules as
     * store() and inserted independently, so one failing target never blocks
     * the others.
     */
    public function bulk(StoreBulkPlanVisitRequest $request): JsonResponse
    {
        $user = Auth::user();
        $tanggalVisit = (string) $request->input('tanggal_visit');
        $scheduleScope = $request->scheduleScope();

        // De-duplicate (type, id) pairs while keeping request order.
        $targets = collect($request->input('targets', []))
            ->map(fn (array $target): array => [
                'type' => (string) $target['type'],
                'id' => (int) $target['id'],
            ])
            ->unique(fn (array $target): string => $target['type'].':'.$target['id'])
            ->values();

        Log::channel('planvisit')->info('Plan visit bulk add initiated', [
            'user_id' => $user->id,
            'payload' => [
                'tanggal_visit' => $tanggalVisit,
                'schedule_scope' => $scheduleScope,
                'targets' => $targets->all(),
            ],
        ]);

        $outletIds = $targets->where('type', 'outlet')->pluck('id')->all();
        $registerIds = $targets->where('type', 'register')->pluck('id')->all();

        $outlets = $outletIds === []
            ? collect()
            : Outlet::visibleTo($user)->whereIn('id', $outletIds)->get()->keyBy('id');
        $registers = $registerIds === []
            ? collect()
            : Register::visibleTo($user)->whereIn('id', $registerIds)->get()->keyBy('id');

        $periodStart = Carbon::parse($tanggalVisit)->startOfDay();
        $cutoff = $scheduleScope === 'weekly' ? $this->weeklyCutoff($user, $periodStart) : null;
        $legacyApp = version_compare(trim($request->header(RegisterAttributeService::APP_VERSION_HEADER, '0.0.0')), '2.8.0', '<');
        $created = [];
        $failed = [];
        $cutoffBlocked = 0;

        foreach ($targets as $item) {
            $isOutlet = $item['type'] === 'outlet';
            $visitableType = $isOutlet ? Outlet::class : Register::class;
            $target = $isOutlet ? $outlets->get($item['id']) : $registers->get($item['id']);

            try {
                $plan = $this->createPlanForTarget(
                    $user,
                    $visitableType,
                    $item['id'],
                    $target,
                    $periodStart->copy(),
                    $scheduleScope,
                    bulkWeekOpen: $cutoff === null,
                );

                if ($plan) {
                    $created[] = $plan;
                } else {
                    $cutoffBlocked++;

                    if ($legacyApp) {
                        $failed[] = [
                            ...$item,
                            'nama' => $target->nama_outlet,
                            'message' => $cutoff['message'],
                            'reason' => $cutoff['reason'],
                        ];
                    }
                }
            } catch (BadRequestException|ResourceNotFoundException $exception) {
                Log::channel('planvisit')->warning('Plan visit bulk add failed for target', [
                    'user_id' => $user->id,
                    'visitable_type' => $visitableType,
                    'visitable_id' => $item['id'],
                    'message' => $exception->getMessage(),
                ]);

                $details = $exception->getData();
                $message = $exception->getMessage();
                if ($legacyApp && in_array($details['reason'] ?? null, ['plan_week_conflict', 'visited_this_week'], true)) {
                    $name = preg_replace('/\s+/', ' ', trim((string) $target?->nama_outlet));
                    if ($name !== '' && str_starts_with($message, $name.' ')) {
                        $message = substr($message, strlen($name) + 1);
                    }
                }

                $failed[] = array_merge([
                    ...$item,
                    'nama' => $target?->nama_outlet,
                    'message' => $message,
                ], is_array($details) ? $details : []);
            }
        }

        // Reload (like store()'s fresh()) and keep the request order.
        $createdIds = array_map(fn (PlanVisit $plan): int => (int) $plan->id, $created);
        $createdPlans = $createdIds === []
            ? collect()
            : PlanVisit::query()
                ->with('visitable')
                ->whereIn('id', $createdIds)
                ->get()
                ->sortBy(fn (PlanVisit $plan): int => (int) array_search((int) $plan->id, $createdIds, true))
                ->values();

        $requested = $targets->count();
        $createdCount = count($created);
        $failedCount = count($failed) + ($legacyApp ? 0 : $cutoffBlocked);

        Log::channel('planvisit')->info('Plan visit bulk add finished', [
            'user_id' => $user->id,
            'tanggal_visit' => $tanggalVisit,
            'schedule_scope' => $scheduleScope,
            'requested' => $requested,
            'created_count' => $createdCount,
            'failed_count' => $failedCount,
        ]);

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => "{$createdCount} dari {$requested} plan visit berhasil ditambahkan",
            ],
            'data' => [
                'tanggal_visit' => $periodStart->toDateString(),
                'schedule_scope' => $scheduleScope,
                'requested' => $requested,
                'created_count' => $createdCount,
                'failed_count' => $failedCount,
                'created' => PlanVisitCompactResource::collection($createdPlans)->resolve($request),
                'failed' => $failed,
                ...($cutoff ? ['weekly_cutoff' => [...$cutoff, 'blocked_count' => $cutoffBlocked]] : []),
            ],
            'errors' => null,
        ]);
    }

    /**
     * Shared per-target plan visit creation used by store() and bulk().
     *
     * @param  class-string<Outlet|Register>  $visitableType
     *
     * @throws ResourceNotFoundException|BadRequestException
     */
    private function createPlanForTarget(
        User $user,
        string $visitableType,
        int $targetId,
        Outlet|Register|null $target,
        Carbon $periodStart,
        string $scheduleScope = 'daily',
        ?bool $bulkWeekOpen = null,
    ): ?PlanVisit {
        if ($visitableType === Outlet::class) {
            if (! $target) {
                Log::channel('planvisit')->warning('Plan visit add failed: outlet not found', [
                    'user_id' => $user->id,
                    'outlet_id' => $targetId,
                ]);

                throw new ResourceNotFoundException('Outlet tidak ditemukan');
            }
        } else {
            if (! $target) {
                Log::channel('planvisit')->warning('Plan visit add failed: register not found', [
                    'user_id' => $user->id,
                    'register_id' => $targetId,
                ]);

                throw new ResourceNotFoundException('Register tidak ditemukan');
            }

            $registerStatus = strtoupper((string) $target->status);

            if ($registerStatus === 'APPROVED') {
                throw new BadRequestException('Register sudah menjadi outlet, gunakan target outlet');
            }

            if ($registerStatus === 'REJECTED') {
                throw new BadRequestException('Register sudah REJECTED dan tidak dapat dijadikan target plan visit');
            }

            if (! $this->systemSettings->allowsRegisterVisitForModel($target)) {
                throw new BadRequestException('Setting sistem tidak mengizinkan visit/plan visit ke LEAD/NOO untuk target ini');
            }
        }

        $schedulePayload = PlanVisit::schedulePayload($periodStart, $scheduleScope);

        // The sales plans for themself: the app is the only API client that creates plans.
        $attributes = array_merge($schedulePayload, [
            'user_id' => (string) $user->id,
            'visitable_type' => $visitableType,
            'visitable_id' => $target->id,
            'created_by' => $user->id,
            'source' => PlanVisit::SOURCE_APP,
        ]);

        try {
            $addPlan = DB::transaction(function () use ($user, $attributes, $scheduleScope, $periodStart, $target, $bulkWeekOpen): ?PlanVisit {
                // Check-in locks the same row before reading or writing visits.
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($scheduleScope === 'weekly') {
                    $cutoff = $bulkWeekOpen === null ? $this->weeklyCutoff($user, $periodStart) : null;
                    if ($cutoff || $bulkWeekOpen === false) {
                        (new PlanVisit($attributes))->assertPlacementAllowed();

                        if ($cutoff) {
                            throw new BadRequestException($cutoff['message'], [
                                'reason' => $cutoff['reason'],
                                'period_start' => $cutoff['period_start'],
                                'earliest_period_start' => $cutoff['earliest_period_start'],
                            ]);
                        }

                        return null;
                    }
                } else {
                    $this->assertDailyDateIsAllowed($target, $periodStart);
                }

                return PlanVisit::createOrRestoreForPeriod($attributes);
            });
        } catch (PlanVisitRuleException $exception) {
            Log::channel('planvisit')->warning('Plan visit add refused by a weekly rule', [
                'user_id' => $user->id,
                'visitable_type' => $visitableType,
                'visitable_id' => $target->id,
                'period_start' => $schedulePayload['period_start'],
                'reason' => $exception->reason(),
            ]);

            throw new BadRequestException($exception->getMessage(), $exception->toApiData());
        } catch (ValidationException $exception) {
            Log::channel('planvisit')->warning('Plan visit add failed: duplicate', [
                'user_id' => $user->id,
                'visitable_type' => $visitableType,
                'visitable_id' => $target->id,
                'period_start' => $schedulePayload['period_start'],
            ]);

            throw new BadRequestException(
                $scheduleScope === 'weekly'
                    ? 'Plan visit mingguan untuk target ini di minggu tersebut sudah ada'
                    : 'Plan visit untuk target ini sudah ada'
            );
        }

        if (! $addPlan) {
            return null;
        }

        Log::channel('planvisit')->info('Plan visit add success', [
            'plan_visit_id' => $addPlan->id,
            'user_id' => $user->id,
            'visitable_type' => $visitableType,
            'visitable_id' => $target->id,
            'schedule_scope' => $addPlan->schedule_scope,
            'period_start' => $addPlan->period_start,
            'period_end' => $addPlan->period_end,
        ]);

        return $addPlan;
    }

    /**
     * Daily plans follow the target's H+N setting.
     *
     * @throws BadRequestException
     */
    private function assertDailyDateIsAllowed(Outlet|Register $target, Carbon $periodStart): void
    {
        $minPlanDays = $this->systemSettings->planVisitMinDaysForIds(
            $target->badanusaha_id ? (int) $target->badanusaha_id : null,
            $target->divisi_id ? (int) $target->divisi_id : null,
            $target->region_id ? (int) $target->region_id : null,
            $target->cluster_id ? (int) $target->cluster_id : null,
            3
        );
        $minAllowedDate = now()->startOfDay()->addDays($minPlanDays);

        if ($periodStart->lt($minAllowedDate)) {
            throw new BadRequestException(
                $minPlanDays > 0
                    ? "Plan visit harus dibuat minimal H+{$minPlanDays} dari hari ini"
                    : 'Plan visit tidak boleh di tanggal lampau'
            );
        }
    }

    /**
     * Weekly plans follow the same cut-off as the admin weekly import: the
     * sales' own System Settings "Batas buat plan mingguan" (default Rabu 17:00).
     *
     * @return array{reason: string, message: string, period_start: string, earliest_period_start: string}|null
     */
    private function weeklyCutoff(User $sales, Carbon $periodStart): ?array
    {
        $now = now();
        $settings = $this->systemSettings->planVisitSettingsForUser($sales);

        if (PlanVisitWeeklyCutoff::allowsWeek($periodStart, $now, $settings)) {
            return null;
        }

        $earliest = PlanVisitWeeklyCutoff::earliestWeekStart($now, $settings);
        $requested = $periodStart->copy()->startOfWeek(Carbon::MONDAY);

        return [
            'reason' => 'weekly_cutoff',
            'message' => 'Plan mingguan mulai '.$requested->locale('id')->translatedFormat('d M Y')
                .' sudah melewati batas '.PlanVisitWeeklyCutoff::label($settings)
                .'. Pilih minggu mulai '.$earliest->locale('id')->translatedFormat('d M Y').' atau gunakan plan harian.',
            'period_start' => $requested->toDateString(),
            'earliest_period_start' => $earliest->toDateString(),
        ];
    }

    public function destroy(int $id): JsonResponse
    {
        $user = Auth::user();

        Log::channel('planvisit')->info('Penghapusan plan visit dimulai', [
            'user_id' => $user->id,
            'plan_visit_id' => $id,
        ]);

        $planVisit = PlanVisit::query()
            ->whereKey($id)
            ->where('user_id', $user->id)
            ->first();

        if (! $planVisit) {
            Log::channel('planvisit')->warning('Penghapusan plan visit gagal: plan tidak ditemukan', [
                'user_id' => $user->id,
                'plan_visit_id' => $id,
            ]);

            throw new ResourceNotFoundException('Plan visit tidak ditemukan');
        }

        if (! $planVisit->canBeDeletedFromApp()) {
            $reason = $this->deleteRefusalReason($planVisit);

            Log::channel('planvisit')->warning('Penghapusan plan visit ditolak', [
                'user_id' => $user->id,
                'plan_visit_id' => $planVisit->id,
                'schedule_scope' => $planVisit->schedule_scope,
                'source' => $planVisit->source,
                'created_by' => $planVisit->created_by,
                'reason' => $reason,
            ]);

            throw new BadRequestException($reason);
        }

        $deleted = $planVisit->delete();

        if (! $deleted) {
            Log::channel('planvisit')->warning('Penghapusan plan visit gagal: tidak ada data yang dihapus', [
                'user_id' => $user->id,
                'plan_visit_id' => $id,
            ]);

            throw new BadRequestException('Gagal menghapus plan visit');
        }

        Log::channel('planvisit')->info('Penghapusan plan visit berhasil', [
            'user_id' => $user->id,
            'plan_visit_id' => $planVisit->id,
            'schedule_scope' => $planVisit->schedule_scope,
            'source' => $planVisit->source,
            'deleted_count' => 1,
        ]);

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
            ],
            'data' => 1,
            'errors' => null,
        ]);
    }

    private function deleteRefusalReason(PlanVisit $planVisit): string
    {
        if ($planVisit->realized_at) {
            return 'Plan visit sudah terealisasi dan tidak dapat dihapus';
        }

        if ($planVisit->isAssignedByManagement()) {
            $creator = $planVisit->creator?->nama_lengkap;

            return $creator
                ? "Plan visit ini ditetapkan oleh {$creator} dan hanya bisa diubah dari web"
                : 'Plan visit ini ditetapkan manajemen dan hanya bisa diubah dari web';
        }

        if ($planVisit->source === null && $planVisit->isWeekly()) {
            return 'Plan visit mingguan tidak dapat dihapus';
        }

        return 'Plan visit yang sudah berjalan tidak dapat dihapus, hanya plan untuk besok dan seterusnya';
    }
}
