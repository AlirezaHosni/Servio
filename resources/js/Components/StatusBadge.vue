<script setup>
defineProps({
    status: { type: String, required: true }, // App\Enums\ServerStatus values
});

const styles = {
    new: 'bg-zinc-800 text-zinc-300',
    connecting: 'bg-amber-500/15 text-amber-300',
    connected: 'bg-green-500/15 text-green-400',
    failed: 'bg-red-500/15 text-red-400',
};
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium" :class="styles[status]">
        <span class="size-1.5 rounded-full bg-current" :class="{ 'animate-pulse': status === 'connecting' }" />
        {{ status }}
    </span>
</template>
