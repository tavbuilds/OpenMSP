<?php

namespace App\Filament\Resources\BackupSites\Tables;

use App\Enums\BackupStatus;
use App\Filament\Resources\BackupSites\BackupSiteResource;
use App\Filament\Resources\BackupSites\Support\BackupActions;
use App\Models\BackupSite;
use App\Support\Breakpoints;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class BackupSitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->recordUrl(fn (BackupSite $record) => BackupSiteResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable()->weight('bold')
                    ->description(fn (BackupSite $record) => $record->url),
                TextColumn::make('company.name')->label(__('Customer'))->placeholder(__('Internal'))->searchable()->visibleFrom(Breakpoints::COLUMN_SECONDARY),
                TextColumn::make('last_status')->label(__('Last backup'))->badge()->placeholder(__('Not run yet')),
                TextColumn::make('last_run_at')->label(__('Last run'))->since()->sortable()->placeholder(__('—'))
                    ->tooltip(fn (BackupSite $record) => $record->last_run_at?->format('Y-m-d H:i')),
                TextColumn::make('findings')
                    ->label(__('Findings'))
                    ->state(fn (BackupSite $record): int => $record->openFindingsCount())
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'success'),
                TextColumn::make('updates')
                    ->label(__('Updates'))
                    ->state(fn (BackupSite $record): int => $record->updatesNeededCount())
                    ->badge()
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? (string) $state : '—')
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->tooltip(__('Plugins, themes or WordPress versions with known vulnerabilities that an update fixes.')),
                TextColumn::make('run_at')
                    ->label(__('Time'))
                    ->state(fn (BackupSite $record) => $record->runTime())
                    ->visibleFrom(Breakpoints::COLUMN_WIDEST),
                IconColumn::make('enabled')->label(__('On'))->boolean()->visibleFrom(Breakpoints::COLUMN_TERTIARY),
            ])
            ->filters([
                SelectFilter::make('last_status')->label(__('Last backup'))->options(BackupStatus::class),
                SelectFilter::make('company_id')->label(__('Customer'))->relationship('company', 'name')->searchable()->preload(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BackupActions::backupSelected(),
            ])
            ->poll('30s');
    }
}
