import { describe, it, expect } from 'vitest';
import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Footnote from '@/components/common/tiptap/extensions/Footnote.js';
import { collectFootnotes } from '@/utils/footnotes.js';

const makeEditor = (content = '<p>Text</p>', options = {}) => new Editor({
    element: document.createElement('div'),
    extensions: [StarterKit, Footnote.configure(options)],
    content,
});

const twoNotes = '<p>A<sup data-footnote="one">1</sup>B<sup data-footnote="two">2</sup></p>';

describe('the footnote in the editor', () => {
    it('writes the note into the text it belongs to', () => {
        const editor = makeEditor();
        editor.commands.insertFootnote('Where this comes from');

        expect(editor.getHTML()).toContain('data-footnote="Where this comes from"');
        expect(editor.getHTML()).toContain('>1</sup>');
        editor.destroy();
    });

    it('reads notes that were saved earlier back out', () => {
        const editor = makeEditor(twoNotes);

        expect(collectFootnotes(editor.state.doc).map(note => note.text)).toEqual(['one', 'two']);
        editor.destroy();
    });

    // Delete the first note and the second is the first now
    it('numbers the notes again when one of them goes', () => {
        const editor = makeEditor(twoNotes);
        const [first] = collectFootnotes(editor.state.doc);

        editor.commands.removeFootnote(first.pos);

        const html = editor.getHTML();
        expect(html).not.toContain('data-footnote="one"');
        expect(html).toContain('data-footnote="two"');
        expect(html).toContain('>1</sup>');
        editor.destroy();
    });

    it('corrects numbers that arrived wrong', () => {
        const editor = makeEditor('<p>A<sup data-footnote="one">8</sup></p>');

        // Any edit settles the bookkeeping
        editor.commands.insertContent('!');

        expect(editor.getHTML()).toContain('>1</sup>');
        editor.destroy();
    });

    it('renumbering is not something to undo', () => {
        const editor = makeEditor('<p>A<sup data-footnote="one">8</sup></p>');
        editor.commands.insertContent('!');
        expect(editor.getHTML()).toContain('>1</sup>');

        editor.commands.undo();

        expect(editor.getHTML()).not.toContain('!');
        editor.destroy();
    });

    it('changes the note without touching the text around it', () => {
        const editor = makeEditor(twoNotes);
        const [, second] = collectFootnotes(editor.state.doc);

        editor.commands.setFootnoteText(second.pos, 'the other one');

        expect(editor.getHTML()).toContain('data-footnote="the other one"');
        expect(editor.getText()).toContain('A');
        editor.destroy();
    });

    it('refuses a position that is not a note', () => {
        const editor = makeEditor(twoNotes);

        expect(editor.commands.setFootnoteText(0, 'nope')).toBe(false);
        expect(editor.commands.removeFootnote(0)).toBe(false);
        editor.destroy();
    });

    it('asks the editor to open a note that was clicked', () => {
        const asked = [];
        const editor = makeEditor(twoNotes, { onEdit: target => asked.push(target) });
        const [first] = collectFootnotes(editor.state.doc);
        const node = editor.state.doc.nodeAt(first.pos);

        const handled = editor.view.someProp('handleClickOn', fn => fn(editor.view, first.pos, node, first.pos, new MouseEvent('click'), true));

        expect(handled).toBe(true);
        expect(asked).toEqual([{ pos: first.pos, text: 'one', index: 1 }]);
        editor.destroy();
    });
});
