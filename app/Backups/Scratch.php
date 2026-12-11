<?php

namespace App\Backups;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** A private temporary folder for keys, known_hosts and filter files. */
final class Scratch
{
    private function __construct(public readonly string $path) {}

    public static function make(): self
    {
        $path = BackupSettings::workPath('tmp/'.Str::random(20));
        File::ensureDirectoryExists($path, 0700);
        @chmod($path, 0700);

        return new self($path);
    }

    public function write(string $name, string $contents, int $mode = 0600): string
    {
        $file = $this->path.'/'.$name;
        file_put_contents($file, $contents);
        @chmod($file, $mode);

        return $file;
    }

    public function file(string $name): string
    {
        return $this->path.'/'.$name;
    }

    public function remove(): void
    {
        File::deleteDirectory($this->path);
    }
}
