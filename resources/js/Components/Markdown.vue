<script setup>
import { computed } from 'vue';
import MarkdownIt from 'markdown-it';

/**
 * Renders Claude's answers (it writes Markdown: lists, `code`, ```blocks```, tables).
 *
 * This is one of the very few places Servio uses v-html, so it must be safe:
 *   - html: false → raw HTML in the text is ESCAPED, not rendered. Claude's answers can quote
 *     server output, and server output is untrusted (a log line could contain <script>).
 *   - markdown-it's validateLink refuses javascript:, vbscript: and data: links by default.
 *   - links open in a new tab, with rel="noopener noreferrer" (the new page can't control
 *     ours, and doesn't learn our URL).
 * The rendered HTML is markdown-it's own, not text we didn't control.
 */
const props = defineProps({
    text: { type: String, required: true },
});

const md = new MarkdownIt({ html: false, linkify: true, breaks: true });

const defaultLinkOpen = md.renderer.rules.link_open ?? ((tokens, idx, options, env, self) => self.renderToken(tokens, idx, options));
md.renderer.rules.link_open = (tokens, idx, options, env, self) => {
    tokens[idx].attrSet('target', '_blank');
    tokens[idx].attrSet('rel', 'noopener noreferrer');

    return defaultLinkOpen(tokens, idx, options, env, self);
};

const html = computed(() => md.render(props.text));
</script>

<template>
    <!-- eslint-disable-next-line vue/no-v-html -- safe: see the comment above -->
    <div class="markdown" v-html="html" />
</template>
