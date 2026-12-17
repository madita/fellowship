import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/translations/en.js';
import WritingSessionBar from '@/components/sandbox/WritingSessionBar.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false });

const slot = tag => ({ template: `<${tag}><slot /></${tag}>` });

const stubs = {
    'v-btn': { template: '<button><slot /></button>' },
    'v-icon': slot('i'),
    'v-tooltip': { template: '<span><slot /></span>' },
    'v-menu': { template: '<span><slot /></span>' },
    'v-list': slot('ul'),
    'v-list-item': { template: '<li><slot /></li>' },
    'v-list-item-title': slot('span'),
    'v-list-subheader': slot('span'),
    'v-text-field': { template: '<input>' },
    'v-progress-linear': { props: ['modelValue', 'color'], template: '<div class="progress" :data-value="modelValue" :data-color="color" />' },
};

const render = (props = {}) => mount(WritingSessionBar, {
    props: { words: 1200, sessionWords: 120, elapsed: '4:12', ...props },
    global: { plugins: [i18n], stubs },
});

describe('WritingSessionBar', () => {
    it('reads out the document and the sitting', () => {
        const text = render().text();

        expect(text).toContain('1200 words');
        expect(text).toContain('120 written this sitting');
        expect(text).toContain('4:12');
    });

    it('says the clock is waiting rather than letting it look stopped', () => {
        expect(render({ idle: false }).text()).not.toContain('paused');
        expect(render({ idle: true }).text()).toContain('paused');
    });

    it('shows the target along the top edge, and only when one is set', () => {
        expect(render().find('.progress').exists()).toBe(false);

        const aimed = render({ target: 500, progress: 24 });
        expect(aimed.find('.progress').attributes('data-value')).toBe('24');
        expect(aimed.text()).toContain('120 of 500 words');
    });

    it('turns green on arrival', () => {
        const done = render({ target: 100, progress: 100, reached: true });

        expect(done.find('.progress').attributes('data-color')).toBe('success');
        expect(done.text()).toContain('Target reached');
    });

    it('keeps the pace to itself until it means something', () => {
        expect(render({ pace: null }).text()).not.toContain('a minute');
        expect(render({ pace: 32 }).text()).toContain('32 words a minute');
    });

    it('hands the target and a fresh start back to the editor', async () => {
        const bar = render({ target: 500 });

        await bar.findAll('li')[0].trigger('click');
        expect(bar.emitted('update:target')[0]).toEqual([250]);

        await bar.findAll('button').at(-1).trigger('click');
        expect(bar.emitted('reset')).toHaveLength(1);
    });
});
