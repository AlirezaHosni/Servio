<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The Blade file loaded on the first (full page) visit: resources/views/app.blade.php
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version. When this changes (new `npm run build`),
     * Inertia forces open tabs to do a full reload so nobody runs stale JS.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props merged into EVERY page. Everything here ends up in the page's HTML/JSON,
     * so only share what the browser is allowed to see.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                // A closure is evaluated lazily: skipped on partial reloads that don't ask for it.
                // `only()` = an allow-list, so new sensitive columns never leak by accident.
                'user' => fn () => $request->user()?->only('id', 'name', 'email'),
            ],
        ];
    }
}
