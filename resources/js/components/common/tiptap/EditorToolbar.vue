<template>
    <div class="editor-toolbar" :class="`editor-toolbar--${mode}`">
        <!-- What the current block is, and what else it could be. One
             control instead of seven heading buttons. -->
        <v-menu v-if="full">
            <template #activator="{ props: menu }">
                <v-btn
                    v-bind="menu"
                    class="toolbar-select"
                    variant="text"
                    size="small"
                    append-icon="mdi-menu-down"
                >
                    {{ blockLabel }}
                </v-btn>
            </template>
            <v-list density="compact" min-width="200">
                <v-list-item
                    v-for="option in blockOptions"
                    :key="option.key"
                    :active="option.active"
                    @click="option.run()"
                >
                    <template #prepend>
                        <v-icon size="20">{{ option.icon }}</v-icon>
                    </template>
                    <v-list-item-title>{{ option.label }}</v-list-item-title>
                </v-list-item>
            </v-list>
        </v-menu>

        <div class="toolbar-group">
            <v-tooltip
                v-for="action in inlineActions"
                :key="action.key"
                :text="hint(action)"
                location="bottom"
                :open-delay="400"
            >
                <template #activator="{ props: tip }">
                    <v-btn
                        v-bind="tip"
                        class="toolbar-btn"
                        :class="{ 'is-active': action.active }"
                        icon
                        size="small"
                        variant="text"
                        @click="action.run()"
                    >
                        <v-icon size="20">{{ action.icon }}</v-icon>
                    </v-btn>
                </template>
            </v-tooltip>
        </div>

        <div class="toolbar-group">
            <v-tooltip
                v-for="action in listActions"
                :key="action.key"
                :text="hint(action)"
                location="bottom"
                :open-delay="400"
            >
                <template #activator="{ props: tip }">
                    <v-btn
                        v-bind="tip"
                        class="toolbar-btn"
                        :class="{ 'is-active': action.active }"
                        icon
                        size="small"
                        variant="text"
                        @click="action.run()"
                    >
                        <v-icon size="20">{{ action.icon }}</v-icon>
                    </v-btn>
                </template>
            </v-tooltip>
        </div>

        <div class="toolbar-group">
            <v-tooltip
                v-for="action in insertActions"
                :key="action.key"
                :text="hint(action)"
                location="bottom"
                :open-delay="400"
            >
                <template #activator="{ props: tip }">
                    <v-btn
                        v-bind="tip"
                        class="toolbar-btn"
                        :class="{ 'is-active': action.active }"
                        icon
                        size="small"
                        variant="text"
                        @click="action.run()"
                    >
                        <v-icon size="20">{{ action.icon }}</v-icon>
                    </v-btn>
                </template>
            </v-tooltip>

            <!-- The rarer insertions, out of the way but one click deep -->
            <v-menu v-if="full">
                <template #activator="{ props: menu }">
                    <v-btn
                        v-bind="menu"
                        class="toolbar-select"
                        variant="text"
                        size="small"
                        prepend-icon="mdi-plus"
                        append-icon="mdi-menu-down"
                    >
                        {{ $t('editor.insert') }}
                    </v-btn>
                </template>
                <v-list density="compact" min-width="200">
                    <v-list-item
                        v-for="option in insertMenu"
                        :key="option.key"
                        @click="option.run()"
                    >
                        <template #prepend>
                            <v-icon size="20">{{ option.icon }}</v-icon>
                        </template>
                        <v-list-item-title>{{ option.label }}</v-list-item-title>
                    </v-list-item>
                </v-list>
            </v-menu>
        </div>

        <!-- Table controls only while the cursor is in a table -->
        <v-menu v-if="full && inTable">
            <template #activator="{ props: menu }">
                <v-btn
                    v-bind="menu"
                    class="toolbar-select"
                    variant="text"
                    size="small"
                    color="primary"
                    prepend-icon="mdi-table-cog"
                    append-icon="mdi-menu-down"
                >
                    {{ $t('editor.table') }}
                </v-btn>
            </template>
            <v-list density="compact" min-width="220">
                <template v-for="group in tableGroups" :key="group.title">
                    <v-list-subheader>{{ group.title }}</v-list-subheader>
                    <v-list-item
                        v-for="option in group.items"
                        :key="option.key"
                        @click="option.run()"
                    >
                        <template #prepend>
                            <v-icon size="20" :color="option.danger ? 'error' : undefined">{{ option.icon }}</v-icon>
                        </template>
                        <v-list-item-title :class="{ 'text-error': option.danger }">
                            {{ option.label }}
                        </v-list-item-title>
                    </v-list-item>
                </template>
            </v-list>
        </v-menu>

        <v-spacer />

        <div v-if="full" class="toolbar-group">
            <v-tooltip
                v-for="action in historyActions"
                :key="action.key"
                :text="hint(action)"
                location="bottom"
                :open-delay="400"
            >
                <template #activator="{ props: tip }">
                    <v-btn
                        v-bind="tip"
                        class="toolbar-btn"
                        :disabled="action.disabled"
                        icon
                        size="small"
                        variant="text"
                        @click="action.run()"
                    >
                        <v-icon size="20">{{ action.icon }}</v-icon>
                    </v-btn>
                </template>
            </v-tooltip>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

