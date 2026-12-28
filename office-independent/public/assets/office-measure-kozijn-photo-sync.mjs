import {
    buildPhotoPayload
} from './office-measure-kozijn-camera.mjs';

export class MeasurePhotoSync {
    constructor({
        sync,
        queue,
        getUploadContext,
        transport = globalThis.fetch,
        checkpoint = async () => {}
    }) {
        this.sync = sync;
        this.queue = queue;
        this.getUploadContext = getUploadContext;
        this.transport = transport;
        this.checkpoint = checkpoint;
        this.busy = false;
    }

    async flush(onProgress = () => {}) {
        if (this.busy) {
            throw new Error('PHOTO_SYNC_BUSY');
        }

        this.busy = true;

        let uploaded = 0;

        try {
            let state = this.sync.snapshot();

            if (!state.writable || state.conflict) {
                throw new Error('WRITE_DISABLED');
            }

            if (state.dirty) {
                state = await this.sync.save();
            }

            while (this.queue.items.length) {
                const item = this.queue.items[0];

                if (item.status === 'uncertain') {
                    throw new Error(
                        'PHOTO_REGISTRATION_UNCERTAIN'
                    );
                }

                state = this.sync.snapshot();

                if (
                    !state.writable
                    || state.conflict
                    || state.dirty
                ) {
                    throw new Error('PHOTO_SYNC_BLOCKED');
                }

                const matches = state.form.kozijnen.filter(
                    p => String(p.positie || '').trim()
                        === item.position
                );

                if (matches.length !== 1) {
                    throw new Error('PHOTO_POSITION_MISSING');
                }

                const context =
                    await this.getUploadContext(state);

                if (
                    !context
                    || context.revision !== state.revision
                    || !context.csrf
                ) {
                    throw new Error('PHOTO_CONTEXT_CHANGED');
                }

                const payload = buildPhotoPayload({
                    file: item.file,
                    category: item.category,
                    position: item.position,
                    opnameId: state.opnameId,
                    revision: state.revision,
                    csrf: context.csrf
                });

                item.status = 'uploading';

                try {
                    await this.checkpoint();
                } catch (error) {
                    item.status = 'pending';
                    throw error;
                }

                let response;
                let data;

                try {
                    response = await this.transport(
                        '/office-test/gebouwen?id='
                        + encodeURIComponent(state.buildingId),
                        {
                            method: 'POST',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            redirect: 'error',
                            headers: {
                                Accept: 'application/json'
                            },
                            body: payload
                        }
                    );

                    data = await response.json();

                } catch {
                    item.status = 'uncertain';

                    throw new Error(
                        'PHOTO_REGISTRATION_UNCERTAIN'
                    );
                }

                if (!response.ok) {
                    item.status = 'uncertain';

                    throw new Error(
                        'PHOTO_REGISTRATION_UNCERTAIN'
                    );
                }

                if (
                    data.ok !== true
                    || !Number.isSafeInteger(data.document_id)
                    || data.document_id < 1
                    || data.revision !== state.revision + 1
                ) {
                    item.status = 'uncertain';

                    throw new Error(
                        'PHOTO_REGISTRATION_UNCERTAIN'
                    );
                }

                // Confirmed registration: never resend this item.
                this.queue.remove(item.id);
                uploaded++;

                // Keep the new authoritative revision before
                // persisting the remaining photo queue.
                try {
                    const fresh = await this.sync.load();

                    if (fresh.revision !== data.revision) {
                        this.sync.conflict = true;
                        throw new Error('PHOTO_REVISION_CHANGED');
                    }
                } catch (error) {
                    this.sync.conflict = true;
                    await this.checkpoint();
                    throw error;
                }

                await this.checkpoint();

                onProgress({
                    uploaded,
                    remaining: this.queue.count(),
                    documentId: data.document_id
                });

                state = await this.sync.load();

                if (state.revision !== data.revision) {
                    throw new Error(
                        'PHOTO_REVISION_CHANGED'
                    );
                }
            }

            return {
                uploaded,
                remaining: this.queue.count()
            };

        } finally {
            this.busy = false;
        }
    }
}
