<?php

namespace App\Filament\Resources\BackupSites\Schemas;

use App\Backups\BackupRunner;
use App\Enums\BackupStatus;
use App\Enums\SftpAuth;
use App\Models\BackupRun;
use App\Models\BackupSite;
use App\Support\Breakpoints;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

class BackupSiteInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Status'))
                ->columns(Breakpoints::THREE)
                ->schema([
                    TextEntry::make('last_status')
                        ->label(__('Last backup'))
                        ->badge()
                        ->placeholder(__('Not run yet')),
                    TextEntry::make('last_run_at')
                        ->label(__('Last run'))
                        ->dateTime('M j, Y H:i')
                        ->placeholder(__('—')),
                    TextEntry::make('next_run')
                        ->label(__('Next run'))
                        ->state(fn (BackupSite $record): string => $record->enabled
                            ? __('Daily at :time', ['time' => $record->runTime()])
                            : __('Off')),
                    TextEntry::make('open_findings')
                        ->label(__('Open findings (latest scan)'))
                        ->state(fn (BackupSite $record): int => $record->openFindingsCount())
                        ->badge()
                        ->color(fn (int $state): string => $state > 0 ? 'danger' : 'success'),
                    TextEntry::make('snapshots')
                        ->label(__('Backups on the Storage Box'))
                        ->state(fn (BackupSite $record): int => $record->runs()->whereNotNull('snapshot_id')->whereNull('removed_from_storage_at')->count()),
                    TextEntry::make('size')
                        ->label(__('Size of the latest backup'))
                        ->state(fn (BackupSite $record): string => ($run = self::latestGood($record))
                            ? BackupRunner::bytes($run->totalBytes()).' · '.__(':count files', ['count' => number_format((int) $run->files_count, 0, ',', '.')])
                            : '—'),
                    TextEntry::make('wordpress')
                        ->label(__('WordPress'))
                        ->state(fn (BackupSite $record): string => ($run = self::latestGood($record))
                            ? (string) ($run->inventory['core']['version'] ?? '?').' · '.__(':count plugins', ['count' => count($run->inventory['plugins'] ?? [])])
                            : '—'),
                    TextEntry::make('last_error')
                        ->label(__('Last error'))
                        ->state(fn (BackupSite $record): ?string => $record->latestRun?->error)
                        ->visible(fn (BackupSite $record): bool => filled($record->latestRun?->error))
                        ->color('danger')
                        ->columnSpanFull(),
                ]),
            Section::make(__('Website'))
                ->columns(Breakpoints::THREE)
                ->collapsible()
                ->schema([
                    TextEntry::make('name')->label(__('Name'))->weight('bold'),
                    TextEntry::make('company.name')->label(__('Customer'))->placeholder(__('Internal')),
                    TextEntry::make('url')->label(__('Site address'))->url(fn ($state) => $state)->openUrlInNewTab(),
                    TextEntry::make('sftp')
                        ->label(__('Hosting login'))
                        ->state(fn (BackupSite $record) => strtoupper($record->protocol?->value ?? 'sftp').' · '.$record->sftp_username.'@'.$record->sftp_host.':'.$record->sftp_port)
                        ->fontFamily(FontFamily::Mono),
                    TextEntry::make('sftp_public_key')
                        ->label(__('Public key'))
                        ->helperText(__('Paste this in the control panel. DirectAdmin: Account Manager → SSH Keys → Paste key. The account needs SSH access for the SSH method; SFTP works with the key either way.'))
                        ->fontFamily(FontFamily::Mono)
                        ->copyable()
                        ->visible(fn (BackupSite $record): bool => $record->sftp_auth === SftpAuth::Key && filled($record->sftp_public_key))
                        ->columnSpanFull(),
                    TextEntry::make('wp_path')->label(__('WordPress folder'))->placeholder('/')->fontFamily(FontFamily::Mono),
                    TextEntry::make('db_method')->label(__('Database'))->badge(),
                    TextEntry::make('repository')
                        ->label(__('Folder on the Storage Box'))
                        ->state(fn (BackupSite $record) => $record->repositoryPath())
                        ->fontFamily(FontFamily::Mono)
                        ->copyable(),
                    TextEntry::make('retention_days')->label(__('Kept for'))->suffix(' '.__('days')),
                    IconEntry::make('enabled')->label(__('Nightly backup on'))->boolean(),
                    TextEntry::make('notes')->label(__('Notes'))->placeholder(__('—'))->columnSpanFull(),
                ]),
        ]);
    }

    private static function latestGood(BackupSite $site): ?BackupRun
    {
        return $site->runs()
            ->whereIn('status', [BackupStatus::Success->value, BackupStatus::Warning->value])
            ->latest('id')
            ->first();
    }
}
