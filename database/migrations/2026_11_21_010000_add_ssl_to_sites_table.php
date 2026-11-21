<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HTTPS for a site (step 4, part D): a Let's Encrypt certificate made on the server by certbot.
 * The certificate and its private key stay on the server (/etc/letsencrypt/live/<domain>/).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // true = the nginx config Servio writes serves HTTPS and redirects HTTP to it.
            $table->boolean('ssl_enabled')->default(false)->after('deploy_key');

            // When the certificate expired as of the last task that issued it. Certbot renews
            // it on the server by itself, so after a renewal this date is older than the real one.
            $table->timestamp('certificate_expires_at')->nullable()->after('ssl_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['ssl_enabled', 'certificate_expires_at']);
        });
    }
};
