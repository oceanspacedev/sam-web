<?php

namespace App\Filament\Resources\Outlets\RelationManagers;

use App\Enums\OutletRequestStatus;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Models\OutletObservation;
use App\Support\StorageDisk;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * "Toko tutup saat dikunjungi" notes on the points the admin covers, with the
 * closure request that followed, if any. A note never closes a point itself.
 */
class ObservationsRelationManager extends RelationManager
{
    protected static ?string $title = 'Catatan Kunjungan';

    protected static string $relationship = 'observations';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->whereHas('detail', fn (Builder $points) => $points->visibleTo(Auth::user()))
                ->with(['detail:id,name', 'user:id,nama_lengkap', 'followUpRequest']))
            ->columns([
                TextColumn::make('created_at')->label('Waktu')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('detail.name')->label('Gerai'),
                TextColumn::make('user.nama_lengkap')->label('Oleh')->placeholder('-'),
                TextColumn::make('reason')->label('Catatan')->wrap()->limit(120),
                TextColumn::make('latlong')
                    ->label('Lokasi')
                    ->formatStateUsing(fn (): string => 'LOKASI')
                    ->url(fn (?string $state): ?string => $state ? 'https://www.google.com/maps/place/'.$state : null, shouldOpenInNewTab: true)
                    ->placeholder('-')
                    ->color('primary'),
                TextColumn::make('evidence')
                    ->label('Bukti')
                    ->state(fn (OutletObservation $record): array => $record->evidence ?? [])
                    ->formatStateUsing(fn (string $state): HtmlString => new HtmlString('<a href="'.e(StorageDisk::url($state)).'" target="_blank" class="text-primary-600 hover:underline">'.e(basename($state)).'</a>'))
                    ->html()
                    ->listWithLineBreaks()
                    ->placeholder('-'),
                TextColumn::make('followUpRequest.status')
                    ->label('Tindak Lanjut')
                    ->badge()
                    ->formatStateUsing(fn (OutletObservation $record, OutletRequestStatus $state): string => $record->followUpRequest->type->label().' · '.$state->label())
                    ->color(fn (OutletRequestStatus $state): string => $state->color())
                    ->url(fn (OutletObservation $record): ?string => $record->followUpRequest && Gate::allows('view', $record->followUpRequest)
                        ? OutletRequestResource::getUrl('view', ['record' => $record->followUpRequest])
                        : null)
                    ->placeholder('Belum ada'),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
