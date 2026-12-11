<?php

namespace App\Filament\Resources\BackupSites\Pages;

use App\Filament\Resources\BackupSites\BackupSiteResource;
use App\Filament\Resources\BackupSites\Support\BackupActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewBackupSite extends ViewRecord
{
    protected static string $resource = BackupSiteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            BackupActions::backupNow(),
            EditAction::make(),
            BackupActions::repositoryPassword(),
            BackupActions::deleteSite(),
        ];
    }
}
