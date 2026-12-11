<?php

namespace App\Backups;

use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Models\BackupRestore;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Puts a snapshot back on the server.
 *
 * A fresh backup always goes first, so a restore can itself be undone.
 * Files that the restore overwrites or that are not in the snapshot are
 * moved to a quarantine folder outside the web root rather than deleted:
 * after a hack that folder is the evidence.
 */
class RestoreRunner
{
    public function __construct(private readonly BackupRunner $backups) {}

    public function run(BackupRestore $restore): BackupRestore
    {
        $site = $restore->site;
        $run = $restore->run;
        $shell = new Shell;
        $connection = new SiteConnection($site, $shell);
        $restic = new Restic($site, $shell);
        $channel = null;
        $target = BackupSettings::workPath('restore/'.$restore->getKey());

        $restore->forceFill(['status' => BackupStatus::Running, 'started_at' => now()]);
        $restore->appendLog('Restore of snapshot '.$run?->shortSnapshotId().' started ('.$restore->scope->value.').');
        $restore->save();

        try {
            if ($run === null || ! $run->isRestorable()) {
                throw new BackupException(__('This backup is no longer on the Storage Box.'));
            }

            // 1. Safety net
            $safety = $this->backups->start($site, BackupTrigger::PreRestore, $restore->user instanceof User ? $restore->user : null);
            $restore->safety_run_id = $safety->getKey();
            if ($safety->status === BackupStatus::Failed) {
                throw new BackupException(__('The backup before the restore failed, so nothing was changed: :error', ['error' => (string) $safety->error]));
            }
            $restore->appendLog('Safety backup '.$safety->shortSnapshotId().' made.');
            $restore->save();

            // 2. Snapshot to local disk
            File::deleteDirectory($target);
            File::ensureDirectoryExists($target);
            $restic->restore((string) $run->snapshot_id, $target);
            $restore->appendLog('Snapshot unpacked.');

            $connection->open();
            $channel = BackupRunner::channelFor($connection);

            // 3. Files
            if ($restore->scope->files()) {
                $local = $target.'/'.BackupRunner::MIRROR;
                if (! is_dir($local)) {
                    throw new BackupException(__('The snapshot holds no files.'));
                }

                $quarantineRoot = $site->remoteQuarantinePath();
                $quarantine = $quarantineRoot.'/'.now()->format('Y-m-d_His');
                $rules = new ExcludeRules([...$site->excludePatterns(), '/openmsp-quarantine/**']);
                $filter = $connection->scratch()->write('filter.txt', $rules->rcloneFilter());

                $connection->mustRclone([
                    'sync', $local, $connection->remote(),
                    '--filter-from', $filter,
                    '--backup-dir', SiteConnection::REMOTE.':'.$quarantine,
                    '--skip-links',
                    '--transfers', '4',
                    '--retries', '3',
                ], 'Uploading the files', timeout: 6 * 3600);

                $connection->rclone(['rcat', SiteConnection::REMOTE.':'.$quarantineRoot.'/.htaccess'], "Require all denied\nDeny from all\n", 60);
                $restore->appendLog('Files uploaded. Replaced and extra files moved to '.$quarantine.'.');

                // Same size and date, different content: push those again.
                $hashes = $channel->hashes($rules);
                if ($hashes !== null) {
                    $local = Manifest::build($local);
                    $differs = array_keys(array_filter(
                        $hashes,
                        fn (string $md5, string $path) => $local->has($path) && $local->md5($path) !== null && $local->md5($path) !== $md5,
                        ARRAY_FILTER_USE_BOTH,
                    ));
                    if ($differs !== []) {
                        $list = $connection->scratch()->write('differs.txt', implode("\n", $differs)."\n");
                        $connection->mustRclone([
                            'copy', $target.'/'.BackupRunner::MIRROR, $connection->remote(),
                            '--files-from', $list, '--ignore-times', '--no-traverse',
                        ], 'Uploading the files');
                        $restore->appendLog(count($differs).' file(s) with the same size and date but other content uploaded again.');
                    }
                }
            }

            // 4. Database
            if ($restore->scope->database()) {
                $dump = $target.'/'.BackupRunner::DUMP;
                if (! is_file($dump)) {
                    throw new BackupException(__('The snapshot holds no database.'));
                }
                $channel->import($dump);
                $restore->appendLog('Database loaded.');
            }

            $restore->status = BackupStatus::Success;
        } catch (Throwable $e) {
            $restore->status = BackupStatus::Failed;
            $restore->error = $shell->redact($e->getMessage());
            $restore->appendLog('Failed: '.$restore->error);
            report($e);
        } finally {
            try {
                $channel?->close();
            } catch (Throwable) {
            }
            $connection->close();
            $restic->close();
            File::deleteDirectory($target);
        }

        $restore->finished_at = now();
        $restore->save();

        return $restore;
    }
}
