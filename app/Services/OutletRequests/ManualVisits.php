<?php

namespace App\Services\OutletRequests;

use App\Enums\OutletRequestType;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\User;
use App\Models\Visit;
use App\Support\StorageDisk;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonTimeZone;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A visit that was made but could not be recorded at the outlet: no check-in,
 * or a check-in without its check-out. SAM was down, the phone failed, whatever
 * the cause. The superior judges it on the reason and the photos, and the
 * approval records it.
 */
class ManualVisits
{
    public const MAX_DAYS_BACK = 7;

    /** A phone's clock can run ahead, and a kept report is sent by itself. */
    private const CLOCK_AHEAD_MINUTES = 5;

    private const ZONE_NAMES = [420 => 'WIB', 480 => 'WITA', 540 => 'WIT'];

    /**
     * @param  array<string, mixed>  $proposal
     * @param  list<string>  $evidence
     * @param  CarbonInterface  $askedAt  when it was first reported: a correction is not late because of the wait
     */
    public function assertPossible(User $visitor, Outlet $outlet, OutletDetail $point, array $proposal, array $evidence, CarbonInterface $askedAt, ?OutletRequest $self = null): void
    {
        [$checkIn, $checkOut] = $this->times($proposal);

        $refusal = match (true) {
            $checkOut->isAfter(now()->addMinutes(self::CLOCK_AHEAD_MINUTES)) => ['check_out_time', 'Jam pulang belum lewat. Laporkan setelah kunjungan selesai.'],
            $checkIn->startOfDay()->lt($askedAt->copy()->startOfDay()->subDays(self::MAX_DAYS_BACK)) => ['visit_date', 'Visit Manual paling lama '.self::MAX_DAYS_BACK.' hari ke belakang.'],
            $this->photos($evidence) === [] => ['evidence', 'Foto bukti kunjungan wajib diisi.'],
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] => $refusal[1]]);
        }

        $this->unfinished($visitor->id, $outlet, $point->id, $proposal);

        $waiting = OutletRequest::query()->undecided()
            ->where('type', OutletRequestType::ManualVisit->value)
            ->whereKeyNot($self?->id)
            ->where('requested_by_id', $visitor->id)
            ->where('outlet_id', $outlet->id)
            ->where('payload->visit_date', $proposal['visit_date'])
            ->first();

        if ($waiting) {
            throw OutletRequestRuleException::because(
                'already_requested',
                'Visit Manual untuk outlet dan tanggal ini sudah dikirim dan masih menunggu persetujuan.',
                ['outlet_request_id' => $waiting->id],
                409,
            );
        }
    }

    /**
     * Called while the engine holds the lock of the sales, so no check-out comes in between.
     *
     * @return array<string, mixed> stored as the request's result
     */
    public function record(OutletRequest $request): array
    {
        [$checkIn, $checkOut] = $this->times($request->payload);
        $visit = $this->unfinished((int) $request->requested_by_id, $request->outlet, (int) $request->outlet_detail_id, $request->payload);
        $photos = $this->photos($request->evidence ?? []);

        $visit ??= new Visit([
            'tanggal_visit' => $checkIn->startOfDay(),
            'user_id' => $request->requested_by_id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $request->outlet_id,
            'outlet_detail_id' => $request->outlet_detail_id,
            'outlet_detail_snapshot' => $this->placeReported($request),
            'outlet_request_id' => $request->detail->undecidedSource()?->id,
            'tipe_visit' => 'EXTRACALL',
            'check_in_time' => $checkIn,
            'picture_visit_in' => $this->copyOf(array_shift($photos), 'visit-in'),
        ]);
        $visit->fill([
            'check_out_time' => $checkOut,
            'laporan_visit' => $request->payload['laporan_visit'],
            'transaksi' => $request->payload['transaksi'],
            'picture_visit_out' => $this->copyOf(array_shift($photos), 'visit-out'),
            'manual_request_id' => $request->id,
        ])->save();

        return ['outlet_id' => $request->outlet_id, 'outlet_detail_id' => $request->outlet_detail_id, 'visit_id' => $visit->id];
    }

    /**
     * The store as it was when the visit was reported: it may have moved before the decision.
     *
     * @return array<string, mixed>
     */
    private function placeReported(OutletRequest $request): array
    {
        return (clone $request->detail)->unsetRelations()
            ->forceFill(Arr::only($request->before['detail'] ?? [], OutletDetail::ARCHIVE_FIELDS))
            ->snapshot();
    }

    /** The visit of that day that still misses its check-out, if any. Refuses a day that has a finished one. */
    private function unfinished(int $visitorId, Outlet $outlet, int $pointId, array $proposal): ?Visit
    {
        [$checkIn, $checkOut] = $this->times($proposal);
        $visit = Visit::query()
            ->where('user_id', $visitorId)
            ->where('visitable_type', Outlet::class)
            ->where('visitable_id', $outlet->id)
            ->whereBetween('tanggal_visit', [$checkIn->startOfDay(), $checkIn->endOfDay()])
            ->orderByRaw('check_out_time is null')
            ->first();

        if ($visit?->check_out_time) {
            throw OutletRequestRuleException::because('already_visited', 'Visit ke outlet ini pada tanggal itu sudah tercatat.', ['visit_id' => $visit->id]);
        }

        if ($visit?->outlet_detail_id && (int) $visit->outlet_detail_id !== $pointId) {
            throw OutletRequestRuleException::because(
                'other_point_visited',
                'Hari itu sudah ada check-in di '.($visit->outlet_detail_snapshot['name'] ?? 'cabang lain').' untuk outlet ini. Laporkan jam pulangnya untuk tempat itu.',
                ['visit_id' => $visit->id, 'outlet_detail_id' => $visit->outlet_detail_id],
            );
        }

        if ($visit?->check_in_time?->gte($checkOut)) {
            throw ValidationException::withMessages([
                'check_out_time' => 'Check-in sudah tercatat jam '.$visit->check_in_time->setTimezone(self::zone($proposal))->format('H.i').'. Jam pulang harus setelahnya.',
            ]);
        }

        return $visit;
    }

    /** WIB, WITA or WIT: the zone the reported times are in. */
    public static function zoneName(array $proposal): string
    {
        $zone = self::zone($proposal);

        return self::ZONE_NAMES[(int) ($zone->getOffset(now()) / 60)] ?? 'UTC'.now($zone)->format('P');
    }

    /** The visitor reads the times off a phone, which follows the zone of the outlet and not SAM's. */
    private static function zone(array $proposal): CarbonTimeZone
    {
        return isset($proposal['utc_offset'])
            ? CarbonTimeZone::createFromMinuteOffset((int) $proposal['utc_offset'])
            : CarbonTimeZone::create(config('app.timezone'));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} in SAM's own zone, as every visit is stored */
    private function times(array $proposal): array
    {
        return array_map(
            fn (string $field): CarbonImmutable => CarbonImmutable::createFromFormat('Y-m-d H:i', $proposal['visit_date'].' '.$proposal[$field], self::zone($proposal))
                ->startOfMinute()
                ->setTimezone(config('app.timezone')),
            ['check_in_time', 'check_out_time'],
        );
    }

    /**
     * @param  list<string>  $evidence
     * @return list<string>
     */
    private function photos(array $evidence): array
    {
        return array_values(array_filter($evidence, fn (string $path): bool => ! Str::endsWith(strtolower($path), '.pdf')));
    }

    /** A copy: the visit removes its photos when they are replaced, the request keeps its evidence. */
    private function copyOf(?string $photo, string $directory): ?string
    {
        if ($photo === null) {
            return null;
        }

        $copy = $directory.'/'.basename($photo);

        // A photo that cannot be read must not keep the visit from being recorded: the request still shows it.
        return rescue(fn (): bool => Storage::disk(StorageDisk::default())->copy($photo, $copy), false) ? $copy : null;
    }
}
