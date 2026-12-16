import { describe, it, expect, vi, beforeAll } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/translations/en.js';
import Tiptap from '@/components/common/tiptap/Tiptap.vue';

// The picker talks to the media library, which this is not about
vi.mock('@/components/common/tiptap/MediaPickerModal.vue', () => ({
    default: { name: 'MediaPickerModal', template: '<div class="media-picker" />' },
}));

// A note is written in the small editor, which hands back paragraphs
vi.mock('@/components/common/tiptap/SimpleEditor.vue', () => ({
    default: {
        name: 'SimpleEditor',
        props: ['modelValue'],
        emits: ['update:modelValue', 'submit'],
        template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', \'<p>\' + $event.target.value + \'</p>\')" />',
    },
}));

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false });

const slot = (tag, extra = {}) => ({ template: `<${tag}><slot /></${tag}>`, ...extra });

const stubs = {
    'v-btn': {
        props: ['icon', 'disabled', 'title'],
        emits: ['click'],
        template: '<button :data-icon="icon" :disabled="disabled" :title="title" @click="$emit(\'click\', $event)"><slot /></button>',
    },
    'v-icon': slot('i'),
    'v-tooltip': { template: '<span><slot name="activator" :props="{}" /></span>' },
    'v-menu': { template: '<span><slot name="activator" :props="{}" /><slot /></span>' },
    'v-list': slot('ul'),
    'v-list-item': { emits: ['click'], template: '<li @click="$emit(\'click\')"><slot name="prepend" /><slot /></li>' },
    'v-list-item-title': slot('span'),
    'v-list-subheader': slot('span'),
    'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" class="dialog"><slot /></div>' },
    'v-card': slot('div'),
    'v-card-title': slot('div'),
    'v-card-text': slot('div'),
    'v-card-actions': slot('div'),
    'v-textarea': {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    },
    'v-text-field': {
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
    },
    'v-spacer': slot('span'),
    'v-progress-circular': slot('span'),
    'v-expand-transition': slot('div'),
    'bubble-menu': slot('div'),
    'BubbleMenu': slot('div'),
};

// ProseMirror measures the text it scrolls to; jsdom lays nothing out
beforeAll(() => {
    const flat = { configurable: true, value: () => [] };
    Object.defineProperty(Text.prototype, 'getClientRects', flat);
    Object.defineProperty(Element.prototype, 'getClientRects', flat);
    Object.defineProperty(Range.prototype, 'getClientRects', flat);

    const box = { configurable: true, value: () => ({ top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0 }) };
    Object.defineProperty(Text.prototype, 'getBoundingClientRect', box);
    Object.defineProperty(Range.prototype, 'getBoundingClientRect', box);

    Element.prototype.scrollIntoView = function scrollIntoView() {};
});

/**
 * Tiptap reports that it is ready a tick after it is built, and passes its
 * state on to Vue two animation frames after every change, so a test waits
 * for what it is about to read rather than for a fixed moment.
 */
const waitFor = async (check, tries = 120) => {
    for (let i = 0; i < tries; i += 1) {
        if (check()) return true;
        await flushPromises();
        await new Promise(resolve => setTimeout(resolve, 10));
    }
    return check();
};

const render = async (props = {}) => {
    const editor = mount(Tiptap, {
        props: { modelValue: '<p>Hamburg</p>', ...props },
        global: { plugins: [i18n], stubs },
        attachTo: document.body,
    });
    await waitFor(() => editor.find('.editor-status').exists() || props.readonly);
    await flushPromises();
    return editor;
};

const lastSaved = page => (page.emitted('update:modelValue')?.at(-1)?.[0] || '');

const addFootnote = async (page, text) => {
    page.vm.openFootnoteDialog();
    await page.vm.$nextTick();
    await page.find('.dialog textarea').setValue(text);
    const save = page.findAll('.dialog button').at(-1);
    await save.trigger('click');
    await waitFor(() => page.find('.footnote-panel').exists());
};

