<?php

namespace App\Backups;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Runs restic, rclone and ssh. Secrets travel in the environment or on
 * stdin, never on the command line, and are blanked out of every message
 * that might reach a log or the screen.
 */
class Shell
{
    /** @var list<string> */
    private array $secrets = [];

    /** @param list<string|null> $secrets */
    public function hide(array $secrets): static
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $this->secrets[] = $secret;
            }
        }

        return $this;
    }

    /**
     * @param  list<string>|string  $command
     * @param  array<string, string>  $env
     */
    public function run(
        array|string $command,
        array $env = [],
        ?string $cwd = null,
        ?string $input = null,
        int $timeout = 3600,
        ?callable $output = null,
    ): ProcessResult {
        $pending = Process::timeout($timeout)
            ->env($env + $this->baseEnv());

        if ($cwd !== null) {
            $pending = $pending->path($cwd);
        }
        if ($input !== null) {
            $pending = $pending->input($input);
        }

        return $pending->run($command, $output);
    }

    /**
     * Same as run(), and throws with a readable message on a non-zero exit.
     *
     * @param  list<string>|string  $command
     * @param  array<string, string>  $env
     */
    public function mustRun(
        array|string $command,
        string $what,
        array $env = [],
        ?string $cwd = null,
        ?string $input = null,
        int $timeout = 3600,
    ): ProcessResult {
        $result = $this->run($command, $env, $cwd, $input, $timeout);

        if (! $result->successful()) {
            throw new BackupException($what.': '.$this->explain($result));
        }

        return $result;
    }

    public function explain(ProcessResult $result): string
    {
        $text = trim($result->errorOutput()) ?: trim($result->output());
        // Progress lines from rclone say nothing about what went wrong.
        $lines = array_slice(array_values(array_filter(
            explode("\n", $text),
            fn ($l) => trim($l) !== '' && ! self::isProgress($l),
        )), -6);

        return $this->redact(implode("\n", $lines) ?: 'exit code '.$result->exitCode());
    }

    /** rclone --stats-one-line: "320 MiB / 1.2 GiB, 26%, 5 MiB/s, ETA 3m". */
    public static function progressIn(string $line): ?string
    {
        return preg_match('#([\d.]+ [KMGT]?i?B / [\d.]+ [KMGT]?i?B, [^\r\n]*)#', $line, $m) === 1 ? trim($m[1]) : null;
    }

    private static function isProgress(string $line): bool
    {
        return self::progressIn($line) !== null;
    }

    public function redact(string $text): string
    {
        foreach ($this->secrets as $secret) {
            $text = str_replace($secret, '•••', $text);
        }

        return $text;
    }

    /** @return array<string, string> */
    private function baseEnv(): array
    {
        $home = BackupSettings::workPath('home');
        if (! is_dir($home)) {
            @mkdir($home, 0700, true);
        }

        return [
            'HOME' => $home,
            'RESTIC_CACHE_DIR' => BackupSettings::workPath('cache/restic'),
            'RCLONE_CONFIG' => '/dev/null',
            'LC_ALL' => 'C',
        ];
    }
}
