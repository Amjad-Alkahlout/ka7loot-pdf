import test from 'node:test';
import assert from 'node:assert/strict';

// Helper simulating base64 JWT payload creation
function makeJwt(expSeconds) {
    const header = Buffer.from(JSON.stringify({ alg: 'RS256', typ: 'JWT' })).toString('base64url');
    const payload = Buffer.from(JSON.stringify({ sub: 'user_123', exp: expSeconds })).toString('base64url');
    return `${header}.${payload}.signature`;
}

function createTokenManager() {
    let cachedClerkToken = null;
    let cachedClerkTokenExpiresAt = 0;
    let inFlightTokenPromise = null;

    const parseTokenExpMs = (rawToken) => {
        if (!rawToken || typeof rawToken !== 'string') return 0;
        try {
            const parts = rawToken.split('.');
            if (parts.length === 3) {
                const payload = JSON.parse(Buffer.from(parts[1], 'base64url').toString('utf8'));
                return (payload.exp || 0) * 1000;
            }
        } catch {
            return 0;
        }
        return 0;
    };

    const getFreshClerkToken = async (session) => {
        if (!session) return null;
        if (cachedClerkToken && Date.now() < cachedClerkTokenExpiresAt) {
            return cachedClerkToken;
        }
        if (inFlightTokenPromise) {
            return inFlightTokenPromise;
        }

        inFlightTokenPromise = (async () => {
            try {
                let token = null;
                if (typeof session.getToken === 'function') {
                    token = await session.getToken();
                }

                let expMs = parseTokenExpMs(token);

                if (!token || expMs <= Date.now() || (expMs - Date.now() < 10000)) {
                    if (typeof session.getToken === 'function') {
                        const freshToken = await session.getToken({ skipCache: true });
                        if (freshToken) {
                            token = freshToken;
                            expMs = parseTokenExpMs(token);
                        }
                    }
                }

                if (token) {
                    if (expMs === 0 || expMs > Date.now()) {
                        cachedClerkToken = token;
                        cachedClerkTokenExpiresAt = expMs > 0
                            ? Math.min(expMs - 5000, Date.now() + 50000)
                            : Date.now() + 50000;
                        return token;
                    }
                }

                cachedClerkToken = null;
                cachedClerkTokenExpiresAt = 0;
                return null;
            } catch {
                cachedClerkToken = null;
                cachedClerkTokenExpiresAt = 0;
                return null;
            } finally {
                inFlightTokenPromise = null;
            }
        })();

        return inFlightTokenPromise;
    };

    return { getFreshClerkToken, parseTokenExpMs };
}

test('Clerk Token Refresh Suite', async (t) => {
    await t.test('calls skipCache: true when initial token is expired', async () => {
        const { getFreshClerkToken } = createTokenManager();

        const expiredExp = Math.floor(Date.now() / 1000) - 30; // 30s in the past
        const validExp = Math.floor(Date.now() / 1000) + 60; // 60s in the future

        const expiredJwt = makeJwt(expiredExp);
        const freshJwt = makeJwt(validExp);

        let calls = [];
        const fakeSession = {
            async getToken(options) {
                calls.push(options);
                if (options?.skipCache) {
                    return freshJwt;
                }
                return expiredJwt;
            }
        };

        const result = await getFreshClerkToken(fakeSession);

        assert.strictEqual(result, freshJwt);
        assert.strictEqual(calls.length, 2);
        assert.deepStrictEqual(calls[0], undefined);
        assert.deepStrictEqual(calls[1], { skipCache: true });
    });

    await t.test('deduplicates concurrent refresh calls into single in-flight promise', async () => {
        const { getFreshClerkToken } = createTokenManager();

        const validExp = Math.floor(Date.now() / 1000) + 60;
        const freshJwt = makeJwt(validExp);

        let getTokenCalls = 0;
        const fakeSession = {
            async getToken() {
                getTokenCalls++;
                await new Promise((r) => setTimeout(r, 20));
                return freshJwt;
            }
        };

        // Fire 5 concurrent calls
        const results = await Promise.all([
            getFreshClerkToken(fakeSession),
            getFreshClerkToken(fakeSession),
            getFreshClerkToken(fakeSession),
            getFreshClerkToken(fakeSession),
            getFreshClerkToken(fakeSession),
        ]);

        assert.strictEqual(getTokenCalls, 1);
        results.forEach((res) => assert.strictEqual(res, freshJwt));
    });

    await t.test('returns cached token without calling getToken if within valid window', async () => {
        const { getFreshClerkToken } = createTokenManager();

        const validExp = Math.floor(Date.now() / 1000) + 60;
        const freshJwt = makeJwt(validExp);

        let getTokenCalls = 0;
        const fakeSession = {
            async getToken() {
                getTokenCalls++;
                return freshJwt;
            }
        };

        const first = await getFreshClerkToken(fakeSession);
        assert.strictEqual(first, freshJwt);
        assert.strictEqual(getTokenCalls, 1);

        // Immediate second call should use cache
        const second = await getFreshClerkToken(fakeSession);
        assert.strictEqual(second, freshJwt);
        assert.strictEqual(getTokenCalls, 1);
    });
});
