<?php

namespace App\Models;

use App\Enums\FindingSeverity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupFinding extends Model
{
    protected $fillable = [
        'backup_site_id', 'backup_run_id', 'severity', 'type', 'path', 'message',
        'details', 'fingerprint', 'acknowledged_at', 'acknowledged_by', 'acknowledged_globally',
    ];

    protected function casts(): array
    {
        return [
            'severity' => FindingSeverity::class,
            'details' => 'array',
            'acknowledged_at' => 'datetime',
            'acknowledged_globally' => 'boolean',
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

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            'core_modified' => __('WordPress core file changed'),
            'core_missing' => __('WordPress core file missing'),
            'core_unknown' => __('Unknown file in WordPress core'),
            'plugin_modified' => __('Plugin file changed'),
            'plugin_unknown' => __('Unknown file in plugin'),
            'php_in_uploads' => __('PHP file in uploads'),
            'malware_pattern' => __('Suspicious code'),
            'suspicious_file' => __('Suspicious file name'),
            'htaccess' => __('Suspicious .htaccess rule'),
            'vulnerable' => __('Known vulnerabilities'),
            'changed_code' => __('Code changed since last backup'),
            'new_code' => __('New code since last backup'),
            'scan_error' => __('Scan could not finish'),
            default => $type,
        };
    }
}
