import {
    MeasureDraftRecovery
} from './office-measure-kozijn-recovery.mjs';

import {
    MeasurePhotoSync
} from './office-measure-kozijn-photo-sync.mjs';

import {
    getMeasurePhotoContext
} from './office-measure-kozijn-photo-context.mjs';

import {
    MeasurePhotoQueue,
    renderMeasurePhotos
} from './office-measure-kozijn-camera.mjs';

import {
    openMeasureDrawing
} from './office-measure-kozijn-drawing.mjs';

import {
    MeasureKozijnSync
} from './office-measure-kozijn-sync.mjs';

export const sectionTitles = {
    algemeen: 'Algemene gegevens',
    logistiek: 'Bereikbaarheid en logistiek',
    kozijnen: 'Kozijnen',
    ondertekening: 'Ondertekening'
};

export const fieldLabels = {
    opnamedatum: 'Opnamedatum',
    opnemer: 'Opnemer',
    klant: 'Opdrachtgever',
    adres: 'Adres',
    telefoon: 'Telefoon',
    email: 'E-mailadres',
    referentie: 'Referentie',
    positie: 'Kozijnnummer',
    ruimte: 'Ruimte',
    verdieping: 'Verdieping',
    buiten_breedte_mm: 'Buitenbreedte (mm)',
    buiten_hoogte_mm: 'Buitenhoogte (mm)',
    binnen_breedte_mm: 'Binnenbreedte (mm)',
    binnen_hoogte_mm: 'Binnenhoogte (mm)',
    kleur_buiten: 'Kleur buitenzijde',
    kleur_binnen: 'Kleur binnenzijde',
    doorgang_breedte_mm: 'Doorgangsbreedte (mm)',
    doorgang_hoogte_mm: 'Doorgangshoogte (mm)',
    werkhoogte_mm: 'Werkhoogte (mm)'
};

const drawingFields = new Set([
    'situatieschets',
    'schets_binnen',
    'schets_buiten',
    'handtekening'
]);

export function labelFor(key) {
    return fieldLabels[key]
        || key.replaceAll('_', ' ')
            .replace(/^./, c => c.toUpperCase());
}

export function fieldType(key) {
    if (drawingFields.has(key)) return 'drawing';
    if (key.endsWith('_mm')) return 'number';
    if (key.includes('datum')) return 'date';
    if (key === 'email') return 'email';
    if (key === 'telefoon') return 'tel';

    if ([
        'opmerkingen',
        'bijzonderheden',
        'obstakels',
        'beperkingen'
    ].includes(key)) return 'textarea';

    return 'text';
}

export function blankPosition(template, positions) {
    if (!template || typeof template !== 'object') {
        throw new Error('POSITION_TEMPLATE_REQUIRED');
    }

    if (positions.length >= 200) {
        throw new Error('POSITION_LIMIT');
    }

    const result = Object.fromEntries(
        Object.keys(template).map(key => [key, ''])
    );

    const used = new Set(
        positions.map(p =>
            String(p.positie || '').trim().toUpperCase()
        )
    );

    let number = 1;

    while (used.has(
        'K' + String(number).padStart(2, '0')
    )) number++;

    result.positie =
        'K' + String(number).padStart(2, '0');

    return result;
}

export function validatePositions(positions) {
    if (!Array.isArray(positions)
        || positions.length < 1
        || positions.length > 200) {
        throw new Error('INVALID_POSITION_COUNT');
    }

    const used = new Set();

    for (const position of positions) {
        const id = String(position.positie || '')
            .trim().toUpperCase();

        if (!id) throw new Error('POSITION_REQUIRED');

        if (used.has(id)) {
            throw new Error('DUPLICATE_POSITION');
        }

        used.add(id);

        for (const [key, value] of Object.entries(position)) {
            if (!key.endsWith('_mm')) continue;
            if (value === '' || value === null) continue;

            const number = Number(value);

            if (!Number.isInteger(number)
                || number < 1
                || number > 100000) {
                throw new Error('INVALID_DIMENSION');
            }
        }
    }

    return true;
}

