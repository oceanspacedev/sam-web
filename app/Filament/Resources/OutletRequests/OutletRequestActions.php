<?php

namespace App\Filament\Resources\OutletRequests;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\ApiException;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\User;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Decisions on a request from SAM Web. Every action goes through
 * OutletRequestEngine, which checks the step, the actor's rights and scope,
 * and the target again; the visibility flags here come from the same
 * authority the mobile app reads.
 */
class OutletRequestActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [self::approve(), self::revise(), self::reject(), self::redirect(), self::duplicate(), self::cancel()];
    }

    public static function approve(): Action
    {
        return Action::make('approve')
            ->label('Setujui')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (OutletRequest $record): bool => self::can($record, 'can_approve'))
            ->modalHeading(fn (OutletRequest $record): string => 'Setujui: '.($record->activeStep()?->role_name ?? ''))
            ->modalDescription(fn (OutletRequest $record): string => $record->activeStep() && $record->isFinalStep($record->activeStep())
                ? 'Tahap akhir: perubahan diterapkan ke data outlet setelah pemeriksaan ulang.'
                : 'Pengajuan maju ke tahap berikutnya.')
            ->schema(fn (OutletRequest $record): array => self::can($record, 'can_set_code') ? [
                TextInput::make('kode_outlet')
                    ->label('Kode outlet')
                    ->default($record->payload['kode_outlet'] ?? $record->register?->kode_outlet)
                    ->regex('/^\S+$/')
                    ->required()
                    ->rule(fn (): Closure => self::freeCodeRule($record)),
                TextInput::make('limit')
                    ->numeric()
                    ->minValue(0)
                    ->default($record->payload['limit'] ?? $record->register?->limit)
                    ->required(),
            ] : [])
            ->action(fn (OutletRequest $record, array $data, Action $action) => self::run($action, fn () => self::approveRequest($record, $data)));
    }

    /**
     * Code and limit at the commercial step, then the final approval when the
     * same user may give it (as one click did before the queue).
     */
    public static function approveRequest(OutletRequest $request, array $data): OutletRequest
    {
        $user = Auth::user();
        $engine = app(OutletRequestEngine::class);
        $authority = app(OutletRequestAuthority::class);
        $step = $authority->decidableStep($user, $request);

        if ($step && $authority->isCommercialStep($request, $step)) {
            $request = $engine->setCommercialTerms($request, $user, trim((string) $data['kode_outlet']), (int) $data['limit'], approveIfNotFinal: true);
        }

        if ($request->status === OutletRequestStatus::Pending && $authority->decidableStep($user, $request) !== null) {
            $request = $engine->decide($request, $user, ['action' => 'APPROVE', 'step_id' => $request->activeStep()?->id]);
        }

        Notification::make()
            ->title($request->type->label().': '.$request->status->label())
            ->body(match (true) {
                isset($request->result['kode_outlet']) => 'Kode outlet: '.$request->result['kode_outlet'],
                $request->status === OutletRequestStatus::Pending => 'Menunggu tahap berikutnya: '.($request->refresh()->activeStep()?->role_name ?? '-'),
                default => null,
            })
            ->success()
            ->send();

        return $request;
    }

    public static function revise(): Action
    {
        return self::decision('revise', 'Kembalikan untuk perbaikan', 'heroicon-o-arrow-uturn-left', 'warning', 'can_revise', 'REVISE');
    }

    public static function reject(): Action
    {
        return self::decision('reject', 'Tolak', 'heroicon-o-x-circle', 'danger', 'can_reject', 'REJECT');
    }

    public static function redirect(): Action
    {
        return Action::make('redirect')
            ->label('Alihkan ke master')
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->visible(fn (OutletRequest $record): bool => self::can($record, 'can_redirect'))
            ->modalDescription('Pelanggan sudah terdaftar: NOO ditutup sebagai Dialihkan dan pengajuan pengganti dibuat dengan data Register ini. Tidak ada master atau kode baru.')
            ->schema(fn (OutletRequest $record): array => [
                Select::make('type')
                    ->label('Tindakan pengganti')
                    ->options(collect(OutletRequestType::redirectTargets())->mapWithKeys(fn (OutletRequestType $type) => [$type->value => $type->label()])->all())
                    ->required()
                    ->live(),
                self::masterSelect($record),
                self::pointSelect()
                    ->required(fn (Get $get): bool => (bool) OutletRequestType::tryFrom((string) $get('type'))?->targetsDetail())
                    ->visible(fn (Get $get): bool => OutletRequestType::tryFrom((string) $get('type')) !== OutletRequestType::AddDetail),
                TextInput::make('limit')
                    ->label('Limit titik baru')
                    ->numeric()
                    ->minValue(0)
                    ->helperText('Diisi bila master memakai limit per titik.')
                    ->visible(fn (Get $get): bool => $get('type') === OutletRequestType::AddDetail->value),
                Textarea::make('reason')->label('Alasan')->required(),
            ])
            ->action(fn (OutletRequest $record, array $data, Action $action) => self::run($action, function () use ($record, $data): void {
                $result = app(OutletRequestEngine::class)->decide($record, Auth::user(), [
                    'action' => 'REDIRECT',
                    'step_id' => $record->activeStep()?->id,
                    'type' => $data['type'],
                    'outlet_id' => $data['outlet_id'],
                    'outlet_detail_id' => $data['outlet_detail_id'] ?? null,
                    'reason' => $data['reason'],
                    'payload' => filled($data['limit'] ?? null) ? ['limit' => (int) $data['limit']] : [],
                ]);

                Notification::make()->title('Dialihkan ke '.OutletRequestType::from($data['type'])->label())
                    ->body('Pengajuan pengganti #'.($result->result['replacement_request_id'] ?? '-'))
                    ->success()
                    ->send();
            }));
    }

    public static function duplicate(): Action
    {
        return Action::make('duplicate')
            ->label('Tandai duplikat')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (OutletRequest $record): bool => self::can($record, 'can_redirect'))
            ->modalDescription('Gerai yang sama sudah terdaftar dengan data yang benar. NOO ditutup dan ditautkan ke titik tersebut; tidak ada master, titik, atau NOO sukses tambahan.')
            ->schema(fn (OutletRequest $record): array => [
                self::masterSelect($record),
                self::pointSelect()->required(),
                Textarea::make('reason')->label('Alasan')->required(),
            ])
            ->action(fn (OutletRequest $record, array $data, Action $action) => self::run($action, function () use ($record, $data): void {
                app(OutletRequestEngine::class)->decide($record, Auth::user(), [
                    'action' => 'DUPLICATE',
                    'step_id' => $record->activeStep()?->id,
                    'outlet_id' => $data['outlet_id'],
                    'outlet_detail_id' => $data['outlet_detail_id'],
                    'reason' => $data['reason'],
                ]);

                Notification::make()->title('Ditandai duplikat')->success()->send();
            }));
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label('Batalkan')
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->visible(fn (OutletRequest $record): bool => self::can($record, 'can_cancel'))
            ->requiresConfirmation()
            ->schema([Textarea::make('reason')->label('Alasan')])
            ->action(fn (OutletRequest $record, array $data, Action $action) => self::run($action, function () use ($record, $data): void {
                app(OutletRequestEngine::class)->decide($record, Auth::user(), ['action' => 'CANCEL', 'reason' => $data['reason'] ?? null]);

                Notification::make()->title('Pengajuan dibatalkan')->success()->send();
            }));
    }

    /** A refused decision keeps the form open and says why, instead of an error page. */
    public static function run(Action $action, Closure $decide): void
    {
        try {
            $decide();
        } catch (ApiException|ValidationException $refusal) {
            $message = $refusal instanceof ValidationException
                ? collect($refusal->errors())->flatten()->first()
                : $refusal->getMessage();

            Notification::make()->title('Keputusan ditolak sistem')->body($message)->danger()->send();
            $action->halt();
        }
    }

    private static function decision(string $name, string $label, string $icon, string $color, string $flag, string $verb): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (OutletRequest $record): bool => self::can($record, $flag))
            ->schema([Textarea::make('reason')->label('Alasan')->required()])
            ->action(fn (OutletRequest $record, array $data, Action $action) => self::run($action, function () use ($record, $data, $verb, $label): void {
                app(OutletRequestEngine::class)->decide($record, Auth::user(), [
                    'action' => $verb,
                    'step_id' => $record->activeStep()?->id,
                    'reason' => $data['reason'],
                ]);

                Notification::make()->title($label.': tersimpan')->success()->send();
            }));
    }

    /** Masters of the same divisi within the reviewer's scope, by code or name; closed ones included. */
    private static function masterSelect(OutletRequest $record): Select
    {
        return Select::make('outlet_id')
            ->label('Master outlet')
            ->searchable()
            ->required()
            ->live()
            ->afterStateUpdated(fn (Set $set) => $set('outlet_detail_id', null))
            ->getSearchResultsUsing(fn (string $search): array => Outlet::query()
                ->visibleTo(Auth::user())
                ->where('divisi_id', $record->divisi_id)
                ->where(fn ($query) => $query->where('kode_outlet', 'like', "%{$search}%")->orWhere('nama_outlet', 'like', "%{$search}%"))
                ->orderBy('kode_outlet')
                ->limit(30)
                ->get(['id', 'kode_outlet', 'nama_outlet', 'operational_status'])
                ->mapWithKeys(fn (Outlet $outlet): array => [$outlet->id => self::masterLabel($outlet)])
                ->all())
            ->getOptionLabelUsing(fn ($value): ?string => ($outlet = Outlet::query()->visibleTo(Auth::user())->find($value)) ? self::masterLabel($outlet) : null);
    }

    /** Points of the chosen master the reviewer covers. */
    private static function pointSelect(): Select
    {
        return Select::make('outlet_detail_id')
            ->label('Titik')
            ->options(fn (Get $get): array => $get('outlet_id')
                ? OutletDetail::query()->where('outlet_id', $get('outlet_id'))->visibleTo(Auth::user())->orderBy('id')->get()
                    ->mapWithKeys(fn (OutletDetail $point): array => [$point->id => $point->name.' — '.$point->alamat_outlet.' ('.$point->operational_status?->label().')'])
                    ->all()
                : []);
    }

    private static function masterLabel(Outlet $outlet): string
    {
        return $outlet->kode_outlet.' — '.$outlet->nama_outlet.($outlet->operational_status?->value === 'ACTIVE' ? '' : ' ('.$outlet->operational_status?->label().')');
    }

    /** The code must be free in the divisi, closed and deleted masters included. */
    private static function freeCodeRule(OutletRequest $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            if ($existing = Outlet::findByCode((int) $record->divisi_id, trim((string) $value))) {
                $fail("Kode {$value} sudah dipakai {$existing->nama_outlet}. Gunakan kode lain, atau alihkan NOO ke master tersebut atau tandai duplikat.");
            }
        };
    }

    private static function can(OutletRequest $record, string $flag): bool
    {
        $user = Auth::user();

        return $user instanceof User && (app(OutletRequestAuthority::class)->actions($user, $record)[$flag] ?? false);
    }
}
