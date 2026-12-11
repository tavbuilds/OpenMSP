<?php

namespace App\Backups;

/** Checks that a database dump arrived whole. */
final class DumpFile
{
    /** Lines that only appear when the dump ran to its end. */
    private const COMPLETE_MARKERS = ['-- OpenMSP dump completed', '-- Dump completed'];

    public static function verify(string $file): void
    {
        if (! is_file($file) || filesize($file) < 20) {
            throw new BackupException(__('The database dump is empty.'));
        }

        $gz = @gzopen($file, 'rb');
        if ($gz === false) {
            throw new BackupException(__('The database dump is not a valid gzip file.'));
        }

        $tail = '';
        $head = null;
        while (! gzeof($gz)) {
            $chunk = gzread($gz, 1048576);
            if ($chunk === false) {
                gzclose($gz);
                throw new BackupException(__('The database dump is damaged.'));
            }
            $head ??= substr($chunk, 0, 2000);
            $tail = substr($tail.$chunk, -4000);
        }
        gzclose($gz);

        if (preg_match('/-- OpenMSP error: (.*)/', $tail, $m) === 1) {
            throw new BackupException(__('The server stopped the database dump: :error', ['error' => trim($m[1])]));
        }

        foreach (self::COMPLETE_MARKERS as $marker) {
            if (str_contains($tail, $marker)) {
                return;
            }
        }

        throw new BackupException(__('The database dump stopped before the end. The server may have hit a time or memory limit.'));
    }

    /** Compress a plain SQL file in place (the agent's fallback without zlib). */
    public static function gzipInPlace(string $file): void
    {
        $target = $file.'.gz.tmp';
        $in = fopen($file, 'rb');
        $out = gzopen($target, 'wb6');
        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1048576));
        }
        fclose($in);
        gzclose($out);
        rename($target, $file);
    }
}
