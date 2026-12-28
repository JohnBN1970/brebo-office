const DATABASE = 'brebo-measure-kozijnopname';
const STORE = 'drafts';
const VERSION = 1;

export function draftKey(operatorId, buildingId, opnameId) {
    const ids = [operatorId, buildingId, opnameId];

    if (ids.some(id =>
        !Number.isSafeInteger(id) || id < 1
    )) {
        throw new Error('INVALID_OFFLINE_CONTEXT');
    }

    return ids.join(':');
}

export function prepareOfflineRecord({
    operatorId,
    buildingId,
    opnameId,
    revision,
    form,
    photos = [],
    dirty = false,
    conflict = false
}) {
    const key = draftKey(
        operatorId, buildingId, opnameId
    );

    if (!Number.isSafeInteger(revision)
        || revision < 1) {
        throw new Error('INVALID_OFFLINE_REVISION');
    }

    if (!form
        || !Array.isArray(form.kozijnen)
        || form.kozijnen.length < 1
        || form.kozijnen.length > 200) {
        throw new Error('INVALID_OFFLINE_FORM');
    }

    if (!Array.isArray(photos)
        || photos.length > 100) {
        throw new Error('INVALID_OFFLINE_PHOTOS');
    }

    const formBytes = new TextEncoder().encode(
        JSON.stringify(form)
    ).length;

    if (formBytes > 250000) {
        throw new Error('OFFLINE_FORM_TOO_LARGE');
    }

    let totalBytes = 0;

    const safePhotos = photos.map(item => {
        if (
            !item.file
            || !(item.file instanceof Blob)
            || !['image/jpeg','image/png'].includes(
                item.file.type
            )
            || item.file.size < 1
            || item.file.size > 25 * 1024 * 1024
        ) {
            throw new Error('INVALID_OFFLINE_PHOTO');
        }

        if (!Number.isSafeInteger(item.id)
            || item.id < 1
            || typeof item.position !== 'string'
            || !item.position.trim()
            || ![
                'buitenzijde',
                'binnenzijde',
                'detail_onderhoek',
                'bereikbaarheid'
            ].includes(item.category)) {
            throw new Error('INVALID_OFFLINE_PHOTO_CONTEXT');
        }

        totalBytes += item.file.size;

        return {
            id: item.id,
            position: item.position,
            category: item.category,
            file: item.file,

            // Interrupted uploads must never
            // automatically be submitted again.
            status: ['uploading','uncertain'].includes(
                item.status
            ) ? 'uncertain' : 'pending'
        };
    });

    if (totalBytes > 100 * 1024 * 1024) {
        throw new Error('OFFLINE_PHOTOS_TOO_LARGE');
    }

    return {
        schema: 1,
        key,
        operatorId,
        buildingId,
        opnameId,
        revision,
        form: structuredClone(form),
        photos: safePhotos,
        dirty: Boolean(dirty),
        conflict: Boolean(conflict),
        savedAt: new Date().toISOString()
    };
}

export function recoveryDecision(local, server) {
    if (!local) return 'NO_LOCAL_DRAFT';

    if (!server) return 'OFFLINE_RECOVERY';

    if (
        local.buildingId !== server.buildingId
        || local.opnameId !== server.opnameId
    ) {
        return 'CONTEXT_MISMATCH';
    }

    const pending = local.dirty
        || local.conflict
        || local.photos.length > 0;

    if (!pending) return 'USE_SERVER';

    if (local.revision !== server.revision
        || local.conflict) {
        return 'MANUAL_CONFLICT_REVIEW';
    }

    return 'RESTORE_LOCAL_DRAFT';
}

export class MeasureOfflineStore {
    constructor(factory = globalThis.indexedDB) {
        this.factory = factory;
        this.connection = null;
    }

