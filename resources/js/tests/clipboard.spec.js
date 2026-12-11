import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { copyText } from '@/utils/clipboard.js';

// jsdom has neither navigator.clipboard nor execCommand, so each test says
// which of the two the "browser" offers.
const withClipboard = (writeText) => {
    Object.defineProperty(navigator, 'clipboard', {
        value: writeText ? { writeText } : undefined,
        configurable: true,
        writable: true,
    });
};

describe('copyText', () => {
    beforeEach(() => {
        withClipboard(null);
        document.execCommand = vi.fn(() => true);
    });

    afterEach(() => {
        delete document.execCommand;
    });

    it('uses the clipboard API when it is there', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        withClipboard(writeText);

        expect(await copyText('php artisan migration:run-mapping "Users"')).toBe(true);
        expect(writeText).toHaveBeenCalledWith('php artisan migration:run-mapping "Users"');
        expect(document.execCommand).not.toHaveBeenCalled();
    });

    it('falls back to a textarea when the API is missing', async () => {
        expect(await copyText('php artisan migration:run-mapping "Users"')).toBe(true);
        expect(document.execCommand).toHaveBeenCalledWith('copy');
    });

    it('falls back when the API rejects, as it does outside a secure context', async () => {
        const writeText = vi.fn(() => Promise.reject(new Error('Document is not focused')));
        withClipboard(writeText);

        expect(await copyText('one\ntwo')).toBe(true);
        expect(document.execCommand).toHaveBeenCalledWith('copy');
    });

    it('leaves no textarea behind', async () => {
        await copyText('one');
        expect(document.querySelectorAll('textarea')).toHaveLength(0);
    });

    it('reports failure when neither way works', async () => {
        document.execCommand = vi.fn(() => false);
        expect(await copyText('one')).toBe(false);
    });

    it('reports failure when execCommand throws', async () => {
        document.execCommand = vi.fn(() => { throw new Error('nope'); });
        expect(await copyText('one')).toBe(false);
        expect(document.querySelectorAll('textarea')).toHaveLength(0);
    });

    it('says nothing to copy for empty text', async () => {
        expect(await copyText('')).toBe(false);
        expect(await copyText(null)).toBe(false);
        expect(document.execCommand).not.toHaveBeenCalled();
    });
});
