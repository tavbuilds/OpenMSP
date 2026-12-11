<?php

namespace App\Filament\Resources\BackupSites\Support;

use App\Backups\BackupRunner;
use App\Backups\BackupSettings;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\RestoreScope;
use App\Filament\Resources\BackupSites\BackupSiteResource;
use App\Jobs\BuildBackupDownload;
use App\Jobs\DestroyBackupRepository;
use App\Jobs\ForgetSnapshot;
use App\Jobs\RestoreBackup;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\BackupSite;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;

/** Actions shared by the backup pages and tables. */
final class BackupActions
{
    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    private static function canManage(): bool
    {
        return self::user()?->canManageContracts() ?? false;
    }

    private static function canAdminister(): bool
    {
        return self::user()?->canAdminister() ?? false;
    }

    /** Queue a manual backup; false when one is already waiting or running. */
    public static function queue(BackupSite $site): bool
    {
        if ($site->runs()->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->exists()) {
            return false;
        }

        $run = $site->runs()->create([
            'trigger' => BackupTrigger::Manual,
            'status' => BackupStatus::Queued,
            'user_id' => self::user()?->getKey(),
        ]);
        RunBackup::dispatch($run);

        return true;
    }

    private static function storageMissing(): bool
    {
        if (BackupSettings::configured()) {
            return false;
        }

        Notification::make()
            ->title(__('Set up backup storage first'))
            ->body(__('Fill in the Storage Box under Backup storage.'))
            ->warning()
            ->send();

        return true;
    }

    public static function backupNow(): Action
    {
        return Action::make('backupNow')
            ->label(__('Back up now'))
            ->icon('heroicon-o-play')
            ->visible(fn () => self::canManage())
            ->action(fn (BackupSite $record) => self::queueWithFeedback($record));
    }

    public static function queueWithFeedback(BackupSite $site): void
    {
        if (self::storageMissing()) {
            return;
        }

        self::queue($site)
            ? Notification::make()->title(__('Backup queued'))->body(__('It starts as soon as the backup worker is free. This page shows the progress.'))->success()->send()
            : Notification::make()->title(__('A backup of this site is already waiting or running.'))->info()->send();
    }

