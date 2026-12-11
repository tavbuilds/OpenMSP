<?php

namespace App\Filament\Resources\BackupSites\RelationManagers;

use App\Enums\BackupStatus;
use App\Enums\FindingSeverity;
use App\Models\BackupFinding;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class FindingsRelationManager extends RelationManager
{
    protected static string $relationship = 'findings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Scan findings');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    private function latestRunId(): ?int
    {
        return $this->getOwnerRecord()->runs()
            ->whereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value])
            ->latest('id')
            ->value('id');
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 5 END")
                ->orderBy('path'))
            ->description(__('Vulnerability data provided by Wordfence Intelligence. Acknowledged findings stay quiet in later scans as long as the file does not change.'))
            ->columns([
                TextColumn::make('severity')->label(__('Severity'))->badge(),
                TextColumn::make('type')
                    ->label(__('Kind'))
                    ->formatStateUsing(fn (string $state) => BackupFinding::typeLabel($state)),
                TextColumn::make('path')
                    ->label(__('File'))
                    ->fontFamily('mono')
                    ->wrap()
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('message')->label(__('Finding'))->wrap()->searchable(),
                TextColumn::make('run.created_at')->label(__('Backup'))->dateTime('Y-m-d')->visibleFrom('xl'),
                TextColumn::make('acknowledged_at')
                    ->label(__('Acknowledged'))
                    ->since()
                    ->placeholder('—')
                    ->visibleFrom('lg'),
            ])
            ->filters([
                TernaryFilter::make('latest')
                    ->label(__('Latest scan only'))
                    ->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->where('backup_run_id', $this->latestRunId() ?? 0),
                        false: fn (Builder $q) => $q,
                    ),
                TernaryFilter::make('open')
                    ->label(__('Open'))
                    ->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->whereNull('acknowledged_at'),
                        false: fn (Builder $q) => $q->whereNotNull('acknowledged_at'),
                    ),
                // Information (issues in every WordPress version, nothing to do)
                // stays out of sight unless asked for.
                SelectFilter::make('severity')
                    ->label(__('Severity'))
                    ->options(FindingSeverity::class)
                    ->multiple()
                    ->default(['critical', 'high', 'medium', 'low']),
            ])
            ->recordActions([
                Action::make('details')
                    ->label(__('Details'))
                    ->icon('heroicon-o-information-circle')
                    ->color('gray')
                    ->modalHeading(fn (BackupFinding $record) => BackupFinding::typeLabel($record->type))
                    ->modalContent(fn (BackupFinding $record) => new HtmlString($this->detailsHtml($record)))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->action(fn () => null),
                Action::make('acknowledge')
                    ->label(__('Mark as OK'))
                    ->icon('heroicon-o-check')
                    ->visible(fn (BackupFinding $record) => $record->acknowledged_at === null && $this->canChange())
                    ->action(fn (BackupFinding $record) => $this->acknowledge(collect([$record]))),
                Action::make('acknowledgeEverywhere')
                    ->label(__('OK for all sites'))
                    ->icon('heroicon-o-check-badge')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(__('This finding is marked as OK on every site, now and in later scans, as long as the file or version is exactly the same.'))
                    ->visible(fn (BackupFinding $record) => ! $record->acknowledged_globally && $this->canAdminister())
                    ->action(fn (BackupFinding $record) => $this->acknowledgeEverywhere($record)),
                Action::make('reopen')
                    ->label(__('Reopen'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->visible(fn (BackupFinding $record) => $record->acknowledged_at !== null && $this->canChange())
                    ->action(function (BackupFinding $record): void {
                        // A global OK ends everywhere; other sites keep their
                        // own acknowledgement until someone reopens it there.
                        if ($record->acknowledged_globally) {
                            BackupFinding::query()
                                ->where('fingerprint', $record->fingerprint)
                                ->update(['acknowledged_globally' => false]);
                        }

                        BackupFinding::query()
                            ->where('backup_site_id', $record->backup_site_id)
                            ->where('fingerprint', $record->fingerprint)
                            ->update(['acknowledged_at' => null, 'acknowledged_by' => null, 'acknowledged_globally' => false]);
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('acknowledge')
                    ->label(__('Mark as OK'))
                    ->icon('heroicon-o-check')
                    ->visible(fn () => $this->canChange())
                    ->action(fn (Collection $records) => $this->acknowledge($records))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    private function canChange(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canManageContracts();
    }

    private function canAdminister(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAdminister();
    }

    private function acknowledgeEverywhere(BackupFinding $record): void
    {
        abort_unless($this->canAdminister(), 403);

        BackupFinding::query()
            ->where('fingerprint', $record->fingerprint)
            ->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now(), 'acknowledged_by' => auth()->id()]);

        BackupFinding::query()
            ->where('fingerprint', $record->fingerprint)
            ->update(['acknowledged_globally' => true]);
    }

    /** @param Collection<int, BackupFinding> $records */
    private function acknowledge(Collection $records): void
    {
        foreach ($records as $record) {
            // Every copy with the same fingerprint, so older scans agree.
            BackupFinding::query()
                ->where('backup_site_id', $record->backup_site_id)
                ->where('fingerprint', $record->fingerprint)
                ->whereNull('acknowledged_at')
                ->update(['acknowledged_at' => now(), 'acknowledged_by' => auth()->id()]);
        }
    }

    private function detailsHtml(BackupFinding $record): string
    {
        $html = '<p>'.e($record->message).'</p>';
        if ($record->path) {
            $html .= '<p style="font-family: monospace; margin-top: .5rem;">'.e($record->path).'</p>';
        }

        $details = $record->details ?? [];
        if (isset($details['vulnerabilities']) && is_array($details['vulnerabilities'])) {
            if (! empty($details['update_to'])) {
                $html .= '<p style="margin-top: .5rem; font-weight: 600;">'.e(__('Update to :version or later', ['version' => $details['update_to']])).'</p>';
            }
            $html .= '<ul style="margin-top: .75rem; display: grid; gap: .5rem;">';
            foreach ($details['vulnerabilities'] as $vuln) {
                $severity = FindingSeverity::tryFrom((string) ($vuln['severity'] ?? ''));
                $html .= '<li><span style="font-weight: 600;">['.e($severity?->getLabel() ?? '?').']</span> '
                    .'<a href="'.e((string) ($vuln['url'] ?? '#')).'" target="_blank" rel="noopener" style="text-decoration: underline;">'.e((string) ($vuln['title'] ?? '')).'</a>'
                    .(! empty($vuln['cve']) ? ' <span style="opacity: .7;">'.e((string) $vuln['cve']).'</span>' : '')
                    .' — '.e(! empty($vuln['fixed_in'])
                        ? __('fixed in :version', ['version' => $vuln['fixed_in']])
                        : __('no fix yet'))
                    .'</li>';
            }
            $html .= '</ul>';
        }
        if (isset($details['url'])) {
            $html .= '<p style="margin-top: .5rem;"><a href="'.e((string) $details['url']).'" target="_blank" rel="noopener" style="text-decoration: underline;">'.e(__('Read more at Wordfence')).'</a></p>';
        }
        if (isset($details['excerpt'])) {
            $html .= '<p style="margin-top: .5rem;">'.e(__('Line :line', ['line' => $details['line'] ?? '?'])).':</p><pre style="white-space: pre-wrap; font-size: .8rem;">'.e((string) $details['excerpt']).'</pre>';
        }
        if (isset($details['files'])) {
            $html .= '<pre style="white-space: pre-wrap; font-size: .8rem; margin-top: .5rem;">'.e(implode("\n", (array) $details['files'])).'</pre>';
        }
        if ($record->acknowledged_at) {
            $html .= '<p style="margin-top: .5rem; opacity: .7;">'.e(__('Acknowledged by :name on :date', [
                'name' => $record->acknowledger?->name ?? '?',
                'date' => $record->acknowledged_at->format('Y-m-d H:i'),
            ])).($record->acknowledged_globally ? ' · '.e(__('OK for all sites')) : '').'</p>';
        }

        return $html;
    }
}
