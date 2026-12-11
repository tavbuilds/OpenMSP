<?php

namespace App\Models;

use App\Enums\BackupStatus;
use App\Enums\RestoreScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupRestore extends Model
{
    protected $fillable = [
        'backup_site_id', 'backup_run_id', 'safety_run_id', 'user_id', 'scope', 'status',
        'started_at', 'finished_at', 'error', 'log',
    ];

    protected function casts(): array
    {
        return [
            'scope' => RestoreScope::class,
            'status' => BackupStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(BackupSite::class, 'backup_site_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'backup_run_id');
    }

    public function safetyRun(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'safety_run_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function appendLog(string $line): void
    {
        $this->log = ltrim(($this->log ?? '')."\n".'['.now()->format('H:i:s').'] '.$line);
    }
}
