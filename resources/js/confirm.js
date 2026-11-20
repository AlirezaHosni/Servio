import { reactive } from 'vue';

/**
 * A themed replacement for window.confirm(), with the same "ask, then continue" shape:
 *
 *     if (await confirmAction({ title: 'Delete this key?', confirmLabel: 'Delete', tone: 'danger' })) {
 *         router.delete(...);
 *     }
 *
 * One shared dialog (ConfirmDialog.vue, mounted once in AppLayout) shows whatever is in
 * `confirmState`. confirmAction() returns a Promise that resolves to true (confirmed) or false
 * (cancelled, Esc, clicked outside). Pages don't need their own dialog markup.
 *
 * Options:
 *   title         the question                       "Remove “web-1” from Servio?"
 *   message       one short paragraph (optional)
 *   details       a list of bullet points (optional) ['nginx and PHP 8.4', …]
 *   warning       a highlighted caution (optional)
 *   confirmLabel  the button text                    'Remove server'   (default 'Confirm')
 *   cancelLabel   default 'Cancel'
 *   tone          'primary' (green) | 'danger' (red; Cancel gets the focus)
 */
export const confirmState = reactive({
    open: false,
    options: {},
    resolve: null,
});

export function confirmAction(options) {
    // Only one question at a time: a new one answers the previous one with "no".
    confirmState.resolve?.(false);

    return new Promise((resolve) => {
        confirmState.options = { confirmLabel: 'Confirm', cancelLabel: 'Cancel', tone: 'primary', ...options };
        confirmState.resolve = resolve;
        confirmState.open = true;
    });
}

/** Called by ConfirmDialog with the answer. */
export function answerConfirm(confirmed) {
    const resolve = confirmState.resolve;

    confirmState.open = false;
    confirmState.resolve = null;
    resolve?.(confirmed);
}
