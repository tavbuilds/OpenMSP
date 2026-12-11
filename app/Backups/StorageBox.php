<?php

namespace App\Backups;

use App\Support\PlatformSettings;

/** Connection checks and key setup for the Storage Box. */
class StorageBox
{
    public function __construct(private readonly Shell $shell) {}

    /**
     * Pin the host key, create the backup folder and check that it can be
     * listed.
     *
     * @return array{fingerprints: string, folders: int}
     */
    public function test(): array
    {
        $target = SftpTarget::forStorageBox();
        $this->shell->hide($target->secrets());

        if (! filled($target->hostKey)) {
            $target->hostKey = $target->scanHostKey($this->shell);
            PlatformSettings::set(PlatformSettings::BACKUP_BOX_HOST_KEY, $target->hostKey);
        }

        $scratch = Scratch::make();
        try {
            $env = $target->rcloneEnv(Restic::REMOTE, $scratch, $this->shell);
            $prefix = BackupSettings::pathPrefix();

            $this->shell->mustRun(['rclone', 'mkdir', Restic::REMOTE.':'.$prefix, '--log-level=ERROR', '--contimeout=20s'], 'Creating the backup folder', $env, timeout: 120);
            $list = $this->shell->mustRun(['rclone', 'lsjson', '--dirs-only', '--no-modtime', Restic::REMOTE.':'.$prefix, '--log-level=ERROR'], 'Listing the backup folder', $env, timeout: 120);
            $folders = json_decode($list->output(), true);

            return [
                'fingerprints' => SftpTarget::fingerprints($target->hostKey, $this->shell),
                'folders' => is_array($folders) ? count($folders) : 0,
            ];
        } finally {
            $scratch->remove();
        }
    }

    /**
     * A fresh ed25519 key pair for OpenMSP. The private half is stored
     * encrypted; the public half is shown so it can be added to the box.
     */
    public function generateKey(): string
    {
        $pair = KeyPair::generate('openmsp-backups', shell: $this->shell);
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_PRIVATE_KEY, $pair->privateKey);
        PlatformSettings::set(PlatformSettings::BACKUP_BOX_PUBLIC_KEY, $pair->publicKey);

        return $pair->publicKey;
    }

    /**
     * Log in with the password once and append OpenMSP's public key to
     * .ssh/authorized_keys on the box.
     */
    public function installKey(): void
    {
        $public = BackupSettings::boxPublicKey();
        $password = BackupSettings::boxPassword();
        if ($public === null || $password === null) {
            throw new BackupException(__('Generate a key and save the Storage Box password first.'));
        }

        $target = new SftpTarget(
            host: (string) BackupSettings::boxHost(),
            port: BackupSettings::boxPort(),
            username: (string) BackupSettings::boxUsername(),
            password: $password,
            hostKey: BackupSettings::boxHostKey(),
        );
        $this->shell->hide([$password]);

        $scratch = Scratch::make();
        try {
            $env = $target->rcloneEnv(Restic::REMOTE, $scratch, $this->shell);
            $current = $this->shell->run(['rclone', 'cat', Restic::REMOTE.':.ssh/authorized_keys', '--log-level=ERROR'], $env, timeout: 60);
            $keys = $current->successful() ? rtrim($current->output()) : '';

            if (str_contains($keys, $public)) {
                return;
            }

            $this->shell->mustRun(['rclone', 'mkdir', Restic::REMOTE.':.ssh', '--log-level=ERROR'], 'Creating .ssh on the Storage Box', $env, timeout: 60);
            $this->shell->mustRun(
                ['rclone', 'rcat', Restic::REMOTE.':.ssh/authorized_keys', '--log-level=ERROR'],
                'Writing authorized_keys',
                $env,
                input: ltrim($keys."\n".$public)."\n",
                timeout: 60,
            );
        } finally {
            $scratch->remove();
        }
    }
}