const messages = {
    NETWORK_ERROR: 'Geen verbinding. Invoer blijft behouden.',
    REVISION_CONFLICT:
        'De opname is elders gewijzigd. Lokale invoer blijft behouden.',
    LOGIN_REQUIRED: 'Meld opnieuw aan bij CompanyControl.',
    WRITE_DISABLED: 'Deze opname is alleen-lezen.',
    INVALID_DIMENSION: 'Controleer de maatvoering in millimeters.',
    DUPLICATE_POSITION: 'Kozijnnummers moeten uniek zijn.',
    POSITION_REQUIRED: 'Vul ieder kozijnnummer in.',
    POSITION_LIMIT: 'Maximaal 200 kozijnposities.',
    UNSAVED_CHANGES: 'Er zijn niet-opgeslagen wijzigingen.'
};

function element(tag, text = '', className = '') {
    const node = document.createElement(tag);

    if (text) node.textContent = text;
    if (className) node.className = className;

    return node;
}

export class MeasureKozijnForm {
    constructor(root, options) {
        this.root = root;
        this.sync = new MeasureKozijnSync(options);
        this.draft = null;
        this.photoQueue = new MeasurePhotoQueue();

        this.recovery = Number.isSafeInteger(options.operatorId)
            && options.operatorId > 0
            ? new MeasureDraftRecovery({
                operatorId: options.operatorId,
                sync: this.sync,
                queue: this.photoQueue,
                onStatus: status => {
                    this.localStatus = status;
                }
            })
            : null;

        this.localStatus = '';
        this.photoSync = new MeasurePhotoSync({
            sync: this.sync,
            queue: this.photoQueue,
            getUploadContext: getMeasurePhotoContext,
            checkpoint: async () => {
                if (!this.recovery) {
                    throw new Error('OFFLINE_CHECKPOINT_REQUIRED');
                }

                await this.recovery.persist();
            }
        });
        this.writable = false;
        this.busy = false;
        this.drawingEditor = options.drawingEditor || openMeasureDrawing;
        this.fieldOptions = options.fieldOptions || {};
    }

    notify(message) {
        if (this.notice) {
            this.notice.textContent = message;
        }
    }

    showError(error) {
        this.notify(
            messages[error.code || error.message]
            || 'De handeling is niet voltooid.'
        );
    }

    persistLocal() {
        if (!this.recovery) return Promise.resolve(null);

        return this.recovery.persist().catch(error => {
            this.notify(
                'Lokale opslag mislukt. Sluit Measure niet af.'
            );

            throw error;
        });
    }

    queueLocalSave() {
        this.persistLocal().catch(() => {});
    }

    async open() {
        const state = await this.sync.load();

        this.draft = state.form;
        this.writable = state.writable;

        let recoveryMessage = '';

        if (this.recovery) {
            try {
                const result = await this.recovery.restore(state);

                if (result.decision === 'RESTORE_LOCAL_DRAFT') {
                    this.draft = this.sync.snapshot().form;
                    recoveryMessage =
                        'Lokale opname en wachtende foto’s hersteld.';
                }

                if (this.recovery.blocked) {
                    this.writable = false;

                    recoveryMessage =
                        'Lokale opname vereist controle. Centrale gegevens worden niet overschreven.';
                }
            } catch (error) {
                this.writable = false;

                recoveryMessage =
                    'Lokale opslag niet beschikbaar. Bewerken is geblokkeerd.';
            }
        }

        this.render();

        if (recoveryMessage) this.notify(recoveryMessage);
    }

    update(target, key, value) {
        if (!this.writable || this.busy) return;

        if (
            key === 'positie'
            && value !== target[key]
            && this.photoQueue.forPosition(
                String(target[key] || '')
            ).length
        ) {
            this.render();
            this.notify(
                'Verwijder eerst het wachtende fotobewijs voordat het kozijnnummer wijzigt.'
            );
            return;
        }

        target[key] = value;

        this.sync.replaceForm(this.draft);

        this.notify('Niet-opgeslagen wijzigingen');
        this.queueLocalSave();
    }

