<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ServerConnectionTestController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerHostKeyController;
use App\Http\Controllers\ServerProvisionController;
use App\Http\Controllers\ServerSiteController;
use App\Http\Controllers\SiteCertificateController;
use App\Http\Controllers\SiteDeploymentController;
use App\Http\Controllers\SiteEnvironmentController;
use App\Http\Controllers\SiteVersionController;
use App\Http\Controllers\ServerTaskController;
use App\Http\Controllers\SshKeyController;
use App\Http\Controllers\TaskOutputController;
use App\Http\Controllers\ToolCallDecisionController;
use Illuminate\Support\Facades\Route;

// Only for visitors who are NOT logged in (logged-in users get redirected to /dashboard).
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

// Everything else requires a logged-in user. There is deliberately NO /register route:
// Servio controls your servers, so accounts are created from the CLI (php artisan servio:user).
Route::middleware('auth')->group(function () {
    Route::redirect('/', '/dashboard');

    // Route::inertia() = shortcut for a route that only renders a page, no controller needed.
    Route::inertia('/dashboard', 'Dashboard')->name('dashboard');

    // Route::resource() generates the standard REST routes; only() keeps the ones we built.
    // `php artisan route:list --except-vendor` shows them all.
    // No `create` route: the "Add server" form is a modal on the index page.
    Route::resource('servers', ServerController::class)->only(['index', 'store', 'show', 'destroy']);
    Route::post('/servers/{server}/connection-test', ServerConnectionTestController::class)->name('servers.connection-test');
    Route::post('/servers/{server}/provision', ServerProvisionController::class)->name('servers.provision');
    // DELETE: we're removing something (the pinned key), like `ssh-keygen -R`.
    Route::delete('/servers/{server}/host-key', [ServerHostKeyController::class, 'destroy'])->name('servers.host-key.destroy');

    // scopeBindings(): {task} is looked up THROUGH {server} ($server->tasks()), so
    // /servers/4/tasks/12 is a 404 unless task 12 really belongs to server 4.
    // Without it, the server check could pass while the task belongs to another server.
    Route::scopeBindings()->group(function () {
        Route::post('/servers/{server}/tasks', [ServerTaskController::class, 'store'])->name('servers.tasks.store');
        Route::get('/servers/{server}/tasks/{task}', [ServerTaskController::class, 'show'])->name('servers.tasks.show');
        Route::get('/servers/{server}/tasks/{taskId}/output', TaskOutputController::class)->whereNumber('taskId')->name('servers.tasks.output');

        // Sites (step 4, part B). {site} is looked up through {server} too.
        Route::post('/servers/{server}/sites', [ServerSiteController::class, 'store'])->name('servers.sites.store');
        Route::get('/servers/{server}/sites/{site}', [ServerSiteController::class, 'show'])->name('servers.sites.show');
        Route::post('/servers/{server}/sites/{site}/install', [ServerSiteController::class, 'install'])->name('servers.sites.install');
        Route::delete('/servers/{server}/sites/{site}', [ServerSiteController::class, 'destroy'])->name('servers.sites.destroy');

        // Deploys (step 4, part C)
        Route::put('/servers/{server}/sites/{site}/repository', [SiteDeploymentController::class, 'updateRepository'])->name('servers.sites.repository.update');
        Route::post('/servers/{server}/sites/{site}/deployments', [SiteDeploymentController::class, 'store'])->name('servers.sites.deployments.store');

        // The .env editor (step 4, part C2): JSON, fetched only when the editor is opened.
        Route::get('/servers/{server}/sites/{site}/environment', [SiteEnvironmentController::class, 'show'])->name('servers.sites.environment.show');
        Route::put('/servers/{server}/sites/{site}/environment', [SiteEnvironmentController::class, 'update'])->name('servers.sites.environment.update');

        // HTTPS (step 4, part D): a Let's Encrypt certificate made on the server by certbot.
        Route::post('/servers/{server}/sites/{site}/certificate', [SiteCertificateController::class, 'store'])->name('servers.sites.certificate.store');

        // Laravel and PHP versions (Extra 1): read from the server now, then stored.
        Route::post('/servers/{server}/sites/{site}/versions', [SiteVersionController::class, 'store'])->name('servers.sites.versions.store');
    });

    Route::resource('ssh-keys', SshKeyController::class)->only(['index', 'store', 'destroy']);

    // The assistant. {conversation} uses the `assistant` URL name, so the resource
    // parameter is renamed: /assistant/{conversation}, not /assistant/{assistant}.
    Route::resource('assistant', ConversationController::class)
        ->only(['index', 'store', 'show', 'destroy'])
        ->parameters(['assistant' => 'conversation']);
    Route::post('/assistant/{conversation}/messages', ConversationMessageController::class)->name('assistant.messages.store');

    // {toolCall} is looked up through $conversation->toolCalls(): a call from another chat is a 404.
    Route::scopeBindings()->group(function () {
        Route::post('/assistant/{conversation}/tool-calls/{toolCall}/approve', [ToolCallDecisionController::class, 'approve'])->name('assistant.tool-calls.approve');
        Route::post('/assistant/{conversation}/tool-calls/{toolCall}/reject', [ToolCallDecisionController::class, 'reject'])->name('assistant.tool-calls.reject');
    });

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});
