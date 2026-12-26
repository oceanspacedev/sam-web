<?php

namespace App\Filament\Resources\Outlets\RelationManagers;

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Filament\Resources\Outlets\OutletResource;
use App\Models\OutletDetail;
use App\Services\OutletRequests\OutletWriter;
use App\Support\StorageDisk;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DetailsRelationManager extends RelationManager
{
    protected static ?string $title = 'Titik / Gerai';

    protected static string $relationship = 'details';

    private const MEDIA = [
        'poto_shop_sign' => 'Foto Tanda Toko',
        'poto_depan' => 'Foto Depan',
        'poto_kiri' => 'Foto Kiri',
        'poto_kanan' => 'Foto Kanan',
        'video' => 'Video',
    ];

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(Auth::user())->with(['region', 'cluster', 'sourceRequest']))
            ->columns([
                TextColumn::make('name')->label('Nama Titik')->searchable(),
                TextColumn::make('operational_status')
                    ->label('Status Operasional')
                    ->badge()
                    ->formatStateUsing(fn (OperationalStatus $state): string => $state->label())
                    ->color(fn (OperationalStatus $state): string => $state->color()),
                TextColumn::make('approval')
                    ->label('Persetujuan')
                    ->badge()
                    ->state(fn (OutletDetail $record): ?OutletRequestStatus => $record->approvalStatus())
                    ->formatStateUsing(fn (OutletRequestStatus $state): string => $state->label())
                    ->color(fn (OutletRequestStatus $state): string => $state->color())
                    ->placeholder('Resmi'),
                TextColumn::make('alamat_outlet')->label('Alamat')->limit(60)->wrap(),
                TextColumn::make('distric')->label('Distrik')->toggleable(),
                TextColumn::make('latlong')->label('GPS')->placeholder('Belum ada'),
                TextColumn::make('radius')->label('Radius')->formatStateUsing(OutletResource::radiusText(...)),
                TextColumn::make('region.name')->label('Region'),
                TextColumn::make('cluster.name')->label('Cluster'),
                TextColumn::make('status_reason')->label('Alasan Status')->placeholder('-')->wrap()->toggleable(),
                TextColumn::make('reopen_on')->label('Perkiraan Buka')->date('d M Y')->placeholder('-')->toggleable(),
                ...array_map(fn (string $field, string $label): TextColumn => TextColumn::make($field)
                    ->label($label)
                    ->state(fn (OutletDetail $record): ?string => in_array($record->{$field}, [null, '', '-', '0'], true) ? null : $record->{$field})
                    ->formatStateUsing(fn (): string => $field === 'video' ? 'VIDEO' : 'FOTO')
                    ->url(fn (?string $state): ?string => $state ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->placeholder('-')
                    ->color('primary'), array_keys(self::MEDIA), self::MEDIA),
            ])
            ->recordActions([
                Action::make('radius')
                    ->label('Ubah Radius')
                    ->icon('heroicon-o-map-pin')
                    ->authorize(fn (): bool => Auth::user()->can('update', $this->getOwnerRecord()))
                    ->modalHeading(fn (OutletDetail $record): string => 'Radius check-in '.$record->name)
                    ->modalWidth('md')
                    ->fillForm(fn (OutletDetail $record): array => $record->only('radius'))
                    ->schema([OutletResource::radiusInput()])
                    ->action(function (OutletDetail $record, array $data): void {
                        DB::transaction(fn () => app(OutletWriter::class)->setRadius(
                            OutletDetail::query()->lockForUpdate()->findOrFail($record->id),
                            (int) $data['radius'],
                            Auth::user(),
                        ));
                    })
                    ->successNotificationTitle('Radius disimpan'),
            ])
            ->defaultSort('id');
    }
}
