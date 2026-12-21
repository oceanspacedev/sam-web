<?php

namespace App\Filament\Exports;

use App\Filament\Resources\Outlets\OutletResource;
use App\Models\Outlet;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Models\Export;

class OutletExporter extends BaseExporter
{
    protected static ?string $model = Outlet::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('badanusaha.name')->label('Badan Usaha'),
            ExportColumn::make('divisi.name')->label('Divisi'),
            ExportColumn::make('point_region')->label('Region')->state(self::point('region.name')),
            ExportColumn::make('point_cluster')->label('Cluster')->state(self::point('cluster.name')),
            ExportColumn::make('kode_outlet')
                ->formatStateUsing(fn ($state): string => static::textValue($state))
                ->label('Kode Outlet'),
            ExportColumn::make('nama_outlet')->label('Nama Outlet'),
            ExportColumn::make('point_name')->label('Gerai')->state(self::point('name')),
            ExportColumn::make('alamat_outlet')->label('Alamat Outlet')->state(self::point('alamat_outlet')),
            ExportColumn::make('distric')->label('Distrik')->state(self::point('distric')),
            ExportColumn::make('status_outlet')->label('Status Outlet'),
            ExportColumn::make('radius')->label('Radius')->state(self::point('radius')),
            ExportColumn::make('limit')->label('Limit'),
            ExportColumn::make('latlong')
                ->state(self::point('latlong'))
                ->formatStateUsing(fn ($state) => static::mapLinkFromLatLong($state))
                ->label('Latlong'),
            ExportColumn::make('nama_pemilik_outlet')->label('Nama Pemilik Outlet'),
            ExportColumn::make('nomer_tlp_outlet')->label('Nomor Telepon Outlet'),
            ExportColumn::make('created_at')
                ->formatStateUsing(function ($state) {
                    return Carbon::parse($state)->format('d M Y');
                })
                ->label('Tanggal Registrasi'),
            ExportColumn::make('poto_shop_sign')
                ->state(self::point('poto_shop_sign'))
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Foto Shop Sign'),
            ExportColumn::make('poto_depan')
                ->state(self::point('poto_depan'))
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Foto Depan'),
            ExportColumn::make('poto_kiri')
                ->state(self::point('poto_kiri'))
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Foto Kiri'),
            ExportColumn::make('poto_kanan')
                ->state(self::point('poto_kanan'))
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Foto Kanan'),
            ExportColumn::make('poto_ktp')
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Foto KTP'),
            ExportColumn::make('video')
                ->state(self::point('video'))
                ->formatStateUsing(fn ($state) => static::storageImageFormula($state))
                ->label('Video'),
            ExportColumn::make('updated_at')
                ->formatStateUsing(function ($state) {
                    return Carbon::parse($state)->format('d M Y');
                })
                ->label('Diperbaharui pada'),
        ];
    }

    /**
     * Physical data of the point the exporting user sees (the export job runs
     * as that user), never the master's mirror of a point outside their scope.
     */
    private static function point(string $path): Closure
    {
        return fn (Outlet $record): mixed => data_get(OutletResource::shownPoint($record), $path);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Ekspor data outlet Anda telah selesai. Sebanyak '.number_format($export->successful_rows).' '.str('baris')->plural($export->successful_rows).' berhasil diekspor.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' Namun, '.number_format($failedRowsCount).' '.str('baris')->plural($failedRowsCount).' gagal diekspor.';
        }

        return $body;
    }
}
