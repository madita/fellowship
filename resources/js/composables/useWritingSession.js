import { computed, getCurrentInstance, onUnmounted, ref } from 'vue';

/**
 * A writing session: how long you have been at it, how much you have written
 * since you sat down, and how close that is to what you set out to write.
 *
 * The clock measures time spent writing, not time with the window open, so a
 * minute of silence stops it and the next keystroke starts it again. Without
 * that, walking away for lunch would leave a two-hour session behind and the
 * number would mean nothing.
 */

/** A minute of quiet and the clock waits for you */
export const IDLE_AFTER_MS = 60000;

/** Where a sandbox remembers the target you set for it */
export const TARGET_KEY_PREFIX = 'fellowship.writingTarget.';

/** Offered in the menu; any other number can be typed */
export const TARGET_PRESETS = [250, 500, 1000, 2000];

/** h:mm:ss once there is an hour to show, m:ss before that */
export const formatDuration = (ms) => {
    const total = Math.max(0, Math.floor(ms / 1000));
    const seconds = String(total % 60).padStart(2, '0');
    const minutes = Math.floor(total / 60) % 60;
    const hours = Math.floor(total / 3600);

    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}`
        : `${minutes}:${seconds}`;
};

const readTarget = (storageKey) => {
    if (!storageKey) return 0;

    try {
        return Number.parseInt(window.localStorage.getItem(TARGET_KEY_PREFIX + storageKey), 10) || 0;
    } catch (error) {
        return 0;
    }
};

const writeTarget = (storageKey, value) => {
    if (!storageKey) return;

    try {
        if (value > 0) {
            window.localStorage.setItem(TARGET_KEY_PREFIX + storageKey, String(value));
        } else {
            window.localStorage.removeItem(TARGET_KEY_PREFIX + storageKey);
        }
    } catch (error) {
        /* A browser that refuses storage still writes fine, it just forgets the target */
    }
};

/**
 * @param {import('vue').Ref<number>} words  the document's current word count
 * @param {{ storageKey?: string, now?: () => number, tickMs?: number }} options
 */
export function useWritingSession(words, options = {}) {
    const { storageKey = null, now = () => Date.now(), tickMs = 1000 } = options;

    const startedWords = ref(words.value || 0);
    const elapsedMs = ref(0);
    const running = ref(false);
    const idle = ref(false);
    const target = ref(readTarget(storageKey));

    let timer = null;
    let lastActivityAt = now();
    let lastTickAt = now();

    /** Written since this session began; deleting your way back does not go negative */
    const sessionWords = computed(() => Math.max(0, (words.value || 0) - startedWords.value));

    const progress = computed(() => (target.value > 0
        ? Math.min(100, Math.round((sessionWords.value / target.value) * 100))
        : 0));

    const reached = computed(() => target.value > 0 && sessionWords.value >= target.value);

    const elapsed = computed(() => formatDuration(elapsedMs.value));

    /** Only once there is a minute to divide by, or the number is noise */
    const pace = computed(() => (elapsedMs.value >= 60000
        ? Math.round(sessionWords.value / (elapsedMs.value / 60000))
        : null));

    const tick = () => {
        const at = now();

        if (at - lastActivityAt < IDLE_AFTER_MS) {
            elapsedMs.value += at - lastTickAt;
            idle.value = false;
        } else {
            idle.value = true;
        }

        lastTickAt = at;
    };

    const start = () => {
        if (timer) return;

        lastTickAt = now();
        lastActivityAt = now();
        idle.value = false;
        running.value = true;
        timer = setInterval(tick, tickMs);
    };

    const pause = () => {
        if (timer) clearInterval(timer);

        timer = null;
        running.value = false;
    };

    /** Typing, so the clock runs again from this moment */
    const markActivity = () => {
        lastActivityAt = now();

        if (idle.value) {
            lastTickAt = lastActivityAt;
            idle.value = false;
        }
    };

    /**
     * The words already on the page when the writing starts. Kept apart from
     * reset() because the document arrives after the editor is built — and in
     * a shared document it arrives again on every sync — so the starting line
     * has to be drawn at the first keystroke, not when the screen opens, or
     * the whole chapter would count as written just now.
     */
    const markStart = () => {
        startedWords.value = words.value || 0;
    };

    /** Sitting down again: the words written so far become the starting line */
    const reset = () => {
        startedWords.value = words.value || 0;
        elapsedMs.value = 0;
        lastActivityAt = now();
        lastTickAt = lastActivityAt;
        idle.value = false;
    };

    const setTarget = (value) => {
        const parsed = Math.max(0, Math.min(1000000, Math.round(Number(value) || 0)));

        target.value = parsed;
        writeTarget(storageKey, parsed);
    };

    /* Only inside a component; the clock is also usable from a plain test */
    if (getCurrentInstance()) onUnmounted(pause);

    return {
        elapsedMs,
        elapsed,
        running,
        idle,
        sessionWords,
        target,
        progress,
        reached,
        pace,
        start,
        pause,
        reset,
        markStart,
        setTarget,
        markActivity,
    };
}
