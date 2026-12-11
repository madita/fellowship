// Copying text, for the times the async Clipboard API is not there.
//
// `navigator.clipboard` only exists in a secure context (https or localhost),
// and even where it exists it rejects when the document is not focused or a
// permissions policy forbids writing. None of that means the user cannot have
// the text, so fall back to the old textarea-and-execCommand trick before
// telling them copying failed.
//
// Returns true when the text made it to the clipboard.
export const copyText = async (text) => {
    const value = String(text ?? '');
    if (!value) return false;

    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(value);
            return true;
        } catch (e) {
            // Fall through to the textarea below.
        }
    }

    return legacyCopy(value);
};

// A hidden textarea, selected and copied, then taken away again. Deprecated
// but synchronous, which is exactly why it still works where the API does not.
const legacyCopy = (value) => {
    if (typeof document === 'undefined' || !document.body) return false;

    const area = document.createElement('textarea');
    area.value = value;
    // Off-screen, but not hidden: a display:none element cannot be selected.
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.top = '-1000px';
    area.style.opacity = '0';
    document.body.appendChild(area);

    const selection = document.getSelection();
    const previous = selection && selection.rangeCount > 0 ? selection.getRangeAt(0) : null;

    let copied = false;
    try {
        area.select();
        area.setSelectionRange(0, value.length);
        copied = document.execCommand('copy');
    } catch (e) {
        copied = false;
    }

    document.body.removeChild(area);

    // Put the user's own selection back where it was.
    if (previous && selection) {
        selection.removeAllRanges();
        selection.addRange(previous);
    }

    return copied;
};

export default copyText;
