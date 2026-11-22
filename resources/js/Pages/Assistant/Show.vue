<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import Markdown from '../../Components/Markdown.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import { confirmAction } from '../../confirm.js';

const props = defineProps({
    conversation: { type: Object, required: true },
    items: { type: Array, required: true }, // user / assistant / tool items, in order (ConversationPresenter)
});

// --- Live updates -----------------------------------------------------------------------
// Poll only while something can change by itself: Claude is thinking, or an approved command
// is running. While it waits for YOUR decision, nothing changes, so no polling.
const { start, stop } = usePoll(1500, { only: ['conversation', 'items'] }, { autoStart: false });

const working = computed(() => props.conversation.status === 'thinking' || props.items.some((item) => item.is_active));

watch(working, (busy) => (busy ? start() : stop()), { immediate: true });

const waitingForMe = computed(() => props.items.some((item) => item.needs_decision));

// --- Auto-scroll ------------------------------------------------------------------------
// Follow new items, but only if the user is already near the bottom (don't yank them away
// while they read something above).
const nearBottom = () => window.innerHeight + window.scrollY >= document.body.scrollHeight - 200;
const scrollToBottom = () => window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });

onMounted(() => window.scrollTo({ top: document.body.scrollHeight }));

watch(
    () => props.items.length,
    async () => {
        const follow = nearBottom();
        await nextTick();
        if (follow) scrollToBottom();
    },
);

// --- Sending ----------------------------------------------------------------------------
const form = useForm({ message: '' });

const send = () => {
    if (props.conversation.is_busy || !form.message.trim()) return;

    form.post(`/assistant/${props.conversation.id}/messages`, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            nextTick(scrollToBottom);
        },
    });
};

// --- Approve / reject -------------------------------------------------------------------
const deciding = ref(null); // id of the call being sent, to disable its buttons
const rejecting = ref(null); // id of the call whose "why?" box is open
const note = ref('');

const decide = (call, action, data = {}) => {
    deciding.value = call.id;
    router.post(`/assistant/${props.conversation.id}/tool-calls/${call.id}/${action}`, data, {
        preserveScroll: true,
        onFinish: () => {
            deciding.value = null;
            rejecting.value = null;
            note.value = '';
        },
    });
};

// Destructive tools (delete_site): the approver types the domain first. Checked on the server too.
const typed = ref({}); // call id → what was typed
const confirmed = (call) => !call.confirm_text || typed.value[call.id] === call.confirm_text;

const approve = (call) => decide(call, 'approve', call.confirm_text ? { confirm_text: typed.value[call.id] ?? '' } : {});
const reject = (call) => decide(call, 'reject', { note: note.value });

// How much a tool can change (decided in Servio's code per tool, never by Claude).
const riskLabels = {
    change: { text: 'Changes the server', class: 'bg-amber-500/15 text-amber-300' },
    destructive: { text: 'Destructive', class: 'bg-red-500/15 text-red-400' },
};

const destroy = async () => {
    const ok = await confirmAction({
        title: 'Delete this conversation?',
        message: 'Commands that already ran are not undone. Their tasks stay in the server history.',
        confirmLabel: 'Delete conversation',
        tone: 'danger',
    });

    if (ok) router.delete(`/assistant/${props.conversation.id}`);
};

const formatNumber = (n) => new Intl.NumberFormat().format(n);
</script>

