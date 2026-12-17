import { describe, it, expect, beforeAll } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/translations/en.js';
import SimpleEditor from '@/components/common/tiptap/SimpleEditor.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false });

const stubs = {
    'v-btn': { emits: ['click'], template: '<button @click="$emit(\'click\', $event)"><slot /></button>' },
    'v-icon': { template: '<i><slot /></i>' },
    'v-spacer': { template: '<span />' },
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

// The editor is built once the component is on the page
const render = async (props = {}) => {
    const page = mount(SimpleEditor, {
        props: { modelValue: '<p>abcdef</p>', ...props },
        global: { plugins: [i18n], stubs },
        attachTo: document.body,
    });
    await flushPromises();
    return page;
};

const select = (page, from, to) => page.vm.editor.commands.setTextSelection({ from, to });
const selection = page => [page.vm.editor.state.selection.from, page.vm.editor.state.selection.to];

describe('SimpleEditor', () => {
    /*
     * The click that ends a drag is still a click: sending the caret to the
     * end of the text there left nothing selected, so nothing could be made
     * bold, italic or struck.
     */
    it('keeps a selection made in the text', async () => {
        const page = await render();
        select(page, 2, 4);

        await page.find('.ProseMirror').trigger('click');

        expect(selection(page)).toEqual([2, 4]);
    });

    it('still finds the caret from the space around the text', async () => {
        const page = await render();
        select(page, 2, 4);

        await page.find('.simple-editor__body').trigger('click');

        expect(selection(page)).toEqual([7, 7]);
    });

    it('marks what is selected', async () => {
        const page = await render();
        select(page, 2, 4);

        await page.findAll('.simple-editor__toolbar button')[0].trigger('click');

        expect(page.emitted('update:modelValue').at(-1)[0]).toContain('<strong>bc</strong>');
    });
});
