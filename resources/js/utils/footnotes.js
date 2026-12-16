/**
 * Footnotes travel inside the text they belong to.
 *
 * The editor writes each one as `<sup data-footnote="the note">3</sup>`, so
 * the note itself is part of the HTML: it survives a copy, an export, a
 * plain v-html, and a round trip through the editor, with no second field
 * and no second request. What the markup cannot be trusted about is the
 * number — delete the first note and every number after it is wrong — so
 * the numbering is counted again from document order whenever the text is
 * read or drawn.
 */

import { sanitizeHtml } from '@/utils/sanitize.js';

export const FOOTNOTE_ATTRIBUTE = 'data-footnote';
export const FOOTNOTE_SELECTOR = `sup[${FOOTNOTE_ATTRIBUTE}]`;
export const FOOTNOTE_NODE = 'footnote';

export const footnoteRefId = (index, prefix = '') => `${prefix}fnref-${index}`;
export const footnoteId = (index, prefix = '') => `${prefix}fn-${index}`;

const hasMarkers = (html) => typeof html === 'string' && html.includes(FOOTNOTE_ATTRIBUTE);

/**
 * A note is written in the simple editor, which hands back paragraphs; a
 * note belongs on one line at the end of the text, so the paragraphs are
 * unwrapped and joined with breaks. Bold, italic and the rest stay.
 */
export function noteHtml(value) {
    const raw = (value || '').trim();
    if (!raw) return '';

    const holder = document.createElement('div');
    holder.innerHTML = raw;

    const children = Array.from(holder.children);
    const blocks = children.filter(child => /^(P|DIV)$/.test(child.tagName));
    if (children.length && blocks.length === children.length) {
        return blocks.map(block => block.innerHTML.trim()).filter(Boolean).join('<br>');
    }

    return holder.innerHTML.trim();
}

/** The note as plain words, for a tooltip or a list of search results. */
export function noteText(value) {
    const holder = document.createElement('div');
    holder.innerHTML = String(value ?? '').replace(/<br\s*\/?>/gi, ' ');

    return (holder.textContent || '').replace(/\s+/g, ' ').trim();
}

/** The note as it is drawn: one line, and nothing that could bite. */
export const noteDisplayHtml = (value) => sanitizeHtml(noteHtml(value));

/**
 * Number the markers in a piece of editor HTML and read the notes out of it.
 *
 * Markers are renumbered in document order and wired to the list that
 * `RichContent` draws underneath the text. A marker with an empty note is
 * dropped: it would be a number pointing at nothing.
 *
 * @param {string} html editor HTML
 * @param {string} prefix keeps ids apart where a page draws several texts
 * @returns {{html: string, notes: Array<{index: number, text: string, id: string, refId: string}>}}
 */
export function numberFootnotes(html, prefix = '') {
    if (!hasMarkers(html)) return { html: html || '', notes: [] };

    const holder = document.createElement('div');
    holder.innerHTML = html;

    const notes = [];
    holder.querySelectorAll(FOOTNOTE_SELECTOR).forEach((marker) => {
        const text = (marker.getAttribute(FOOTNOTE_ATTRIBUTE) || '').trim();
        if (!text) {
            marker.remove();
            return;
        }

        const index = notes.length + 1;
        notes.push({
            index,
            text,
            html: noteDisplayHtml(text),
            plain: noteText(text),
            id: footnoteId(index, prefix),
            refId: footnoteRefId(index, prefix),
        });

        marker.textContent = String(index);
        marker.setAttribute('id', footnoteRefId(index, prefix));
        marker.setAttribute('class', 'footnote-ref');
        marker.setAttribute('role', 'doc-noteref');
        marker.setAttribute('tabindex', '0');
        marker.setAttribute('title', noteText(text));
        marker.setAttribute('data-footnote-index', String(index));
    });

    return { html: holder.innerHTML, notes };
}

/** How many notes a piece of text carries. */
export const countFootnotes = (html) => numberFootnotes(html).notes.length;

/** The text without its markers, for excerpts and search results. */
export function stripFootnotes(html) {
    if (!hasMarkers(html)) return html || '';

    const holder = document.createElement('div');
    holder.innerHTML = html;
    holder.querySelectorAll(FOOTNOTE_SELECTOR).forEach(marker => marker.remove());

    return holder.innerHTML;
}

/**
 * The notes of an open document, with the position of each marker so a
 * click in the list can reach the marker in the text.
 *
 * @param {object} doc a ProseMirror document
 * @returns {Array<{pos: number, index: number, text: string}>}
 */
export function collectFootnotes(doc) {
    const notes = [];
    if (!doc || typeof doc.descendants !== 'function') return notes;

    doc.descendants((node, pos) => {
        if (node?.type?.name !== FOOTNOTE_NODE) return;
        notes.push({ pos, index: notes.length + 1, text: node.attrs?.text || '' });
    });

    return notes;
}
