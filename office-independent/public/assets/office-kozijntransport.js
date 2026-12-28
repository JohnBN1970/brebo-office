(() => {
    'use strict';

    function initialize() {
        document.querySelectorAll(
            '.office-kozijnopname'
        ).forEach(section => {
            const form = section.closest('form');

            if (!form || form.dataset.kozijnTransport) {
                return;
            }

            form.dataset.kozijnTransport = '1';

            form.addEventListener('formdata', event => {
                const fd = event.formData;

                const data = {
                    algemeen: {},
                    logistiek: {},
                    kozijnen: [],
                    ondertekening: {}
                };

                const keys = [];

                for (const [name,value] of fd.entries()) {
                    if (!name.startsWith(
                        'kozijnopname['
                    )) {
                        continue;
                    }

                    let match = name.match(
                        /^kozijnopname\[(algemeen|logistiek|ondertekening)\]\[([a-z0-9_]+)\]$/
                    );

                    if (match) {
                        data[match[1]][match[2]] =
                            String(value);

                        keys.push(name);
                        continue;
                    }

                    match = name.match(
                        /^kozijnopname\[kozijnen\]\[(\d+)\]\[([a-z0-9_]+)\]$/
                    );

                    if (match) {
                        const index = Number(match[1]);

                        if (!Number.isInteger(index)
                            || index<0
                            || index>=200) {
                            return;
                        }

                        data.kozijnen[index] ??= {};

                        data.kozijnen[index][match[2]] =
                            String(value);

                        keys.push(name);
                    }
                }

                const json = JSON.stringify(data);

                for (const name of keys) {
                    fd.delete(name);
                }

                fd.set('kozijnopname_json',json);

                fd.set(
                    'kozijnopname_position_count',
                    String(data.kozijnen.length)
                );

                fd.set(
                    'kozijnopname_complete','1'
                );
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',initialize
        );
    } else {
        initialize();
    }
})();
