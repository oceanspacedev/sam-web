<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Edit pages reload their record on every request while the form keeps what
 * was shown. The placement shown when the form was filled is remembered and
 * made the record's original before saving, so the model's guarded save
 * (PlanVisitWriteLock::assertCurrentPlacement, under the sales lock) refuses
 * a save when another request changed that placement meanwhile.
 */
trait GuardsStalePlacement
{
    /** @var array<string, mixed> */
    public array $loadedPlacement = [];

    /**
     * @return array<int, string>
     */
    abstract protected function placementColumns(): array;

    protected function afterFill(): void
    {
        $this->rememberLoadedPlacement();
    }

    protected function afterSave(): void
    {
        $this->rememberLoadedPlacement();
    }

    protected function rememberLoadedPlacement(): void
    {
        $this->loadedPlacement = Arr::only($this->getRecord()->getRawOriginal(), $this->placementColumns());
    }

    protected function applyLoadedPlacement(Model $record): void
    {
        if ($this->loadedPlacement !== []) {
            $record->setRawAttributes(array_merge($record->getRawOriginal(), $this->loadedPlacement), true);
        }
    }
}
