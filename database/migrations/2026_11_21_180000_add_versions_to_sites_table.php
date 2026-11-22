<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Laravel and PHP a site runs (Extra 1), read from the server on demand: composer.lock,
 * composer.json and the PHP binary. Stored so the page, the assistant and later the upgrade
 * advice (Extras 2 and 3) can compare sites without connecting to every server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('laravel_version', 40)->nullable()->after('certificate_expires_at'); // from composer.lock, e.g. 13.2.0
            $table->string('php_constraint', 60)->nullable()->after('laravel_version');         // composer.json "require.php", e.g. ^8.3
            $table->string('php_runtime_version', 20)->nullable()->after('php_constraint');      // what the server runs, e.g. 8.4.15
            $table->timestamp('versions_checked_at')->nullable()->after('php_runtime_version');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['laravel_version', 'php_constraint', 'php_runtime_version', 'versions_checked_at']);
        });
    }
};
