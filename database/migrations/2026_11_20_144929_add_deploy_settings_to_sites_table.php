<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a site's code comes from and how it's deployed (step 4, part C).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('repository')->nullable()->after('type');        // git@github.com:owner/repo.git
            $table->string('branch', 100)->default('main')->after('repository');
            $table->text('deploy_script')->nullable()->after('branch');    // NULL = the default script

            // The PUBLIC half of the site's deploy key. The private half is created on the
            // server and never leaves it (/home/servio/.ssh/deploy_<domain>).
            $table->text('deploy_key')->nullable()->after('deploy_script');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['repository', 'branch', 'deploy_script', 'deploy_key']);
        });
    }
};