/**
 * The controls above the editor.
 *
 * Every button is one entry in a list here rather than twenty near-identical
 * blocks of markup, and the groups are the ones writing actually falls into:
 * what this block is, how the letters look, lists, what to put in, and undo.
 * Anything that only applies inside a table waits until the cursor is in one.
 */
const props = defineProps({
    editor: { type: Object, required: true },
    // 'full' is the whole toolbar; 'simple' is the handful a reply needs
    mode: { type: String, default: 'full' },
    footnotes: { type: Boolean, default: true },
});

const emit = defineEmits(['link', 'image', 'footnote']);

const { t } = useI18n();

const full = computed(() => props.mode === 'full');

// Written the way the keyboard in front of the reader is labelled
const isApple = typeof navigator !== 'undefined'
    && /Mac|iPhone|iPad|iPod/.test(navigator.platform || navigator.userAgent || '');
const MOD = isApple ? '⌘' : 'Ctrl';
const ALT = isApple ? '⌥' : 'Alt';
const SHIFT = isApple ? '⇧' : 'Shift';

const hint = (action) => (action.shortcut ? `${action.label} (${action.shortcut})` : action.label);

const chain = () => props.editor.chain().focus();
const is = (name, attrs) => props.editor.isActive(name, attrs);

// Not every editor registers every extension: the sandbox keeps its history
// in the shared document, and a reply box has no tables at all
const has = command => typeof props.editor.commands?.[command] === 'function';

const inlineActions = computed(() => {
    const actions = [
        {
            key: 'bold',
            icon: 'mdi-format-bold',
            label: t('editor.bold'),
            shortcut: `${MOD}+B`,
            active: is('bold'),
            run: () => chain().toggleBold().run(),
        },
        {
            key: 'italic',
            icon: 'mdi-format-italic',
            label: t('editor.italic'),
            shortcut: `${MOD}+I`,
            active: is('italic'),
            run: () => chain().toggleItalic().run(),
        },
        {
            key: 'strike',
            icon: 'mdi-format-strikethrough-variant',
            label: t('editor.strikeThrough'),
            shortcut: `${MOD}+${SHIFT}+S`,
            active: is('strike'),
            run: () => chain().toggleStrike().run(),
        },
        {
            key: 'code',
            icon: 'mdi-code-tags',
            label: t('editor.code'),
            shortcut: `${MOD}+E`,
            active: is('code'),
            run: () => chain().toggleCode().run(),
        },
    ];

    if (full.value) {
        actions.push({
            key: 'clear',
            icon: 'mdi-format-clear',
            label: t('editor.clearFormatting'),
            active: false,
            run: () => chain().unsetAllMarks().clearNodes().run(),
        });
    }

    return actions;
});

const listActions = computed(() => [
    {
        key: 'bulletList',
        icon: 'mdi-format-list-bulleted',
        label: t('editor.bulletList'),
        shortcut: `${MOD}+${SHIFT}+8`,
        active: is('bulletList'),
        run: () => chain().toggleBulletList().run(),
    },
    {
        key: 'orderedList',
        icon: 'mdi-format-list-numbered',
        label: t('editor.numberedList'),
        shortcut: `${MOD}+${SHIFT}+7`,
        active: is('orderedList'),
        run: () => chain().toggleOrderedList().run(),
    },
]);

const insertActions = computed(() => {
    const actions = has('setLink') ? [
        {
            key: 'link',
            icon: 'mdi-link-variant',
            label: is('link') ? t('editor.editLink') : t('editor.addLink'),
            shortcut: `${MOD}+K`,
            active: is('link'),
            run: () => emit('link'),
        },
    ] : [];

    if (has('unsetLink') && is('link')) {
        actions.push({
            key: 'unlink',
            icon: 'mdi-link-variant-off',
            label: t('editor.removeLink'),
            active: false,
            run: () => chain().unsetLink().run(),
        });
    }

    if (full.value && has('setImage')) {
        actions.push({
            key: 'image',
            icon: 'mdi-image-outline',
            label: t('editor.addImage'),
            active: false,
            run: () => emit('image'),
        });
    }

    if (full.value && props.footnotes && has('insertFootnote')) {
        actions.push({
            key: 'footnote',
            icon: 'mdi-note-text-outline',
            label: is('footnote') ? t('editor.editFootnote') : t('editor.addFootnote'),
            shortcut: `${MOD}+${ALT}+F`,
            active: is('footnote'),
            run: () => emit('footnote'),
        });
    }

    return actions;
});

