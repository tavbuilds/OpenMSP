<?php

namespace App\Filament\Resources\BackupSites\Pages;

use App\Enums\SftpAuth;
use App\Enums\SiteProtocol;
use App\Filament\Resources\BackupSites\BackupSiteResource;
use App\Models\BackupSite;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditBackupSite extends EditRecord
{
    protected static string $resource = BackupSiteResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * A password left empty means "keep the stored one". After the host,
     * port, user or site address changes, keeping it would send it to the
     * new server every night, so it has to be typed again; a stored
     * database password that is not retyped is dropped (the backup then
     * reads it from wp-config.php on the server).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var BackupSite $site */
        $site = $this->getRecord();
        $target = [
            'protocol' => $data['protocol'] ?? null,
            'sftp_host' => $data['sftp_host'] ?? null,
            'sftp_port' => $data['sftp_port'] ?? 22,
            'sftp_username' => $data['sftp_username'] ?? null,
            'url' => $data['url'] ?? null,
        ];
        $auth = $data['sftp_auth'] ?? null;
        $auth = $auth instanceof SftpAuth ? $auth : SftpAuth::tryFrom((string) $auth);
        $protocol = $data['protocol'] ?? null;
        $protocol = $protocol instanceof SiteProtocol ? $protocol : SiteProtocol::tryFrom((string) $protocol);
        if ($protocol !== null && $protocol->isFtp()) {
            $auth = SftpAuth::Password; // FTP only knows passwords
            $data['sftp_auth'] = SftpAuth::Password;
        }

        // Whatever the login method: a stored password must not survive a
        // change of target, or switching to a key, changing the host and
        // switching back would hand it to the new server after all.
        if (! filled($data['sftp_password'] ?? null) && ! $site->passwordStillFor($target)) {
            if ($auth === SftpAuth::Password) {
                throw ValidationException::withMessages([
                    'data.sftp_password' => __('The host, port or username changed: enter the password again.'),
                ]);
            }

            $data['sftp_password'] = null;
        }

        if ($auth === SftpAuth::Password && ! filled($data['sftp_password'] ?? null) && ! filled($site->sftp_password)) {
            throw ValidationException::withMessages([
                'data.sftp_password' => __('Enter the password.'),
            ]);
        }

        if (! filled($data['db_password'] ?? null)
            && filled($site->db_password)
            && ! $site->databasePasswordStillFor($target)) {
            $data['db_password'] = null;
        }

        return $data;
    }
}
