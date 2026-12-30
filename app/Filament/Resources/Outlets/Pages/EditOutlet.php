<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Filament\Resources\Outlets\OutletResource;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Services\OutletRequests\OutletWriter;
use App\Services\OutletRequests\PlanFollowUp;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditOutlet extends EditRecord
{
    protected static string $resource = OutletResource::class;

    /** @var array<string, mixed> the values this form opened with, to tell what was changed in it */
    #[Locked]
    public array $shown = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (['poto_ktp', ...OutletDetail::MEDIA_FIELDS] as $field) {
            // Old rows hold a word such as "kosong" or "-" instead of a file, which would block the upload box.
            $data[$field] = str_contains((string) ($data[$field] ?? ''), '.') ? $data[$field] : null;
        }

        $this->shown = Arr::only($data, Outlet::CHANGE_ARCHIVE_FIELDS);

        return $data;
    }

    /** Writes only what was changed in this form: a photo or GPS a sales sent in the meantime stays. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $changed = array_filter(
            Arr::except($data, 'radius'),
            fn (mixed $value, string $field): bool => (string) $value !== (string) ($this->shown[$field] ?? ''),
            ARRAY_FILTER_USE_BOTH,
        );

        try {
            DB::transaction(function () use ($record, $data, $changed): void {
                $outlet = Outlet::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                app(OutletWriter::class)->updateMaster(
                    $outlet,
                    $changed,
                    Auth::user(),
                    action: OutletChangeArchive::ACTION_UPDATE,
                    meta: ['path' => 'admin'],
                );

                if (isset($data['radius'])) {
                    app(OutletWriter::class)->setRadius($outlet->primaryDetail()->firstOrFail(), (int) $data['radius'], Auth::user());
                }

                if (Arr::hasAny($changed, ['divisi_id', 'region_id', 'cluster_id'])) {
                    app(PlanFollowUp::class)->syncOutlet($outlet);
                }
            });
        } catch (OutletRequestRuleException $refusal) {
            throw ValidationException::withMessages(['data.kode_outlet' => $refusal->getMessage()]);
        }

        $this->shown = [...$this->shown, ...$changed];

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
