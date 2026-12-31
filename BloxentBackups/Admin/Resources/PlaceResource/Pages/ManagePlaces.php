<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Admin\Resources\PlaceResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Paymenter\Extensions\Others\BloxentBackups\Admin\Resources\PlaceResource;

class ManagePlaces extends ManageRecords
{
    protected static string $resource = PlaceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add a place')];
    }
}
