<script setup>
// Used for both server statuses (new/connecting/connected/failed)
// and task statuses (pending/running/finished/failed/timed_out).
defineProps({
    status: { type: String, required: true },
});

const styles = {
    new: 'bg-zinc-800 text-zinc-300',
    pending: 'bg-zinc-800 text-zinc-300',
    connecting: 'bg-amber-500/15 text-amber-300',
    running: 'bg-amber-500/15 text-amber-300',
    connected: 'bg-green-500/15 text-green-400',
    finished: 'bg-green-500/15 text-green-400',
    failed: 'bg-red-500/15 text-red-400',
    timed_out: 'bg-orange-500/15 text-orange-300',
};

const busy = ['connecting', 'running', 'pending'];
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium" :class="styles[status]">
        <span class="size-1.5 rounded-full bg-current" :class="{ 'animate-pulse': busy.includes(status) }" />
        {{ status.replace('_', ' ') }}
    </span>
</template>
