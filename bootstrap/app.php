<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Append to the "web" group: it must run AFTER the session middleware
        // (it reads validation errors and the user from the session).
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        // Where the `guest` middleware sends users who are already logged in.
        $middleware->redirectUsersTo('/dashboard');

        // Two global middlewares change EVERY request's input: TrimStrings trims whitespace
        // (and \0) from both ends, ConvertEmptyStringsToNull turns '' into null. Right for
        // form fields, wrong for a .env file, which must be saved byte for byte (its final
        // newline, an empty file, and a NUL byte that validation must SEE to reject).
        $middleware->trimStrings(except: ['env_content']);
        // A path check, not routeIs(): global middleware runs BEFORE routing, so the request
        // has no route yet and routeIs() would always be false.
        $middleware->convertEmptyStringsToNull(except: [
            fn (Request $request) => $request->is('servers/*/sites/*/environment'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // When validation fails on a normal form post, Laravel "flashes" the submitted input
        // into the session (so the form can be refilled). Sessions are stored on disk / in
        // the database: secrets must never be flashed. Passwords are excluded by default.
        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
            'env_content', // a site's .env (SiteEnvironmentController)
        ]);
    })->create();
