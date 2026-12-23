(() => {
    'use strict';

    function initialize(section) {
        if (section.dataset.kozijnInitialized === '1') {
            return;
        }

        const container = section.querySelector(
            '[data-kozijn-positions]'
        );
        const add = section.querySelector(
            '[data-kozijn-add]'
        );
        const counter = section.querySelector(
            '[name="kozijnopname_position_count"]'
        );

        if (!container || !add || !counter) {
            return;
        }

        const original = container.querySelector(
            '[data-kozijn-position]'
        );

        if (!original) {
            return;
        }

        section.dataset.kozijnInitialized = '1';

        const template = original.cloneNode(true);

        function rows() {
            return Array.from(container.querySelectorAll(
                '[data-kozijn-position]'
            ));
        }

        function renumber() {
            const positions = rows();

            positions.forEach((row, index) => {
                const legend = row.querySelector('legend');

                if (legend) {
                    legend.textContent = `Kozijn ${index + 1}`;
                }

                row.querySelectorAll(
                    '[data-photo-category]'
                ).forEach(group => {
                    const category = group.dataset.photoCategory;
                    const id = `kozijn-photo-${index}-${category}`;

                    const input = group.querySelector(
                        '[data-kozijn-photo-input]'
                    );

                    const label = group.querySelector('label');

                    if (input) input.id = id;
                    if (label) label.htmlFor = id;
                });

                row.querySelectorAll('[name]').forEach(field => {
                    field.name = field.name.replace(
                        /kozijnopname\[kozijnen\]\[\d+\]/,
                        `kozijnopname[kozijnen][${index}]`
                    );
                });
            });

            counter.value = String(positions.length);
            add.disabled = positions.length >= 200;
        }

        function blankPosition() {
            const row = template.cloneNode(true);

            row.querySelectorAll(
                'input, select, textarea'
            ).forEach(field => {
                if (
                    field.type === 'checkbox' ||
                    field.type === 'radio'
                ) {
                    field.checked = false;
                } else {
                    field.value = '';
                }
            });

            return row;
        }

        add.addEventListener('click', () => {
            if (rows().length >= 200) {
                return;
            }

            const row = blankPosition();
            container.appendChild(row);
            renumber();

            const first = row.querySelector('input');

            if (first) {
                first.focus();
            }
        });

        container.addEventListener('click', event => {
            const button = event.target.closest(
                '[data-kozijn-remove]'
            );

            if (!button) {
                return;
            }

            const row = button.closest(
                '[data-kozijn-position]'
            );

            if (!row) {
                return;
            }

            if (!window.confirm(
                'Deze kozijnpositie verwijderen?'
            )) {
                return;
            }

            row.remove();

            if (rows().length === 0) {
                container.appendChild(blankPosition());
            }

            renumber();
        });

        renumber();
    }

    function start() {
        document.querySelectorAll(
            '.office-kozijnopname'
        ).forEach(initialize);
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded', start
        );
    } else {
        start();
    }
})();
