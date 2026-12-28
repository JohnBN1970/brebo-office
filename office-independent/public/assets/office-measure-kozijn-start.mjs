import {
    MeasureKozijnForm
} from './office-measure-kozijn-form.mjs';

export function readContext(search) {
    const query = new URLSearchParams(search);

    function positive(name) {
        const raw = query.get(name);

        if (!raw || !/^[1-9][0-9]*$/.test(raw)) {
            throw new Error('INVALID_CONTEXT');
        }

        const value = Number(raw);

        if (!Number.isSafeInteger(value)) {
            throw new Error('INVALID_CONTEXT');
        }

        return value;
    }

    return {
        buildingId: positive('building_id'),
        opnameId: positive('opname_id')
    };
}

export function validateBootstrap(data, context) {
    if (
        !data
        || data.contract_version !== '1.0'
        || data.building_id !== context.buildingId
        || data.opname_id !== context.opnameId
        || !Number.isSafeInteger(data.operator_id)
        || data.operator_id < 1
    ) {
        throw new Error('INVALID_BOOTSTRAP');
    }

    return {
        ...context,
        operatorId: data.operator_id
    };
}

export async function bootstrap(
    context,
    transport = globalThis.fetch
) {
    const query = new URLSearchParams({
        building_id: String(context.buildingId),
        opname_id: String(context.opnameId)
    });

    const response = await transport(
        '/office-test/api/measure/v1/kozijnopname?'
        + query.toString(),
        {
            method:'GET',
            credentials:'same-origin',
            cache:'no-store',
            redirect:'error',
            headers:{Accept:'application/json'}
        }
    );

    if (response.status === 401) {
        throw new Error('LOGIN_REQUIRED');
    }

    if (response.status === 403) {
        throw new Error('ACCESS_DENIED');
    }

    if (!response.ok) {
        throw new Error('MEASURE_UNAVAILABLE');
    }

    return validateBootstrap(
        await response.json(),
        context
    );
}

async function start() {
    const root = document.querySelector(
        '[data-measure-kozijn-root]'
    );

    if (!root) return;

    root.textContent = 'Opname laden...';

    try {
        const context = readContext(
            globalThis.location.search
        );

        const options = await bootstrap(context);

        const form = new MeasureKozijnForm(
            root,
            options
        );

        await form.open();

        globalThis.addEventListener(
            'beforeunload',
            event => {
                if (
                    form.sync.snapshot().dirty
                    || form.photoQueue.count()
                ) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            }
        );

        globalThis.addEventListener(
            'online',
            () => form.notify(
                'Verbinding hersteld. Synchroniseren is weer mogelijk.'
            )
        );

        globalThis.addEventListener(
            'offline',
            () => form.notify(
                'Geen verbinding. Controleer de lokale opslagstatus.'
            )
        );

    } catch (error) {
        root.replaceChildren();

        const title = document.createElement('h2');
        title.textContent = 'Opname niet beschikbaar';

        const message = document.createElement('p');

        const messages = {
            INVALID_CONTEXT:
                'Selecteer eerst een gebouw en opname.',
            LOGIN_REQUIRED:
                'Meld eerst aan bij CompanyControl.',
            ACCESS_DENIED:
                'Geen toegang tot deze opname.',
            INVALID_BOOTSTRAP:
                'Gebruikerscontext niet vastgesteld.'
        };

        message.textContent =
            messages[error.message]
            || 'Controleer de verbinding en probeer opnieuw.';

        const back = document.createElement('a');

        back.href = '/office-test/gebouwen';
        back.textContent = 'Naar gebouwen';

        root.append(title,message,back);
    }
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',start,{once:true}
        );
    } else {
        start();
    }
}
