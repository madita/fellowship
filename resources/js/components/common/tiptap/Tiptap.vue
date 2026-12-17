<template>
    <div
        class="tiptap-editor"
        :class="{
            'tiptap-editor--focused': focused,
            'tiptap-editor--readonly': readonly,
        }"
    >
        <editor-toolbar
            v-if="editorReady && editor && !readonly"
            :editor="editor"
            :mode="type"
            :footnotes="footnotes"
            @link="openLinkDialog"
            @image="addImage"
            @footnote="openFootnoteDialog()"
        />

        <div class="editor-content-wrapper">
            <div v-if="showPlaceholder" class="editor-placeholder">{{ placeholder }}</div>
            <editor-content :editor="editor" />
        </div>

        <div v-if="editorReady && editor" class="editor-footer">
            <!-- The notes of this text, in the order they are referred to. The
                 numbers in the text are small on purpose, so the notes
                 themselves are readable and reachable from down here. -->
            <div v-if="footnotes && footnoteList.length" class="footnote-panel">
                <button type="button" class="footnote-panel__header" @click="footnotePanelOpen = !footnotePanelOpen">
                    <v-icon size="18" class="mr-2">mdi-note-text-outline</v-icon>
                    <span class="text-caption font-weight-medium">
                        {{ $t('editor.footnoteCount', footnoteList.length) }}
                    </span>
                    <v-icon size="18" class="footnote-panel__chevron">{{ footnotePanelOpen ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                </button>

                <v-expand-transition>
                    <ol v-show="footnotePanelOpen" class="footnote-panel__list">
                        <li v-for="note in footnoteList" :key="note.pos" class="footnote-panel__item">
                            <button
                                type="button"
                                class="footnote-panel__text"
                                :title="$t('editor.footnoteGoTo')"
                                @click="goToFootnote(note)"
                            >
                                <span v-if="note.html" v-html="note.html" />
                                <span v-else>{{ $t('editor.footnoteEmpty') }}</span>
                            </button>
                            <v-btn
                                icon="mdi-pencil-outline"
                                size="x-small"
                                variant="text"
                                :title="$t('editor.editFootnote')"
                                :disabled="readonly"
                                @click="openFootnoteDialog(note)"
                            />
                            <v-btn
                                icon="mdi-delete-outline"
                                size="x-small"
                                variant="text"
                                :title="$t('editor.removeFootnote')"
                                :disabled="readonly"
                                @click="removeFootnoteAt(note.pos)"
                            />
                        </li>
                    </ol>
                </v-expand-transition>
            </div>

            <!-- How much has been written, and how much is left where that is
                 capped. Shown while writing, not only once the cap is near. -->
            <div
                class="editor-status"
                :class="{
                    'editor-status--warning': limit && characters >= limit * 0.9 && characters < limit,
                    'editor-status--error': limit && characters >= limit,
                }"
            >
                <span class="text-caption text-medium-emphasis">
                    {{ $t('editor.wordCount', words) }}
                </span>
                <v-spacer />
                <div v-if="limit" class="d-flex align-center ga-2">
                    <v-progress-circular
                        :model-value="Math.min(percentage, 100)"
                        :color="percentage >= 100 ? 'error' : percentage >= 90 ? 'warning' : 'primary'"
                        size="16"
                        width="2"
                    />
                    <span class="text-caption">{{ characters }}/{{ limit }}</span>
                </div>
                <span v-else class="text-caption text-medium-emphasis">
                    {{ $t('editor.characterCount', characters) }}
                </span>
            </div>
        </div>

        <!-- Bubble Menu: what a selection is usually for -->
        <bubble-menu
            v-if="editorReady && editor && !readonly"
            :editor="editor"
            :tippy-options="{ duration: 100, placement: 'top' }"
            class="bubble-menu"
        >
            <v-card class="bubble-menu-content" elevation="8">
                <div class="d-flex pa-1 ga-1">
                    <v-btn
                        v-for="action in bubbleActions"
                        :key="action.key"
                        :class="{ 'is-active': action.active }"
                        :title="action.label"
                        icon
                        size="small"
                        variant="text"
                        @click="action.run()"
                    >
                        <v-icon size="16">{{ action.icon }}</v-icon>
                    </v-btn>
                </div>
            </v-card>
        </bubble-menu>

        <editor-insert-dialogs ref="insertsRef" :editor="editor" />
    </div>
</template>

<script setup>
import { ref, watch, computed, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { BubbleMenu, useEditor, EditorContent } from '@tiptap/vue-3';
import CharacterCount from '@tiptap/extension-character-count';
import StarterKit from '@tiptap/starter-kit';
import Table from '@tiptap/extension-table';
import TableCell from '@tiptap/extension-table-cell';
import TableHeader from '@tiptap/extension-table-header';
import TableRow from '@tiptap/extension-table-row';
import Link from '@tiptap/extension-link';
import Image from '@tiptap/extension-image';

import CustomMention from './mention/CustomMention.js';
import suggestion from './mention/suggestion.js';
import Footnote from './extensions/Footnote.js';
import EditorToolbar from './EditorToolbar.vue';
import EditorInsertDialogs from './EditorInsertDialogs.vue';
import { collectFootnotes, noteDisplayHtml } from '@/utils/footnotes.js';

const props = defineProps({
    // 'full' is the whole toolbar, 'simple' the few controls a reply needs
    type: {
        type: String,
        default: 'full',
    },
    modelValue: {
        type: String,
        default: '',
    },
    limit: {
        type: Number,
        default: null,
    },
    placeholder: {
        type: String,
        default: '',
    },
    readonly: {
        type: Boolean,
        default: false,
    },
    footnotes: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits(['update:modelValue']);

const { t } = useI18n();

const insertsRef = ref(null);
const footnotePanelOpen = ref(true);
const focused = ref(false);
const editorReady = ref(false);

const editor = useEditor({
    content: props.modelValue,
    editable: !props.readonly,
    onCreate: () => {
        editorReady.value = true;
    },
    extensions: [
        StarterKit,
        Table.configure({
            resizable: true,
        }),
        TableRow,
        TableHeader,
        TableCell,
        Image.configure({
            inline: false,
            allowBase64: true,
        }),
        Link.configure({
            openOnClick: false,
            HTMLAttributes: {
                class: 'editor-link',
            },
        }),
        CharacterCount.configure({
            limit: props.limit,
        }),
        CustomMention.extend({
            name: 'mention',
        }).configure({
            HTMLAttributes: {
                class: 'mention',
            },
            suggestion,
        }),
        // Always on, button or not: a text that holds notes has to keep
        // them when it passes through an editor that cannot add any.
        Footnote.configure({
            onEdit: target => openFootnoteDialog(target),
        }),
    ],
    editorProps: {
        attributes: {
            class: 'tiptap-content',
        },
        handleKeyDown: (view, event) => {
            // The shortcut every editor has for a link
            if ((event.metaKey || event.ctrlKey) && !event.altKey && (event.key || '').toLowerCase() === 'k') {
                openLinkDialog();
                return true;
            }
            return false;
        },
    },
    onFocus: () => {
        focused.value = true;
    },
    onBlur: () => {
        focused.value = false;
    },
    onUpdate: ({ editor }) => {
        emit('update:modelValue', editor.getHTML());
    },
});

const characters = computed(() => (editorReady.value && editor.value)
    ? editor.value.storage.characterCount.characters()
    : 0);

const words = computed(() => (editorReady.value && editor.value)
    ? editor.value.storage.characterCount.words()
    : 0);

const percentage = computed(() => {
    if (!props.limit) return 0;
    return Math.round((100 / props.limit) * characters.value);
});

const showPlaceholder = computed(() => Boolean(props.placeholder)
    && editorReady.value
    && editor.value?.isEmpty);

// Read from the document itself, so the list is never a copy that can drift
const footnoteList = computed(() => ((editorReady.value && editor.value)
    ? collectFootnotes(editor.value.state.doc)
    : []).map(note => ({ ...note, html: noteDisplayHtml(note.text) })));

const bubbleActions = computed(() => {
    if (!editor.value) return [];
    const chain = () => editor.value.chain().focus();

    return [
        { key: 'bold', icon: 'mdi-format-bold', label: t('editor.bold'), active: editor.value.isActive('bold'), run: () => chain().toggleBold().run() },
        { key: 'italic', icon: 'mdi-format-italic', label: t('editor.italic'), active: editor.value.isActive('italic'), run: () => chain().toggleItalic().run() },
        { key: 'strike', icon: 'mdi-format-strikethrough-variant', label: t('editor.strikeThrough'), active: editor.value.isActive('strike'), run: () => chain().toggleStrike().run() },
        { key: 'link', icon: 'mdi-link-variant', label: t('editor.addLink'), active: editor.value.isActive('link'), run: () => openLinkDialog() },
        ...(props.footnotes ? [{
            key: 'footnote',
            icon: 'mdi-note-text-outline',
            label: t('editor.addFootnote'),
            active: editor.value.isActive('footnote'),
            run: () => openFootnoteDialog(),
        }] : []),
    ];
});

const openLinkDialog = () => insertsRef.value?.openLink();
const addImage = () => insertsRef.value?.openMedia();
const openFootnoteDialog = (note = null) => insertsRef.value?.openFootnote(note);

const removeFootnoteAt = (pos) => {
    editor.value.commands.removeFootnote(pos);
};

// From the list back to the place in the text the note belongs to
const goToFootnote = (note) => {
    editor.value.chain().focus().setNodeSelection(note.pos).scrollIntoView().run();
};

const focusEditor = () => {
    editor.value?.commands.focus();
};

watch(() => props.modelValue, (value) => {
    if (!editor.value) return;

    const isSame = editor.value.getHTML() === value;
    if (isSame) return;

    editor.value.commands.setContent(value, false);
});

watch(() => props.readonly, (value) => {
    editor.value?.setEditable(!value);
});

onBeforeUnmount(() => {
    if (editor.value) {
        editor.value.destroy();
    }
});

defineExpose({ focusEditor, focus: focusEditor });
</script>

<style scoped>
/* One line around the writing, and none inside it */
.tiptap-editor {
    display: flex;
    flex-direction: column;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    background: rgb(var(--v-theme-surface));
    transition: border-color 0.15s ease;
}

/* The box answers the cursor the way a text field does. This is the theme's
   own colour on a border that is there anyway, not the ring a browser draws
   around a focused element — that one stays off. */
.tiptap-editor--focused {
    border-color: rgb(var(--v-theme-primary));
}

/* Rounded with the box, so the toolbar does not square off its corners */
.tiptap-editor :deep(.editor-toolbar) {
    border-radius: 7px 7px 0 0;
}

.tiptap-editor--readonly {
    background: rgba(var(--v-theme-on-surface), 0.02);
}

.editor-content-wrapper {
    position: relative;
}

.editor-placeholder {
    position: absolute;
    top: 16px;
    left: 16px;
    right: 16px;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    pointer-events: none;
}

.editor-footer {
    margin-top: 4px;
    border-radius: 0 0 7px 7px;
}

.footnote-panel__header {
    display: flex;
    align-items: center;
    width: 100%;
    padding: 6px 12px;
    color: inherit;
    cursor: pointer;
}

.footnote-panel__chevron {
    margin-left: auto;
}

.footnote-panel__header:hover {
    background: rgba(var(--v-theme-on-surface), 0.04);
}

.footnote-panel__list {
    margin: 0;
    padding: 0 8px 8px 36px;
}

.footnote-panel__item {
    display: flex;
    align-items: center;
    gap: 2px;
}

.footnote-panel__item::marker {
    color: rgb(var(--v-theme-primary));
    font-weight: 600;
    font-size: 0.8125rem;
}

.footnote-panel__text {
    flex: 1 1 auto;
    padding: 2px 4px;
    border-radius: 4px;
    text-align: left;
    font-size: 0.8125rem;
    line-height: 1.5;
    color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
    cursor: pointer;
    overflow-wrap: anywhere;
}

.footnote-panel__text:hover {
    background: rgba(var(--v-theme-primary), 0.08);
    color: rgb(var(--v-theme-primary));
}

.editor-status {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 12px;
}

.editor-status--warning {
    background: rgba(var(--v-theme-warning), 0.1);
}

.editor-status--error {
    background: rgba(var(--v-theme-error), 0.1);
}

.bubble-menu-content {
    border-radius: 8px !important;
}

.v-btn.is-active {
    background: rgba(var(--v-theme-primary), 0.12);
    color: rgb(var(--v-theme-primary));
}
</style>

<style>
/* ProseMirror Editor Styles */
.tiptap-editor .ProseMirror {
    padding: 16px;
    outline: none;
    min-height: 220px;
    line-height: 1.6;
    color: rgb(var(--v-theme-on-surface));
    caret-color: rgb(var(--v-theme-primary));
}

.tiptap-editor .ProseMirror:focus,
.tiptap-editor .ProseMirror:focus-visible {
    outline: none;
    border: none;
}

.tiptap-editor .ProseMirror > * + * {
    margin-top: 0.75em;
}

.tiptap-editor .ProseMirror h1,
.tiptap-editor .ProseMirror h2,
.tiptap-editor .ProseMirror h3,
.tiptap-editor .ProseMirror h4,
.tiptap-editor .ProseMirror h5,
.tiptap-editor .ProseMirror h6 {
    line-height: 1.1;
    margin-top: 2.5rem;
    margin-bottom: 1rem;
    font-weight: 600;
}

.tiptap-editor .ProseMirror h1 {
    font-size: 2rem;
}

.tiptap-editor .ProseMirror h2 {
    font-size: 1.75rem;
}

.tiptap-editor .ProseMirror h3 {
    font-size: 1.5rem;
}

.tiptap-editor .ProseMirror h4 {
    font-size: 1.25rem;
}

.tiptap-editor .ProseMirror h5 {
    font-size: 1.125rem;
}

.tiptap-editor .ProseMirror h6 {
    font-size: 1rem;
}

.tiptap-editor .ProseMirror ul,
.tiptap-editor .ProseMirror ol {
    padding: 0 1rem;
    margin: 1rem 0;
}

.tiptap-editor .ProseMirror li {
    margin: 0.25rem 0;
}

.tiptap-editor .ProseMirror code {
    background-color: rgba(var(--v-theme-surface-variant), 0.8);
    color: rgb(var(--v-theme-primary));
    padding: 0.2rem 0.4rem;
    border-radius: 4px;
    font-size: 0.875rem;
    font-family: 'Monaco', 'Menlo', 'Ubuntu Mono', monospace;
}

.tiptap-editor .ProseMirror pre {
    background: rgb(var(--v-theme-surface-variant));
    color: rgb(var(--v-theme-on-surface));
    font-family: 'Monaco', 'Menlo', 'Ubuntu Mono', monospace;
    padding: 1rem;
    border-radius: 8px;
    overflow-x: auto;
    margin: 1rem 0;
}

.tiptap-editor .ProseMirror pre code {
    color: inherit;
    padding: 0;
    background: none;
    font-size: 0.875rem;
}

.tiptap-editor .ProseMirror img {
    max-width: 100%;
    height: auto;
    border-radius: 8px;
    margin: 1rem 0;
}

.tiptap-editor .ProseMirror blockquote {
    margin: 1rem 0;
    padding: 0 0 0 1rem;
    border-left: 3px solid rgba(var(--v-theme-primary), 0.5);
    font-style: italic;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.tiptap-editor .ProseMirror hr {
    border: none;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    margin: 2rem 0;
}

/* Table Styles */
.tiptap-editor .ProseMirror table {
    border-collapse: collapse;
    table-layout: fixed;
    width: 100%;
    margin: 1rem 0;
}

.tiptap-editor .ProseMirror td,
.tiptap-editor .ProseMirror th {
    min-width: 1em;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    padding: 8px 12px;
    vertical-align: top;
    box-sizing: border-box;
    position: relative;
    background: rgb(var(--v-theme-surface));
}

.tiptap-editor .ProseMirror th {
    font-weight: 600;
    text-align: left;
    background: rgb(var(--v-theme-surface-variant));
    color: rgb(var(--v-theme-on-surface-variant));
}

.tiptap-editor .ProseMirror .selectedCell:after {
    z-index: 2;
    position: absolute;
    content: "";
    left: 0;
    right: 0;
    top: 0;
    bottom: 0;
    background: rgba(var(--v-theme-primary), 0.2);
    pointer-events: none;
}

.tiptap-editor .ProseMirror .column-resize-handle {
    position: absolute;
    right: -2px;
    top: 0;
    bottom: -2px;
    width: 4px;
    background-color: rgb(var(--v-theme-primary));
    pointer-events: none;
    opacity: 0;
    transition: opacity 0.2s;
}

.tiptap-editor .ProseMirror table:hover .column-resize-handle {
    opacity: 0.5;
}

.tiptap-editor .ProseMirror .tableWrapper {
    overflow-x: auto;
    margin: 1rem 0;
}

.tiptap-editor .ProseMirror .resize-cursor {
    cursor: ew-resize;
    cursor: col-resize;
}

.tiptap-editor .ProseMirror p {
    margin: 0.5rem 0;
}

.tiptap-editor .ProseMirror p:first-child {
    margin-top: 0;
}

.tiptap-editor .ProseMirror p:last-child {
    margin-bottom: 0;
}

/* Link Styles */
.tiptap-editor .ProseMirror .editor-link {
    color: rgb(var(--v-theme-primary));
    text-decoration: underline;
    text-decoration-color: rgba(var(--v-theme-primary), 0.4);
    text-underline-offset: 2px;
    transition: all 0.2s;
}

.tiptap-editor .ProseMirror .editor-link:hover {
    text-decoration-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.08);
}

/* Mentions, hashtags and wiki links: a tinted word, not a boxed one */
.tiptap-editor .ProseMirror .mention,
.tiptap-editor .ProseMirror .hashtag,
.tiptap-editor .ProseMirror .wiki {
    padding: 0.05rem 0.25rem;
    border-radius: 4px;
    font-weight: 500;
    text-decoration: none;
    box-decoration-break: clone;
    transition: background 0.15s ease;
}

.tiptap-editor .ProseMirror .mention {
    background: rgba(var(--v-theme-primary), 0.12);
    color: rgb(var(--v-theme-primary));
}

.tiptap-editor .ProseMirror .mention:hover {
    background: rgba(var(--v-theme-primary), 0.22);
}

.tiptap-editor .ProseMirror .hashtag {
    background: rgba(var(--v-theme-secondary), 0.12);
    color: rgb(var(--v-theme-secondary));
}

.tiptap-editor .ProseMirror .hashtag:hover {
    background: rgba(var(--v-theme-secondary), 0.22);
}

.tiptap-editor .ProseMirror .wiki {
    background: rgba(var(--v-theme-info), 0.12);
    color: rgb(var(--v-theme-info));
}

.tiptap-editor .ProseMirror .wiki:hover {
    background: rgba(var(--v-theme-info), 0.22);
}

/* Selection */
.tiptap-editor .ProseMirror ::selection {
    background: rgba(var(--v-theme-primary), 0.2);
}

/* Scroll styling */
.tiptap-editor .ProseMirror::-webkit-scrollbar {
    width: 6px;
}

.tiptap-editor .ProseMirror::-webkit-scrollbar-track {
    background: transparent;
}

.tiptap-editor .ProseMirror::-webkit-scrollbar-thumb {
    background: rgba(var(--v-theme-on-surface), 0.2);
    border-radius: 3px;
}

.tiptap-editor .ProseMirror::-webkit-scrollbar-thumb:hover {
    background: rgba(var(--v-theme-on-surface), 0.3);
}

/* Print styles */
@media print {
    .tiptap-editor .ProseMirror {
        max-height: none;
        overflow: visible;
    }

    .tiptap-editor .ProseMirror td,
    .tiptap-editor .ProseMirror th {
        border: 1px solid #000;
    }

    .tiptap-editor .ProseMirror .mention,
    .tiptap-editor .ProseMirror .hashtag,
    .tiptap-editor .ProseMirror .wiki {
        color: #000 !important;
        background: transparent !important;
    }
}

/* Mobile responsive */
@media (max-width: 768px) {
    .tiptap-editor .ProseMirror {
        padding: 12px;
        font-size: 16px; /* Prevent zoom on iOS */
    }

    .tiptap-editor .ProseMirror table {
        font-size: 14px;
    }

    .tiptap-editor .ProseMirror td,
    .tiptap-editor .ProseMirror th {
        padding: 6px 8px;
    }
}


/* Footnote markers: small enough not to interrupt the line, big enough to
   hit, and they say what they hold on hover */
.tiptap-editor .ProseMirror .footnote-ref {
    display: inline-block;
    min-width: 1.25em;
    padding: 0 0.2em;
    margin: 0 1px;
    border-radius: 4px;
    background: rgba(var(--v-theme-primary), 0.14);
    color: rgb(var(--v-theme-primary));
    font-size: 0.7em;
    font-weight: 700;
    line-height: 1.5;
    text-align: center;
    vertical-align: super;
    cursor: pointer;
    user-select: none;
    transition: background 0.15s ease;
}

.tiptap-editor .ProseMirror .footnote-ref:hover {
    background: rgba(var(--v-theme-primary), 0.3);
}

.tiptap-editor .ProseMirror .footnote-ref.ProseMirror-selectednode {
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
}
</style>
