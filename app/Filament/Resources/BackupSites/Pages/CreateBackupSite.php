<?php

namespace App\Filament\Resources\BackupSites\Pages;

use App\Filament\Resources\BackupSites\BackupSiteResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBackupSite extends CreateRecord
{
    protected static string $resource = BackupSiteResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
