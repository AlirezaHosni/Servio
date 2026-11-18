<script setup>
import { computed, watch } from 'vue';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import StatusBadge from '../../Components/StatusBadge.vue';

const props = defineProps({
    server: { type: Object, required: true },
    tasks: { type: Array, required: true }, // the 10 latest (TaskResource: no script/output)
});

// Poll every 2s, but ONLY while something is in progress (a connection test or a task),
// and ask for just `server` + `tasks` (a partial reload: shared props aren't recomputed).
const { start, stop } = usePoll(2000, { only: ['server', 'tasks'] }, { autoStart: false });

const somethingRunning = computed(() => props.server.is_busy || props.tasks.some((t) => t.is_active));

watch(somethingRunning, (busy) => (busy ? start() : stop()), { immediate: true });

// "Run command": the server redirects to the new task's page, where the live log is.
const command = useForm({ command: '' });
const runCommand = () => command.post(`/servers/${props.server.id}/tasks`);

const testConnection = () => {
    router.post(`/servers/${props.server.id}/connection-test`, {}, { preserveScroll: true });
};

// The job's error message for a mismatch starts with this (HostKeyMismatchException::for).
const hostKeyChanged = computed(() => props.server.last_error?.startsWith('Host key changed') ?? false);

const forgetHostKey = () => {
    const ok = confirm(
        'Forget the pinned host key?\n\n' +
            'Only do this if you KNOW the server changed (e.g. you reinstalled it). ' +
            'If you did not, someone may be intercepting the connection.\n\n' +
            'Servio will reconnect and trust whatever key it sees next. ' +
            'Compare the new fingerprint with the server afterwards.',
    );

    if (ok) {
        router.delete(`/servers/${props.server.id}/host-key`, { preserveScroll: true });
    }
};

const destroy = () => {
    if (confirm(`Remove "${props.server.name}" from Servio? Nothing is changed on the server itself.`)) {
        router.delete(`/servers/${props.server.id}`);
    }
};
</script>

<template>
    <Head :title="server.name" />

    <div class="flex flex-wrap items-center gap-4">
        <h1 class="text-2xl font-semibold">{{ server.name }}</h1>
        <StatusBadge :status="server.status" />

        <div class="ml-auto flex gap-2">
            <button
                :disabled="server.is_busy"
                class="rounded-md border border-zinc-700 px-4 py-2 text-sm hover:bg-zinc-800 disabled:opacity-50"
                @click="testConnection"
            >
                {{ server.is_busy ? 'Testing…' : 'Test connection' }}
            </button>
            <button class="rounded-md px-4 py-2 text-sm text-red-400 hover:bg-red-950/50" @click="destroy">Remove</button>
        </div>
    </div>

    <p class="mt-1 font-mono text-sm text-zinc-400">{{ server.ssh_user }}@{{ server.ip_address }}:{{ server.ssh_port }}</p>

    <div v-if="server.status === 'failed' && server.last_error" class="mt-6 rounded-md border border-red-800 bg-red-950/40 p-4 text-sm text-red-300">
        <p class="font-medium">Connection failed</p>
        <p class="mt-1 break-words">{{ server.last_error }}</p>
        <button
            v-if="hostKeyChanged"
            class="mt-3 rounded-md border border-red-700 px-3 py-1.5 text-xs font-medium text-red-200 hover:bg-red-900/50"
            @click="forgetHostKey"
        >
            I reinstalled this server: forget the old host key
        </button>
    </div>

    <div v-if="server.is_busy" class="mt-6 rounded-md border border-amber-800 bg-amber-950/30 p-4 text-sm text-amber-200">
        Connecting… This runs in a background job. If it stays here, make sure a queue worker is running:
        <code class="ml-1 rounded bg-black/40 px-1.5 py-0.5">php artisan queue:work</code>
    </div>

    <dl class="mt-8 grid gap-x-8 gap-y-4 rounded-xl border border-zinc-800 p-6 sm:grid-cols-2">
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Operating system</dt>
            <dd class="mt-1">{{ server.os_name ?? '—' }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Last connected</dt>
            <dd class="mt-1">{{ server.last_connected_at ?? 'never' }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">SSH key</dt>
            <dd class="mt-1">{{ server.ssh_key?.name }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Host key (trusted on first use)</dt>
            <dd class="mt-1 break-all font-mono text-xs">
                <template v-if="server.host_key_fingerprint">{{ server.host_key_type }} {{ server.host_key_fingerprint }}</template>
                <template v-else>not pinned yet</template>
            </dd>
            <button
                v-if="server.host_key_fingerprint && !server.is_busy"
                class="mt-2 text-xs text-zinc-500 underline hover:text-zinc-300"
                @click="forgetHostKey"
            >
                Forget host key
            </button>
        </div>
    </dl>

    <!-- Run command -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Run command</h2>
        <p class="mt-1 text-sm text-amber-300/90">
            ⚠ Runs as <code class="font-mono">{{ server.ssh_user }}</code> on this server, with no undo. Every run is recorded below.
        </p>

        <form class="mt-3 space-y-3" @submit.prevent="runCommand">
            <textarea
                v-model="command.command"
                rows="4"
                spellcheck="false"
                placeholder="uptime && df -h /"
                class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                @keydown.ctrl.enter="runCommand"
            />
            <p v-if="command.errors.command" class="text-sm text-red-400">{{ command.errors.command }}</p>
            <div class="flex items-center gap-3">
                <button
                    type="submit"
                    :disabled="command.processing || !command.command.trim()"
                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50"
                >
                    Run
                </button>
                <span class="text-xs text-zinc-500">Ctrl+Enter</span>
            </div>
        </form>
    </section>

    <!-- Recent tasks -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Recent tasks</h2>

        <p v-if="tasks.length === 0" class="mt-3 text-sm text-zinc-500">Nothing has run on this server yet.</p>

        <ul v-else class="mt-3 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
            <li v-for="task in tasks" :key="task.id">
                <Link :href="`/servers/${server.id}/tasks/${task.id}`" class="flex items-center gap-4 px-4 py-3 hover:bg-zinc-900">
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-mono text-sm">{{ task.name }}</p>
                        <p class="text-xs text-zinc-500">
                            {{ task.created_at }}
                            <template v-if="task.started_by"> · by {{ task.started_by }}</template>
                            <template v-if="task.duration"> · {{ task.duration }}</template>
                            <template v-if="task.exit_code !== null"> · exit {{ task.exit_code }}</template>
                        </p>
                    </div>
                    <StatusBadge :status="task.status" />
                </Link>
            </li>
        </ul>
    </section>
</template>
