import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';

// Hoisted: the stores build their axios instances at module load, so the
// mock has to be in place before the import is evaluated
const { http } = vi.hoisted(() => ({
    http: { get: vi.fn(), post: vi.fn() },
}));

vi.mock('@/api/useAPI.js', () => ({ useApi: () => http }));
vi.mock('@/plugins/sessionTimeout.js', () => ({ resetSessionTimeoutState: vi.fn() }));

const { useAuthStore } = await import('@/store/authStore.js');
const { useUserStore } = await import('@/store/userStore.js');

/**
 * Signing up used to post straight through a bare axios import and then
 * call signIn() with no credentials. Registering already signs the new
 * member in, so there was nothing to sign in to - the call threw while
 * destructuring undefined, and the page reported a created account as
 * "Registration failed. Please try again."
 */
describe('registering a new member', () => {
    const payload = {
        name: 'Frodo',
        username: 'frodo',
        email: 'frodo@example.test',
        password: 'one-ring-to-rule',
        password_confirmation: 'one-ring-to-rule',
    };

    beforeEach(() => {
        const data = new Map();
        vi.stubGlobal('localStorage', {
            getItem: key => (data.has(key) ? data.get(key) : null),
            setItem: (key, value) => data.set(key, String(value)),
            removeItem: key => data.delete(key),
            clear: () => data.clear(),
        });
        setActivePinia(createPinia());
        http.get.mockReset();
        http.post.mockReset();
        http.get.mockResolvedValue({ data: { user: { id: 7, email: payload.email, email_verified_at: null } } });
        http.post.mockResolvedValue({ status: 201, data: {} });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('fetches a CSRF cookie before posting', async () => {
        await useAuthStore().register(payload);

        expect(http.get).toHaveBeenCalledWith('/sanctum/csrf-cookie');
        expect(http.post).toHaveBeenCalledWith('/register', payload);

        const csrf = http.get.mock.invocationCallOrder[0];
        const post = http.post.mock.invocationCallOrder[0];
        expect(csrf).toBeLessThan(post);
    });

    it('signs the new member in without a second set of credentials', async () => {
        const auth = useAuthStore();

        await expect(auth.register(payload)).resolves.not.toThrow();

        expect(auth.isLoggedIn).toBe(true);
        expect(auth.email).toBe(payload.email);
        expect(useUserStore().user).toMatchObject({ id: 7 });
    });

    it('reports a fresh account as unverified, so the page can route to the notice', async () => {
        const auth = useAuthStore();

        await auth.register(payload);

        expect(auth.isVerified).toBe(false);
    });

    it('reads verification from the server rather than assuming it', async () => {
        http.get.mockResolvedValue({
            data: { user: { id: 8, email: payload.email, email_verified_at: '2026-12-08 22:28:49' } },
        });

        const auth = useAuthStore();
        await auth.register(payload);

        expect(auth.isVerified).toBe(true);
    });

    it('rethrows a rejected signup with the validation errors intact', async () => {
        const refusal = { response: { status: 422, data: { errors: { email: ['Taken.'] } } } };
        http.post.mockRejectedValue(refusal);

        const auth = useAuthStore();

        await expect(auth.register(payload)).rejects.toBe(refusal);
        expect(auth.isLoggedIn).toBe(false);
    });

    it('does not throw a destructuring error when login is called with nothing', async () => {
        http.post.mockRejectedValue({ response: { status: 422, data: { errors: {} } } });

        // Whatever comes back must be the server's refusal, never a
        // TypeError that no caller can turn into a message
        await useAuthStore().login().catch(error => {
            expect(error).not.toBeInstanceOf(TypeError);
        });

        expect(http.post).toHaveBeenCalledWith('/login', { email: undefined, password: undefined });
    });
});
