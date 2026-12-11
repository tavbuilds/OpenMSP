<?php

namespace App\Notifications;

use App\Enums\BackupStatus;
use App\Filament\Resources\BackupSites\BackupSiteResource;
use App\Models\BackupRun;
use App\Support\PlatformSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A backup failed, or its scan found something serious that was not there
 * the night before. Words are built in toMail() so each recipient gets
 * their own language.
 */
class BackupAlert extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public BackupRun $run,
        public int $newFindings = 0,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = $this->run->site;
        $url = BackupSiteResource::getUrl('view', ['record' => $site]);
        $mail = new MailMessage;

        if ($this->run->status === BackupStatus::Failed) {
            return $mail
                ->error()
                ->subject(PlatformSettings::name().': '.__('Backup of :site failed', ['site' => $site->name]))
                ->line(__('The backup of :site (:url) did not finish.', ['site' => $site->name, 'url' => $site->url]))
                ->line(__('Error: :error', ['error' => (string) $this->run->error]))
                ->action(__('Open the site in OpenMSP'), $url);
        }

        $mail->subject(PlatformSettings::name().': '.__('Backup scan of :site needs a look', ['site' => $site->name]))
            ->line(__('The backup of :site succeeded, but the scan found :count new serious finding(s).', [
                'site' => $site->name,
                'count' => $this->newFindings,
            ]));

        $top = $this->run->findings()
            ->whereIn('severity', ['critical', 'high'])
            ->whereNull('acknowledged_at')
            ->limit(10)
            ->get();
        foreach ($top as $finding) {
            $mail->line('• ['.$finding->severity->getLabel().'] '.($finding->path ? $finding->path.' — ' : '').$finding->message);
        }

        return $mail->action(__('Open the site in OpenMSP'), $url);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'backup_run_id' => $this->run->getKey(),
            'backup_site_id' => $this->run->backup_site_id,
            'site' => $this->run->site->name,
            'status' => $this->run->status->value,
            'new_findings' => $this->newFindings,
        ];
    }
}
