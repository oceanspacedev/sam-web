<?php

namespace App\Filament\Resources\Registers;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\ApiException;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Filament\Resources\OutletRequests\OutletRequestActions;
use App\Filament\Resources\Registers\Pages\ListRegisters;
use App\Models\Outlet;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\User;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Register page actions for a NOO, through its request in the one approval
 * queue: AR sets code and limit at the commercial step, the final step
 * creates the customer. A used code is refused with the way out (redirect or
 * duplicate in Pengajuan Outlet); there is no -CB code and no override.
 */
class NooApproval
{
    /** The pending NOO request of this register, without adopting anything (safe while rendering). */
    public static function pendingRequest(Register $register): ?OutletRequest
    {
        return OutletRequest::query()
            ->where('register_id', $register->id)
            ->where('type', OutletRequestType::Noo->value)
            ->where('status', OutletRequestStatus::Pending->value)
            ->with('allSteps')
            ->first();
    }

    /**
     * Whether the signed-in user may take $action on this NOO now. A NOO that
     * was pending before the queue existed has no request yet: it is adopted
     * on its old confirm-then-approve path when acted on, so the permission of
     * that path's step decides here.
     *
     * @return array{commercial: bool}|null
     */
    public static function decision(?Register $register, string $action = 'APPROVE'): ?array
    {
        $user = Auth::user();

        if (! $register || ! $user instanceof User || strtoupper((string) $register->type) !== 'NOO') {
            return null;
        }

        $authority = app(OutletRequestAuthority::class);

        if ($request = self::pendingRequest($register)) {
            $step = $authority->decidableStep($user, $request, $action);

            return $step ? ['commercial' => $authority->isCommercialStep($request, $step)] : null;
        }

        $adoptable = in_array($register->status, ['PENDING', 'CONFIRMED'], true)
            && ! $register->matched_outlet_id
            && ! $register->outletRequests()->exists();
        $permission = $register->status === 'PENDING' ? ApprovalRouteResolver::CONFIRM_PERMISSION : 'Approve:Register';
        $fits = $user->can($permission) || ($action === 'REJECT' && $user->can(OutletRequestAuthority::REJECT_NOO));

        return $adoptable && $fits && (int) $register->created_by_id !== (int) $user->id && $authority->covers($user, [OutletRequestAuthority::scopeOf($register)])
            ? ['commercial' => $register->status === 'PENDING']
            : null;
    }

    public static function canApprove(?Register $register): bool
    {
        return self::decision($register) !== null;
    }

    public static function canReject(?Register $register): bool
    {
        return self::decision($register, 'REJECT') !== null;
    }