describe('the full editor', () => {
    it('writes the text it was given and says how long it is', async () => {
        const page = await render();

        expect(page.text()).toContain('Hamburg');
        expect(page.find('.editor-status').text()).toContain('1 word');
    });

    it('leaves the controls out when the text may not be changed', async () => {
        const page = await render({ readonly: true });

        expect(page.findComponent({ name: 'EditorToolbar' }).exists()).toBe(false);
    });

    // One control that says what the block is instead of seven that do not
    it('names the block the cursor is in, and changes it', async () => {
        const page = await render();
        const toolbar = page.findComponent({ name: 'EditorToolbar' });

        expect(toolbar.text()).toContain(en.editor.paragraph);

        // paragraph, headings 1 to 6, quote, code block
        await toolbar.findAll('li')[2].trigger('click');
        await waitFor(() => lastSaved(page).includes('<h2>'));

        expect(lastSaved(page)).toContain('<h2>');
        expect(toolbar.text()).toContain(en.editor.headingLevel.replace('{level}', '2'));
    });

    it('shows a placeholder only while there is nothing to read', async () => {
        const empty = await render({ modelValue: '', placeholder: 'Write something' });
        expect(empty.find('.editor-placeholder').exists()).toBe(true);

        const written = await render({ placeholder: 'Write something' });
        expect(written.find('.editor-placeholder').exists()).toBe(false);
    });
});

describe('footnotes in the full editor', () => {
    it('puts the note into the text and lists it underneath', async () => {
        const page = await render();

        await addFootnote(page, 'Founded 808');

        expect(lastSaved(page)).toContain('data-footnote="Founded 808"');
        expect(page.find('.footnote-panel').text()).toContain('Founded 808');
        expect(page.find('.footnote-panel__header').text()).toContain('1 footnote');
    });

    it('keeps an empty note out of the text', async () => {
        const page = await render();

        page.vm.openFootnoteDialog();
        await page.vm.$nextTick();
        await page.findAll('.dialog button').at(-1).trigger('click');
        await flushPromises();

        expect(page.find('.footnote-panel').exists()).toBe(false);
    });

    // Written in the small editor, so a title in the note can be a title
    it('keeps the formatting a note was written with', async () => {
        const page = await render();

        await addFootnote(page, 'Founded <em>808</em>');

        // Markup inside an attribute value needs no escaping, and the
        // tooltip the marker carries is the note in plain words
        expect(lastSaved(page)).toContain('data-footnote="Founded <em>808</em>"');
        expect(lastSaved(page)).toContain('title="Founded 808"');
        expect(page.find('.footnote-panel').html()).toContain('<em>808</em>');
    });

    // The paragraph the small editor wraps it in is not part of the note
    it('puts the note on one line', async () => {
        const page = await render();

        await addFootnote(page, 'Founded 808');

        expect(lastSaved(page)).toContain('data-footnote="Founded 808"');
    });

    it('takes a note out again from the list', async () => {
        const page = await render();
        await addFootnote(page, 'Founded 808');

        const remove = page.find('.footnote-panel__item').findAll('button').at(-1);
        await remove.trigger('click');
        await waitFor(() => !page.find('.footnote-panel').exists());

        expect(page.find('.footnote-panel').exists()).toBe(false);
        expect(lastSaved(page)).not.toContain('data-footnote');
    });

    it('reads notes that were saved before back into the list', async () => {
        const page = await render({ modelValue: '<p>Bremen<sup data-footnote="Founded 787">1</sup></p>' });

        expect(page.find('.footnote-panel').text()).toContain('Founded 787');
    });

    it('has no notes to offer where a text does not take them', async () => {
        const page = await render({
            modelValue: '<p>Bremen<sup data-footnote="Founded 787">1</sup></p>',
            footnotes: false,
        });

        expect(page.find('.footnote-panel').exists()).toBe(false);
        // The note still travels with the text it was saved in
        expect(page.html()).toContain('Founded 787');
    });
});
