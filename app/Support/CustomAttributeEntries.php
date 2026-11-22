<?php

namespace App\Support;

use App\Filament\Infolists\Components\StorageImageEntry;
use App\Models\RegisterAttribute;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;

/**
 * Renders presented custom attribute values (RegisterAttributeService::present)
 * for the admin panel: infolist entries for register/outlet detail pages and
 * short lines for table columns.
 */
class CustomAttributeEntries
{
    /**
     * Native infolist entries: text values in a two-column grid, images as
     * thumbnails below.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<int, Grid>
     */
    public static function infolist(array $items): array
    {
        [$images, $texts] = collect($items)->partition(fn (array $item): bool => $item['type'] === RegisterAttribute::TYPE_IMAGE);

        $grids = [];

        if ($texts->isNotEmpty()) {
            $grids[] = Grid::make(['default' => 1, 'md' => 2])
                ->schema($texts->map(fn (array $item): TextEntry => TextEntry::make('custom_attribute_'.$item['key'])
                    ->label($item['label'])
                    ->state($item['display_value'])
                    ->placeholder('-'))
                    ->values()
                    ->all());
        }

        if ($images->isNotEmpty()) {
            $grids[] = Grid::make(['default' => 1, 'md' => 2])
                ->schema($images->map(fn (array $item): StorageImageEntry => StorageImageEntry::make('custom_attribute_'.$item['key'])
                    ->label($item['label'])
                    ->state(filled($item['value']) ? (string) $item['value'] : null)
                    ->placeholder('-'))
                    ->values()
                    ->all());
        }

        return $grids;
    }

    /**
     * "Label: value" lines for a table column; images show as "Ada".
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    public static function lines(array $items): array
    {
        return collect($items)
            ->map(fn (array $item): string => $item['label'].': '.($item['type'] === RegisterAttribute::TYPE_IMAGE ? 'Ada' : $item['display_value']))
            ->values()
            ->all();
    }
}
