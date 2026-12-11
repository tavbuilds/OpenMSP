<?php

namespace App\Jobs;

use App\Backups\DownloadBuilder;
use App\Models\BackupRun;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;
use Throwable;

class BuildBackupDownload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 6 * 3600;

    public bool $failOnTimeout = true;

    public function __construct(
        public BackupRun $run,
        public string $kind,
        public User $user,
    ) {
        $this->onConnection(BackupQueue::connection());
        $this->onQueue('backups');
    }

    public function handle(DownloadBuilder $builder): void
    {
        $name = $builder->build($this->run, $this->kind);
        $url = URL::temporarySignedRoute('backups.download', now()->addHours(DownloadBuilder::LIFETIME_HOURS), ['file' => $name]);

        Notification::make()
            ->title(__('Download of :site is ready', ['site' => $this->run->site->name]))
            ->body(__('The link works for 24 hours.'))
            ->success()
            ->actions([
                Action::make('download')
                    ->label(__('Download'))
                    ->url($url)
                    ->openUrlInNewTab(),
            ])
            ->sendToDatabase($this->user);
    }

    public function failed(?Throwable $e): void
    {
        Notification::make()
            ->title(__('Download of :site failed', ['site' => $this->run->site->name]))
            ->body($e?->getMessage())
            ->danger()
            ->sendToDatabase($this->user);
    }
}
