<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Archives of MainWP Child: full copies of the site, database included. */
    private const MAINWP_EXCLUDE = 'wp-content/uploads/mainwp/backup*/**';

    public function up(): void
    {
        Schema::table('backup_sites', function (Blueprint $table) {
            // sftp | ftps | ftp. Some hosts only offer FTP.
            $table->string('protocol')->default('sftp')->after('url');
            // FTPS on shared hosting often presents the server's own
            // certificate, not one for the name used to connect.
            $table->boolean('ftp_verify_tls')->default(true)->after('sftp_host_key');
        });

        Schema::table('backup_findings', function (Blueprint $table) {
            // "OK for all sites": the same fingerprint stays quiet everywhere.
            $table->boolean('acknowledged_globally')->default(false)->after('acknowledged_by');
            $table->index(['fingerprint', 'acknowledged_globally']);
        });

        foreach (DB::table('backup_sites')->get(['id', 'exclude_rules']) as $site) {
            $rules = (string) $site->exclude_rules;
            if (! str_contains($rules, self::MAINWP_EXCLUDE)) {
                DB::table('backup_sites')->where('id', $site->id)->update([
                    'exclude_rules' => rtrim($rules)."\n".self::MAINWP_EXCLUDE,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('backup_findings', function (Blueprint $table) {
            $table->dropIndex(['fingerprint', 'acknowledged_globally']);
            $table->dropColumn('acknowledged_globally');
        });

        Schema::table('backup_sites', function (Blueprint $table) {
            $table->dropColumn(['protocol', 'ftp_verify_tls']);
        });
    }
};
