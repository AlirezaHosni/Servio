<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';

const page = usePage();
</script>

<template>
    <Head title="Dashboard" />

    <h1 class="text-2xl font-semibold">Welcome, {{ page.props.auth.user.name }}</h1>
    <p class="mt-1 text-zinc-400">Your servers and sites will show up here.</p>

    <div class="mt-8 rounded-xl border border-dashed border-zinc-700 p-10 text-center">
        <p class="font-medium">No servers yet</p>
        <p class="mt-1 text-sm text-zinc-500">
            <Link href="/ssh-keys" class="underline">Add an SSH key</Link>, then
            <Link href="/servers" class="underline">connect your first server</Link>.
        </p>
    </div>
</template>
