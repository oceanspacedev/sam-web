<?php

namespace App\Services\OutletRequests;

use App\Enums\ApprovalStepStatus;
use App\Enums\OutletRequestStatus as Status;
use App\Enums\OutletRequestType as Type;
use App\Exceptions\Api\ForbiddenException;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Models\ApprovalRequestStep;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletObservation;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\User;
use App\Support\SalesHierarchy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OutletRequestEngine
{
    public const ACTIONS = ['APPROVE', 'REJECT', 'REVISE', 'CANCEL', 'REDIRECT', 'DUPLICATE'];

    /** Stored with the decision when a route ends at the level of its own requester. */
    public const OWN_DECISION = 'Diputuskan sendiri, karena jalur persetujuannya berhenti di tingkat pengaju';

    private const NOO_FIELDS = OutletRequestProposal::NOO_FIELDS;

    private const NOO_MEDIA = ['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'poto_ktp', 'video'];

    public function __construct(
        private ApprovalRouteResolver $routes,
        private OutletRequestAuthority $authority,
        private OutletRequestProposal $proposal,
        private OutletRequestApplier $applier,
        private PlanFollowUp $plans,
        private OutletRequestNotifier $notifier,
        private SalesHierarchy $hierarchy,
        private ManualVisits $manualVisits,
        private OutletMaintenance $maintenance,
    ) {}

    /**
     * New request about an existing customer. Retrying with the same
     * client_request_id returns the request created the first time.
     *
     * @param  array{type: string, outlet_id: int, outlet_detail_id?: int|null, reason?: string|null, client_request_id: string, payload?: array, observation_id?: int|null, source_request_id?: int|null, draft?: bool}  $input
     * @param  array<string, string>  $media  staged media paths by column
     * @param  list<string>  $evidence  staged evidence paths
     */
    public function submit(User $actor, array $input, array $media = [], array $evidence = []): OutletRequest
    {
        if ($existing = $this->retried($actor, $input['client_request_id'])) {
            return $existing;
        }

        $type = Type::from($input['type']);

        if ($type === Type::Noo) {
            throw OutletRequestRuleException::because('noo_from_register', 'NOO diajukan dari Register (LEAD atau NOO baru).');
        }

        $outlet = Outlet::query()->with('details')->visibleTo($actor)->find($input['outlet_id'] ?? 0)
            ?? throw new ResourceNotFoundException('Outlet tidak ditemukan');
        $detail = $type->targetsDetail() ? $this->detailOf($outlet, $input['outlet_detail_id'] ?? null) : null;
        $source = $this->sourceRequest($actor, $type, $outlet, $detail, $input['source_request_id'] ?? null);
        $draft = (bool) ($input['draft'] ?? false);
        $payload = $input['payload'] ?? [];

        if ($source) {
            $payload = [...Arr::except($source->payload ?? [], Type::FILE_FIELDS), ...$payload];
            $media = [...Arr::only($source->payload ?? [], Type::FILE_FIELDS), ...$media];
            $evidence = $evidence ?: ($source->evidence ?? []);
        }

        $proposal = $this->proposal->normalize($type, $outlet, $detail, $payload, $media, $draft);
        $observation = $this->observationFor($type, $outlet, $detail, $input['observation_id'] ?? null, $source);

        try {
            return DB::transaction(function () use ($actor, $input, $type, $outlet, $detail, $proposal, $evidence, $draft, $source, $observation): OutletRequest {
                if (! $draft) {
                    $this->lockForWriting($outlet->id, $type, $actor->id);
                    [$outlet, $detail] = $this->lockedTarget($outlet->id, $detail?->id);
                }

                $this->assertSubmittable($actor, $type, $outlet, $detail, $proposal, $draft);
                $this->claimLinks($source, $observation);

                if (! $draft && $type->isHelpReport()) {
                    $this->assertReportable($actor, $type, $outlet, $detail, $proposal, $input['reason'] ?? null, $evidence);
                }

                if (! $draft) {
                    $proposal = $this->withoutRepeats($type, $outlet, $detail, $proposal);
                }

                $request = new OutletRequest([
                    'type' => $type,
                    'status' => $draft ? Status::Draft : Status::Pending,
                    'requested_by_id' => $actor->id,
                    'client_request_id' => $input['client_request_id'],
                    'outlet_id' => $outlet->id,
                    'outlet_detail_id' => $detail?->id,
                    'register_id' => $source?->register_id,
                    'parent_request_id' => $source?->id,
                    'observation_id' => $observation?->id,
                    'reason' => $input['reason'] ?? null,
                    'payload' => $proposal,
                    'evidence' => $evidence,
                    ...$this->targetState($type, $outlet, $detail, $proposal),
                    ...$this->listingScope($type, $outlet, $detail, $proposal),
                ]);
                $request->save();

                $observation?->forceFill(['follow_up_request_id' => $request->id])->save();
                $this->record($request, $draft ? 'DRAFT_SAVED' : 'SUBMITTED', null, $request->status, $actor, $request->reason, $source ? ['source_request_id' => $source->id] : null);

                if (! $draft && $this->launch($request, $outlet, $detail, $actor)) {
                    $this->startRoute($request, $this->routes->stepsFor($type, $outlet->badanusaha_id, $outlet->divisi_id, $actor->id), $actor);
                }

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->retried($actor, $input['client_request_id']) ?? throw OutletRequestRuleException::because('conflict', 'Pengajuan sedang diproses, coba lagi.', status: 409);
        } catch (OutletRequestRuleException $refusal) {
            return $this->retried($actor, $input['client_request_id']) ?? throw $refusal;
        }
    }

    public function openNoo(Register $register, bool $legacy = false): OutletRequest
    {
        if ($open = OutletRequest::query()->open()->where('register_id', $register->id)->first()) {
            return $open;
        }

        try {
            return DB::transaction(function () use ($register, $legacy): OutletRequest {
                $confirmed = $legacy && $register->status === 'CONFIRMED';
                $request = OutletRequest::query()->create([
                    'type' => Type::Noo,
                    'status' => Status::Pending,
                    // A few old registers lost their creator; their superior is always known.
                    'requested_by_id' => $register->created_by_id ?? $register->tm_id,
                    'client_request_id' => (string) Str::uuid(),
                    'register_id' => $register->id,
                    'route' => $legacy ? OutletRequest::ROUTE_LEGACY : OutletRequest::ROUTE_WORKFLOW,
                    'open_key' => 'register:'.$register->id,
                    'payload' => [
                        ...$register->only(self::NOO_FIELDS),
                        'region_id' => $register->region_id,
                        'cluster_id' => $register->cluster_id,
                        'kode_outlet' => $confirmed ? $register->kode_outlet : null,
                        'limit' => $confirmed ? $register->limit : null,
                    ],
                    'badanusaha_id' => $register->badanusaha_id,
                    'divisi_id' => $register->divisi_id,
                    'region_id' => $register->region_id,
                    'cluster_id' => $register->cluster_id,
                ]);

                $this->record($request, 'SUBMITTED', null, Status::Pending, $register->createdBy, null, $legacy ? ['route' => OutletRequest::ROUTE_LEGACY] : null);
                $this->startRoute($request, $legacy
                    ? $this->routes->nooSteps()
                    : $this->routes->stepsFor(Type::Noo, $register->badanusaha_id, $register->divisi_id, (int) $request->requested_by_id));

                if ($confirmed) {
                    $first = $request->allSteps()->where('position', 1)->first();
                    $first->forceFill([
                        'status' => ApprovalStepStatus::Approved,
                        'actor_id' => $register->confirmed_by_id,
                        'actor_name' => $register->confirmedBy?->nama_lengkap,
                        'decided_at' => $register->confirmed_at,
                    ])->save();
                    $request->allSteps()->where('position', 2)->first()?->forceFill(['status' => ApprovalStepStatus::Pending])->save();
                    $this->record($request, 'LEGACY_CONFIRMED', Status::Pending, Status::Pending, $register->confirmedBy, null, ['kode_outlet' => $register->kode_outlet, 'limit' => $register->limit]);
                }

                return $request->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            return OutletRequest::query()->open()->where('register_id', $register->id)->firstOrFail();
        }
    }

    public function nooRequestFor(Register $register): ?OutletRequest
    {
        if ($open = OutletRequest::query()->open()->where('register_id', $register->id)->first()) {
            return $open;
        }

        $pendingNoo = $register->type === 'NOO' && in_array($register->status, ['PENDING', 'CONFIRMED'], true);

        if (! $pendingNoo || $register->matched_outlet_id || $register->outletRequests()->exists()) {
            return null;
        }

        return $this->openNoo($register, legacy: true);
    }

    /**
     * One decision on a request. Rights, step, target state and data versions
     * are checked again here, inside the transaction that writes the result.
     *
     * @param  array{action: string, reason?: string|null, step_id?: int|null, kode_outlet?: string|null, limit?: int|null, outlet_id?: int|null, outlet_detail_id?: int|null, type?: string|null, payload?: array|null}  $decision
     */
    public function decide(OutletRequest $request, User $actor, array $decision): OutletRequest
    {
        $action = strtoupper((string) $decision['action']);
        $reason = trim((string) ($decision['reason'] ?? '')) ?: null;

        if (in_array($action, ['REJECT', 'REVISE', 'REDIRECT', 'DUPLICATE'], true) && $reason === null) {
            throw OutletRequestRuleException::because('reason_required', 'Alasan wajib diisi.');
        }

        $stale = null;
        $result = DB::transaction(function () use ($request, $actor, $action, $reason, $decision, &$stale): OutletRequest {
            $request = $this->locked($request, $decision['outlet_id'] ?? null);

            if ($replay = $this->replayed($request, $actor, $action, $decision['step_id'] ?? null)) {
                return $replay;
            }

            if ($action === 'CANCEL') {
                return $this->cancel($request, $actor, $reason);
            }

            $step = $this->stepToDecide($request, $actor, $decision['step_id'] ?? null, $action);

            return match ($action) {
                'APPROVE' => $this->approve($request, $step, $actor, $reason, $stale),
                'REJECT' => $this->close($request, $step, $actor, $reason, Status::Rejected, ApprovalStepStatus::Rejected, 'REJECTED'),
                'REVISE' => $this->revise($request, $step, $actor, $reason),
                'REDIRECT' => $this->redirect($request, $step, $actor, $reason, $decision),
                'DUPLICATE' => $this->duplicate($request, $step, $actor, $reason, $decision),
                default => throw OutletRequestRuleException::because('invalid_action', 'Aksi tidak dikenal.'),
            };
        });

        if ($stale !== null) {
            throw $stale;
        }

        return $result;
    }

    public function setCommercialTerms(OutletRequest $request, User $actor, string $kodeOutlet, int $limit, bool $approveIfNotFinal = false): OutletRequest
    {
        return DB::transaction(function () use ($request, $actor, $kodeOutlet, $limit, $approveIfNotFinal): OutletRequest {
            $request = $this->locked($request);
            $step = $this->stepToDecide($request, $actor, null);

            $this->storeCommercialTerms($request, $step, $actor, $kodeOutlet, $limit);

            if ($approveIfNotFinal && ! $request->isFinalStep($step)) {
                $this->advance($request, $step, $actor, null);
            }

            return $request->refresh();
        });
    }

    public function resubmit(OutletRequest $request, User $actor, array $input, array $media = [], array $evidence = []): OutletRequest
    {
        if ((int) $request->requested_by_id !== (int) $actor->id) {
            throw new ForbiddenException('Hanya pengaju yang dapat mengirim ulang pengajuan ini.');
        }

        if (! in_array($request->status, [Status::Draft, Status::Revision], true)) {
            throw OutletRequestRuleException::because('invalid_transition', 'Pengajuan hanya dapat dikirim ulang saat Draf atau Perlu Perbaikan.');
        }

        $from = $request->status;
        $draft = (bool) ($input['draft'] ?? false) && $from === Status::Draft;
        $current = $request->payload ?? [];
        $registerMedia = [];

        if ($request->type === Type::Noo) {
            $proposal = [...$current, ...$this->proposal->nooCorrection($input['payload'] ?? [])];
            $registerMedia = Arr::only($media, self::NOO_MEDIA);
        } else {
            $outlet = Outlet::query()->with('details')->withTrashed()->findOrFail($request->outlet_id);
            $detail = $request->outlet_detail_id ? OutletDetail::query()->find($request->outlet_detail_id) : null;
            $proposal = $this->proposal->normalize(
                $request->type,
                $outlet,
                $detail,
                [...Arr::except($current, Type::FILE_FIELDS), ...($input['payload'] ?? [])],
                [...Arr::only($current, Type::FILE_FIELDS), ...$media],
                $draft,
            );
        }

        return DB::transaction(function () use ($request, $actor, $input, $proposal, $evidence, $draft, $from, $current, $registerMedia): OutletRequest {
            $request = $this->locked($request);

            if ($request->status !== $from) {
                throw OutletRequestRuleException::because('invalid_transition', 'Status pengajuan sudah berubah. Muat ulang pengajuan.', ['status' => $request->status->value], 409);
            }

            $changed = $proposal != $current || $registerMedia !== [];
            $outlet = $detail = null;

            if ($request->type === Type::Noo) {
                $this->correctRegister($request, $proposal, $registerMedia);
            } else {
                [$outlet, $detail] = $this->lockedTarget($request->outlet_id, $request->outlet_detail_id);
                $this->assertSubmittable($actor, $request->type, $outlet, $detail, $proposal, $draft);

                if (! $draft && $request->type->isHelpReport()) {
                    $this->assertReportable($actor, $request->type, $outlet, $detail, $proposal, $input['reason'] ?? $request->reason, $evidence ?: ($request->evidence ?? []), $request);
                }

                $proposal = $draft ? $proposal : $this->withoutRepeats($request->type, $outlet, $detail, $proposal, $request);
            }

            $request->fill([
                'payload' => $proposal,
                'reason' => $input['reason'] ?? $request->reason,
                'evidence' => $evidence !== [] ? $evidence : $request->evidence,
            ]);

            if ($draft) {
                $request->save();
                $this->record($request, 'DRAFT_SAVED', $from, $from, $actor, $request->reason);

                return $request->refresh();
            }

            // A visit stays at the place it was first reported for.
            if (! in_array($request->type, [Type::Noo, Type::ManualVisit], true)) {
                $request->fill($this->targetState($request->type, $outlet, $detail, $proposal));
            }

            $request->status = Status::Pending;
            $request->save();
            $this->record($request, $from === Status::Draft ? 'SUBMITTED' : 'RESUBMITTED', $from, Status::Pending, $actor, $request->reason, [
                'previous_payload' => $current,
                'substance_changed' => $changed,
                'client_request_id' => $input['client_request_id'] ?? null,
            ]);

            if ($outlet && ! $this->launch($request, $outlet, $detail, $actor)) {
                return $request->refresh();
            }

            if ($from === Status::Draft) {
                $this->startRoute($request, $this->routes->stepsFor($request->type, $outlet->badanusaha_id, $outlet->divisi_id, $actor->id), $actor);
            } else {
                $this->restartRoute($request, keepApprovals: ! $changed);
            }

            return $request->refresh();
        });
    }

    /**
     * Nobody can correct what was returned to a requester who has left, so it
     * goes back to whoever returned it, to be approved or rejected.
     *
     * @return int how many went back
     */
    public function takeBackFromLeavers(): int
    {
        return OutletRequest::query()
            ->where('status', Status::Revision)
            ->whereHas('requestedBy', fn (Builder $requester) => $requester->onlyTrashed())
            ->get()
            ->sum(fn (OutletRequest $request): int => rescue(fn (): int => $this->takeBack($request), 0));
    }

    private function takeBack(OutletRequest $request): int
    {
        return DB::transaction(function () use ($request): int {
            $request = $this->locked($request);

            if ($request->status !== Status::Revision || ! $request->requesterLeft()) {
                return 0;
            }

            $request->forceFill(['status' => Status::Pending])->save();
            $this->restartRoute($request, keepApprovals: true);
            $this->record($request, 'REQUESTER_LEFT', Status::Revision, Status::Pending, null, 'Pengaju sudah keluar');

            return 1;
        });
    }

    private function approve(OutletRequest $request, ApprovalRequestStep $step, User $actor, ?string $reason, ?OutletRequestRuleException &$stale): OutletRequest
    {
        if ($this->authority->isCommercialStep($request, $step) && blank($request->payload['kode_outlet'] ?? null)) {
            throw OutletRequestRuleException::because('code_required', 'Setujui NOO ini di SAM Web. Kode outletnya diisi di sana.');
        }

        if (! $request->isFinalStep($step)) {
            return $this->advance($request, $step, $actor, $reason);
        }

        if ($request->type !== Type::Noo && ($stale = $this->refreshIfStale($request, $actor)) !== null) {
            return $request->refresh();
        }

        if ($request->type === Type::Noo) {
            OutletWriter::assertCodeAvailable((int) $request->divisi_id, $request->payload['kode_outlet'] ?? null);
        }

        $result = $this->applier->apply($request, $actor);
        $this->markStep($step, ApprovalStepStatus::Approved, $actor, $reason);
        $request->forceFill([
            'status' => Status::Approved,
            'result' => $result,
            'open_key' => null,
            'closed_at' => now(),
            'outlet_id' => $request->outlet_id ?? $result['outlet_id'] ?? null,
            'outlet_detail_id' => $request->outlet_detail_id ?? $result['outlet_detail_id'] ?? null,
        ])->save();
        $this->record($request, 'APPROVED', Status::Pending, Status::Approved, $actor, $reason, $result);

        return $request->refresh();
    }

    private function advance(OutletRequest $request, ApprovalRequestStep $step, User $actor, ?string $reason): OutletRequest
    {
        $this->markStep($step, ApprovalStepStatus::Approved, $actor, $reason);
        $next = $request->allSteps()->where('revision', $request->revision)->where('position', '>', $step->position)->orderBy('position')->first();
        $next?->forceFill(['status' => ApprovalStepStatus::Pending])->save();
        $this->record($request, 'STEP_APPROVED', Status::Pending, Status::Pending, $actor, $reason, ['step' => $step->role_name, 'next_step' => $next?->role_name]);

        return $request->refresh();
    }

    private function revise(OutletRequest $request, ApprovalRequestStep $step, User $actor, string $reason): OutletRequest
    {
        if ($request->requesterLeft()) {
            throw OutletRequestRuleException::because('requester_left', 'Pengaju sudah keluar, tidak ada yang bisa memperbaiki. Setujui atau tolak pengajuan ini.');
        }

        $this->markStep($step, ApprovalStepStatus::Revision, $actor, $reason);
        $request->forceFill(['status' => Status::Revision])->save();
        $this->record($request, 'REVISION_REQUESTED', Status::Pending, Status::Revision, $actor, $reason, ['step' => $step->role_name]);

        return $request->refresh();
    }

    private function close(OutletRequest $request, ?ApprovalRequestStep $step, User $actor, ?string $reason, Status $to, ApprovalStepStatus $stepStatus, string $event, array $data = []): OutletRequest
    {
        $from = $request->status;

        if ($step) {
            $this->markStep($step, $stepStatus, $actor, $reason);
        }

        $this->cancelOpenSteps($request);
        $request->forceFill(['status' => $to, 'open_key' => null, 'closed_at' => now()])->save();
        $this->record($request, $event, $from, $to, $actor, $reason, $data ?: null);

        if ($request->type === Type::AddDetail) {
            [$outlet] = $this->lockedTarget($request->outlet_id);
            $this->applier->withdrawPoint($request, $outlet, $actor, 'Pengajuan gerai '.mb_strtolower($to->label()).($reason ? ': '.$reason : '.'));
        }

        if ($request->type === Type::Noo && $to === Status::Rejected) {
            Register::withoutEvents(fn () => $request->register->forceFill([
                'status' => 'REJECTED',
                'keterangan' => $reason,
                'rejected_by_id' => $actor->id,
                'rejected_at' => now(),
            ])->save());
        }

        return $request->refresh();
    }

    private function cancel(OutletRequest $request, User $actor, ?string $reason): OutletRequest
    {
        if ((int) $request->requested_by_id !== (int) $actor->id) {
            throw new ForbiddenException('Hanya pengaju yang dapat membatalkan pengajuan ini.');
        }

        if (! $request->status->isOpen()) {
            throw OutletRequestRuleException::because('invalid_transition', 'Pengajuan sudah selesai dan tidak dapat dibatalkan.');
        }

        $request = $this->close($request, null, $actor, $reason, Status::Cancelled, ApprovalStepStatus::Cancelled, 'CANCELLED');

        if ($request->type === Type::Noo && $request->register && $request->register->status !== 'APPROVED') {
            Register::withoutEvents(fn () => $request->register->forceFill(['type' => 'LEAD', 'status' => 'PENDING'])->save());
        }

        return $request;
    }

    private function redirect(OutletRequest $request, ApprovalRequestStep $step, User $actor, string $reason, array $decision): OutletRequest
    {
        $this->assertNoo($request);
        $type = Type::tryFrom((string) ($decision['type'] ?? ''));

        if (! in_array($type, Type::redirectTargets(), true)) {
            throw OutletRequestRuleException::because('invalid_redirect_type', 'Pilih jenis tindakan pengganti yang valid.', [
                'allowed_types' => array_map(fn (Type $allowed) => $allowed->value, Type::redirectTargets()),
            ]);
        }

        [$outlet, $detail] = $this->matchedTarget($request, $actor, $decision, $type->targetsDetail());
        [$outlet, $detail] = $this->lockedTarget($outlet->id, $detail?->id);
        $register = $request->register;
        $fromRegister = $this->payloadFromRegister($type, $register, $detail);

        $proposal = $this->proposal->normalize(
            $type,
            $outlet,
            $detail,
            [...Arr::except($fromRegister, Type::FILE_FIELDS), ...Arr::except($decision['payload'] ?? [], Type::FILE_FIELDS)],
            Arr::only($fromRegister, Type::FILE_FIELDS),
            false,
        );
        $this->proposal->assertTargetAllows($type, $outlet, $detail, $proposal);
        $proposal = $this->withoutRepeats($type, $outlet, $detail, $proposal);

        if (! $this->authority->covers($actor, $this->authority->scopesOf($type, $outlet, $detail, $proposal))) {
            throw new ForbiddenException('Tindakan pengganti menyentuh titik atau wilayah di luar akses Anda.');
        }

        $replacement = OutletRequest::query()->create([
            'type' => $type,
            'status' => Status::Pending,
            'requested_by_id' => $request->requested_by_id,
            'client_request_id' => (string) Str::uuid(),
            'register_id' => $request->register_id,
            'outlet_id' => $outlet->id,
            'outlet_detail_id' => $detail?->id,
            'parent_request_id' => $request->id,
            'reason' => $reason,
            'payload' => $proposal,
            'evidence' => $request->evidence,
            ...$this->targetState($type, $outlet, $detail, $proposal),
            ...$this->listingScope($type, $outlet, $detail, $proposal),
        ]);
        $this->record($replacement, 'SUBMITTED', null, Status::Pending, $actor, $reason, ['redirected_from' => $request->id]);

        if ($this->launch($replacement, $outlet, $detail, $actor)) {
            $this->startRoute($replacement, $this->routes->stepsFor($type, $outlet->badanusaha_id, $outlet->divisi_id, (int) $replacement->requested_by_id));
        }

        $this->matchRegister($register, $outlet, 'REDIRECTED');
        $request->forceFill([
            'outlet_id' => $outlet->id,
            'result' => ['outlet_id' => $outlet->id, 'replacement_request_id' => $replacement->id, 'new_customer' => false],
        ])->save();

        return $this->close($request, $step, $actor, $reason, Status::Redirected, ApprovalStepStatus::Redirected, 'REDIRECTED', [
            'outlet_id' => $outlet->id,
            'type' => $type->value,
            'replacement_request_id' => $replacement->id,
        ]);
    }

    private function duplicate(OutletRequest $request, ApprovalRequestStep $step, User $actor, string $reason, array $decision): OutletRequest
    {
        $this->assertNoo($request);
        [$outlet, $detail] = $this->matchedTarget($request, $actor, $decision, detailRequired: true);

        $this->matchRegister($request->register, $outlet, 'DUPLICATE');
        $request->forceFill([
            'outlet_id' => $outlet->id,
            'outlet_detail_id' => $detail->id,
            'result' => ['outlet_id' => $outlet->id, 'outlet_detail_id' => $detail->id, 'new_customer' => false],
        ])->save();

        return $this->close($request, $step, $actor, $reason, Status::Duplicate, ApprovalStepStatus::Duplicate, 'DUPLICATE', [
            'outlet_id' => $outlet->id,
            'outlet_detail_id' => $detail->id,
        ]);
    }

    private function storeCommercialTerms(OutletRequest $request, ApprovalRequestStep $step, User $actor, string $kodeOutlet, int $limit): void
    {
        if (! $this->authority->isCommercialStep($request, $step)) {
            throw OutletRequestRuleException::because('not_commercial_step', 'Kode dan limit diisi pada tahap konfirmasi NOO.');
        }

        $kodeOutlet = trim($kodeOutlet);

        if ($kodeOutlet === '' || preg_match('/\s/', $kodeOutlet) || $limit < 0) {
            throw OutletRequestRuleException::because('invalid_terms', 'Kode outlet wajib diisi tanpa spasi dan limit minimal 0.');
        }

        OutletWriter::assertCodeAvailable((int) $request->divisi_id, $kodeOutlet);

        $request->forceFill(['payload' => [...$request->payload ?? [], 'kode_outlet' => $kodeOutlet, 'limit' => $limit]])->save();
        Register::withoutEvents(fn () => $request->register->forceFill([
            'kode_outlet' => $kodeOutlet,
            'limit' => $limit,
            'status' => 'CONFIRMED',
            'confirmed_by_id' => $actor->id,
            'confirmed_at' => now(),
        ])->save());
        $this->record($request, 'TERMS_SET', $request->status, $request->status, $actor, null, ['kode_outlet' => $kodeOutlet, 'limit' => $limit, 'step' => $step->role_name]);
    }

    /**
     * Final approval writes only onto the data the approver reviewed. When a
     * target changed since, the request takes the new data as its "before",
     * stays on the same step, and the approver is asked to look again.
     *
     * The master and every point are read with FOR UPDATE, master first, and
     * everything after (versions, target rules, scope, the applier) uses
     * these rows. A plain read under REPEATABLE READ returns the transaction's
     * snapshot, which can still show a point that another approval closed and
     * committed meanwhile: two "close point" approvals on the last two active
     * points would both pass the last-active-point rule.
     */
    private function refreshIfStale(OutletRequest $request, User $actor): ?OutletRequestRuleException
    {
        [$outlet, $detail] = $this->lockedTarget($request->outlet_id, $request->outlet_detail_id);
        $current = $this->targetState($request->type, $outlet, $detail, $request->payload ?? []);

        if ($current['target_versions'] == ($request->target_versions ?? [])) {
            $request->setRelation('outlet', $outlet)->setRelation('detail', $detail);
            $this->proposal->assertTargetAllows($request->type, $outlet, $detail, $request->payload ?? []);

            if (! $this->authority->reaches($actor, $request)) {
                throw new ForbiddenException('Sasaran pengajuan kini mencakup titik atau wilayah di luar akses Anda.');
            }

            return null;
        }

        $previous = $request->before;
        $request->forceFill($current)->save();
        $this->record($request, 'STALE_REFRESHED', Status::Pending, Status::Pending, $actor, null, ['previous_before' => $previous]);

        return OutletRequestRuleException::because(
            'stale_target',
            'Data outlet berubah sejak pengajuan dibuat. Periksa data terbaru, lalu putuskan lagi.',
            ['outlet_request_id' => $request->id],
            409,
        );
    }

    /** @return array{0: Outlet, 1: OutletDetail|null} */
    private function lockedTarget(int $outletId, ?int $detailId = null): array
    {
        $outlet = Outlet::withTrashed()->whereKey($outletId)->lockForUpdate()->firstOrFail();
        $points = OutletDetail::query()->with('sourceRequest')->where('outlet_id', $outlet->id)->orderBy('id')->lockForUpdate()->get()
            ->each(fn (OutletDetail $point) => $point->setRelation('outlet', $outlet));
        $outlet->setRelation('details', $points);

        return [$outlet, $detailId ? $points->firstWhere('id', $detailId) : null];
    }

    /**
     * Field work never waits for a decision: a new point opens at once and
     * missing data is written at once. True when the rest needs approvers.
     */
    private function launch(OutletRequest $request, Outlet $outlet, ?OutletDetail $detail, User $actor): bool
    {
        if ($request->type === Type::AddDetail) {
            $this->applier->openPoint($request, $outlet, $actor);
        }

        return ! $this->complete($request, $outlet, $detail, $actor);
    }

    /** Writes the part of the proposal that fills missing data. True when that was all of it. */
    private function complete(OutletRequest $request, Outlet $outlet, ?OutletDetail $detail, User $actor): bool
    {
        $proposal = $request->payload ?? [];
        $completions = $this->proposal->completions($request->type, $outlet, $detail, $proposal);

        if ($completions === []) {
            return false;
        }

        $request->setRelation('outlet', $outlet)->setRelation('detail', $detail);
        $result = $this->applier->apply($request, $actor, $completions);
        $remaining = array_diff_key($proposal, $completions);

        if ($remaining === []) {
            $this->cancelOpenSteps($request);
            $request->forceFill(['status' => Status::Approved, 'result' => $result, 'submitted_at' => now(), 'closed_at' => now()])->save();
            $this->record($request, 'APPLIED_DIRECTLY', Status::Pending, Status::Approved, $actor, null, $result);

            return true;
        }

        // A move is reviewed by its photos of the new place, so the request keeps the ones already written.
        $isMove = $request->type === Type::MoveDetail;
        $state = $this->targetState($request->type, $outlet, $detail, $remaining);

        if ($isMove) {
            $state['before']['detail'] = [...$state['before']['detail'], ...array_fill_keys(array_keys($completions), null)];
        }

        $request->forceFill(['payload' => $isMove ? $proposal : $remaining, ...$state])->save();
        $this->record($request, 'BLANKS_FILLED', Status::Pending, Status::Pending, $actor, null, ['filled' => $completions]);

        return false;
    }

    /**
     * The proposal, or only the missing data it completes when an undecided
     * request already asks for the rest. Refuses one with nothing new.
     */
    private function withoutRepeats(Type $type, Outlet $outlet, ?OutletDetail $detail, array $proposal, ?OutletRequest $self = null): array
    {
        $completions = $this->proposal->completions($type, $outlet, $detail, $proposal);
        $asks = array_diff_key($proposal, $completions);

        if ($completions !== [] && $asks === []) {
            return $proposal;
        }

        $asked = OutletRequest::query()->undecided()
            ->with('requestedBy:id,nama_lengkap')
            ->whereKeyNot($self?->id)
            ->where('type', $type->value)
            ->where('outlet_id', $outlet->id)
            ->where('outlet_detail_id', $detail?->id)
            ->get()
            ->first(fn (OutletRequest $undecided): bool => $this->proposal->repeats($undecided, $asks));

        if ($asked === null) {
            return $proposal;
        }

        if ($completions !== [] && $type !== Type::MoveDetail) {
            return $completions;
        }

        throw OutletRequestRuleException::because(
            'already_requested',
            'Pengajuan yang sama sudah dikirim oleh '.($asked->requestedBy?->nama_lengkap ?? 'pengguna lain').' dan masih menunggu persetujuan.',
            ['outlet_request_id' => $asked->id],
            409,
        );
    }

    /** @param  ?User  $sender  the requester, when they send it themselves and may end a route at their own level */
    private function startRoute(OutletRequest $request, array $steps, ?User $sender = null): void
    {
        foreach (array_values($steps) as $index => $step) {
            $request->allSteps()->create([
                'revision' => $request->revision,
                'position' => $index + 1,
                'role_id' => $step['role_id'],
                'role_name' => $step['role_name'],
                'permission' => $step['permission'],
                'by_superior' => $step['by_superior'] ?? false,
                'status' => $index === 0 ? ApprovalStepStatus::Pending : ApprovalStepStatus::Waiting,
            ]);
        }

        $request->forceFill(['submitted_at' => now()])->save();

        if ($sender && ($steps[0]['by_requester'] ?? false)) {
            $stale = null;
            $request->refresh();
            $this->approve($request, $request->activeStep(), $sender, self::OWN_DECISION, $stale);
        }
    }

    private function restartRoute(OutletRequest $request, bool $keepApprovals): void
    {
        $previous = $request->allSteps()->where('revision', $request->revision)->orderBy('position')->get();
        $revisingPosition = $previous->firstWhere('status', ApprovalStepStatus::Revision)?->position ?? 1;
        $request->forceFill(['revision' => $request->revision + 1])->save();

        foreach ($previous as $step) {
            $carried = $keepApprovals && $step->position < $revisingPosition && $step->status === ApprovalStepStatus::Approved;
            $active = $keepApprovals ? $step->position === $revisingPosition : $step->position === 1;

            $request->allSteps()->create([
                ...$step->only(['position', 'role_id', 'role_name', 'permission', 'by_superior']),
                'revision' => $request->revision,
                'status' => match (true) {
                    $carried => ApprovalStepStatus::Approved,
                    $active => ApprovalStepStatus::Pending,
                    default => ApprovalStepStatus::Waiting,
                },
                'actor_id' => $carried ? $step->actor_id : null,
                'actor_name' => $carried ? $step->actor_name : null,
                'decided_at' => $carried ? $step->decided_at : null,
            ]);
        }
    }

    private function stepToDecide(OutletRequest $request, User $actor, ?int $stepId, string $action = 'APPROVE'): ApprovalRequestStep
    {
        if ($request->status !== Status::Pending) {
            throw OutletRequestRuleException::because('invalid_transition', 'Pengajuan tidak sedang menunggu persetujuan.', ['status' => $request->status->value]);
        }

        $active = $request->activeStep()
            ?? throw OutletRequestRuleException::because('invalid_transition', 'Pengajuan tidak memiliki tahap aktif.');

        if ($stepId !== null && (int) $stepId !== (int) $active->id) {
            throw OutletRequestRuleException::because('step_changed', 'Tahap pengajuan sudah berubah. Muat ulang pengajuan.', ['active_step_id' => $active->id], 409);
        }

        if ((int) $request->requested_by_id === (int) $actor->id) {
            throw new ForbiddenException('Pengaju tidak dapat memutuskan pengajuannya sendiri.');
        }

        if ($this->authority->decidableStep($actor, $request, $action) === null) {
            throw new ForbiddenException('Anda tidak berwenang memutuskan tahap '.$active->roleLabel().' untuk pengajuan ini.');
        }

        return $active;
    }

    private function replayed(OutletRequest $request, User $actor, string $action, ?int $stepId): ?OutletRequest
    {
        $terminal = [
            'APPROVE' => Status::Approved, 'REJECT' => Status::Rejected, 'CANCEL' => Status::Cancelled,
            'REDIRECT' => Status::Redirected, 'DUPLICATE' => Status::Duplicate, 'REVISE' => Status::Revision,
        ];

        if ($request->status === ($terminal[$action] ?? null)) {
            return $request;
        }

        if ($action === 'APPROVE' && $stepId !== null) {
            $step = $request->allSteps->firstWhere('id', $stepId);

            if ($step && $step->status === ApprovalStepStatus::Approved && (int) $step->actor_id === (int) $actor->id) {
                return $request;
            }
        }

        return null;
    }

    private function assertSubmittable(User $actor, Type $type, Outlet $outlet, ?OutletDetail $detail, array $proposal, bool $draft): void
    {
        $completesOwner = $type === Type::UpdateProfile
            && $this->authority->canCompleteOwner($actor, $outlet)
            && array_diff_key($proposal, $this->proposal->completions($type, $outlet, $detail, $proposal)) === [];

        if (! $completesOwner && ! $this->authority->canSubmit($actor, $type, $outlet, $detail, $proposal, $draft)) {
            throw new ForbiddenException($type->targetsWholeOutlet()
                ? 'Tindakan seluruh outlet memerlukan akses ke semua titik outlet ini.'
                : 'Anda tidak memiliki akses untuk mengajukan perubahan pada titik atau wilayah ini.');
        }

        if (! $draft) {
            $this->proposal->assertTargetAllows($type, $outlet, $detail, $proposal);
        }

        if (! $draft && in_array($type, [Type::AddDetail, Type::MoveDetail], true)) {
            $this->proposal->assertNewPlaceHasMedia($type, $proposal);
        }
    }

    /** What the decider of a report needs to judge it, and the limits the approval would run into. */
    private function assertReportable(User $actor, Type $type, Outlet $outlet, OutletDetail $detail, array $proposal, ?string $reason, array $evidence, ?OutletRequest $self = null): void
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi.']);
        }

        if ($type === Type::ManualVisit) {
            $this->manualVisits->assertPossible($actor, $outlet, $detail, $proposal, $evidence, $self?->created_at ?? now(), $self);
        } else {
            $this->maintenance->enforceResetLimits($outlet, 'Reset outlet');
        }
    }

    /** @return array{0: Outlet, 1: OutletDetail|null} */
    private function matchedTarget(OutletRequest $request, User $actor, array $decision, bool $detailRequired): array
    {
        $outlet = Outlet::query()->with('details')->visibleTo($actor)->find($decision['outlet_id'] ?? 0)
            ?? throw new ResourceNotFoundException('Master outlet tidak ditemukan dalam akses Anda');

        if ((int) $outlet->divisi_id !== (int) $request->divisi_id) {
            throw OutletRequestRuleException::because('different_division', 'Pencocokan hanya dengan master di badan usaha dan divisi yang sama.');
        }

        $detail = $detailRequired || filled($decision['outlet_detail_id'] ?? null)
            ? $this->detailOf($outlet, $decision['outlet_detail_id'] ?? null)
            : null;

        if ($detail && ! $this->authority->covers($actor, [OutletRequestAuthority::scopeOf($detail)])) {
            throw new ForbiddenException('Titik tersebut di luar akses Anda.');
        }

        return [$outlet, $detail];
    }

    private function payloadFromRegister(Type $type, Register $register, ?OutletDetail $detail): array
    {
        $point = [
            'alamat_outlet' => $register->alamat_outlet,
            'distric' => $register->distric,
            'latlong' => $register->latlong,
            'region_id' => $register->region_id,
            'cluster_id' => $register->cluster_id,
            ...array_filter($register->only(Type::MEDIA_FIELDS), fn ($path) => filled($path) && $path !== '-'),
        ];

        return match ($type) {
            Type::AddDetail => ['name' => $register->nama_outlet, ...$point],
            Type::MoveDetail, Type::UpdateDetail => $point,
            Type::ReopenOutlet => ['detail_ids' => array_filter([$detail?->id])],
            Type::UpdateProfile => [
                ...$register->only(Type::PROFILE_FIELDS),
                ...array_filter($register->only(Type::PROFILE_MEDIA_FIELDS), fn ($path) => filled($path) && $path !== '-'),
            ],
            default => [],
        };
    }

    private function matchRegister(Register $register, Outlet $outlet, string $result): void
    {
        Register::withoutEvents(fn () => $register->forceFill(['matched_outlet_id' => $outlet->id, 'match_result' => $result])->save());
        $this->plans->convertRegisterPlans($register, $outlet);
    }

    private function correctRegister(OutletRequest $request, array $proposal, array $media): void
    {
        Register::withoutEvents(fn () => $request->register->forceFill([
            ...Arr::only($proposal, self::NOO_FIELDS),
            ...$media,
        ])->save());
    }

    /**
     * "before" and the versions of every row the approval will write.
     *
     * @return array{before: array, target_versions: array}
     */
    private function targetState(Type $type, ?Outlet $outlet, ?OutletDetail $detail, array $proposal): array
    {
        $identity = $outlet ? [
            'kode_outlet' => $outlet->kode_outlet,
            'nama_outlet' => $outlet->nama_outlet,
            'operational_status' => $outlet->operational_status?->value,
        ] : [];

        $details = match (true) {
            $type->targetsWholeOutlet() && $type !== Type::UpdateProfile => $outlet->details,
            $detail !== null => collect([$detail]),
            default => collect(),
        };

        $before = match (true) {
            $detail !== null => [...$identity, 'detail' => ['id' => $detail->id, ...$detail->archiveSnapshot()]],
            $type === Type::UpdateProfile => [...$identity, ...$outlet->only([...Type::PROFILE_FIELDS, ...Type::PROFILE_MEDIA_FIELDS])],
            $type->targetsWholeOutlet() => [...$identity, 'details' => $outlet->details->map(fn (OutletDetail $point) => [
                'id' => $point->id, 'name' => $point->name, 'operational_status' => $point->operational_status?->value,
            ])->all()],
            default => $identity,
        };

        return [
            'before' => $before,
            // A visit that was made stays true, whatever changes at the outlet meanwhile.
            'target_versions' => $type === Type::ManualVisit ? [] : [
                'outlet' => $outlet?->version,
                'details' => $details->mapWithKeys(fn (OutletDetail $point) => [(string) $point->id => $point->version])->all(),
            ],
        ];
    }

    private function listingScope(Type $type, Outlet $outlet, ?OutletDetail $detail, array $proposal): array
    {
        $point = $detail ?? $outlet->details->first();

        return [
            'badanusaha_id' => $outlet->badanusaha_id,
            'divisi_id' => $outlet->divisi_id,
            'region_id' => $type === Type::AddDetail ? ($proposal['region_id'] ?? null) : $point?->region_id,
            'cluster_id' => $type === Type::AddDetail ? ($proposal['cluster_id'] ?? null) : $point?->cluster_id,
        ];
    }

    private function detailOf(Outlet $outlet, mixed $detailId): OutletDetail
    {
        return $outlet->details->firstWhere('id', (int) $detailId)
            ?? throw OutletRequestRuleException::because('detail_required', 'Pilih titik milik outlet ini.');
    }

    private function sourceRequest(User $actor, Type $type, Outlet $outlet, ?OutletDetail $detail, mixed $sourceId): ?OutletRequest
    {
        if (blank($sourceId)) {
            return null;
        }

        $source = OutletRequest::query()->find($sourceId);

        if (! $source
            || (int) $source->requested_by_id !== (int) $actor->id
            || ! in_array($source->status, [Status::Rejected, Status::Cancelled], true)
            || $source->type !== $type
            || (int) $source->outlet_id !== (int) $outlet->id
            || (int) $source->outlet_detail_id !== (int) $detail?->id) {
            throw OutletRequestRuleException::because('invalid_source', 'Pengajuan asal tidak dapat diajukan ulang.');
        }

        return $source;
    }

    private function observationFor(Type $type, Outlet $outlet, ?OutletDetail $detail, mixed $observationId, ?OutletRequest $source): ?OutletObservation
    {
        if ($source?->observation_id && filled($observationId) && (int) $observationId !== (int) $source->observation_id) {
            throw OutletRequestRuleException::because('invalid_observation', 'Pengajuan ulang tetap memakai catatan kunjungan pengajuan asal.');
        }

        $observationId = filled($observationId) ? $observationId : $source?->observation_id;

        if (blank($observationId)) {
            return null;
        }

        $observation = OutletObservation::query()->where('outlet_id', $outlet->id)->find($observationId)
            ?? throw OutletRequestRuleException::because('invalid_observation', 'Catatan kunjungan tidak ditemukan pada outlet ini.');

        if (! in_array($type, [Type::CloseDetail, Type::CloseOutlet], true)
            || ($type === Type::CloseDetail && (int) $observation->outlet_detail_id !== (int) $detail?->id)) {
            throw OutletRequestRuleException::because('invalid_observation', 'Catatan kunjungan hanya dapat ditindaklanjuti dengan penutupan titik yang dicatat atau penutupan seluruh outlet.');
        }

        return $observation;
    }

    private function claimLinks(?OutletRequest $source, ?OutletObservation $observation): void
    {
        if ($source) {
            OutletRequest::query()->whereKey($source->id)->lockForUpdate()->value('id');

            if (OutletRequest::query()->where('parent_request_id', $source->id)->exists()) {
                throw OutletRequestRuleException::because('already_reapplied', 'Pengajuan ini sudah diajukan ulang.', status: 409);
            }
        }

        $followUp = $observation
            ? OutletObservation::query()->whereKey($observation->id)->lockForUpdate()->first()?->followUpRequest
            : null;

        if ($followUp && ! in_array($followUp->status, [Status::Rejected, Status::Cancelled], true)) {
            throw OutletRequestRuleException::because('observation_followed_up', 'Catatan kunjungan ini sudah ditindaklanjuti pengajuan lain.', status: 409);
        }
    }

    private function retried(User $actor, string $clientRequestId): ?OutletRequest
    {
        return OutletRequest::query()
            ->where('requested_by_id', $actor->id)
            ->where('client_request_id', $clientRequestId)
            ->first();
    }

    private function assertNoo(OutletRequest $request): void
    {
        if ($request->type !== Type::Noo) {
            throw OutletRequestRuleException::because('invalid_transition', 'Hanya NOO yang dapat dialihkan atau ditandai duplikat.');
        }
    }

    /**
     * The outlet, then the sales whose visit is written: the order a check-in
     * takes them in, and a check-out waits for the sales too. No plain read
     * comes first: it would hide what others commit during the wait.
     */
    private function lockForWriting(mixed $outletId, Type $type, ?int $requesterId): void
    {
        Outlet::withTrashed()->whereKey($outletId)->lockForUpdate()->value('id');

        if ($type === Type::ManualVisit) {
            User::withTrashed()->whereKey($requesterId)->lockForUpdate()->value('id');
        }
    }

    /** Locks a request, after what it writes to (for a NOO, the master it is matched with). */
    private function locked(OutletRequest $request, mixed $matchedOutletId = null): OutletRequest
    {
        $this->lockForWriting($request->outlet_id ?? $matchedOutletId, $request->type, $request->requested_by_id);
        $locked = OutletRequest::query()->with('allSteps')->whereKey($request->id)->lockForUpdate()->firstOrFail();
        // Another superior may have been set since this request first looked, or during the wait.
        $this->hierarchy->forget();

        return $locked;
    }

    private function cancelOpenSteps(OutletRequest $request): void
    {
        $request->allSteps()
            ->where('revision', $request->revision)
            ->whereIn('status', [ApprovalStepStatus::Waiting->value, ApprovalStepStatus::Pending->value])
            ->update(['status' => ApprovalStepStatus::Cancelled->value]);
    }

    private function markStep(ApprovalRequestStep $step, ApprovalStepStatus $status, User $actor, ?string $reason): void
    {
        $step->forceFill([
            'status' => $status,
            'actor_id' => $actor->id,
            'actor_name' => $actor->nama_lengkap,
            'reason' => $reason,
            'decided_at' => now(),
        ])->save();
    }

    private function record(OutletRequest $request, string $event, ?Status $from, ?Status $to, ?User $actor, ?string $reason, ?array $data = null): void
    {
        $request->events()->create([
            'event' => $event,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->nama_lengkap,
            'reason' => $reason,
            'data' => $data,
            'created_at' => now(),
        ]);

        DB::afterCommit(fn () => rescue(fn () => $this->notifier->announce($request->id, $event, $actor, $reason)));
    }
}
