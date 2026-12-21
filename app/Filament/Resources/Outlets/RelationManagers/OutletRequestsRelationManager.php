<?php

namespace App\Filament\Resources\Outlets\RelationManagers;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Models\OutletRequest;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Requests on this customer the admin may see; decisions happen on the request page. */
class OutletRequestsRelationManager extends RelationManager
{
    protected static ?string $title = 'Pengajuan';

    protected static string $relationship = 'requests';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(Auth::user())->with(['requestedBy', 'detail']))
            ->columns([
                TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (OutletRequestType $state): string => $state->label()),
                TextColumn::make('detail.name')->label('Titik')->placeholder('Seluruh outlet'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OutletRequestStatus $state): string => $state->label())
                    ->color(fn (OutletRequestStatus $state): string => $state->color()),
                TextColumn::make('requestedBy.nama_lengkap')->label('Pengaju'),
                TextColumn::make('created_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('open')
                    ->label('Buka')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (OutletRequest $record): string => OutletRequestResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
