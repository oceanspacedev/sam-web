<?php

namespace App\Filament\Resources\Outlets\RelationManagers;

use App\Enums\OperationalStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** The customer's points the admin covers. Points change only through Pengajuan Outlet. */
class DetailsRelationManager extends RelationManager
{
    protected static ?string $title = 'Titik / Gerai';

    protected static string $relationship = 'details';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(Auth::user())->with(['region', 'cluster']))
            ->columns([
                TextColumn::make('name')->label('Nama Titik')->searchable(),
                TextColumn::make('operational_status')
                    ->label('Status Operasional')
                    ->badge()
                    ->formatStateUsing(fn (OperationalStatus $state): string => $state->label())
                    ->color(fn (OperationalStatus $state): string => $state->color()),
                TextColumn::make('alamat_outlet')->label('Alamat')->limit(60)->wrap(),
                TextColumn::make('distric')->label('Distrik')->toggleable(),
                TextColumn::make('latlong')->label('GPS')->placeholder('Belum ada'),
                TextColumn::make('radius')->label('Radius (m)')->placeholder('Bawaan'),
                TextColumn::make('region.name')->label('Region'),
                TextColumn::make('cluster.name')->label('Cluster'),
                TextColumn::make('limit')->label('Limit Titik')->numeric()->placeholder('-'),
            ])
            ->defaultSort('id');
    }
}