    renderField(target, key) {
        const wrap = element('div', '', 'measure-field');
        const label = element('label', labelFor(key));

        const type = fieldType(key);
        const value = target[key] ?? '';

        if (type === 'drawing') {
            const button = element(
                'button',
                key === 'handtekening'
                    ? 'Handtekening plaatsen / wijzigen'
                    : value && value !== '[]'
                        ? 'Schets bekijken / bewerken'
                        : 'Schets toevoegen'
            );

            button.type = 'button';

            button.disabled =
                !this.writable || !this.drawingEditor;

            button.addEventListener('click', async () => {
                if (this.busy) return;

                try {
                    const result = await this.drawingEditor(
                        key, target[key] || '[]'
                    );

                    if (result !== null) {
                        this.update(target, key, result);
                        this.render();
                    }
                } catch (error) {
                    this.showError(error);
                }
            });

            label.append(button);
            wrap.append(label);
            return wrap;
        }

        let input;

        const choices = this.fieldOptions[key];

        if (Array.isArray(choices)) {
            input = element('select');

            const values = [...new Set([
                '', ...choices, String(value)
            ])];

            for (const option of values) {
                const item = element(
                    'option', option || 'Maak een keuze'
                );

                item.value = option;
                input.append(item);
            }

        } else if (type === 'textarea') {
            input = element('textarea');
            input.rows = 3;

        } else {
            input = element('input');
            input.type = type;

            if (type === 'number') {
                input.min = '1';
                input.max = '100000';
                input.step = '1';
                input.inputMode = 'numeric';
            }
        }

        input.value = String(value);
        input.disabled = !this.writable || this.busy;

        input.addEventListener('input', () => {
            this.update(target, key, input.value);
        });

        label.append(input);
        wrap.append(label);

        return wrap;
    }

    renderSection(key, data) {
        const section = element(
            'fieldset', '', 'measure-section'
        );

        section.append(
            element('legend', sectionTitles[key] || key)
        );

        for (const field of Object.keys(data)) {
            section.append(
                this.renderField(data, field)
            );
        }

        return section;
    }

    renderPositions() {
        const section = element(
            'section', '', 'measure-positions'
        );

        section.append(element('h2', 'Kozijnen'));

        this.draft.kozijnen.forEach((position, index) => {
            const details = element(
                'details', '', 'measure-position'
            );

            details.open = index === 0;

            details.append(element(
                'summary',
                (position.positie || 'Nieuw kozijn')
                + ' - ' + (position.ruimte || 'Ruimte')
            ));

            for (const key of Object.keys(position)) {
                details.append(
                    this.renderField(position, key)
                );
            }

            details.append(renderMeasurePhotos({
                position: String(position.positie || ''),
                queue: this.photoQueue,
                writable: this.writable && !this.busy,
                onChange: () => {
                    this.render();
                    this.queueLocalSave();
                },
                notify: message => this.notify(message)
            }));

            const remove = element(
                'button', 'Kozijn verwijderen'
            );

            remove.type = 'button';
            remove.disabled = !this.writable
                || this.draft.kozijnen.length === 1;

            remove.addEventListener('click', () => {
                if (this.busy) return;

                if (!globalThis.confirm(
                    'Deze kozijnpositie verwijderen?'
                )) return;

                if (this.photoQueue.forPosition(
                    String(position.positie || '')
                ).length) {
                    this.notify(
                        'Verwijder eerst het wachtende fotobewijs.'
                    );
                    return;
                }

                this.draft.kozijnen.splice(index, 1);
                this.sync.replaceForm(this.draft);
                this.render();
                this.queueLocalSave();
            });

            details.append(remove);
            section.append(details);
        });

        const add = element(
            'button', '+ Kozijn toevoegen'
        );

        add.type = 'button';
        add.disabled = !this.writable
            || this.draft.kozijnen.length >= 200;

        add.addEventListener('click', () => {
            if (this.busy) return;

            try {
                const position = blankPosition(
                    this.draft.kozijnen[0],
                    this.draft.kozijnen
                );

                this.draft.kozijnen.push(position);
                this.sync.replaceForm(this.draft);
                this.render();
                this.queueLocalSave();

                const rows = this.root.querySelectorAll('.measure-position');

                if (rows.length) {
                    rows[rows.length - 1].open = true;
                }

            } catch (error) {
                this.showError(error);
            }
        });

        section.append(add);

        return section;
    }

