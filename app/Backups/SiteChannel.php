<?php

namespace App\Backups;

/**
 * The part of a backup that needs code running on the server: the
 * database and the hash list. SFTP alone cannot do either.
 */
interface SiteChannel
{
    /** @return array<string, mixed> what the server reports about itself */
    public function ping(): array;

    /** Write a gzipped SQL dump to $file. */
    public function dump(string $file): void;

    /**
     * md5 of every code file on the server, keyed by path relative to the
     * WordPress folder. Null when the server cannot tell.
     *
     * @return array<string, string>|null
     */
    public function hashes(ExcludeRules $rules): ?array;

    /** Load a gzipped SQL dump into the site's database. */
    public function import(string $file): void;

    /** Remove whatever was left on the server. */
    public function close(): void;
}
