<?php

namespace App\Filament\Resources\BackupSites\RelationManagers;

use App\Backups\BackupRunner;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Filament\Resources\BackupSites\Support\BackupActions;
use App\Models\BackupRun;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RunsRelationManager extends RelationManager
{
    protected static string $relationship = 'runs';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Backups');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'findings as open_findings_count' => fn (Builder $q) => $q->whereNull('acknowledged_at')->whereIn('severity', ['critical', 'high', 'medium']),
            ]))
            ->columns([
                TextColumn::make('created_at')->label(__('Date'))->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('trigger')->label(__('Type'))->badge()->color('gray'),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('duration')
                    ->label(__('Duration'))
                    ->state(fn (BackupRun $record) => $record->durationForHumans())
                    ->placeholder('—')
                    ->visibleFrom('lg'),
                TextColumn::make('size')
                    ->label(__('Size'))
                    ->state(fn (BackupRun $record) => $record->files_bytes !== null ? BackupRunner::bytes($record->totalBytes()) : null)
                    ->description(fn (BackupRun $record) => $record->bytes_added !== null ? '+'.BackupRunner::bytes((int) $record->bytes_added).' '.__('new') : null)
                    ->placeholder('—'),
                TextColumn::make('changed_files')->label(__('Changed files'))->numeric()->placeholder('—')->visibleFrom('lg'),
                TextColumn::make('open_findings_count')
                    ->label(__('Findings'))
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'success'),
                TextColumn::make('snapshot_id')
                    ->label(__('Snapshot'))
                    ->formatStateUsing(fn (?string $state, BackupRun $record) => $record->removed_from_storage_at
                        ? __('removed')
                        : substr((string) $state, 0, 8))
                    ->color(fn (BackupRun $record) => $record->removed_from_storage_at ? 'gray' : null)
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(BackupStatus::class),
                SelectFilter::make('trigger')->label(__('Type'))->options(BackupTrigger::class),
                TernaryFilter::make('available')
                    ->label(__('Still on the Storage Box'))
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('snapshot_id')->whereNull('removed_from_storage_at'),
                        false: fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('snapshot_id')->orWhereNotNull('removed_from_storage_at')),
                    ),
            ])
            ->headerActions([
                BackupActions::backupNow()->action(fn () => BackupActions::queueWithFeedback($this->getOwnerRecord())),
            ])
            ->recordActions([
                BackupActions::download(),
                BackupActions::restore(),
                BackupActions::viewLog(),
                BackupActions::forget(),
            ])
            ->poll(fn () => $this->getOwnerRecord()->runs()->whereIn('status', ['queued', 'running'])->exists() ? '5s' : null);
    }
}