<template>
    <Head :title="conversation.title" />

    <Link href="/assistant" class="text-sm text-zinc-400 hover:text-white">← Assistant</Link>

    <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="min-w-0 truncate text-xl font-semibold">{{ conversation.title }}</h1>
        <StatusBadge :status="conversation.status" />
        <span class="text-xs text-zinc-500" :title="`${formatNumber(conversation.tokens.cached)} of the input tokens were read from the cache`">
            {{ formatNumber(conversation.tokens.input) }} in · {{ formatNumber(conversation.tokens.output) }} out tokens
        </span>
        <button class="ml-auto rounded-md px-3 py-1.5 text-sm text-red-400 hover:bg-red-950/50" @click="destroy">Delete</button>
    </div>

    <div class="mt-6 space-y-5">
        <template v-for="item in items" :key="item.key">
            <!-- What I typed -->
            <div v-if="item.kind === 'user'" class="flex justify-end">
                <!-- {{ }} = plain text, escaped. My own text needs no Markdown. -->
                <p class="max-w-[85%] rounded-2xl rounded-br-sm bg-zinc-800 px-4 py-2.5 text-sm whitespace-pre-wrap">{{ item.text }}</p>
            </div>

            <!-- Claude's answer -->
            <div v-else-if="item.kind === 'assistant'" class="max-w-[95%] text-sm text-zinc-200">
                <Markdown :text="item.text" />
            </div>

            <!-- A tool Claude asked for -->
            <div
                v-else-if="item.kind === 'tool'"
                class="rounded-lg border text-sm"
                :class="item.needs_decision ? 'border-violet-700 bg-violet-950/20' : 'border-zinc-800 bg-zinc-900/50'"
            >
                <div class="flex flex-wrap items-center gap-3 px-4 py-3">
                    <span class="text-zinc-500">{{ item.script !== null ? '›_' : '⚙' }}</span>
                    <span class="min-w-0 flex-1 font-medium">{{ item.summary }}</span>
                    <span
                        v-if="item.needs_decision && riskLabels[item.risk]"
                        class="rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap"
                        :class="riskLabels[item.risk].class"
                    >
                        {{ riskLabels[item.risk].text }}
                    </span>
                    <StatusBadge :status="item.status" />
                </div>

                <div v-if="item.reason || item.script !== null" class="space-y-3 border-t border-zinc-800 px-4 py-3">
                    <p v-if="item.reason" class="text-zinc-300"><span class="text-zinc-500">Why:</span> {{ item.reason }}</p>
                    <!-- The approver must READ this: shown in full, as plain text. -->
                    <pre
                        v-if="item.script !== null"
                        class="overflow-x-auto rounded-md border border-zinc-800 bg-zinc-950 p-3 font-mono text-xs text-zinc-200"
                    >{{ item.script }}</pre>
                </div>

                <!-- Waiting for MY decision -->
                <div v-if="item.needs_decision" class="space-y-3 border-t border-violet-900/60 px-4 py-3">
                    <template v-if="rejecting === item.id">
                        <input
                            v-model="note"
                            type="text"
                            maxlength="1000"
                            placeholder="Why not? (optional, Claude will read it)"
                            class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm outline-none focus:border-red-500"
                            @keydown.enter.prevent="reject(item)"
                        />
                        <div class="flex flex-wrap gap-2">
                            <button
                                :disabled="deciding === item.id"
                                class="min-w-24 shrink-0 rounded-md bg-red-600 px-4 py-2 text-sm font-medium whitespace-nowrap text-white hover:bg-red-500 disabled:opacity-50"
                                @click="reject(item)"
                            >
                                Reject
                            </button>
                            <button
                                class="shrink-0 rounded-md px-4 py-2 text-sm whitespace-nowrap text-zinc-400 hover:text-white"
                                @click="rejecting = null"
                            >
                                Cancel
                            </button>
                        </div>
                    </template>
                    <div v-else class="flex flex-wrap items-center gap-2">
                        <div v-if="item.confirm_text" class="w-full">
                            <label :for="`confirm-${item.id}`" class="mb-1 block text-xs text-red-300">
                                This can't be undone. Type <code class="font-mono text-red-200">{{ item.confirm_text }}</code> to approve.
                            </label>
                            <input
                                :id="`confirm-${item.id}`"
                                v-model="typed[item.id]"
                                type="text"
                                spellcheck="false"
                                autocomplete="off"
                                autocapitalize="off"
                                class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-red-500"
                            />
                        </div>
                        <button
                            :disabled="deciding === item.id || !confirmed(item)"
                            class="shrink-0 rounded-md px-4 py-2 text-sm font-medium whitespace-nowrap text-white disabled:opacity-50"
                            :class="item.risk === 'destructive' ? 'bg-red-600 hover:bg-red-500' : 'bg-green-600 hover:bg-green-500'"
                            @click="approve(item)"
                        >
                            Approve and run
                        </button>
                        <button
                            :disabled="deciding === item.id"
                            class="min-w-24 shrink-0 rounded-md border border-zinc-700 px-4 py-2 text-sm whitespace-nowrap hover:bg-zinc-800 disabled:opacity-50"
                            @click="rejecting = item.id"
                        >
                            Reject…
                        </button>
                        <span v-if="item.script !== null" class="text-xs text-zinc-500">Read the script before approving: it runs exactly as shown.</span>
                        <span v-else class="text-xs text-zinc-500">Runs the same steps as Servio's button for this.</span>
                    </div>
                </div>

                <!-- After the decision -->
                <div
                    v-else-if="item.decided_by || item.task || item.result"
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-zinc-800 px-4 py-2.5 text-xs text-zinc-400"
                >
                    <span v-if="item.decided_by">
                        {{ item.status === 'rejected' ? 'Rejected' : 'Approved' }} by {{ item.decided_by }}<template v-if="item.decision_note">: “{{ item.decision_note }}”</template>
                    </span>
                    <Link v-if="item.task" :href="item.task.url" class="text-green-400 hover:underline">Open the live log →</Link>
                    <details v-if="item.result && item.status !== 'rejected'" class="w-full">
                        <summary class="cursor-pointer select-none hover:text-white">What Claude received</summary>
                        <pre
                            class="mt-2 max-h-80 overflow-auto rounded-md border bg-zinc-950 p-3 font-mono whitespace-pre-wrap"
                            :class="item.is_error ? 'border-red-900 text-red-300' : 'border-zinc-800 text-zinc-300'"
                        >{{ item.result }}</pre>
                    </details>
                </div>
            </div>
        </template>

        <!-- Status at the end of the chat -->
        <p v-if="conversation.status === 'thinking'" class="animate-pulse text-sm text-sky-300">Claude is thinking…</p>
        <p v-else-if="waitingForMe" class="text-sm text-violet-300">Waiting for your decision on the command above.</p>
        <div v-else-if="conversation.status === 'failed'" class="rounded-md border border-red-800 bg-red-950/40 px-4 py-3 text-sm text-red-300">
            {{ conversation.last_error }}
        </div>
    </div>

    <!-- Next message -->
    <form class="sticky bottom-0 mt-8 border-t border-zinc-800 bg-zinc-950 pt-4 pb-6" @submit.prevent="send">
        <div class="flex items-end gap-3">
            <textarea
                v-model="form.message"
                rows="2"
                :disabled="conversation.is_busy"
                :placeholder="conversation.is_busy ? 'Wait for the assistant (or decide on the pending command)…' : 'Reply…  (Ctrl+Enter to send)'"
                class="min-w-0 flex-1 rounded-lg border border-zinc-700 bg-zinc-900 px-4 py-2.5 text-sm outline-none focus:border-green-500 disabled:opacity-50"
                @keydown.ctrl.enter="send"
            />
            <button
                type="submit"
                :disabled="conversation.is_busy || form.processing || !form.message.trim()"
                class="rounded-md bg-green-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50"
            >
                Send
            </button>
        </div>
        <p v-if="form.errors.message" class="mt-2 text-sm text-red-400">{{ form.errors.message }}</p>
    </form>
</template>
