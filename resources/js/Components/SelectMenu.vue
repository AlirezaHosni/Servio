<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';

/**
 * A themed replacement for <select>: the closed button AND the open list match the app.
 *
 *     <SelectMenu v-model="form.php_version" :options="[{ value: '8.4', label: 'PHP 8.4', hint: 'Recommended' }]" />
 *
 * Built as an ARIA "listbox" so it still works like a real select:
 *   - keyboard: ↓/↑/Enter/Space open it; ↓/↑, Home/End move; Enter/Space choose;
 *     Esc closes; typing letters jumps to a matching option; Tab closes and moves on
 *   - screen readers: aria-haspopup/aria-expanded on the button, role=option + aria-selected
 *     on items, aria-activedescendant follows the highlighted item
 *
 * The list is position: FIXED (placed from the button's position), not teleported to <body>:
 * inside a modal <dialog> (e.g. "Add server") the rest of the page is inert and the dialog
 * may clip what overflows it. A fixed element isn't clipped by the dialog's overflow, and it
 * stays inside the dialog, so it remains clickable.
 */
const props = defineProps({
    options: { type: Array, required: true }, // [{ value, label, hint? }]
    id: { type: String, default: undefined }, // so a <label for="…"> can point at the button
    labelledby: { type: String, default: undefined }, // id of a visible label (name = label + value)
    ariaLabel: { type: String, default: undefined }, // when there is no visible label
    placeholder: { type: String, default: 'Choose…' },
    disabled: { type: Boolean, default: false },
    mono: { type: Boolean, default: false }, // monospace hints (fingerprints, versions)
});

const model = defineModel({ default: null });

const uid = useId();
const buttonId = computed(() => props.id ?? `${uid}-button`);
const valueId = `${uid}-value`;
const listId = `${uid}-list`;
const optionId = (index) => `${uid}-option-${index}`;

const root = ref(null);
const button = ref(null);
const list = ref(null);

const open = ref(false);
const active = ref(0); // highlighted item while open
const opensUp = ref(false);
const position = ref({});

const selectedIndex = computed(() => props.options.findIndex((option) => option.value === model.value));
const selected = computed(() => props.options[selectedIndex.value] ?? null);

// --- Opening and placing ------------------------------------------------------------------
const MAX_HEIGHT = 256; // px, the list's max-h-64

const place = () => {
    const rect = button.value.getBoundingClientRect();
    const needed = Math.min(MAX_HEIGHT, props.options.length * 44 + 8) + 8;
    const below = window.innerHeight - rect.bottom;

    // Open upwards only when it doesn't fit below AND there is more room above.
    opensUp.value = below < needed && rect.top > below;
    position.value = {
        left: `${rect.left}px`,
        minWidth: `${rect.width}px`,
        maxWidth: `${Math.max(rect.width, window.innerWidth - rect.left - 16)}px`,
        ...(opensUp.value ? { bottom: `${window.innerHeight - rect.top + 4}px` } : { top: `${rect.bottom + 4}px` }),
    };
};

const openList = async () => {
    if (props.disabled || open.value || props.options.length === 0) return;

    place();
    active.value = Math.max(selectedIndex.value, 0);
    open.value = true;

    await nextTick();
    list.value?.focus({ preventScroll: true });
    scrollActiveIntoView();
};

const close = (refocus = true) => {
    if (!open.value) return;

    open.value = false;
    if (refocus) button.value?.focus();
};

const choose = (index) => {
    const option = props.options[index];
    if (!option) return;

    model.value = option.value;
    close();
};

// --- Keyboard -------------------------------------------------------------------------------
const scrollActiveIntoView = () => {
    document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' });
};

const move = (index) => {
    active.value = Math.min(Math.max(index, 0), props.options.length - 1);
    nextTick(scrollActiveIntoView);
};

// Type "8" then "5" quickly → jumps to "PHP 8.5"-like labels; resets after half a second.
let typed = '';
let typedTimer = null;
const typeahead = (key) => {
    typed += key.toLowerCase();
    clearTimeout(typedTimer);
    typedTimer = setTimeout(() => (typed = ''), 500);

    const index = props.options.findIndex((option) => String(option.label).toLowerCase().includes(typed));
    if (index >= 0) move(index);
};

const onButtonKeydown = (event) => {
    if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) {
        event.preventDefault();
        openList();
    }
};

