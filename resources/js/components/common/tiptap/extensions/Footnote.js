import { Node, mergeAttributes } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { FOOTNOTE_ATTRIBUTE, FOOTNOTE_NODE, noteText } from '@/utils/footnotes.js';

/**
 * A footnote is one inline node that carries its own text.
 *
 * It draws as a superscript number in the text and keeps the note in
 * `data-footnote`, so nothing has to be stored beside the document; see
 * `utils/footnotes.js` for the reasoning and for the reading side.
 *
 * Numbers are kept in document order by a transaction appended after every
 * change, outside the undo history: renumbering is bookkeeping, not an edit
 * anybody made, and it should not cost a press of Ctrl+Z.
 *
 * Options:
 *   onEdit({ pos, text, index })  a click on a note, so the editor can offer
 *                                 to change it; pos is null for a new note
 *                                 asked for by keyboard.
 */
export const Footnote = Node.create({
    name: FOOTNOTE_NODE,

    inline: true,
    group: 'inline',
    atom: true,
    selectable: true,
    draggable: false,

    addOptions() {
        return {
            HTMLAttributes: { class: 'footnote-ref' },
            onEdit: null,
        };
    },

    addAttributes() {
        return {
            text: {
                default: '',
                parseHTML: element => element.getAttribute(FOOTNOTE_ATTRIBUTE) || '',
                renderHTML: attributes => ({ [FOOTNOTE_ATTRIBUTE]: attributes.text || '' }),
            },
            // Written out so the number is already right in exported HTML;
            // readers count again anyway.
            index: {
                default: 1,
                parseHTML: element => Number.parseInt(element.textContent, 10) || 1,
                renderHTML: attributes => ({ 'data-footnote-index': String(attributes.index || 1) }),
            },
        };
    },

    parseHTML() {
        return [{ tag: `sup[${FOOTNOTE_ATTRIBUTE}]` }];
    },

    renderHTML({ HTMLAttributes, node }) {
        return [
            'sup',
            mergeAttributes(this.options.HTMLAttributes, HTMLAttributes, {
                // The note may be written with formatting; a tooltip takes words
                title: noteText(node.attrs.text),
            }),
            String(node.attrs.index || 1),
        ];
    },

    // Plain-text copies and excerpts keep a trace of the note
    renderText({ node }) {
        return `[${node.attrs.index || 1}]`;
    },

    addCommands() {
        return {
            // Add one where the cursor is, after whatever is selected
            insertFootnote: (text = '') => ({ chain, state }) => chain()
                .focus()
                .setTextSelection(state.selection.to)
                .insertContent({ type: this.name, attrs: { text } })
                .run(),

            setFootnoteText: (pos, text) => ({ tr, dispatch, state }) => {
                const node = state.doc.nodeAt(pos);
                if (!node || node.type.name !== this.name) return false;
                if (dispatch) dispatch(tr.setNodeMarkup(pos, undefined, { ...node.attrs, text }));
                return true;
            },

            removeFootnote: (pos) => ({ tr, dispatch, state }) => {
                const node = state.doc.nodeAt(pos);
                if (!node || node.type.name !== this.name) return false;
                if (dispatch) dispatch(tr.delete(pos, pos + node.nodeSize));
                return true;
            },
        };
    },

    addKeyboardShortcuts() {
        return {
            'Mod-Alt-f': () => {
                if (!this.options.onEdit) return false;
                this.options.onEdit({ pos: null, text: '', index: null });
                return true;
            },
        };
    },

    addProseMirrorPlugins() {
        const name = this.name;
        const options = this.options;

        return [
            new Plugin({
                key: new PluginKey('footnoteNumbering'),
                appendTransaction: (transactions, oldState, newState) => {
                    if (!transactions.some(transaction => transaction.docChanged)) return null;

                    let tr = null;
                    let index = 0;

                    newState.doc.descendants((node, pos) => {
                        if (node.type.name !== name) return;
                        index += 1;
                        if (node.attrs.index === index) return;
                        tr = tr || newState.tr;
                        tr.setNodeMarkup(pos, undefined, { ...node.attrs, index });
                    });

                    return tr ? tr.setMeta('addToHistory', false) : null;
                },
                props: {
                    handleClickOn: (view, pos, node, nodePos, event, direct) => {
                        if (!direct || node.type.name !== name || !options.onEdit) return false;
                        options.onEdit({ pos: nodePos, text: node.attrs.text || '', index: node.attrs.index || 1 });
                        return true;
                    },
                },
            }),
        ];
    },
});

export default Footnote;
