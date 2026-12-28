export const PHOTO_CATEGORIES = Object.freeze({
    buitenzijde: 'Buitenzijde kozijn',
    binnenzijde: 'Binnenzijde kozijn',
    detail_onderhoek: 'Detail onderhoek',
    bereikbaarheid: 'Bereikbaarheid en aanvoer'
});

export const MAX_PHOTO_BYTES = 25 * 1024 * 1024;

export function validatePhoto(file, category, position) {
    if (!Object.hasOwn(PHOTO_CATEGORIES, category)) {
        throw new Error('INVALID_PHOTO_CATEGORY');
    }

    if (
        typeof position !== 'string'
        || !position.trim()
        || new TextEncoder().encode(position.trim()).length > 80
    ) {
        throw new Error('INVALID_POSITION');
    }

    if (
        !file
        || !['image/jpeg','image/png'].includes(file.type)
    ) {
        throw new Error('INVALID_PHOTO_TYPE');
    }

    if (
        !Number.isSafeInteger(file.size)
        || file.size < 1
        || file.size > MAX_PHOTO_BYTES
    ) {
        throw new Error('INVALID_PHOTO_SIZE');
    }

    return true;
}

export function buildPhotoPayload({
    file,
    category,
    position,
    opnameId,
    revision,
    csrf
}) {
    validatePhoto(file, category, position);

    if (
        !Number.isSafeInteger(opnameId)
        || opnameId < 1
        || !Number.isSafeInteger(revision)
        || revision < 1
    ) {
        throw new Error('INVALID_CONTEXT');
    }

    if (typeof csrf !== 'string' || !csrf) {
        throw new Error('WRITE_DISABLED');
    }

    const data = new FormData();

    data.set('building_action', 'cl204_photo_upload');
    data.set('form_id', String(opnameId));
    data.set('revision', String(revision));
    data.set('csrf_token', csrf);
    data.set('position', position.trim());
    data.set('category', category);
    data.set('photo', file, 'kozijnbewijs.' + (
        file.type === 'image/png' ? 'png' : 'jpg'
    ));

    return data;
}

export class MeasurePhotoQueue {
    constructor() {
        this.items = [];
        this.sequence = 0;
    }

    add(position, category, file) {
        validatePhoto(file, category, position);

        if (this.items.length >= 100) {
            throw new Error('PHOTO_QUEUE_LIMIT');
        }

        const bytes = this.items.reduce(
            (total, item) => total + item.file.size, 0
        );

        if (bytes + file.size > 100 * 1024 * 1024) {
            throw new Error('PHOTO_QUEUE_SIZE_LIMIT');
        }

        const item = {
            id: ++this.sequence,
            position: position.trim(),
            category,
            file,
            status: 'pending'
        };

        this.items.push(item);

        return item.id;
    }

    remove(id) {
        this.items = this.items.filter(
            item => item.id !== id
        );
    }

    forPosition(position) {
        return this.items.filter(
            item => item.position === position.trim()
        );
    }

    count() {
        return this.items.length;
    }
}

export function renderMeasurePhotos({
    position,
    queue,
    writable,
    onChange,
    notify
}) {
    const section = document.createElement('section');

    section.className = 'measure-photo-section';

    const heading = document.createElement('h3');
    heading.textContent = 'Fotobewijs';

    section.append(heading);

    const note = document.createElement('p');

    note.textContent =
        'Foto’s worden voorbereid voor centrale registratie. '
        + 'Nog niet verzonden foto’s blijven alleen in deze sessie.';

    section.append(note);

    for (const [category,label] of
        Object.entries(PHOTO_CATEGORIES)) {

        const group = document.createElement('div');
        group.className = 'measure-photo-category';

        const title = document.createElement('strong');
        title.textContent = label;

        const input = document.createElement('input');

        input.type = 'file';
        input.accept = 'image/jpeg,image/png';
        input.setAttribute('capture','environment');

        input.setAttribute(
            'aria-label', 'Foto maken: ' + label
        );

        input.disabled = !writable || !position.trim();

        input.addEventListener('change', () => {
            const file = input.files?.[0];

            if (!file) return;

            try {
                queue.add(position, category, file);
                onChange();

            } catch (error) {
                notify(error.message);
            }
        });

        group.append(title,input);

        const pending = queue.forPosition(position)
            .filter(item => item.category === category);

        for (const item of pending) {
            const row = document.createElement('div');

            row.className = 'measure-photo-preview';

            const preview = document.createElement('img');

            preview.alt = label;
            preview.loading = 'lazy';

            const url = URL.createObjectURL(item.file);

            preview.addEventListener(
                'load',
                () => URL.revokeObjectURL(url),
                {once:true}
            );

            preview.addEventListener(
                'error',
                () => URL.revokeObjectURL(url),
                {once:true}
            );

            preview.src = url;

            const status = document.createElement('span');
            status.textContent = item.status === 'uncertain'
                ? 'Registratie onzeker - controleer Documenten'
                : 'Nog niet geregistreerd';

            const remove = document.createElement('button');

            remove.type = 'button';
            remove.textContent = 'Verwijderen';
            remove.disabled = !writable;

            remove.addEventListener('click', () => {
                queue.remove(item.id);
                onChange();
            });

            row.append(preview,status,remove);
            group.append(row);
        }

        section.append(group);
    }

    return section;
}
