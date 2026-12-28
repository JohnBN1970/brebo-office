(() => {
    'use strict';

    function init() {
        const editor = document.querySelector('#cl204-editor');
        if (!editor) return;

        const form = editor.querySelector('form');
        if (!form) return;

        const formId = form.querySelector('[name="form_id"]');
        const revision = form.querySelector('[name="revision"]');
        const csrf = form.querySelector('[name="csrf_token"]');

        if (!formId || !revision || !csrf) return;

        let busy = false;
        let dirty = false;

        const savedRows = new WeakMap();

        form.querySelectorAll('[data-kozijn-position]')
            .forEach(row => {
                const position = row.querySelector(
                    '[name$="[positie]"]'
                );

                if (!position || !position.value.trim()) return;

                savedRows.set(row, position.value.trim());

                row.querySelectorAll(
                    '[data-kozijn-photo-input],'
                    + '[data-kozijn-photo-upload]'
                ).forEach(control => {
                    control.disabled = false;
                });

                row.querySelectorAll('[data-photo-status]')
                    .forEach(status => {
                        status.textContent = 'Foto toevoegen';
                    });
            });

        form.addEventListener('input', event => {
            if (!event.target.matches(
                '[data-kozijn-photo-input]'
            )) {
                dirty = true;
            }
        });

        form.addEventListener('click', event => {
            if (event.target.closest(
                '[data-kozijn-remove],[data-kozijn-add]'
            )) {
                dirty = true;
            }
        });

        form.addEventListener('submit', event => {
            if (busy) event.preventDefault();
        });

        form.addEventListener('click', async event => {
            const button = event.target.closest(
                '[data-kozijn-photo-upload]'
            );

            if (!button) return;

            event.preventDefault();

            if (busy) return;

            const row = button.closest('[data-kozijn-position]');
            const group = button.closest('[data-photo-category]');

            if (!row || !group) return;

            const input = group.querySelector(
                '[data-kozijn-photo-input]'
            );

            const status = group.querySelector(
                '[data-photo-status]'
            );

            const position = row.querySelector(
                '[name$="[positie]"]'
            );

            if (!input || !status || !position) return;

            if (dirty || !savedRows.has(row)
                || savedRows.get(row) !== position.value.trim()) {
                status.textContent =
                    'Sla eerst de gewijzigde opname op.';
                return;
            }

            const photo = input.files[0];

            if (!photo) {
                status.textContent = 'Selecteer of maak een foto.';
                input.click();
                return;
            }

            if (photo.size > 25 * 1024 * 1024) {
                status.textContent = 'Foto is groter dan 25 MB.';
                return;
            }

            const payload = new FormData();

            payload.append('building_action', 'cl204_photo_upload');
            payload.append('form_id', formId.value);
            payload.append('revision', revision.value);
            payload.append('csrf_token', csrf.value);
            payload.append('position', position.value.trim());
            payload.append('category', group.dataset.photoCategory);
            payload.append('photo', photo);

            busy = true;
            button.disabled = true;
            status.textContent = 'Foto wordt opgeslagen...';

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: payload,
                    credentials: 'same-origin',
                    cache: 'no-store'
                });

                const result = await response.json();

                if (!response.ok || !result.ok) {
                    throw new Error(
                        result.message || 'Foto niet opgeslagen.'
                    );
                }

                revision.value = String(result.revision);
                input.value = '';

                status.textContent =
                    'Opgeslagen in Documenten #'
                    + result.document_id;

                // Reload the authoritative revision, including
                // signature invalidation and new evidence.
                const url = new URL(form.action);
                url.searchParams.set('tab', 'opnames');
                url.searchParams.set('opname_id', formId.value);
                window.location.assign(url.toString());

            } catch (error) {
                status.textContent = error.message
                    || 'Upload mislukt.';
                button.disabled = false;
                busy = false;
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
