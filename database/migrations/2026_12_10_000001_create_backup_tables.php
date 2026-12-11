<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            // Folder name on the Storage Box. Fixed once the first backup exists.
            $table->string('slug')->unique();
            $table->string('url');
            $table->boolean('enabled')->default(true);
            $table->string('run_at', 5)->nullable(); // HH:MM, null = platform default

            // SFTP (and SSH, when db_method = ssh). Secrets are encrypted casts.
            $table->string('sftp_host');
            $table->unsignedInteger('sftp_port')->default(22);
            $table->string('sftp_username');
            $table->string('sftp_auth')->default('password'); // password | key
            $table->text('sftp_password')->nullable();
            $table->text('sftp_private_key')->nullable();
            $table->text('sftp_host_key')->nullable(); // pinned known_hosts lines
            $table->string('wp_path')->default('public_html');
            $table->string('quarantine_path')->nullable();

            // Database
            $table->string('db_method')->default('agent'); // agent | ssh
            $table->boolean('db_prefix_only')->default(false);
            $table->string('db_host')->nullable(); // overrides wp-config when set
            $table->string('db_name')->nullable();
            $table->string('db_username')->nullable();
            $table->text('db_password')->nullable();
            $table->json('detected')->nullable(); // what wp-config.php said, for display

            $table->text('exclude_rules')->nullable();
            $table->unsignedInteger('retention_days')->default(183);

            $table->text('repository_password'); // encrypted, one restic key per site
            $table->timestamp('repository_initialised_at')->nullable();

            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('enabled');
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trigger'); // scheduled | manual | pre_restore
            $table->string('status'); // queued | running | success | warning | failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('snapshot_id')->nullable();
            $table->unsignedBigInteger('files_count')->nullable();
            $table->unsignedBigInteger('files_bytes')->nullable();
            $table->unsignedBigInteger('database_bytes')->nullable();
            $table->unsignedBigInteger('changed_files')->nullable();
            $table->unsignedBigInteger('bytes_added')->nullable();
            $table->json('inventory')->nullable(); // WordPress, plugin and theme versions
            $table->json('scan_summary')->nullable();
            $table->text('error')->nullable();
            $table->longText('log')->nullable();
            $table->timestamp('removed_from_storage_at')->nullable();
            $table->timestamps();

            $table->index(['backup_site_id', 'created_at']);
            $table->index('status');
        });

        Schema::create('backup_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_run_id')->constrained()->cascadeOnDelete();
            $table->string('severity'); // critical | high | medium | low | info
            $table->string('type');
            $table->string('path')->nullable();
            $table->text('message');
            $table->json('details')->nullable();
            // Same type, path and content: an acknowledged finding stays quiet.
            $table->string('fingerprint', 64);
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['backup_site_id', 'fingerprint']);
            $table->index('severity');
        });

        Schema::create('backup_restores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('backup_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('safety_run_id')->nullable()->constrained('backup_runs')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scope'); // files | database | both
            $table->string('status'); // queued | running | success | failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error')->nullable();
            $table->longText('log')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_restores');
        Schema::dropIfExists('backup_findings');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_sites');
    }
};
