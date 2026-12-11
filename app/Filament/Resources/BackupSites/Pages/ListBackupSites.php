<?php

namespace App\Filament\Resources\BackupSites\Pages;

use App\Backups\BackupSettings;
use App\Filament\Pages\BackupStorage;
use App\Filament\Resources\BackupSites\BackupSiteResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBackupSites extends ListRecords
{
    protected static string $resource = BackupSiteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('storage')
                ->label(BackupSettings::configured() ? __('Backup storage') : __('Set up backup storage first'))
                ->color(BackupSettings::configured() ? 'gray' : 'warning')
                ->url(BackupStorage::getUrl())
                ->visible(fn () => BackupStorage::canAccess()),
            CreateAction::make(),
        ];
    }
}