const onListKeydown = (event) => {
    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            move(active.value + 1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            move(active.value - 1);
            break;
        case 'Home':
            event.preventDefault();
            move(0);
            break;
        case 'End':
            event.preventDefault();
            move(props.options.length - 1);
            break;
        case 'Enter':
        case ' ':
            event.preventDefault();
            choose(active.value);
            break;
        case 'Escape':
            // Close only the list, not a <dialog> around it (Esc would close that too).
            event.preventDefault();
            event.stopPropagation();
            close();
            break;
        case 'Tab':
            close(false); // let the browser move focus to the next field
            break;
        default:
            if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) typeahead(event.key);
    }
};

// --- Closing when the user goes elsewhere --------------------------------------------------
const onPointerDown = (event) => {
    if (!root.value?.contains(event.target)) close(false);
};

// The list is fixed: if the page (or a dialog) scrolls, it would float away from the button.
const onScroll = (event) => {
    if (!list.value?.contains(event.target)) close(false);
};

const onResize = () => close(false);

const listen = (on) => {
    const method = on ? 'addEventListener' : 'removeEventListener';
    document[method]('pointerdown', onPointerDown, true);
    window[method]('scroll', onScroll, true);
    window[method]('resize', onResize);
};

watch(open, listen);
onBeforeUnmount(() => {
    listen(false);
    clearTimeout(typedTimer);
});
</script>

<template>
    <div ref="root" class="relative">
        <button
            :id="buttonId"
            ref="button"
            type="button"
            :disabled="disabled"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="listId"
            :aria-labelledby="labelledby ? `${labelledby} ${valueId}` : undefined"
            :aria-label="!labelledby && ariaLabel ? `${ariaLabel}: ${selected?.label ?? placeholder}` : undefined"
            class="flex w-full items-center gap-2 rounded-md border bg-zinc-950 px-3 py-2 text-left text-sm transition outline-none hover:border-zinc-500 focus-visible:border-green-500 focus-visible:ring-2 focus-visible:ring-green-500/20 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:border-zinc-700"
            :class="open ? 'border-green-500 ring-2 ring-green-500/20' : 'border-zinc-700'"
            @click="open ? close() : openList()"
            @keydown="onButtonKeydown"
        >
            <span :id="valueId" class="min-w-0 flex-1 truncate">
                <template v-if="selected">
                    {{ selected.label }}
                    <span v-if="selected.hint" class="ml-1.5 text-xs text-zinc-500" :class="mono && 'font-mono'">{{ selected.hint }}</span>
                </template>
                <span v-else class="text-zinc-500">{{ placeholder }}</span>
            </span>
            <svg
                class="size-4 shrink-0 text-zinc-500 transition-transform duration-150"
                :class="open && 'rotate-180 text-zinc-300'"
                viewBox="0 0 20 20"
                fill="currentColor"
                aria-hidden="true"
            >
                <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
            </svg>
        </button>

        <Transition
            enter-active-class="transition duration-100 ease-out"
            enter-from-class="scale-95 opacity-0"
            leave-active-class="transition duration-75 ease-in"
            leave-to-class="scale-95 opacity-0"
        >
            <ul
                v-if="open"
                :id="listId"
                ref="list"
                role="listbox"
                tabindex="-1"
                :aria-labelledby="labelledby ?? buttonId"
                :aria-activedescendant="optionId(active)"
                class="fixed z-50 max-h-64 overflow-auto rounded-lg border border-zinc-700 bg-zinc-900 p-1 shadow-xl shadow-black/60 outline-none"
                :class="opensUp ? 'origin-bottom' : 'origin-top'"
                :style="position"
                @keydown="onListKeydown"
            >
                <li
                    v-for="(option, index) in options"
                    :id="optionId(index)"
                    :key="option.value"
                    role="option"
                    :aria-selected="option.value === model"
                    class="flex cursor-pointer items-center gap-3 rounded-md px-3 py-2 text-sm select-none"
                    :class="index === active ? 'bg-zinc-800 text-white' : 'text-zinc-300'"
                    @mousemove="active = index"
                    @click="choose(index)"
                >
                    <span class="min-w-0 flex-1">
                        <span class="block truncate" :class="option.value === model && 'font-medium text-white'">{{ option.label }}</span>
                        <span v-if="option.hint" class="block truncate text-xs text-zinc-500" :class="mono && 'font-mono'">{{ option.hint }}</span>
                    </span>
                    <svg
                        v-if="option.value === model"
                        class="size-4 shrink-0 text-green-400"
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        aria-hidden="true"
                    >
                        <path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.58l7.3-7.3a1 1 0 0 1 1.4 0Z" clip-rule="evenodd" />
                    </svg>
                </li>
            </ul>
        </Transition>
    </div>
</template>
