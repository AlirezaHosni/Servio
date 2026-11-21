<script setup>
// Used for server statuses (new/connecting/connected/failed), task statuses
// (pending/running/finished/failed/timed_out), conversation statuses
// (idle/thinking/awaiting_approval/failed) and tool call statuses
// (pending_approval/approved/rejected/running/completed/failed) and provisioning
// statuses (provisioning/provisioned/failed).
defineProps({
    status: { type: String, required: true },
});

const styles = {
    new: 'bg-zinc-800 text-zinc-300',
    pending: 'bg-zinc-800 text-zinc-300',
    idle: 'bg-zinc-800 text-zinc-300',
    connecting: 'bg-amber-500/15 text-amber-300',
    running: 'bg-amber-500/15 text-amber-300',
    thinking: 'bg-sky-500/15 text-sky-300',
    approved: 'bg-amber-500/15 text-amber-300',
    awaiting_approval: 'bg-violet-500/15 text-violet-300',
    pending_approval: 'bg-violet-500/15 text-violet-300',
    connected: 'bg-green-500/15 text-green-400',
    finished: 'bg-green-500/15 text-green-400',
    completed: 'bg-green-500/15 text-green-400',
    provisioning: 'bg-amber-500/15 text-amber-300',
    provisioned: 'bg-green-500/15 text-green-400',
    creating: 'bg-amber-500/15 text-amber-300',
    deleting: 'bg-amber-500/15 text-amber-300',
    deploying: 'bg-sky-500/15 text-sky-300',
    securing: 'bg-sky-500/15 text-sky-300',
    active: 'bg-green-500/15 text-green-400',
    failed: 'bg-red-500/15 text-red-400',
    rejected: 'bg-red-500/15 text-red-400',
    timed_out: 'bg-orange-500/15 text-orange-300',
};

const busy = ['connecting', 'running', 'pending', 'thinking', 'approved', 'awaiting_approval', 'pending_approval', 'provisioning', 'creating', 'deleting', 'deploying', 'securing'];
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium" :class="styles[status]">
        <span class="size-1.5 rounded-full bg-current" :class="{ 'animate-pulse': busy.includes(status) }" />
        {{ status.replaceAll('_', ' ') }}
    </span>
</template>
