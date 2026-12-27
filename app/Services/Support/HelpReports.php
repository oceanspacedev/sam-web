<?php

namespace App\Services\Support;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Models\OutletRequest;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Every report of the help menu in one list, newest first. */
class HelpReports
{
    private const REQUEST_RELATIONS = ['requestedBy.role', 'requestedBy.badanUsahas', 'outlet', 'register', 'allSteps'];

    private const TICKET_RELATIONS = ['user.role', 'user.badanUsahas'];

    /** @return LengthAwarePaginator<int, HelpReport> */
    public function of(User $reporter, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->page($this->all()->where('user_id', $reporter->id), $page, $perPage);
    }

    /**
     * @param  list<string>|null  $refs  only these, when given
     * @return array{page: LengthAwarePaginator<int, HelpReport>, counts: array<string, int>}
     */
    public function search(?string $words, ?string $status, ?array $refs, int $page, int $perPage): array
    {
        $found = $this->all($words)->when($refs !== null, fn (Builder $all) => $all->where(function (Builder $listed) use ($refs): void {
            $listed->whereRaw('1 = 0');

            foreach (collect($refs)->map(HelpReport::parseRef(...))->filter()->groupBy(0) as $kind => $known) {
                $listed->orWhere(fn (Builder $same) => $same->where('kind', $kind)->whereIn('id', $known->pluck(1)));
            }
        }));
        $counts = (clone $found)->select('code', DB::raw('count(*) as total'))->groupBy('code')->pluck('total', 'code');

        return [
            'page' => $this->page($found->when($status, fn (Builder $all) => $all->where('code', $status)), $page, $perPage),
            'counts' => collect(HelpReport::STATUSES)->mapWithKeys(fn (string $code): array => [$code => (int) ($counts[$code] ?? 0)])->all(),
        ];
    }

    public function find(string $ref): ?HelpReport
    {
        [$kind, $id] = HelpReport::parseRef($ref) ?? [null, null];

        $record = match ($kind) {
            HelpReport::REQUEST => OutletRequest::query()->with([...self::REQUEST_RELATIONS, 'events'])
                ->whereIn('type', $this->types())->where('status', '!=', OutletRequestStatus::Draft)->find($id),
            HelpReport::TICKET => SupportTicket::query()->with([...self::TICKET_RELATIONS, 'messages'])->find($id),
            default => null,
        };

        return $record ? HelpReport::of($record) : null;
    }

    private function all(?string $words = null): Builder
    {
        $like = '%'.addcslashes((string) $words, '\\%_').'%';
        $ref = HelpReport::parseRef((string) $words);

        $requests = DB::table('outlet_requests')
            ->leftJoin('outlets', 'outlets.id', '=', 'outlet_requests.outlet_id')
            ->leftJoin('users', 'users.id', '=', 'outlet_requests.requested_by_id')
            ->whereIn('outlet_requests.type', $this->types())
            ->where('outlet_requests.status', '!=', OutletRequestStatus::Draft->value)
            ->when(filled($words), fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereLike('outlets.nama_outlet', $like)
                ->orWhereLike('outlets.kode_outlet', $like)
                ->orWhereLike('users.nama_lengkap', $like)
                ->when(($ref[0] ?? null) === HelpReport::REQUEST, fn (Builder $query) => $query->orWhere('outlet_requests.id', $ref[1]))))
            ->select('outlet_requests.id', 'outlet_requests.created_at', 'outlet_requests.requested_by_id as user_id')
            ->selectRaw("'".HelpReport::REQUEST."' as kind")
            ->selectRaw(self::codeOf('outlet_requests.status', HelpReport::REQUEST_STATUSES).' as code');

        $tickets = DB::table('support_tickets')
            ->when(filled($words), fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereLike('support_tickets.title', $like)
                ->orWhereLike('support_tickets.reporter_name', $like)
                ->when(($ref[0] ?? null) === HelpReport::TICKET, fn (Builder $query) => $query->orWhere('support_tickets.id', $ref[1]))))
            ->select('support_tickets.id', 'support_tickets.created_at', 'support_tickets.user_id')
            ->selectRaw("'".HelpReport::TICKET."' as kind")
            ->selectRaw(self::codeOf('support_tickets.status', HelpReport::TICKET_STATUSES).' as code');

        return DB::query()->fromSub($requests->unionAll($tickets), 'help_reports');
    }

    /** @return LengthAwarePaginator<int, HelpReport> */
    private function page(Builder $reports, int $page, int $perPage): LengthAwarePaginator
    {
        $rows = $reports->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, page: $page);
        $ids = fn (string $kind) => $rows->getCollection()->where('kind', $kind)->pluck('id');
        $records = [
            HelpReport::REQUEST => OutletRequest::query()->with(self::REQUEST_RELATIONS)->findMany($ids(HelpReport::REQUEST))->keyBy('id'),
            HelpReport::TICKET => SupportTicket::query()->with(self::TICKET_RELATIONS)->findMany($ids(HelpReport::TICKET))->keyBy('id'),
        ];

        return $rows->setCollection($rows->getCollection()->map(fn (object $row): HelpReport => HelpReport::of($records[$row->kind][$row->id])));
    }

    /** @return list<string> */
    private function types(): array
    {
        return collect(OutletRequestType::cases())->filter->isHelpReport()->map->value->values()->all();
    }

    /** @param  array<string, string>  $codes  status => code */
    private static function codeOf(string $column, array $codes): string
    {
        return 'case '.$column.' '.collect($codes)->map(fn (string $code, string $status): string => "when '{$status}' then '{$code}'")->implode(' ').' end';
    }
}
