import { describe, it, expect } from 'vitest';
import {
    noteHtml,
    noteText,
    noteDisplayHtml,
    numberFootnotes,
    countFootnotes,
    stripFootnotes,
    collectFootnotes,
    footnoteId,
    footnoteRefId,
} from '@/utils/footnotes.js';

const marker = (text, shown = '1') => `<sup data-footnote="${text}">${shown}</sup>`;

describe('footnotes in saved text', () => {
    it('reads the notes out of the text they are written in', () => {
        const { notes } = numberFootnotes(`<p>Hamburg${marker('Founded 808')} and Bremen${marker('Founded 787', '2')}</p>`);

        expect(notes.map(note => note.text)).toEqual(['Founded 808', 'Founded 787']);
        expect(notes.map(note => note.index)).toEqual([1, 2]);
    });

    // The number in the markup is stale the moment a note before it goes
    it('numbers the markers again in document order', () => {
        const { html } = numberFootnotes(`<p>a${marker('second', '7')}b${marker('third', '2')}</p>`);

        expect(html).toContain('>1</sup>');
        expect(html).toContain('>2</sup>');
        expect(html).not.toContain('>7</sup>');
    });

    it('drops a marker that holds no note', () => {
        const { html, notes } = numberFootnotes(`<p>a<sup data-footnote="">4</sup>b${marker('kept')}</p>`);

        expect(notes).toHaveLength(1);
        expect(notes[0].text).toBe('kept');
        expect(html).toBe('<p>ab<sup data-footnote="kept" id="fn" class="footnote-ref" role="doc-noteref" tabindex="0" title="kept" data-footnote-index="1">1</sup></p>'
            .replace('id="fn"', `id="${footnoteRefId(1)}"`));
    });

    it('says what the note holds without opening it', () => {
        const { html } = numberFootnotes(`<p>a${marker('On the record')}</p>`);

        expect(html).toContain('title="On the record"');
        expect(html).toContain('role="doc-noteref"');
    });

    // Two texts on one page would otherwise fight over the same anchors
    it('keeps the ids of one text apart from another', () => {
        const { notes } = numberFootnotes(`<p>a${marker('note')}</p>`, 'left-');

        expect(notes[0].id).toBe('left-fn-1');
        expect(notes[0].refId).toBe('left-fnref-1');
        expect(footnoteId(2)).toBe('fn-2');
    });

    it('leaves text without notes untouched', () => {
        expect(numberFootnotes('<p>plain</p>')).toEqual({ html: '<p>plain</p>', notes: [] });
        expect(numberFootnotes('')).toEqual({ html: '', notes: [] });
        expect(numberFootnotes(null)).toEqual({ html: '', notes: [] });
    });

    it('counts the notes of a text', () => {
        expect(countFootnotes(`<p>a${marker('one')}b${marker('two')}</p>`)).toBe(2);
        expect(countFootnotes('<p>none</p>')).toBe(0);
    });

    it('takes the markers out for an excerpt and keeps the words', () => {
        expect(stripFootnotes(`<p>Hamburg${marker('Founded 808')}</p>`)).toBe('<p>Hamburg</p>');
        expect(stripFootnotes('<p>plain</p>')).toBe('<p>plain</p>');
    });
});

describe('a note written in the small editor', () => {
    it('comes back as one line, with its formatting', () => {
        expect(noteHtml('<p>Founded <strong>808</strong></p>')).toBe('Founded <strong>808</strong>');
    });

    it('joins what was written as several paragraphs', () => {
        expect(noteHtml('<p>First</p><p>Second</p>')).toBe('First<br>Second');
        expect(noteHtml('<p>First</p><p></p>')).toBe('First');
    });

    it('leaves a note that is already one line alone', () => {
        expect(noteHtml('Founded <em>808</em>')).toBe('Founded <em>808</em>');
        expect(noteHtml('  ')).toBe('');
        expect(noteHtml(null)).toBe('');
    });

    it('reads the words out of a note for a tooltip', () => {
        expect(noteText('<p>Founded <strong>808</strong></p>')).toBe('Founded 808');
        expect(noteText('First<br>Second')).toBe('First Second');
        expect(noteText('')).toBe('');
    });

    // The note travels in an attribute, where markup is only text until it
    // is drawn; what is drawn has to be safe
    it('draws nothing that could bite', () => {
        const drawn = noteDisplayHtml('<p>Founded <em>808</em><img src="x" onerror="alert(1)"><script>alert(2)</scr' + 'ipt></p>');

        expect(drawn).toContain('<em>808</em>');
        expect(drawn).not.toContain('onerror');
        expect(drawn).not.toContain('script');
    });

    it('carries the drawn note and the plain words with each marker', () => {
        const { notes } = numberFootnotes('<p>a<sup data-footnote="Founded <strong>808</strong>">1</sup></p>');

        expect(notes[0].html).toBe('Founded <strong>808</strong>');
        expect(notes[0].plain).toBe('Founded 808');
    });
});

describe('footnotes in an open document', () => {
    // Enough of a ProseMirror document for the walk the editor does
    const doc = (...footnotes) => ({
        descendants(callback) {
            callback({ type: { name: 'paragraph' }, attrs: {} }, 0);
            footnotes.forEach(([pos, text]) => callback({ type: { name: 'footnote' }, attrs: { text } }, pos));
        },
    });

    it('finds every note with the place it is referred to', () => {
        expect(collectFootnotes(doc([12, 'first'], [40, 'second']))).toEqual([
            { pos: 12, index: 1, text: 'first' },
            { pos: 40, index: 2, text: 'second' },
        ]);
    });

    it('has nothing to say about a document that is not there yet', () => {
        expect(collectFootnotes(null)).toEqual([]);
        expect(collectFootnotes({})).toEqual([]);
    });
});
