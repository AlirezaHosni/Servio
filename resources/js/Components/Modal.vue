<script setup>
import { ref, watch } from 'vue';

/**
 * Reusable modal on top of the native <dialog> element.
 * dialog.showModal() gives us for free: a backdrop, Esc to close, focus moved into the
 * dialog and trapped there, the rest of the page made inert, and screen-reader semantics.
 *
 * Usage:  <Modal v-model:open="showForm" title="Add server"> ...form... </Modal>
 */
const props = defineProps({
    title: { type: String, required: true },
    maxWidth: { type: String, default: 'max-w-lg' },
});

// defineModel = Vue 3.4+ shortcut for a prop + "update:open" event (two-way binding).
const open = defineModel('open', { type: Boolean, default: false });

const emit = defineEmits(['close']);

const dialog = ref(null);

watch(open, (isOpen) => {
    if (isOpen && !dialog.value.open) {
        dialog.value.showModal();
    } else if (!isOpen && dialog.value.open) {
        dialog.value.close();
    }
});

// Fires for Esc AND for dialog.close(): keep `open` in sync and tell the parent.
const onClose = () => {
    open.value = false;
    emit('close');
};

// A click whose target is the <dialog> itself = a click on the backdrop (outside the panel).
const onBackdropClick = (event) => {
    if (event.target === dialog.value) {
        open.value = false;
    }
};
</script>

<template>
    <dialog
        ref="dialog"
        :aria-label="props.title"
        class="m-auto w-full rounded-xl border border-zinc-800 bg-zinc-900 p-0 text-zinc-100 shadow-2xl backdrop:bg-black/70 backdrop:backdrop-blur-sm"
        :class="props.maxWidth"
        @close="onClose"
        @click="onBackdropClick"
    >
        <div class="flex items-center justify-between border-b border-zinc-800 px-5 py-4">
            <h2 class="font-semibold">{{ props.title }}</h2>
            <button type="button" class="rounded p-1 text-zinc-400 hover:bg-zinc-800 hover:text-white" aria-label="Close" @click="open = false">
                ✕
            </button>
        </div>

        <div class="px-5 py-5">
            <slot />
        </div>
    </dialog>
</template>
