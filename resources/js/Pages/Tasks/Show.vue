<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import StatusBadge from '../../Components/StatusBadge.vue';

const props = defineProps({
    server: { type: Object, required: true }, // { id, name }
    task: { type: Object, required: true },   // TaskResource + script
    assistant: { type: Object, default: null }, // { url, title } when Claude asked for this task
});

// Local copies: the log loop updates these, without reloading the Inertia page.
const status = ref(props.task.status);
const exitCode = ref(props.task.exit_code);
const duration = ref(props.task.duration);
const output = ref('');
const showScript = ref(false);

let offset = 0;        // how many BYTES of output we already have
let timer = null;
let stopped = false;   // set when leaving the page, so the loop ends
const logBox = ref(null);

/**
 * The live log loop. NOT Inertia polling: a plain JSON endpoint that returns only the
 * output we don't have yet (?offset=…), appended to what we already show.
 */
async function fetchOutput() {
    if (stopped) return;

    let data;
    try {
        const response = await fetch(`/servers/${props.server.id}/tasks/${props.task.id}/output?offset=${offset}`, {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) return; // logged out / no access: stop quietly
        data = await response.json();
    } catch {
        timer = setTimeout(fetchOutput, 3000); // network hiccup: try again a bit later
        return;
    }

    if (data.chunk) {
        // Stick to the bottom only if the user is already there (don't yank them away
        // while they scroll up to read something).
        const box = logBox.value;
        const atBottom = !box || box.scrollHeight - box.scrollTop - box.clientHeight < 40;

        output.value += data.chunk;
        offset = data.offset;

        if (atBottom) {
            await nextTick();
            logBox.value.scrollTop = logBox.value.scrollHeight;
        }
    }

    status.value = data.status;
    exitCode.value = data.exit_code;
    duration.value = data.duration;

    if (data.has_more) {
        fetchOutput();                          // a big log: catch up right away
    } else if (data.is_active) {
        timer = setTimeout(fetchOutput, 1000);  // still running: ask again in 1s
    }
    // finished and nothing left: the loop simply ends
}

onMounted(fetchOutput);

// Leaving the page (Inertia navigation) doesn't reload the browser: stop the loop
// ourselves, or it would keep polling in the background.
onBeforeUnmount(() => {
    stopped = true;
    clearTimeout(timer);
});
</script>

<template>
    <Head :title="task.name" />

    <Link :href="`/servers/${server.id}`" class="text-sm text-zinc-400 hover:text-white">← {{ server.name }}</Link>

    <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="min-w-0 truncate font-mono text-xl font-semibold">{{ task.name }}</h1>
        <StatusBadge :status="status" />
    </div>

    <p class="mt-1 text-sm text-zinc-500">
        {{ task.created_at }}
        <template v-if="task.started_by"> · by {{ task.started_by }}</template>
        <template v-if="duration"> · took {{ duration }}</template>
        <template v-if="exitCode !== null">
            · exit code
            <span :class="exitCode === 0 ? 'text-green-400' : 'text-red-400'">{{ exitCode }}</span>
        </template>
    </p>

    <!-- Back to the conversation where Claude asked for this command (and you approved it). -->
    <Link
        v-if="assistant"
        :href="assistant.url"
        class="mt-3 flex w-fit max-w-full items-center gap-1.5 rounded-md border border-violet-900/60 bg-violet-950/30 px-2.5 py-1 text-xs text-violet-300 hover:border-violet-700 hover:text-violet-200"
    >
        <span class="shrink-0">Requested by the assistant in</span>
        <span class="truncate font-medium">{{ assistant.title }}</span>
        <span class="shrink-0">→</span>
    </Link>

    <button class="mt-4 text-sm text-zinc-400 hover:text-white" @click="showScript = !showScript">
        {{ showScript ? '▾' : '▸' }} Script
    </button>
    <pre v-if="showScript" class="mt-2 overflow-x-auto rounded-lg border border-zinc-800 bg-zinc-900 p-4 text-xs text-zinc-300">{{ task.script }}</pre>

    <div
        ref="logBox"
        class="mt-4 h-[60vh] overflow-auto rounded-lg border border-zinc-800 bg-black p-4 font-mono text-xs leading-relaxed text-zinc-200"
    >
        <!-- {{ }} escapes HTML: server output is shown as text, never rendered as markup. -->
        <pre class="whitespace-pre-wrap break-words">{{ output }}</pre>
        <p v-if="!output && status === 'pending'" class="text-zinc-500">Waiting for a queue worker to pick this up… (is <code>php artisan queue:work</code> running?)</p>
        <p v-else-if="status === 'running'" class="mt-1 animate-pulse text-amber-300">▍</p>
    </div>
</template>
