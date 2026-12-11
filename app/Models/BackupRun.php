<?php

namespace App\Models;

use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BackupRun extends Model
{
    protected $fillable = [
        'backup_site_id', 'user_id', 'trigger', 'status', 'started_at', 'finished_at',
        'snapshot_id', 'files_count', 'files_bytes', 'database_bytes', 'changed_files',
        'bytes_added', 'inventory', 'scan_summary', 'error', 'log', 'removed_from_storage_at',
    ];

    protected function casts(): array
    {
        return [
            'trigger' => BackupTrigger::class,
            'status' => BackupStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'inventory' => 'array',
            'scan_summary' => 'array',
            'removed_from_storage_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(BackupSite::class, 'backup_site_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(BackupFinding::class);
    }

    /** A snapshot that still exists on the Storage Box. */
    public function isRestorable(): bool
    {
        return filled($this->snapshot_id) && $this->removed_from_storage_at === null;
    }

    public function shortSnapshotId(): ?string
    {
        return $this->snapshot_id ? substr($this->snapshot_id, 0, 8) : null;
    }

    public function durationForHumans(): ?string
    {
        if (! $this->started_at || ! $this->finished_at) {
            return null;
        }

        $seconds = $this->started_at->diffInSeconds($this->finished_at);

        return $seconds < 60
            ? (int) $seconds.' s'
            : intdiv((int) $seconds, 60).' min '.((int) $seconds % 60).' s';
    }

    public function appendLog(string $line): void
    {
        $this->log = ltrim(($this->log ?? '')."\n".'['.now()->format('H:i:s').'] '.$line);
    }

    public function totalBytes(): int
    {
        return (int) $this->files_bytes + (int) $this->database_bytes;
    }
}
