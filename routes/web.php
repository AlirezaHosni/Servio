<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\ServerConnectionTestController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerHostKeyController;
use App\Http\Controllers\SshKeyController;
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
    // DELETE: we're removing something (the pinned key), like `ssh-keygen -R`.
    Route::delete('/servers/{server}/host-key', [ServerHostKeyController::class, 'destroy'])->name('servers.host-key.destroy');

    Route::resource('ssh-keys', SshKeyController::class)->only(['index', 'store', 'destroy']);

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});
