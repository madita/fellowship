import { describe, it, expect, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/translations/en.js';
import RichContent from '@/components/common/RichContent.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false });

const render = (content, props = {}) => mount(RichContent, {
    props: { content, ...props },
    global: { plugins: [i18n] },
});

const withNote = '<p>Hamburg<sup data-footnote="Founded 808">1</sup> and Bremen<sup data-footnote="Founded 787">2</sup></p>';

describe('RichContent', () => {
    beforeEach(() => {
        // jsdom has no layout, so nothing scrolls; the calls still have to be safe
        Element.prototype.scrollIntoView = function scrollIntoView() {};
    });

    it('draws the text and lists its notes underneath', () => {
        const page = render(withNote);

        expect(page.find('.rich-content').html()).toContain('Hamburg');
        const notes = page.findAll('.footnotes__item');
        expect(notes).toHaveLength(2);
        expect(notes[0].text()).toContain('Founded 808');
        expect(notes[1].text()).toContain('Founded 787');
    });

    it('draws a note the way it was written', () => {
        const page = render('<p>Hamburg<sup data-footnote="Founded <em>808</em>">1</sup></p>');

        expect(page.find('.footnotes__text').html()).toContain('<em>808</em>');
    });

    it('says nothing about notes in a text that has none', () => {
        const page = render('<p>Just words</p>');

        expect(page.find('.footnotes').exists()).toBe(false);
    });

    it('leaves the notes out where a page only wants the text', () => {
        const page = render(withNote, { footnotes: false });

        expect(page.find('.footnotes').exists()).toBe(false);
        expect(page.find('.rich-content').text()).toContain('Hamburg');
    });

    it('points each marker at its own note', () => {
        const page = render(withNote);

        const marker = page.find('.rich-content').element.querySelectorAll('.footnote-ref')[1];
        const note = page.findAll('.footnotes__item')[1];

        expect(marker.textContent).toBe('2');
        expect(marker.getAttribute('id')).toBe(note.attributes('id').replace('fn-', 'fnref-'));
    });

    it('marks the note a reader jumped to, so the eye finds it', async () => {
        const page = render(withNote);

        await page.find('.rich-content').trigger('click', {}); // not on a marker
        expect(page.find('.footnotes__item--active').exists()).toBe(false);

        const marker = page.find('.rich-content').element.querySelector('.footnote-ref');
        marker.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await page.vm.$nextTick();

        expect(page.findAll('.footnotes__item')[0].classes()).toContain('footnotes__item--active');
    });

    // Older entries are plain text, and a < in them is a < , not a tag
    it('escapes text that was never editor HTML', () => {
        const page = render('Tom & Jerry <3');

        expect(page.find('.rich-content').html()).toContain('Tom &amp; Jerry &lt;3');
    });

    it('keeps the classes the page styles its text with', () => {
        const page = render('<p>x</p>', {});
        expect(page.find('div').classes()).toContain('rich-content');
    });
});
