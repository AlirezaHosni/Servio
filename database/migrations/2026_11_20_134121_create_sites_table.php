<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A website on a server (step 4, part B): one domain, one folder, one nginx config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->id();

            // Removing a server from Servio forgets its sites too (nothing changes on the server).
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();

            $table->string('domain', 253);                       // e.g. "example.com" (lowercase, validated)
            $table->string('web_directory')->default('public');  // served folder inside the site's folder
            $table->string('php_version', 5);                    // the server's PHP when the site was created
            $table->string('type')->default('native');           // native now; docker in step 8 (string, not ENUM)

            // App\Enums\SiteStatus: creating → active | failed, then deleting → (row removed)
            $table->string('status')->default('creating');

            // The latest create/delete task: its log, and how the listener finds the site.
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();

            $table->timestamps();

            // One nginx config per domain on a server: two sites with the same domain would
            // fight over /etc/nginx/sites-available/<domain>.
            $table->unique(['server_id', 'domain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sites');
    }
};