    /** Whether this user sets code and limit now (the active step is the commercial one). */
    public static function setsTerms(?Register $register): bool
    {
        return self::decision($register)['commercial'] ?? false;
    }

    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->slideOver()
            ->modalWidth('md')
            ->visible(fn (Register $record): bool => self::canApprove($record))
            ->schema(self::form())
            ->action(fn (Register $record, array $data, Action $action) => OutletRequestActions::run($action, fn () => self::approve($record, $data)));
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->slideOver()
            ->modalWidth('md')
            ->visible(fn (Register $record): bool => self::canReject($record))
            ->schema([Textarea::make('alasan')->required()])
            ->action(fn (Register $record, array $data, Action $action) => OutletRequestActions::run($action, fn () => self::reject($record, $data['alasan'])));
    }

    public static function bulkApproveAction(): BulkAction
    {
        return BulkAction::make('bulk_approve')
            ->label('Approve')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('NOO yang masih menunggu kode dan limit dilewati; tetapkan kode dan limit per NOO.')
            ->visible(fn (?ListRegisters $livewire = null): bool => self::mayDecide() && in_array($livewire?->activeTab, ['pending', 'confirmed'], true))
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records) => self::bulk($records, 'APPROVE'));
    }

    public static function bulkRejectAction(): BulkAction
    {
        return BulkAction::make('bulk_reject')
            ->label('Reject')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (?ListRegisters $livewire = null): bool => self::mayDecide() && in_array($livewire?->activeTab, ['pending', 'confirmed'], true))
            ->schema([Textarea::make('alasan')->label('Alasan')->required()])
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records, array $data) => self::bulk($records, 'REJECT', $data['alasan']));
    }

    /** Whether the user could decide some NOO step; each record is still checked on its own. */
    private static function mayDecide(): bool
    {
        $user = Auth::user();

        return $user instanceof User && collect([
            ApprovalRouteResolver::CONFIRM_PERMISSION,
            'Approve:Register',
            OutletRequestAuthority::REJECT_NOO,
            OutletRequestAuthority::DECIDE,
        ])->contains(fn (string $permission): bool => $user->can($permission));
    }

    /** @return list<Component|Field> */
    public static function form(): array
    {
        return [
            Hidden::make('checked_kode_outlet'),
            TextInput::make('kode_outlet')
                ->regex('/^\S+$/')
                ->helperText('Isi kode outlet, lalu klik ikon kaca pembesar untuk mengecek.')
                ->default(fn (?Register $record) => $record?->kode_outlet)
                ->visible(fn (?Register $record): bool => self::setsTerms($record))
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Set $set) => $set('checked_kode_outlet', null))
                ->required()
                ->suffixAction(
                    Action::make('check_outlet_code')
                        ->label('Cek')
                        ->icon('heroicon-o-magnifying-glass')
                        ->action(fn (Get $get, Set $set, ?Register $record) => self::checkCode($get, $set, $record)),
                ),
            Placeholder::make('code_check_result')
                ->label('Hasil cek')
                ->content(fn (Get $get, ?Register $record): string => self::codeCheck($record, $get('checked_kode_outlet'))['message'])
                ->visible(fn (Get $get, ?Register $record): bool => self::setsTerms($record) && filled($get('checked_kode_outlet'))),
            TextInput::make('limit')
                ->numeric()
                ->minValue(0)
                ->default(fn (?Register $record) => $record?->limit)
                ->visible(fn (?Register $record): bool => self::setsTerms($record))
                ->required(),
            Placeholder::make('final_step')
                ->label('Persetujuan')
                ->content('Kode dan limit sudah ditetapkan. Persetujuan ini membuat outlet dan gerai pertamanya.')
                ->visible(fn (?Register $record): bool => ! self::setsTerms($record)),
        ];
    }

    /**
     * Whether the code is free in the register's divisi, closed and deleted masters included.
     *
     * @return array{available: bool, existing_outlet_id: int|null, message: string}
     */
    public static function codeCheck(?Register $register, ?string $kodeOutlet): array
    {
        $kodeOutlet = trim((string) $kodeOutlet);
        $existing = $register && $kodeOutlet !== '' ? Outlet::findByCode((int) $register->divisi_id, $kodeOutlet) : null;

        if (! $existing) {
            return ['available' => true, 'existing_outlet_id' => null, 'message' => "Kode {$kodeOutlet} tersedia."];
        }

        return [
            'available' => false,
            'existing_outlet_id' => $existing->id,
            'message' => "Kode {$kodeOutlet} sudah dipakai {$existing->nama_outlet}"
                .($existing->trashed() ? ' (dihapus)' : '')
                .'. Gunakan kode lain, atau buka Pengajuan Outlet dan alihkan NOO ini ke master tersebut (Tambah Titik, Pindah Toko, Koreksi, Buka Kembali) atau tandai Duplikat.',
        ];
    }

    public static function checkCode(Get $get, Set $set, ?Register $register): void
    {
        $kodeOutlet = trim((string) $get('kode_outlet'));

        if ($kodeOutlet === '') {
            throw ValidationException::withMessages(['kode_outlet' => 'Kode outlet wajib diisi sebelum dicek.']);
        }

        $result = self::codeCheck($register, $kodeOutlet);
        $set('checked_kode_outlet', $kodeOutlet);

        Notification::make()
            ->title($result['available'] ? 'Kode outlet tersedia' : 'Kode outlet sudah dipakai')
            ->body($result['available'] ? null : $result['message'])
            ->status($result['available'] ? 'success' : 'warning')
            ->send();
    }

    /** Code and limit at the commercial step (checked again after a change), then the final approval when this user may give it. */
    public static function approve(Register $register, array $data): void
    {
        if (self::setsTerms($register) && trim((string) ($data['checked_kode_outlet'] ?? '')) !== trim((string) ($data['kode_outlet'] ?? ''))) {
            throw ValidationException::withMessages(['kode_outlet' => 'Cek kode outlet lagi setelah mengubah kode.']);
        }

        OutletRequestActions::approveRequest(self::adopted($register), $data);
    }

    public static function reject(Register $register, string $reason): void
    {
        app(OutletRequestEngine::class)->decide(self::adopted($register), Auth::user(), ['action' => 'REJECT', 'reason' => $reason]);

        Notification::make()->title($register->nama_outlet.' ditolak')->success()->send();
    }

    /**
     * Decides each register through the engine. A NOO waiting for code and
     * limit cannot be approved in bulk; refusals are skipped and named.
     *
     * @param  Collection<int, Register>  $registers
     */
    public static function bulk(Collection $registers, string $action, ?string $reason = null): void
    {
        $done = 0;
        $skipped = [];

        foreach ($registers as $register) {
            $decision = self::decision($register, $action);

            if ($decision === null || ($action === 'APPROVE' && $decision['commercial'])) {
                $skipped[] = $register->nama_outlet;

                continue;
            }

            try {
                app(OutletRequestEngine::class)->decide(self::adopted($register), Auth::user(), ['action' => $action, 'reason' => $reason]);
                $done++;
            } catch (ApiException) {
                $skipped[] = $register->nama_outlet;
            }
        }

        if ($done > 0) {
            Notification::make()->title("{$done} register ".($action === 'APPROVE' ? 'disetujui' : 'ditolak'))->success()->send();
        }

        if ($skipped !== []) {
            Notification::make()
                ->title(count($skipped).' data dilewati')
                ->body('Tidak dapat diputuskan pada tahap ini, atau kode dan limit belum ditetapkan: '.implode(', ', array_slice($skipped, 0, 3)).(count($skipped) > 3 ? ' dan lainnya' : ''))
                ->warning()
                ->send();
        }
    }

    /** The NOO's request; a NOO pending since before the queue is adopted on its old path. */
    private static function adopted(Register $register): OutletRequest
    {
        return app(OutletRequestEngine::class)->nooRequestFor($register)
            ?? throw OutletRequestRuleException::because('invalid_transition', 'Register sudah diproses sebelumnya.');
    }
}
