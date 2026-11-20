<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per deploy: the site's deploy history.
 *
 * Why not just use the tasks table? A task knows "what ran"; a deployment also knows WHAT
 * was deployed (branch, commit). And it keeps its result even if the task log is pruned
 * later (task_id is nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who pressed Deploy

            $table->string('branch', 100);
            $table->char('commit', 40)->nullable();   // filled in when the deploy finishes
            $table->string('status')->default('running'); // App\Enums\DeploymentStatus

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployments');
    }
};
