<?php

namespace App\Filament\Resources\BackupSites;

use App\Filament\Resources\BackupSites\Pages\CreateBackupSite;
use App\Filament\Resources\BackupSites\Pages\EditBackupSite;
use App\Filament\Resources\BackupSites\Pages\ListBackupSites;
use App\Filament\Resources\BackupSites\Pages\ViewBackupSite;
use App\Filament\Resources\BackupSites\RelationManagers\FindingsRelationManager;
use App\Filament\Resources\BackupSites\RelationManagers\RestoresRelationManager;
use App\Filament\Resources\BackupSites\RelationManagers\RunsRelationManager;
use App\Filament\Resources\BackupSites\Schemas\BackupSiteForm;
use App\Filament\Resources\BackupSites\Schemas\BackupSiteInfolist;
use App\Filament\Resources\BackupSites\Tables\BackupSitesTable;
use App\Models\BackupSite;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class BackupSiteResource extends Resource
{
    protected static ?string $model = BackupSite::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Backups';

    protected static ?string $modelLabel = 'backup site';

    protected static ?string $pluralModelLabel = 'backup sites';

    protected static ?string $slug = 'backups';

    protected static ?int $navigationSort = 5;

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record?->name;
    }

    public static function getNavigationLabel(): string
    {
        return __(static::$navigationLabel ?? parent::getNavigationLabel());
    }

    public static function getModelLabel(): string
    {
        return __(static::$modelLabel ?? parent::getModelLabel());
    }

    public static function getPluralModelLabel(): string
    {
        return __(static::$pluralModelLabel ?? parent::getPluralModelLabel());
    }

    public static function form(Schema $schema): Schema
    {
        return BackupSiteForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return BackupSiteInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BackupSitesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RunsRelationManager::class,
            FindingsRelationManager::class,
            RestoresRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBackupSites::route('/'),
            'create' => CreateBackupSite::route('/create'),
            'view' => ViewBackupSite::route('/{record}'),
            'edit' => EditBackupSite::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canManageContracts() ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->canManageContracts() ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->canAdminister() ?? false;
    }

    public static function canDeleteAny(): bool
    {
        return false; // one at a time, through the page, which asks about the Storage Box
    }
}
