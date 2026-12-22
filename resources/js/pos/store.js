// Durable device storage. Every sale is written here before it is printed,
// so closing the tab or losing power never loses a receipt.
//
//   kv        settings, device token, catalog snapshot, receipt sequence
//   queue     events waiting for the server, in the order they happened
//   receipts  this device's issued receipts (reprint, refunds while offline)

const VERSION = 1;

export class PosStore {
    constructor(name) {
        this.name = name;
        this.db = null;
    }

    async open() {
        this.db = await new Promise((resolve, reject) => {
            const request = indexedDB.open(this.name, VERSION);
            request.onupgradeneeded = () => {
                const db = request.result;
                db.createObjectStore('kv');
                const queue = db.createObjectStore('queue', { keyPath: 'seq', autoIncrement: true });
                queue.createIndex('id', 'event.id', { unique: true });
                const receipts = db.createObjectStore('receipts', { keyPath: 'id' });
                receipts.createIndex('number', 'number', { unique: true });
                receipts.createIndex('session', 'session_id');
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });

        if (navigator.storage?.persist) {
            navigator.storage.persist().catch(() => {});
        }

        return this;
    }

    get(key) {
        return this.#request('kv', 'readonly', (store) => store.get(key));
    }

    set(key, value) {
        return this.#request('kv', 'readwrite', (store) => store.put(value, key));
    }

    delete(key) {
        return this.#request('kv', 'readwrite', (store) => store.delete(key));
    }

    /** Next receipt sequence, never below what the server has already seen. */
    nextSequence(serverLast) {
        return this.#transaction(['kv'], 'readwrite', (tx, done) => {
            const store = tx.objectStore('kv');
            const read = store.get('sequence');
            read.onsuccess = () => {
                const next = Math.max(Number(read.result || 0), Number(serverLast || 0)) + 1;
                store.put(next, 'sequence');
                done(next);
            };
        });
    }

    /** A receipt and its queued event land together or not at all. */
    saveReceipt(receipt, event) {
        return this.#transaction(['receipts', 'queue'], 'readwrite', (tx, done) => {
            tx.objectStore('receipts').put(receipt);
            tx.objectStore('queue').add({ event, attempts: 0, status: 'queued', message: null });
            done(receipt);
        });
    }

    enqueue(event) {
        return this.#request('queue', 'readwrite', (store) =>
            store.add({ event, attempts: 0, status: 'queued', message: null }),
        );
    }

    queued() {
        return this.#request('queue', 'readonly', (store) => store.getAll());
    }

    removeQueued(seq) {
        return this.#request('queue', 'readwrite', (store) => store.delete(seq));
    }

    updateQueued(entry) {
        return this.#request('queue', 'readwrite', (store) => store.put(entry));
    }

    receipt(id) {
        return this.#request('receipts', 'readonly', (store) => store.get(id));
    }

    receiptByNumber(number) {
        return this.#request('receipts', 'readonly', (store) => store.index('number').get(number));
    }

    putReceipt(receipt) {
        return this.#request('receipts', 'readwrite', (store) => store.put(receipt));
    }

    sessionReceipts(sessionId) {
        return this.#request('receipts', 'readonly', (store) => store.index('session').getAll(sessionId));
    }

    /** Keep the last 30 days of local receipts; the ledger keeps everything. */
    async prune(days = 30) {
        const cutoff = Date.now() - days * 86400000;
        const all = await this.#request('receipts', 'readonly', (store) => store.getAll());
        const pending = new Set((await this.queued()).map((entry) => entry.event.id));
        await Promise.all(
            all
                .filter((receipt) => new Date(receipt.issued_at).getTime() < cutoff && !pending.has(receipt.id))
                .map((receipt) => this.#request('receipts', 'readwrite', (store) => store.delete(receipt.id))),
        );
    }

    #request(storeName, mode, build) {
        return new Promise((resolve, reject) => {
            const tx = this.db.transaction(storeName, mode);
            const request = build(tx.objectStore(storeName));
            tx.oncomplete = () => resolve(request.result);
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error);
        });
    }

    /** Resolves only once the transaction has committed to disk. */
    #transaction(stores, mode, body) {
        return new Promise((resolve, reject) => {
            const tx = this.db.transaction(stores, mode);
            let result;
            tx.oncomplete = () => resolve(result);
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error);
            body(tx, (value) => {
                result = value;
            });
        });
    }
}
