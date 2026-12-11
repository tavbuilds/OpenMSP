<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_sites', function (Blueprint $table) {
            // The public half of a key OpenMSP generated, to paste into the
            // control panel (DirectAdmin: SSH Keys). Not a secret.
            $table->text('sftp_public_key')->nullable()->after('sftp_private_key');
        });
    }

    public function down(): void
    {
        Schema::table('backup_sites', function (Blueprint $table) {
            $table->dropColumn('sftp_public_key');
        });
    }
};