    async open() {
        if (this.connection) return this.connection;

        if (!this.factory) {
            throw new Error('OFFLINE_STORAGE_UNAVAILABLE');
        }

        this.connection = await new Promise(
            (resolve, reject) => {
                const request = this.factory.open(
                    DATABASE, VERSION
                );

                request.onupgradeneeded = () => {
                    const db = request.result;

                    if (!db.objectStoreNames.contains(STORE)) {
                        const store = db.createObjectStore(
                            STORE, {keyPath:'key'}
                        );

                        store.createIndex(
                            'operatorId',
                            'operatorId',
                            {unique:false}
                        );
                    }
                };

                request.onsuccess = () => {
                    const db = request.result;

                    db.onversionchange = () => {
                        db.close();
                        this.connection = null;
                    };

                    resolve(db);
                };

                request.onerror = () => reject(
                    request.error
                    || new Error('OFFLINE_OPEN_FAILED')
                );

                request.onblocked = () => reject(
                    new Error('OFFLINE_STORAGE_BLOCKED')
                );
            }
        );

        return this.connection;
    }

    async transaction(mode, action) {
        const db = await this.open();

        return new Promise((resolve,reject) => {
            const tx = db.transaction(STORE,mode);
            const store = tx.objectStore(STORE);

            let request;

            try {
                request = action(store);
            } catch (error) {
                tx.abort();
                reject(error);
                return;
            }

            tx.oncomplete = () => resolve(
                request?.result
            );

            tx.onerror = () => reject(
                tx.error
                || new Error('OFFLINE_TRANSACTION_FAILED')
            );

            tx.onabort = () => reject(
                tx.error
                || new Error('OFFLINE_TRANSACTION_ABORTED')
            );
        });
    }

    async save(input) {
        const record = prepareOfflineRecord(input);

        await this.transaction(
            'readwrite',
            store => store.put(record)
        );

        return {
            key: record.key,
            savedAt: record.savedAt
        };
    }

    async load(operatorId, buildingId, opnameId) {
        const key = draftKey(
            operatorId,buildingId,opnameId
        );

        const record = await this.transaction(
            'readonly',
            store => store.get(key)
        );

        if (!record) return null;

        if (
            record.schema !== 1
            || record.key !== key
            || record.operatorId !== operatorId
            || record.buildingId !== buildingId
            || record.opnameId !== opnameId
        ) {
            throw new Error('OFFLINE_CONTEXT_MISMATCH');
        }

        return record;
    }

    async remove(operatorId, buildingId, opnameId) {
        const key = draftKey(
            operatorId,buildingId,opnameId
        );

        await this.transaction(
            'readwrite',
            store => store.delete(key)
        );
    }

    async list(operatorId) {
        if (!Number.isSafeInteger(operatorId)
            || operatorId < 1) {
            throw new Error('INVALID_OPERATOR');
        }

        const records = await this.transaction(
            'readonly',
            store => store.index(
                'operatorId'
            ).getAll(operatorId)
        );

        return records.map(record => ({
            buildingId: record.buildingId,
            opnameId: record.opnameId,
            revision: record.revision,
            dirty: record.dirty,
            conflict: record.conflict,
            photos: record.photos.length,
            savedAt: record.savedAt
        }));
    }

    async clearOperator(operatorId) {
        if (!Number.isSafeInteger(operatorId)
            || operatorId < 1) {
            throw new Error('INVALID_OPERATOR');
        }

        const db = await this.open();

        await new Promise((resolve,reject) => {
            const tx = db.transaction(
                STORE,'readwrite'
            );

            const index = tx.objectStore(
                STORE
            ).index('operatorId');

            const request = index.openCursor(operatorId);

            request.onsuccess = () => {
                const cursor = request.result;

                if (!cursor) return;

                cursor.delete();
                cursor.continue();
            };

            tx.oncomplete = resolve;

            tx.onerror = () => reject(
                tx.error
                || new Error('OFFLINE_CLEAR_FAILED')
            );

            tx.onabort = () => reject(
                tx.error
                || new Error('OFFLINE_CLEAR_ABORTED')
            );
        });
    }
}
