import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { ref } from 'vue';
import {
    useWritingSession,
    formatDuration,
    IDLE_AFTER_MS,
    TARGET_KEY_PREFIX,
} from '@/composables/useWritingSession.js';

/*
 * The clock is driven by a real interval, so the tests move both the timer and
 * the session's own idea of the time: a second of wall clock per tick.
 */
let clock = 0;
const now = () => clock;

const advance = (ms) => {
    const steps = Math.round(ms / 1000);

    for (let step = 0; step < steps; step += 1) {
        clock += 1000;
        vi.advanceTimersByTime(1000);
    }
};

const session = (words, storageKey = null) => useWritingSession(words, { storageKey, now });

describe('useWritingSession', () => {
    beforeEach(() => {
        clock = 0;
        vi.useFakeTimers();
        window.localStorage.clear();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('counts the words written since the session began', () => {
        const words = ref(1000);
        const { sessionWords } = session(words);

        words.value = 1120;

        expect(sessionWords.value).toBe(120);
    });

    it('does not go negative when the writer deletes past the starting line', () => {
        const words = ref(500);
        const { sessionWords } = session(words);

        words.value = 420;

        expect(sessionWords.value).toBe(0);
    });

    it('runs the clock while the writing continues', () => {
        const words = ref(0);
        const { start, markActivity, elapsedMs, elapsed } = session(words);

        start();

        for (let minute = 0; minute < 3; minute += 1) {
            advance(30000);
            markActivity();
        }

        expect(elapsedMs.value).toBe(90000);
        expect(elapsed.value).toBe('1:30');
    });

    it('stops counting after a minute of silence and picks up at the next keystroke', () => {
        const words = ref(0);
        const { start, markActivity, elapsedMs, idle } = session(words);

        start();
        advance(30000);
        expect(idle.value).toBe(false);

        /* Nothing typed: the clock keeps the 30 seconds it earned and waits */
        advance(IDLE_AFTER_MS * 3);
        expect(idle.value).toBe(true);
        const paused = elapsedMs.value;

        markActivity();
        advance(10000);

        expect(idle.value).toBe(false);
        expect(elapsedMs.value).toBe(paused + 10000);
    });

    it('starts over from the words already written', () => {
        const words = ref(200);
        const { start, markActivity, reset, sessionWords, elapsedMs } = session(words);

        start();
        words.value = 450;
        markActivity();
        advance(20000);

        reset();

        expect(sessionWords.value).toBe(0);
        expect(elapsedMs.value).toBe(0);

        words.value = 475;
        expect(sessionWords.value).toBe(25);
    });

    it('draws the starting line where the document stood at the first keystroke', () => {
        /* The editor is built empty and the text arrives afterwards */
        const words = ref(0);
        const { markStart, sessionWords } = session(words);

        words.value = 4800;
        expect(sessionWords.value).toBe(4800);

        markStart();
        expect(sessionWords.value).toBe(0);

        words.value = 4830;
        expect(sessionWords.value).toBe(30);
    });

    it('measures the target against this session, not the whole document', () => {
        const words = ref(5000);
        const { setTarget, progress, reached } = session(words);

        setTarget(500);
        expect(reached.value).toBe(false);

        words.value = 5250;
        expect(progress.value).toBe(50);

        words.value = 5600;
        expect(progress.value).toBe(100);
        expect(reached.value).toBe(true);
    });

    it('remembers the target of the document it belongs to', () => {
        const words = ref(0);
        const { setTarget } = session(words, 'abc-123');

        setTarget(750);
        expect(window.localStorage.getItem(`${TARGET_KEY_PREFIX}abc-123`)).toBe('750');

        /* A second sitting with the same document finds the goal still there */
        expect(session(ref(0), 'abc-123').target.value).toBe(750);

        setTarget(0);
        expect(window.localStorage.getItem(`${TARGET_KEY_PREFIX}abc-123`)).toBeNull();
    });

    it('keeps a stray target out of the way', () => {
        const words = ref(0);
        const { setTarget, target } = session(words);

        setTarget('nonsense');
        expect(target.value).toBe(0);

        setTarget(-40);
        expect(target.value).toBe(0);

        setTarget('320');
        expect(target.value).toBe(320);
    });

    it('offers a pace only once there is a minute to divide by', () => {
        const words = ref(0);
        const { start, markActivity, pace } = session(words);

        start();
        advance(30000);
        words.value = 60;
        expect(pace.value).toBeNull();

        markActivity();
        advance(30000);
        expect(pace.value).toBe(60);
    });

    it('writes the duration the way a clock does', () => {
        expect(formatDuration(0)).toBe('0:00');
        expect(formatDuration(9000)).toBe('0:09');
        expect(formatDuration(605000)).toBe('10:05');
        expect(formatDuration(3725000)).toBe('1:02:05');
    });
});
