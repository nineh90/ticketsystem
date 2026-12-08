<?php

namespace App\Filament\Resources\Wiedervorlagen\Pages;

use App\Filament\Resources\Wiedervorlagen\WiedervorlageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWiedervorlagen extends ListRecords
{
    protected static string $resource = WiedervorlageResource::class;

    public function getSubheading(): ?string
    {
        return 'Woran du zu einem Datum erinnert werden willst. Fällige oben.';
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Wiedervorlage anlegen')
                ->modalHeading('Wiedervorlage anlegen'),
        ];
    }
}
