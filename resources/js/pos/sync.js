// Talks to the server and drains the device queue. Nothing here blocks a
// sale: when the network or the session is gone, events simply wait.

const BATCH = 50;
const MAX_AUTOMATIC_ATTEMPTS = 5;

export class ApiError extends Error {
    constructor(status, message) {
        super(message);
        this.status = status;
    }

    get needsLogin() {
        return this.status === 401 || this.status === 419;
    }
}

export class PosApi {
    constructor(base, tokenProvider) {
        this.base = base.replace(/\/$/, '');
        this.token = tokenProvider;
    }

    get(path) {
        return this.#send('GET', path);
    }

    post(path, body) {
        return this.#send('POST', path, body);
    }

    async #send(method, path, body) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 20000);
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        };
        const token = await this.token();
        if (token) {
            headers['X-Pos-Device'] = token;
        }
        if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
        }

        try {
            const response = await fetch(`${this.base}/api/${path}`, {
                method,
                headers,
                body: body === undefined ? undefined : JSON.stringify(body),
                credentials: 'same-origin',
                signal: controller.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new ApiError(response.status, data.message || response.statusText);
            }

            return data;
        } catch (error) {
            if (error instanceof ApiError) {
                throw error;
            }
            throw new ApiError(0, error.message);
        } finally {
            clearTimeout(timer);
        }
    }
}

export class Syncer {
    constructor(store, api, onChange) {
        this.store = store;
        this.api = api;
        this.onChange = onChange;
        this.running = false;
        this.timer = null;
        this.state = { online: navigator.onLine, pending: 0, failed: 0, needsLogin: false, lastSync: null };
    }

    start() {
        window.addEventListener('online', () => this.run());
        window.addEventListener('offline', () => this.#set({ online: false }));
        this.run();
    }

    schedule(ms = 15000) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.run(), ms);
    }

    async run() {
        if (this.running) {
            return this.state;
        }
        this.running = true;

        try {
            // Refused events are retried a few times (the cause may be fixed
            // meanwhile), then wait for the cashier to retry them by hand.
            const entries = (await this.store.queued()).filter((entry) => entry.attempts < MAX_AUTOMATIC_ATTEMPTS);
            for (let start = 0; start < entries.length; start += BATCH) {
                const batch = entries.slice(start, start + BATCH);
                const response = await this.api.post('sync', { events: batch.map((entry) => entry.event) });
                await this.#apply(batch, response);
                if (response.last_sequence) {
                    await this.store.set('server_sequence', response.last_sequence);
                }
            }
            this.#set({ online: true, needsLogin: false, deviceRevoked: false, lastSync: new Date().toISOString() });
        } catch (error) {
            this.#set({ online: Boolean(error.status), needsLogin: Boolean(error.needsLogin), deviceRevoked: error.status === 428 });
        } finally {
            this.running = false;
            await this.#count();
            if (this.state.pending > 0) {
                this.schedule(this.state.online ? 30000 : 15000);
            }
        }

        return this.state;
    }

    /** Retry everything, including events the server refused last time. */
    async retryFailed() {
        const entries = await this.store.queued();
        await Promise.all(
            entries
                .filter((entry) => entry.status === 'error')
                .map((entry) => this.store.updateQueued({ ...entry, status: 'queued', attempts: 0 })),
        );

        return this.run();
    }

    async #apply(batch, response) {
        const results = new Map((response.results || []).map((result) => [result.id, result]));

        for (const entry of batch) {
            const result = results.get(entry.event.id);
            if (!result) {
                continue;
            }

            if (result.status === 'ok' || result.status === 'pending') {
                await this.store.removeQueued(entry.seq);
                const receipt = await this.store.receipt(entry.event.id);
                if (receipt) {
                    await this.store.putReceipt({
                        ...receipt,
                        synced: result.status,
                        server_id: result.server_id,
                        server_message: result.message || null,
                    });
                }
            } else {
                await this.store.updateQueued({
                    ...entry,
                    status: 'error',
                    attempts: entry.attempts + 1,
                    message: result.message || null,
                });
            }
        }
    }

    async #count() {
        const entries = await this.store.queued();
        this.#set({
            pending: entries.length,
            failed: entries.filter((entry) => entry.status === 'error').length,
        });
    }

    #set(patch) {
        this.state = { ...this.state, ...patch };
        this.onChange?.(this.state);
    }
}
