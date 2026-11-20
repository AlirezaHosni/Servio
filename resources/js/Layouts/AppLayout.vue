<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import ConfirmDialog from '../Components/ConfirmDialog.vue';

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
            <div class="mx-auto flex h-14 max-w-6xl items-center gap-3 px-4 sm:gap-6">
                <Link href="/dashboard" class="shrink-0 font-semibold tracking-tight">
                    <span class="text-green-500">▲</span> Servio
                </Link>

                <!--
                    min-w-0 + overflow-x-auto: on a phone the links scroll sideways INSIDE the nav.
                    Without it they push the page wider than the screen, and then everything sized
                    to "the screen" (dialogs, dropdowns) is too wide too.
                -->
                <nav class="flex min-w-0 flex-1 gap-1 overflow-x-auto text-sm [scrollbar-width:none]">
                    <!-- <Link> makes an Inertia visit (XHR + JSON) instead of a full page reload. -->
                    <Link
                        v-for="item in nav"
                        :key="item.href"
                        :href="item.href"
                        class="shrink-0 rounded-md px-3 py-1.5 whitespace-nowrap transition"
                        :class="isActive(item.href) ? 'bg-zinc-800 text-white' : 'text-zinc-400 hover:text-white'"
                    >
                        {{ item.label }}
                    </Link>
                </nav>

                <div class="ml-auto flex shrink-0 items-center gap-3 text-sm">
                    <span class="hidden text-zinc-400 sm:inline">{{ user.email }}</span>
                    <!-- Logout changes state, so it must be a POST (CSRF-protected), never a GET link. -->
                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        class="rounded-md border border-zinc-700 px-3 py-1.5 whitespace-nowrap text-zinc-300 hover:bg-zinc-800"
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

        <!-- The one dialog behind confirmAction() (resources/js/confirm.js), for every page. -->
        <ConfirmDialog />
    </div>
</template>
