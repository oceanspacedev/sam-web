<?php

namespace App\Filament\Resources\Outlets;

use App\Exceptions\Api\ApiException;
use App\Filament\Resources\OutletRequests\OutletRequestActions;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\User;
use App\Services\OutletRequests\OutletMaintenance;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Reset and restore from SAM Web, through the same OutletMaintenance the API
 * uses: a reset clears one point the admin covers (a single-point customer
 * keeps its master archive), never reopens it, and keeps the yearly limits;
 * a master archive is restored only by someone who covers every point.
 */
class OutletMaintenanceActions
{
    public static function reset(bool $locationOnly): Action
    {
        return Action::make($locationOnly ? 'resetLocation' : 'reset')
            ->label($locationOnly ? 'Reset Lokasi' : 'Reset Data')
            ->icon($locationOnly ? 'heroicon-o-map-pin' : 'heroicon-o-building-storefront')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription($locationOnly
                ? 'Alamat, GPS, dan foto titik dikosongkan agar diambil ulang. Status operasional tidak berubah.'
                : 'Alamat, GPS, dan foto titik dikosongkan; pada outlet satu titik, data pemilik juga. Status operasional tidak berubah.')
            ->authorize(fn (Outlet $record): bool => Gate::allows($locationOnly ? 'resetLocation' : 'reset', $record))
            ->schema(fn (Outlet $record): array => self::points($record)->count() > 1 ? [
                Select::make('outlet_detail_id')
                    ->label('Titik')
                    ->options(self::points($record)->mapWithKeys(fn (OutletDetail $point): array => [$point->id => $point->name.' — '.$point->alamat_outlet])->all())
                    ->required(),
            ] : [])
            ->action(fn (Outlet $record, array $data, Action $action) => OutletRequestActions::run($action, function () use ($record, $data, $locationOnly): void {
                self::resetOne($record, $data['outlet_detail_id'] ?? null, $locationOnly);

                Notification::make()->title($locationOnly ? 'Lokasi titik direset' : 'Data titik direset')->success()->send();
            }));
    }

    /** Bulk reset: an outlet where the admin covers several points is skipped (choose the point on its page). */
    public static function bulkReset(bool $locationOnly): BulkAction
    {
        return BulkAction::make($locationOnly ? 'resetLocation' : 'reset')
            ->label($locationOnly ? 'Reset Lokasi Outlet' : 'Reset Data Outlet')
            ->icon($locationOnly ? 'heroicon-o-map-pin' : 'heroicon-o-building-storefront')
            ->requiresConfirmation()
            ->authorize(fn (): bool => Gate::allows($locationOnly ? 'ResetLocation:Outlet' : 'Reset:Outlet'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($locationOnly): void {
                $done = 0;
                $errors = [];

                foreach ($records as $outlet) {
                    try {
                        self::resetOne($outlet, null, $locationOnly);
                        $done++;
                    } catch (ApiException|ValidationException $refusal) {
                        $errors[] = $outlet->kode_outlet.': '.($refusal instanceof ValidationException ? collect($refusal->errors())->flatten()->first() : $refusal->getMessage());
                    }
                }

                if ($done > 0) {
                    Notification::make()->title("{$done} outlet direset")->success()->send();
                }

                if ($errors !== []) {
                    Notification::make()->title(count($errors).' outlet dilewati')->body(implode("\n", array_slice($errors, 0, 3)))->danger()->persistent()->send();
                }
            });
    }

    public static function restore(Closure $owner): Action
    {
        return Action::make('restore')
            ->label('Restore')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('Restore data outlet dari arsip?')
            ->modalDescription('Nilai lama di arsip ini dikembalikan. Perubahan dari pengajuan yang disetujui tidak dapat dipulihkan langsung.')
            ->visible(fn (OutletChangeArchive $record): bool => blank($record->restored_at)
                && in_array($record->action, OutletMaintenance::RESTORABLE_ACTIONS, true)
                && (Gate::allows('Reset:Outlet') || Gate::allows('Update:Outlet')))
            ->action(fn (OutletChangeArchive $record, Action $action) => OutletRequestActions::run($action, function () use ($record, $owner): void {
                $user = self::user();

                DB::transaction(function () use ($record, $owner, $user): void {
                    $outlet = Outlet::query()->whereKey($owner()->getKey())->lockForUpdate()->firstOrFail();
                    $archive = OutletChangeArchive::query()->whereKey($record->getKey())->where('outlet_id', $outlet->id)->lockForUpdate()->firstOrFail();

                    $allowed = $archive->outlet_detail_id === null
                        ? $outlet->isWhollyCoveredBy($user)
                        : $outlet->details()->visibleTo($user)->whereKey($archive->outlet_detail_id)->exists();

                    if (! $allowed) {
                        throw ValidationException::withMessages(['restore' => $archive->outlet_detail_id === null
                            ? 'Memulihkan arsip master memerlukan akses ke semua titik outlet ini.'
                            : 'Titik arsip ini di luar akses Anda.']);
                    }

                    app(OutletMaintenance::class)->restore($outlet, $archive, $user, ['path' => 'admin']);
                });

                Notification::make()->title('Data outlet direstore dari arsip')->success()->send();
            }));
    }

    /** Archives of points the user covers; master archives only with the primary point. */
    public static function visibleArchives(Builder $query, Outlet $outlet): Builder
    {
        $points = self::points($outlet)->modelKeys();
        $seesPrimary = in_array((int) $outlet->details()->min('id'), $points, true);

        return $query->where(fn (Builder $archives) => $archives
            ->whereIn('outlet_detail_id', $points)
            ->when($seesPrimary, fn (Builder $archives) => $archives->orWhereNull('outlet_detail_id')));
    }

    private static function resetOne(Outlet $outlet, ?int $detailId, bool $locationOnly): void
    {
        $user = self::user();

        DB::transaction(function () use ($outlet, $detailId, $locationOnly, $user): void {
            $locked = Outlet::query()->whereKey($outlet->getKey())->lockForUpdate()->firstOrFail();
            $point = OutletMaintenance::pointFor($locked->details()->visibleTo($user)->lockForUpdate()->get(), $detailId);

            app(OutletMaintenance::class)->reset($locked, $point, $user, $locationOnly, ['path' => 'admin']);
        });
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, OutletDetail> */
    private static function points(Outlet $outlet): \Illuminate\Database\Eloquent\Collection
    {
        return $outlet->details()->visibleTo(self::user())->get();
    }

    private static function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