    public static function backupSelected(): BulkAction
    {
        return BulkAction::make('backupSelected')
            ->label(__('Back up selection now'))
            ->icon('heroicon-o-play')
            ->visible(fn () => self::canManage())
            ->action(function (Collection $records): void {
                if (self::storageMissing()) {
                    return;
                }

                $queued = $records->filter(fn (BackupSite $site) => self::queue($site))->count();
                Notification::make()->title(__(':count backup(s) queued', ['count' => $queued]))->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function repositoryPassword(): Action
    {
        return Action::make('repositoryPassword')
            ->label(__('Repository password'))
            ->icon('heroicon-o-key')
            ->color('gray')
            ->visible(fn () => self::canAdminister())
            ->modalHeading(__('Repository password'))
            ->modalDescription(__('Opens this site’s backups with restic, also without OpenMSP. The recovery password under Backup storage opens them too.'))
            ->modalContent(fn (BackupSite $record) => new HtmlString(
                '<p style="font-family: monospace; user-select: all; word-break: break-all;">'.e((string) $record->repository_password).'</p>'
                .'<p style="font-family: monospace; font-size: .8rem; opacity: .7; margin-top: .5rem;">restic -r sftp:'.e((string) BackupSettings::boxUsername()).'@'.e((string) BackupSettings::boxHost()).':'.e($record->repositoryPath()).' -o sftp.args="-p '.BackupSettings::boxPort().'" snapshots</p>'
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->action(fn () => null);
    }

    public static function deleteSite(): Action
    {
        return Action::make('deleteSite')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn () => self::canAdminister())
            ->requiresConfirmation()
            ->modalHeading(__('Delete this site from OpenMSP?'))
            ->modalDescription(__('Nightly backups stop. The backups on the Storage Box stay unless you tick the box below.'))
            ->schema([
                Toggle::make('purge')
                    ->label(__('Also delete all backups of this site from the Storage Box'))
                    ->default(false),
            ])
            ->action(function (BackupSite $record, array $data, $livewire): void {
                if (($data['purge'] ?? false) && BackupSettings::configured()) {
                    DestroyBackupRepository::dispatch($record->slug);
                }

                File::deleteDirectory(BackupRunner::workDir($record));
                $record->delete();

                Notification::make()->title(__('Site deleted'))->success()->send();
                $livewire->redirect(BackupSiteResource::getUrl('index'));
            });
    }

    public static function viewLog(): Action
    {
        return Action::make('log')
            ->label(__('Log'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->modalHeading(__('Backup log'))
            ->modalContent(fn (BackupRun $record) => new HtmlString(
                ($record->error ? '<p style="color: rgb(220 38 38); white-space: pre-wrap; margin-bottom: 1rem;">'.e($record->error).'</p>' : '')
                .'<pre style="white-space: pre-wrap; font-size: .8rem; max-height: 60vh; overflow: auto;">'.e((string) $record->log).'</pre>'
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->action(fn () => null);
    }

    public static function download(): Action
    {
        return Action::make('download')
            ->label(__('Download'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (BackupRun $record) => self::canAdminister() && $record->isRestorable())
            ->modalHeading(__('Download this backup'))
            ->modalDescription(__('OpenMSP unpacks the backup in the background and sends you a notification with the link. Large sites take a while.'))
            ->schema([
                Radio::make('kind')
                    ->label(__('What'))
                    ->options([
                        'full' => __('Files and database (zip)'),
                        'database' => __('Database only (.sql.gz)'),
                    ])
                    ->default('full')
                    ->required(),
            ])
            ->action(function (BackupRun $record, array $data): void {
                BuildBackupDownload::dispatch($record, (string) $data['kind'], self::user());
                Notification::make()->title(__('Preparing the download'))->body(__('You get a notification when it is ready.'))->success()->send();
            });
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->label(__('Restore'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (BackupRun $record) => self::canAdminister() && $record->isRestorable())
            ->modalHeading(__('Put this backup back on the server?'))
            ->modalDescription(__('OpenMSP first makes a fresh backup, so this can be undone. Files that the restore replaces or that are not in this backup move to a quarantine folder outside the web root. The database is replaced table by table.'))
            ->schema(fn (BackupRun $record) => [
                Radio::make('scope')
                    ->label(__('What'))
                    ->options(RestoreScope::class)
                    ->default(RestoreScope::Both->value)
                    ->required(),
                TextInput::make('confirm')
                    ->label(__('Type :name to confirm', ['name' => $record->site->name]))
                    ->required()
                    ->in([$record->site->name])
                    ->validationMessages(['in' => __('Type the site name exactly.')]),
            ])
            ->modalSubmitActionLabel(__('Restore'))
            ->action(function (BackupRun $record, array $data): void {
                $restore = $record->site->restores()->create([
                    'backup_run_id' => $record->getKey(),
                    'user_id' => self::user()?->getKey(),
                    'scope' => $data['scope'] instanceof RestoreScope ? $data['scope'] : RestoreScope::from((string) $data['scope']),
                    'status' => BackupStatus::Queued,
                ]);
                RestoreBackup::dispatch($restore);

                Notification::make()->title(__('Restore queued'))->body(__('You get a notification when it is done.'))->success()->send();
            });
    }

    public static function forget(): Action
    {
        return Action::make('forget')
            ->label(__('Delete from Storage Box'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (BackupRun $record) => self::canAdminister() && $record->isRestorable())
            ->requiresConfirmation()
            ->modalHeading(__('Delete this backup from the Storage Box?'))
            ->modalDescription(__('This cannot be undone. Other backups of this site are not affected.'))
            ->action(function (BackupRun $record): void {
                ForgetSnapshot::dispatch($record, self::user());
                Notification::make()->title(__('Removal queued'))->success()->send();
            });
    }
}
