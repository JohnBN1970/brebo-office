export class MeasureSyncError extends Error {
    constructor(code, status = 0) {
        super(code);
        this.name = 'MeasureSyncError';
        this.code = code;
        this.status = status;
    }
}

export class MeasureKozijnSync {
    constructor({
        buildingId,
        opnameId,
        operatorId = null,
        transport = globalThis.fetch
    }) {
        if (!Number.isSafeInteger(buildingId)
            || buildingId < 1
            || !Number.isSafeInteger(opnameId)
            || opnameId < 1) {
            throw new MeasureSyncError('INVALID_CONTEXT');
        }

        this.operatorId = operatorId;
        this.buildingId = buildingId;
        this.opnameId = opnameId;
        this.transport = transport;
        this.revision = null;
        this.csrf = null;
        this.form = null;
        this.status = null;
        this.dirty = false;
        this.conflict = false;
        this.busy = false;

        const query = new URLSearchParams({
            building_id: String(buildingId),
            opname_id: String(opnameId)
        });

        this.endpoint =
            '/office-test/api/measure/v1/kozijnopname?'
            + query.toString();
    }

    async request(method, payload = null) {
        const headers = {
            'Accept': 'application/json'
        };

        if (method === 'PUT') {
            if (!this.csrf) {
                throw new MeasureSyncError('WRITE_DISABLED');
            }

            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = this.csrf;
        }

        let response;

        try {
            response = await this.transport(this.endpoint, {
                method,
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers,
                ...(payload === null
                    ? {}
                    : {body: JSON.stringify(payload)})
            });
        } catch {
            throw new MeasureSyncError('NETWORK_ERROR');
        }

        let data;

        try {
            data = await response.json();
        } catch {
            throw new MeasureSyncError(
                'INVALID_RESPONSE', response.status
            );
        }

        if (!response.ok) {
            if (response.status === 409) {
                this.conflict = true;
            }

            if ([401, 403].includes(response.status)) {
                this.csrf = null;
            }

            throw new MeasureSyncError(
                data.error || 'REQUEST_FAILED',
                response.status
            );
        }

        return {response, data};
    }

    async load({discardLocal = false} = {}) {
        if (this.busy) {
            throw new MeasureSyncError('SYNC_BUSY');
        }

        if (this.dirty && !discardLocal) {
            throw new MeasureSyncError('UNSAVED_CHANGES');
        }

        this.busy = true;

        try {
            const {response, data} =
                await this.request('GET');

            if (
                (this.operatorId !== null
                    && data.operator_id !== this.operatorId)
                || data.contract_version !== '1.0'
                || data.building_id !== this.buildingId
                || data.opname_id !== this.opnameId
                || !Number.isSafeInteger(data.revision)
                || data.revision < 1
                || !data.kozijnopname
                || !Array.isArray(data.kozijnopname.kozijnen)
            ) {
                throw new MeasureSyncError('INVALID_RESPONSE');
            }

            this.revision = data.revision;
            this.status = data.status;
            this.form = structuredClone(data.kozijnopname);

            this.csrf = response.headers.get('X-CSRF-Token');
            this.dirty = false;
            this.conflict = false;

            return this.snapshot();

        } finally {
            this.busy = false;
        }
    }

    snapshot() {
        return {
            buildingId: this.buildingId,
            opnameId: this.opnameId,
            revision: this.revision,
            status: this.status,
            form: structuredClone(this.form),
            writable: Boolean(this.csrf)
                && this.status === 'concept',
            dirty: this.dirty,
            conflict: this.conflict,
            busy: this.busy
        };
    }

    replaceForm(form) {
        if (this.busy) {
            throw new MeasureSyncError('SYNC_BUSY');
        }

        if (!this.form || this.revision === null) {
            throw new MeasureSyncError('LOAD_REQUIRED');
        }

        if (!this.csrf || this.status !== 'concept') {
            throw new MeasureSyncError('WRITE_DISABLED');
        }

        if (
            !form
            || !Array.isArray(form.kozijnen)
            || form.kozijnen.length < 1
            || form.kozijnen.length > 200
        ) {
            throw new MeasureSyncError('INVALID_FORM');
        }

        this.form = structuredClone(form);
        this.dirty = true;

        return this.snapshot();
    }

    async save() {
        if (this.busy) {
            throw new MeasureSyncError('SYNC_BUSY');
        }

        if (!this.form || this.revision === null) {
            throw new MeasureSyncError('LOAD_REQUIRED');
        }

        if (this.conflict) {
            throw new MeasureSyncError('REVISION_CONFLICT');
        }

        if (!this.csrf || this.status !== 'concept') {
            throw new MeasureSyncError('WRITE_DISABLED');
        }

        if (!this.dirty) {
            return this.snapshot();
        }

        const expectedRevision = this.revision;

        this.busy = true;

        try {
            const {data} = await this.request('PUT', {
                contract_version: '1.0',
                expected_revision: expectedRevision,
                kozijnopname: structuredClone(this.form)
            });

            if (
                data.ok !== true
                || data.building_id !== this.buildingId
                || data.opname_id !== this.opnameId
                || data.revision !== expectedRevision + 1
            ) {
                this.conflict = true;
                throw new MeasureSyncError('INVALID_SAVE_RESPONSE');
            }

            this.revision = data.revision;
            this.dirty = false;

        } finally {
            this.busy = false;
        }

        // Reload authoritative server state, including
        // normalized values and signature invalidation.
        try {
            return await this.load();
        } catch (error) {
            this.conflict = true;
            throw error;
        }
    }
}
