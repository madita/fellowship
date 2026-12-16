import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/translations/en.js';
import EditorToolbar from '@/components/common/tiptap/EditorToolbar.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false });

const slot = tag => ({ template: `<${tag}><slot /></${tag}>` });

const stubs = {
    'v-btn': { template: '<button><slot /></button>' },
    'v-icon': slot('i'),
    'v-tooltip': { template: '<span><slot name="activator" :props="{}" /></span>' },
    'v-menu': { template: '<span><slot name="activator" :props="{}" /><slot /></span>' },
    'v-list': slot('ul'),
    'v-list-item': { template: '<li><slot name="prepend" /><slot /></li>' },
    'v-list-item-title': slot('span'),
    'v-list-subheader': slot('span'),
    'v-spacer': slot('span'),
};

/**
 * The toolbar is shared, and the editors under it do not all know the same
 * commands: the sandbox keeps its history in the collaborative document,
 * and a reply box has no tables.
 */
const editorWith = (commands) => ({
    commands: Object.fromEntries(commands.map(name => [name, () => true])),
    isActive: () => false,
    can: () => ({ undo: () => false, redo: () => false }),
    chain: () => ({ focus: () => ({}) }),
});

const render = (commands, props = {}) => mount(EditorToolbar, {
    props: { editor: editorWith(commands), ...props },
    global: { plugins: [i18n], stubs },
});

describe('EditorToolbar', () => {
    it('offers nothing the editor underneath cannot do', () => {
        const bare = render([]).html();

        expect(bare).toContain('mdi-format-bold');
        expect(bare).not.toContain('mdi-link-variant');
        expect(bare).not.toContain('mdi-image-outline');
        expect(bare).not.toContain('mdi-note-text-outline');
        expect(bare).not.toContain('mdi-table-plus');
        expect(bare).not.toContain('mdi-undo');
    });

    it('offers all of it where the editor knows all of it', () => {
        const full = render(['setLink', 'unsetLink', 'setImage', 'insertFootnote', 'insertTable', 'undo', 'redo']).html();

        expect(full).toContain('mdi-link-variant');
        expect(full).toContain('mdi-image-outline');
        expect(full).toContain('mdi-note-text-outline');
        expect(full).toContain('mdi-table-plus');
        expect(full).toContain('mdi-undo');
        expect(full).toContain('mdi-redo');
    });

    // A reply box gets the handful it needs, not the whole row
    it('keeps the simple editor simple', () => {
        const simple = render(['setLink', 'setImage', 'insertFootnote', 'insertTable', 'undo'], { mode: 'simple' }).html();

        expect(simple).toContain('mdi-format-bold');
        expect(simple).toContain('mdi-link-variant');
        expect(simple).not.toContain('mdi-image-outline');
        expect(simple).not.toContain('mdi-table-plus');
        expect(simple).not.toContain('mdi-undo');
        expect(simple).not.toContain(en.editor.insert);
    });

    it('leaves notes out where a text does not take them', () => {
        const noNotes = render(['insertFootnote'], { footnotes: false }).html();

        expect(noNotes).not.toContain('mdi-note-text-outline');
    });
});
