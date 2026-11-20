<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { answerConfirm, confirmState } from '../confirm.js';

/**
 * The one dialog behind confirmAction() (see resources/js/confirm.js). Mounted once in AppLayout.
 *
 * Native <dialog> + showModal(), like Modal.vue: backdrop, Esc, focus trapped inside, the page
 * behind made inert, all for free. Esc and a click on the backdrop mean "no".
 *
 * Focus starts on the SAFE button: Cancel for dangerous actions (a reflexive Enter must not
 * delete anything), the confirm button for normal ones.
 */
const dialog = ref(null);
const cancelButton = ref(null);
const confirmButton = ref(null);

const options = computed(() => confirmState.options);
const danger = computed(() => options.value.tone === 'danger');

const textInput = ref(null);
const textMatches = computed(() => !options.value.requireText || confirmState.typed === options.value.requireText);

watch(
    () => confirmState.open,
    async (open) => {
        if (open && !dialog.value.open) {
            dialog.value.showModal();
            await nextTick();
            // Typed confirmation: start in the text field. Otherwise the safe button.
            (options.value.requireText ? textInput : danger.value ? cancelButton : confirmButton).value?.focus();
        } else if (!open && dialog.value.open) {
            dialog.value.close();
        }
    },
);

// Esc, or close() from the watcher above. If still open in our state, it's a "no".
const onClose = () => {
    if (confirmState.open) answerConfirm(false);
};

const onBackdropClick = (event) => {
    if (event.target === dialog.value) answerConfirm(false);
};
</script>

<template>
    <dialog
        ref="dialog"
        :aria-labelledby="'confirm-title'"
        :aria-describedby="options.message ? 'confirm-message' : undefined"
        class="m-auto w-[calc(100%-2rem)] max-w-md rounded-xl border border-zinc-800 bg-zinc-900 p-0 text-zinc-100 shadow-2xl shadow-black/60 backdrop:bg-black/70 backdrop:backdrop-blur-sm"
        @close="onClose"
        @click="onBackdropClick"
    >
        <div class="flex gap-4 px-5 pt-5">
            <!-- Icon: a question for normal actions, a warning sign for dangerous ones -->
            <div
                class="flex size-10 shrink-0 items-center justify-center rounded-full"
                :class="danger ? 'bg-red-500/15 text-red-400' : 'bg-green-500/15 text-green-400'"
                aria-hidden="true"
            >
                <svg v-if="danger" class="size-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M8.49 2.87a1.75 1.75 0 0 1 3.02 0l6.28 10.9A1.75 1.75 0 0 1 16.28 16.4H3.72a1.75 1.75 0 0 1-1.51-2.63l6.28-10.9ZM10 6.5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 6.5Zm0 7.5a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd" />
                </svg>
                <svg v-else class="size-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0Zm-8-4.25a2.25 2.25 0 0 0-2.18 1.69.75.75 0 1 0 1.45.37.75.75 0 1 1 1.33.6l-.84.62A1.75 1.75 0 0 0 9 10.43v.32a.75.75 0 0 0 1.5 0v-.32a.25.25 0 0 1 .1-.2l.84-.63A2.25 2.25 0 0 0 10 5.75ZM10 15a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd" />
                </svg>
            </div>

            <div class="min-w-0 flex-1 pb-1">
                <h2 id="confirm-title" class="pt-2 font-semibold break-words">{{ options.title }}</h2>

                <p v-if="options.message" id="confirm-message" class="mt-2 text-sm text-zinc-400">{{ options.message }}</p>

                <ul v-if="options.details?.length" class="mt-3 space-y-1.5 text-sm text-zinc-300">
                    <li v-for="detail in options.details" :key="detail" class="flex gap-2">
                        <span class="mt-2 size-1 shrink-0 rounded-full bg-zinc-500" aria-hidden="true" />
                        <span>{{ detail }}</span>
                    </li>
                </ul>

                <p
                    v-if="options.warning"
                    class="mt-4 rounded-md border px-3 py-2 text-sm"
                    :class="danger ? 'border-red-900/70 bg-red-950/40 text-red-200' : 'border-amber-900/70 bg-amber-950/30 text-amber-200'"
                >
                    {{ options.warning }}
                </p>

                <!-- Typed confirmation for actions that can't be undone -->
                <label v-if="options.requireText" class="mt-4 block text-sm text-zinc-400">
                    Type <code class="rounded bg-zinc-800 px-1.5 py-0.5 font-mono text-zinc-100 select-all">{{ options.requireText }}</code> to confirm
                    <input
                        ref="textInput"
                        v-model="confirmState.typed"
                        type="text"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        class="mt-2 w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm text-zinc-100 outline-none focus:border-red-500"
                        @keydown.enter.prevent="answerConfirm(true)"
                    />
                </label>
            </div>
        </div>

        <div class="mt-5 flex flex-col-reverse gap-2 border-t border-zinc-800 bg-zinc-950/40 px-5 py-4 sm:flex-row sm:justify-end">
            <button
                ref="cancelButton"
                type="button"
                class="rounded-md border border-zinc-700 px-4 py-2 text-sm whitespace-nowrap text-zinc-300 hover:bg-zinc-800 hover:text-white"
                @click="answerConfirm(false)"
            >
                {{ options.cancelLabel }}
            </button>
            <button
                ref="confirmButton"
                type="button"
                :disabled="!textMatches"
                class="rounded-md px-4 py-2 text-sm font-medium whitespace-nowrap text-white disabled:cursor-not-allowed disabled:opacity-40"
                :class="danger ? 'bg-red-600 hover:bg-red-500' : 'bg-green-600 hover:bg-green-500'"
                @click="answerConfirm(true)"
            >
                {{ options.confirmLabel }}
            </button>
        </div>
    </dialog>
</template>
