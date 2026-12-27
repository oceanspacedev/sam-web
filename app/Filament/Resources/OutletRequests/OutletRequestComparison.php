<?php

namespace App\Filament\Resources\OutletRequests;

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestType;
use App\Models\Cluster;
use App\Models\OutletRequest;
use App\Models\Region;
use App\Services\OutletRequests\ManualVisits;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class OutletRequestComparison
{
    private const LABELS = [
        'operational_status' => 'Status operasional',
        'name' => 'Nama toko / cabang',
        'nama_outlet' => 'Nama outlet',
        'nama_pemilik_outlet' => 'Pemilik',
        'nomer_tlp_outlet' => 'Telepon',
        'ktp_outlet' => 'KTP/NPWP',
        'alamat_outlet' => 'Alamat',
        'distric' => 'Distrik',
        'latlong' => 'Koordinat',
        'region_id' => 'Region',
        'cluster_id' => 'Cluster',
        'kode_outlet' => 'Kode outlet',
        'limit' => 'Limit',
        'closure_type' => 'Jenis penutupan',
        'reopen_on' => 'Rencana buka',
        'detail_ids' => 'Yang dibuka lagi',
        'visit_date' => 'Tanggal kunjungan',
        'check_in_time' => 'Jam datang',
        'check_out_time' => 'Jam pulang',
        'transaksi' => 'Transaksi',
        'laporan_visit' => 'Laporan',
        'with_owner' => 'Data pemilik',
    ];

    private const MEDIA_LABELS = [
        'poto_shop_sign' => 'Shop sign',
        'poto_depan' => 'Foto depan',
        'poto_kiri' => 'Foto kiri',
        'poto_kanan' => 'Foto kanan',
        'poto_ktp' => 'Foto KTP',
        'video' => 'Video',
    ];

    /** @return list<array{field: string, before: string, after: string, changed: bool}> */
    public static function rows(OutletRequest $request): array
    {
        $current = self::current($request);

        $changes = Arr::except($request->payload ?? [], [...OutletRequestType::FILE_FIELDS, 'evidence', 'utc_offset']);
        if (in_array($request->type, [OutletRequestType::ReopenDetail, OutletRequestType::ReopenOutlet], true)) {
            $changes['operational_status'] = OperationalStatus::Active->value;
            if ($request->type === OutletRequestType::ReopenOutlet) {
                $current['operational_status'] = $request->before['operational_status'] ?? null;
            }
        }

        if ($request->type === OutletRequestType::ResetDetail) {
            $changes = [...array_fill_keys(['alamat_outlet', 'latlong'], ''), ...array_filter($changes)];
        }

        // In the order of the labels: MySQL returns a JSON payload in an order of its own.
        return collect(array_replace(array_intersect_key(self::LABELS, $changes), $changes))
            ->map(function (mixed $value, string $key) use ($request, $current): array {
                $before = in_array($request->type, [OutletRequestType::Noo, OutletRequestType::ManualVisit], true) ? '—' : self::format($key, $current[$key] ?? null, $request);
                $after = self::format($key, $value, $request);

                return ['field' => self::LABELS[$key] ?? Str::headline($key), 'before' => $before, 'after' => $after, 'changed' => $before !== $after];
            })
            ->values()
            ->all();
    }

    /** @return list<array{field: string, label: string, before: string|null, after: string}> files the request proposes */
    public static function media(OutletRequest $request): array
    {
        $current = self::current($request);

        return collect(OutletRequestType::FILE_FIELDS)
            ->filter(fn (string $field): bool => filled($request->payload[$field] ?? null))
            ->map(fn (string $field): array => [
                'field' => $field,
                'label' => self::MEDIA_LABELS[$field],
                'before' => filled($current[$field] ?? null) && $current[$field] !== '-' ? $current[$field] : null,
                'after' => $request->payload[$field],
            ])
            ->values()
            ->all();
    }

    private static function current(OutletRequest $request): array
    {
        $before = $request->before ?? [];

        return [...Arr::except($before, ['detail', 'details']), ...($before['detail'] ?? [])];
    }

    private static function format(string $key, mixed $value, OutletRequest $request): string
    {
        if (blank($value)) {
            return '—';
        }

        $points = collect($request->before['details'] ?? [])->keyBy('id');

        return match ($key) {
            'operational_status' => OperationalStatus::tryFrom((string) $value)?->label() ?? '—',
            'region_id' => Region::withTrashed()->find($value)?->name ?? '#'.$value,
            'cluster_id' => Cluster::withTrashed()->find($value)?->name ?? '#'.$value,
            'limit' => number_format((float) $value, 0, ',', '.'),
            'closure_type' => $value === 'PERMANENT' ? 'Permanen' : 'Sementara',
            'visit_date' => Carbon::parse($value)->translatedFormat('l, j F Y'),
            'check_in_time', 'check_out_time' => $value.' '.ManualVisits::zoneName($request->payload),
            'transaksi' => $value === 'YES' ? 'Ada' : 'Tidak ada',
            'with_owner' => 'Ikut dikosongkan',
            'detail_ids' => collect($value)->map(fn ($id) => $points[$id]['name'] ?? 'Cabang #'.$id)->implode(', '),
            default => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value,
        };
    }
}
