import { expect, test } from 'bun:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../assets/confirmations.js', import.meta.url), 'utf8');
const relogin = 'Your WordPress session expired or access was denied. Log in again, then reload this page.';

/** Stands in for any element the page touches without the test having to build its markup. */
function anything(): any {
    const node: any = new Proxy(function () {}, {
        get(_target, key) {
            if (key === Symbol.iterator) return function* () {};
            if (key === Symbol.toPrimitive) return () => '';
            if (key === 'querySelectorAll') return () => [];
            if (key === 'then') return undefined;
            return node;
        },
        set: () => true,
        apply: () => node,
    });
    return node;
}

function page(answer: () => unknown) {
    let now = 0;
    let timerId = 0;
    const timers = new Map<number, { at: number; callback: () => void }>();
    const calls: number[] = [];
    const listeners: Record<string, () => void> = {};
    const connection = { textContent: '', classList: { add() {}, remove() {} } };
    const list = Object.assign(anything(), {});
    const elements: Record<string, unknown> = {
        'novamira-confirmations': anything(),
        'novamira-confirmation-requests': new Proxy(list, {
            get: (target, key) => key === 'dataset' ? { view: 'active' } : target[key],
        }),
        'novamira-confirmation-connection': connection,
    };
    const document = {
        hidden: false,
        getElementById: (id: string) => elements[id] ?? anything(),
        createElement: () => anything(),
        querySelectorAll: () => [],
        querySelector: () => null,
        addEventListener: (name: string, callback: () => void) => { listeners[name] = callback; },
    };
    const window = {
        novamiraConfirmations: { path: '/novamira/v1/confirmations', strings: { offline: 'Disconnected.', sessionRefused: relogin }, historyUrl: '', requestTtl: 86400, decisionNonce: 'n' },
        location: { search: '', href: 'https://example.test/' },
        addEventListener: () => {},
    };
    const wp = {
        apiFetch: async (request: { path: string }) => {
            if (!request.path.endsWith('/runtime')) return {};
            calls.push(now);
            return answer();
        },
    };
    runInNewContext(script, {
        wp, window, document, URLSearchParams, URL, Event: class {}, Map, Set, Number, String, Math, Date,
        setTimeout: (callback: () => void, delay: number) => { timers.set(++timerId, { at: now + delay, callback }); return timerId; },
        clearTimeout: (id: number) => { timers.delete(id); },
    });
    const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); };
    return {
        calls,
        connection,
        document,
        settle,
        show: async () => { document.hidden = false; listeners.visibilitychange(); await settle(); },
        /** Run every timer due within the next milliseconds, in order. */
        async advance(milliseconds: number) {
            const until = now + milliseconds;
            await settle();
            for (;;) {
                const due = [...timers.entries()].filter(([, timer]) => timer.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) break;
                timers.delete(due[0]);
                now = due[1].at;
                due[1].callback();
                await settle();
            }
            now = until;
        },
    };
}

const ok = () => ({ requests: [], waiting: 0, has_more: false, runtime: {} });

test('asks every 3 seconds while the tab is visible', async () => {
    const p = page(ok);
    await p.advance(9000);
    expect(p.calls).toEqual([0, 3000, 6000, 9000]);
});

test('asks every 10 seconds in a background tab, and at once when it comes back', async () => {
    const p = page(ok);
    p.document.hidden = true;
    await p.advance(30000);
    expect(p.calls).toEqual([0, 10000, 20000, 30000]);
    await p.advance(4000);
    await p.show();
    expect(p.calls.at(-1)).toBe(34000);
    await p.advance(3000);
    expect(p.calls.at(-1)).toBe(37000);
});

test('stops and asks to log in again when the session is refused', async () => {
    for (const error of [{ code: 'rest_forbidden', data: { status: 403 } }, { code: 'x', data: { status: 401 } }, { code: 'rest_cookie_invalid_nonce' }]) {
        const p = page(() => { throw error; });
        await p.advance(600000);
        expect(p.calls).toEqual([0]);
        expect(p.connection.textContent).toBe(relogin);
        await p.show();
        expect(p.calls).toEqual([0]);
    }
});

test('waits longer after each other failure, up to a minute, and recovers', async () => {
    let failing = true;
    const p = page(() => { if (failing) throw { code: 'fetch_error', message: 'offline' }; return ok(); });
    await p.advance(200000);
    expect(p.calls).toEqual([0, 6000, 18000, 42000, 90000, 150000]);
    expect(p.connection.textContent).toContain('Disconnected.');
    failing = false;
    await p.advance(16000);
    expect(p.calls.slice(-3)).toEqual([210000, 213000, 216000]);
    expect(p.connection.textContent).toBe('');
});
