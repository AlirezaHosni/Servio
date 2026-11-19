<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

// usePage() gives the current page object: { component, props, url, flash, ... }.
// `auth.user` comes from HandleInertiaRequests::share(), so it exists on EVERY page.
const page = usePage();
const user = computed(() => page.props.auth.user);

const nav = [
    { label: 'Dashboard', href: '/dashboard' },
    { label: 'Servers', href: '/servers' },
    { label: 'SSH Keys', href: '/ssh-keys' },
    { label: 'Assistant', href: '/assistant' },
];

// Inertia v3 flash data: set in PHP with Inertia::flash('success', '...'),
// arrives on the next page as page.flash (only once, then it's gone).
const flash = computed(() => page.flash ?? {});

// page.url is the current URL; used to highlight the active link.
const isActive = (href) => page.url.startsWith(href);
</script>

<template>
    <div class="min-h-screen">
        <header class="border-b border-zinc-800 bg-zinc-900/60">
            <div class="mx-auto flex h-14 max-w-6xl items-center gap-6 px-4">
                <Link href="/dashboard" class="font-semibold tracking-tight">
                    <span class="text-green-500">▲</span> Servio
                </Link>

                <nav class="flex gap-1 text-sm">
                    <!-- <Link> makes an Inertia visit (XHR + JSON) instead of a full page reload. -->
                    <Link
                        v-for="item in nav"
                        :key="item.href"
                        :href="item.href"
                        class="rounded-md px-3 py-1.5 transition"
                        :class="isActive(item.href) ? 'bg-zinc-800 text-white' : 'text-zinc-400 hover:text-white'"
                    >
                        {{ item.label }}
                    </Link>
                </nav>

                <div class="ml-auto flex items-center gap-3 text-sm">
                    <span class="hidden text-zinc-400 sm:inline">{{ user.email }}</span>
                    <!-- Logout changes state, so it must be a POST (CSRF-protected), never a GET link. -->
                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        class="rounded-md border border-zinc-700 px-3 py-1.5 text-zinc-300 hover:bg-zinc-800"
                    >
                        Log out
                    </Link>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-6xl px-4 py-8">
            <div v-if="flash.success" class="mb-6 rounded-md border border-green-800 bg-green-950/50 px-4 py-3 text-sm text-green-300">
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="mb-6 rounded-md border border-red-800 bg-red-950/50 px-4 py-3 text-sm text-red-300">
                {{ flash.error }}
            </div>

            <slot />
        </main>
    </div>
</template>
