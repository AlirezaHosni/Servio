<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    {{-- Inertia's <Head> component in Vue can override this per page. --}}
    <title inertia>{{ config('app.name', 'Servio') }}</title>

    {{-- Loads the CSS + JS entry points (dev server in `npm run dev`, hashed files after `npm run build`). --}}
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- Head tags from SSR (unused for now; harmless without an SSR bundle). --}}
    <x-inertia::head />
</head>
<body class="min-h-screen bg-zinc-950 text-zinc-100 antialiased">
    {{-- Renders: <script data-page="app" type="application/json">{page JSON}</script><div id="app"></div>
         Vue mounts into #app and reads its first props from that JSON. --}}
    <x-inertia::app />
</body>
</html>