const insertMenu = computed(() => [
    ...(has('insertTable') ? [{
        key: 'table',
        icon: 'mdi-table-plus',
        label: t('editor.insertTable'),
        run: () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run(),
    }] : []),
    {
        key: 'rule',
        icon: 'mdi-minus',
        label: t('editor.horizontalRule'),
        run: () => chain().setHorizontalRule().run(),
    },
    {
        key: 'break',
        icon: 'mdi-keyboard-return',
        label: t('editor.lineBreak'),
        run: () => chain().setHardBreak().run(),
    },
]);

const historyActions = computed(() => (has('undo') ? [
    {
        key: 'undo',
        icon: 'mdi-undo',
        label: t('editor.undo'),
        shortcut: `${MOD}+Z`,
        disabled: !props.editor.can().undo(),
        run: () => chain().undo().run(),
    },
    {
        key: 'redo',
        icon: 'mdi-redo',
        label: t('editor.redo'),
        shortcut: `${MOD}+${SHIFT}+Z`,
        disabled: !props.editor.can().redo(),
        run: () => chain().redo().run(),
    },
] : []));

const blockOptions = computed(() => [
    {
        key: 'paragraph',
        icon: 'mdi-format-pilcrow',
        label: t('editor.paragraph'),
        active: is('paragraph') && !is('blockquote') && !is('codeBlock'),
        run: () => chain().setParagraph().run(),
    },
    ...[1, 2, 3, 4, 5, 6].map(level => ({
        key: `heading-${level}`,
        icon: `mdi-format-header-${level}`,
        label: t('editor.headingLevel', { level }),
        active: is('heading', { level }),
        run: () => chain().toggleHeading({ level }).run(),
    })),
    {
        key: 'blockquote',
        icon: 'mdi-format-quote-close',
        label: t('editor.quote'),
        active: is('blockquote'),
        run: () => chain().toggleBlockquote().run(),
    },
    {
        key: 'codeBlock',
        icon: 'mdi-code-braces',
        label: t('editor.codeBlock'),
        active: is('codeBlock'),
        run: () => chain().toggleCodeBlock().run(),
    },
]);

// A paragraph inside a quote is a quote first, so the specific wins
const blockLabel = computed(() => {
    if (is('codeBlock')) return t('editor.codeBlock');
    if (is('blockquote')) return t('editor.quote');
    const heading = [1, 2, 3, 4, 5, 6].find(level => is('heading', { level }));
    if (heading) return t('editor.headingLevel', { level: heading });
    return t('editor.paragraph');
});

const inTable = computed(() => is('table'));

const tableGroups = computed(() => [
    {
        title: t('editor.columns'),
        items: [
            { key: 'col-before', icon: 'mdi-table-column-plus-before', label: t('editor.addColumnBefore'), run: () => chain().addColumnBefore().run() },
            { key: 'col-after', icon: 'mdi-table-column-plus-after', label: t('editor.addColumnAfter'), run: () => chain().addColumnAfter().run() },
            { key: 'col-remove', icon: 'mdi-table-column-remove', label: t('editor.deleteColumn'), run: () => chain().deleteColumn().run() },
        ],
    },
    {
        title: t('editor.rows'),
        items: [
            { key: 'row-before', icon: 'mdi-table-row-plus-before', label: t('editor.addRowBefore'), run: () => chain().addRowBefore().run() },
            { key: 'row-after', icon: 'mdi-table-row-plus-after', label: t('editor.addRowAfter'), run: () => chain().addRowAfter().run() },
            { key: 'row-remove', icon: 'mdi-table-row-remove', label: t('editor.deleteRow'), run: () => chain().deleteRow().run() },
        ],
    },
    {
        title: t('editor.cells'),
        items: [
            { key: 'merge', icon: 'mdi-table-merge-cells', label: t('editor.mergeCells'), run: () => chain().mergeCells().run() },
            { key: 'split', icon: 'mdi-table-split-cell', label: t('editor.splitCell'), run: () => chain().splitCell().run() },
            { key: 'header', icon: 'mdi-table-headers-eye', label: t('editor.toggleHeaderRow'), run: () => chain().toggleHeaderRow().run() },
            { key: 'delete', icon: 'mdi-table-remove', label: t('editor.deleteTable'), danger: true, run: () => chain().deleteTable().run() },
        ],
    },
]);
</script>

<style scoped>
.editor-toolbar {
    position: sticky;
    top: 0;
    z-index: 3;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 2px 6px;
    padding: 4px 6px;
    background: rgb(var(--v-theme-surface));
}

.toolbar-group {
    display: flex;
    align-items: center;
    gap: 1px;
}

/* Groups read apart on space alone, with no rule drawn between them */
.toolbar-group + .toolbar-group {
    margin-left: 10px;
}

.toolbar-btn.is-active {
    background: rgba(var(--v-theme-primary), 0.12);
    color: rgb(var(--v-theme-primary));
}

.toolbar-select {
    text-transform: none;
    letter-spacing: normal;
    font-weight: 500;
}

@media (max-width: 600px) {
    .editor-toolbar {
        padding: 4px;
    }

    .toolbar-group + .toolbar-group {
        margin-left: 4px;
    }
}
</style>
