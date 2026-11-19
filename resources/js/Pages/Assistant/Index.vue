<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import StatusBadge from '../../Components/StatusBadge.vue';

defineProps({
    conversations: { type: Array, required: true },
});

// The first message creates the conversation; the server redirects to its page.
const form = useForm({ message: '' });
const start = () => form.post('/assistant');
</script>

<template>
    <Head title="Assistant" />

    <h1 class="text-2xl font-semibold">Assistant</h1>
    <p class="mt-1 text-sm text-zinc-400">
        Ask Claude about your servers. It can look things up on its own, but every command waits for your approval.
    </p>

    <form class="mt-6 space-y-3" @submit.prevent="start">
        <textarea
            v-model="form.message"
            rows="3"
            placeholder="Why is the disk almost full on my server?"
            class="w-full rounded-lg border border-zinc-700 bg-zinc-950 px-4 py-3 text-sm outline-none focus:border-green-500"
            @keydown.ctrl.enter="start"
        />
        <p v-if="form.errors.message" class="text-sm text-red-400">{{ form.errors.message }}</p>
        <div class="flex items-center gap-3">
            <button
                type="submit"
                :disabled="form.processing || !form.message.trim()"
                class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50"
            >
                Start a conversation
            </button>
            <span class="text-xs text-zinc-500">Ctrl+Enter</span>
        </div>
    </form>

    <h2 class="mt-10 text-sm font-medium tracking-wide text-zinc-400 uppercase">Recent conversations</h2>

    <p v-if="!conversations.length" class="mt-3 text-sm text-zinc-500">No conversations yet.</p>

    <ul v-else class="mt-3 divide-y divide-zinc-800 rounded-lg border border-zinc-800">
        <li v-for="conversation in conversations" :key="conversation.id">
            <Link :href="`/assistant/${conversation.id}`" class="flex items-center gap-4 px-4 py-3 hover:bg-zinc-900">
                <span class="min-w-0 flex-1 truncate">{{ conversation.title }}</span>
                <StatusBadge :status="conversation.status" />
                <span class="hidden w-28 text-right text-xs text-zinc-500 sm:inline">{{ conversation.updated_at }}</span>
            </Link>
        </li>
    </ul>
</template>
