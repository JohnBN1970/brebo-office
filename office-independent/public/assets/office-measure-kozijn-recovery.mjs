import {
    MeasureOfflineStore,
    recoveryDecision
} from './office-measure-kozijn-offline.mjs';

export class MeasureDraftRecovery {
    constructor({
        operatorId,
        sync,
        queue,
        store = new MeasureOfflineStore(),
        onStatus = () => {}
    }) {
        if (!Number.isSafeInteger(operatorId)
            || operatorId < 1) {
            throw new Error('VERIFIED_OPERATOR_REQUIRED');
        }

        this.operatorId = operatorId;
        this.sync = sync;
        this.queue = queue;
        this.store = store;
        this.onStatus = onStatus;
        this.chain = Promise.resolve();
        this.blocked = false;
    }

    persist() {
        if (this.blocked) {
            return Promise.reject(
                new Error('OFFLINE_RECOVERY_BLOCKED')
            );
        }

        const state = this.sync.snapshot();

        if (!state.form || !state.revision) {
            return Promise.resolve(null);
        }

        const input = {
            operatorId: this.operatorId,
            buildingId: state.buildingId,
            opnameId: state.opnameId,
            revision: state.revision,
            form: structuredClone(state.form),
            dirty: state.dirty,
            conflict: state.conflict,
            photos: this.queue.items.map(item => ({
                ...item
            }))
        };

        const pending = input.dirty
            || input.conflict
            || input.photos.length > 0;

        const task = this.chain
            .catch(() => {})
            .then(async () => {
                if (pending) {
                    const result =
                        await this.store.save(input);

                    this.onStatus('LOCAL_DRAFT_SAVED');

                    return result;
                }

                await this.store.remove(
                    input.operatorId,
                    input.buildingId,
                    input.opnameId
                );

                this.onStatus('LOCAL_DRAFT_CLEARED');

                return null;
            });

        this.chain = task;

        return task.catch(error => {
            this.onStatus('LOCAL_STORAGE_FAILED');
            throw error;
        });
    }

    async inspect(server) {
        const state = this.sync.snapshot();

        const local = await this.store.load(
            this.operatorId,
            state.buildingId,
            state.opnameId
        );

        return {
            local,
            decision: recoveryDecision(local,server)
        };
    }

    restorePhotos(local) {
        this.queue.items = local.photos.map(item => ({
            ...item,
            status: item.status === 'uploading'
                ? 'uncertain'
                : item.status
        }));

        this.queue.sequence = Math.max(
            0,
            ...this.queue.items.map(item => item.id)
        );
    }

    async restore(server) {
        const result = await this.inspect(server);

        if (
            result.decision === 'MANUAL_CONFLICT_REVIEW'
            || result.decision === 'CONTEXT_MISMATCH'
            || result.decision === 'OFFLINE_RECOVERY'
        ) {
            this.blocked = true;

            this.onStatus(result.decision);

            return result;
        }

        if (result.decision === 'RESTORE_LOCAL_DRAFT') {
            if (!server.writable) {
                this.blocked = true;

                return {
                    ...result,
                    decision: 'RECOVERY_READ_ONLY'
                };
            }

            if (result.local.dirty) {
                this.sync.replaceForm(result.local.form);
            }

            this.restorePhotos(result.local);

            this.onStatus('LOCAL_DRAFT_RESTORED');
        }

        return result;
    }

    async discard() {
        await this.chain.catch(() => {});

        const state = this.sync.snapshot();

        await this.store.remove(
            this.operatorId,
            state.buildingId,
            state.opnameId
        );

        this.blocked = false;

        this.onStatus('LOCAL_DRAFT_DISCARDED');
    }

    async settled() {
        return this.chain;
    }
}