    async uploadPhotos() {
        if (this.busy || !this.writable) return;

        try {
            validatePositions(this.draft.kozijnen);

            this.busy = true;
            this.render();

            this.notify('Fotobewijs registreren...');

            await this.persistLocal();

            const result = await this.photoSync.flush(
                progress => this.notify(
                    progress.uploaded
                    + ' foto(s) geregistreerd; '
                    + progress.remaining
                    + ' resterend.'
                )
            );

            this.notify(
                result.uploaded
                + ' foto(s) centraal geregistreerd.'
            );

        } catch (error) {
            this.notify(
                error.message === 'PHOTO_REGISTRATION_UNCERTAIN'
                    ? 'Registratie onzeker. Controleer Documenten voordat de foto opnieuw wordt aangeboden.'
                    : 'Fotoregistratie gestopt: ' + error.message
            );

        } finally {
            const message = this.notice?.textContent || '';
            const state = this.sync.snapshot();

            this.draft = state.form;
            this.writable = state.writable;
            this.busy = false;

            this.render();
            this.notify(message);
        }
    }

    async save() {
        if (this.busy || !this.writable) return;

        try {
            validatePositions(this.draft.kozijnen);

            this.busy = true;
            this.render();
            this.notify('Synchroniseren met CompanyControl...');

            const state = await this.sync.save();

            this.draft = state.form;
            this.writable = state.writable;
            this.busy = false;

            this.render();
            await this.persistLocal();

            this.notify('Opgeslagen - revisie ' + state.revision);

        } catch (error) {
            this.busy = false;
            this.writable = this.sync.snapshot().writable;
            this.render();
            this.showError(error);
        }
    }

    render() {
        const state = this.sync.snapshot();

        this.root.replaceChildren();
        this.root.classList.add('measure-kozijn-form');

        this.root.append(
            element('h1', 'BREBO Kozijnopname'),
            element(
                'p',
                'Gebouw ' + state.buildingId
                + ' | Opname ' + state.opnameId
                + ' | Revisie ' + state.revision
            )
        );

        this.notice = element(
            'p', state.dirty
                ? 'Niet-opgeslagen wijzigingen'
                : 'Gesynchroniseerd',
            'measure-notice'
        );

        this.notice.setAttribute('role', 'status');
        this.root.append(this.notice);

        if (this.photoQueue.count()) {
            this.root.append(element(
                'p',
                this.photoQueue.count()
                + ' bewijsfoto(s) wachten op centrale registratie.',
                'measure-notice'
            ));
        }

        for (const key of ['algemeen', 'logistiek']) {
            this.root.append(
                this.renderSection(
                    key, this.draft[key] || {}
                )
            );
        }

        this.root.append(this.renderPositions());

        this.root.append(
            this.renderSection(
                'ondertekening',
                this.draft.ondertekening || {}
            )
        );

        const actions = element(
            'div', '', 'measure-actions'
        );

        const save = element(
            'button', 'Opslaan in CompanyControl'
        );

        save.type = 'button';

        save.disabled =
            !this.writable || this.busy || state.conflict;

        save.addEventListener('click', () => this.save());

        const reload = element(
            'button', 'Opnieuw ophalen'
        );

        reload.type = 'button';
        reload.disabled = this.busy
            || Boolean(this.recovery?.blocked);

        reload.addEventListener('click', async () => {
            if (this.busy) return;

            if (this.sync.snapshot().dirty
                && !globalThis.confirm(
                    'Niet-opgeslagen invoer verwerpen?'
                )) return;

            try {
                const fresh = await this.sync.load({
                    discardLocal: true
                });

                this.draft = fresh.form;
                this.writable = fresh.writable;
                this.render();
                this.queueLocalSave();

            } catch (error) {
                this.showError(error);
            }
        });

        const photos = element(
            'button',
            'Fotobewijs registreren (' + this.photoQueue.count() + ')'
        );

        photos.type = 'button';

        photos.disabled =
            !this.writable
            || this.busy
            || state.conflict
            || !this.photoQueue.count()
            || this.photoQueue.items.some(
                item => item.status === 'uncertain'
            );

        photos.addEventListener(
            'click', () => this.uploadPhotos()
        );

        actions.append(save, photos, reload);
        this.root.append(actions);

        if (this.busy) {
            this.root.querySelectorAll(
                'input,select,textarea,button'
            ).forEach(node => {
                node.disabled = true;
            });
        }
    }
}
