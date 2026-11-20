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
 *   requireText   a word the user must type before the confirm button works, e.g. the
 *                 domain of a site being deleted. The promise then resolves to the TYPED
 *                 text (send it to the server, which checks it again) instead of `true`.
 */
export const confirmState = reactive({
    open: false,
    options: {},
    typed: '', // what the user typed, when options.requireText is set
    resolve: null,
});

export function confirmAction(options) {
    // Only one question at a time: a new one answers the previous one with "no".
    confirmState.resolve?.(false);

    return new Promise((resolve) => {
        confirmState.options = { confirmLabel: 'Confirm', cancelLabel: 'Cancel', tone: 'primary', ...options };
        confirmState.typed = '';
        confirmState.resolve = resolve;
        confirmState.open = true;
    });
}

/** Called by ConfirmDialog with the answer. */
export function answerConfirm(confirmed) {
    const { resolve, options, typed } = confirmState;

    // With requireText, "yes" only counts if the text matches exactly.
    if (confirmed && options.requireText && typed !== options.requireText) return;

    confirmState.open = false;
    confirmState.resolve = null;
    resolve?.(confirmed ? (options.requireText ? typed : true) : false);
}
