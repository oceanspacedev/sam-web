<?php

namespace App\Filament\Resources\OutletRequests\Pages;

use App\Enums\OutletRequestStatus;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Models\OutletRequest;
use App\Models\User;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListOutletRequests extends ListRecords
{
    protected static string $resource = OutletRequestResource::class;

    public function getTabs(): array
    {
        /** @var User $user */
        $user = Auth::user();

        return [
            'inbox' => Tab::make('Perlu keputusan saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->awaitingDecisionBy($user)),
            'mine' => Tab::make('Pengajuan saya')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('outlet_requests.requested_by_id', $user->id)),
            'open' => Tab::make('Berjalan')
                ->modifyQueryUsing(fn (Builder $query) => $query->open()),
            'all' => Tab::make('Semua'),
            ...(OutletRequestResource::isAdmin() ? [
                'stuck' => Tab::make('Kendala')
                    ->modifyQueryUsing(fn (Builder $query) => $query->whereKey($this->stuckIds())),
            ] : []),
        ];
    }

    /** @return list<int> pending requests nobody can decide now */
    private function stuckIds(): array
    {
        return OutletRequest::query()
            ->with('allSteps')
            ->where('status', OutletRequestStatus::Pending->value)
            ->get()
            ->filter(fn (OutletRequest $request): bool => OutletRequestResource::isStuck($request))
            ->modelKeys();
    }
}
