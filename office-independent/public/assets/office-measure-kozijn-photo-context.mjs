export async function getMeasurePhotoContext(
    state,
    transport = globalThis.fetch
) {
    const query = new URLSearchParams({
        id: String(state.buildingId),
        opname_id: String(state.opnameId),
        tab: 'opnames'
    });

    const response = await transport(
        '/office-test/gebouwen?' + query.toString(),
        {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error'
        }
    );

    if (!response.ok) {
        throw new Error('PHOTO_CONTEXT_UNAVAILABLE');
    }

    const html = await response.text();

    const document = new DOMParser().parseFromString(
        html, 'text/html'
    );

    const candidates = Array.from(
        document.querySelectorAll('form')
    ).filter(form => {
        return form.querySelector('.office-kozijnopname')
            && form.querySelector(
                'input[name="form_id"]'
            )?.value === String(state.opnameId);
    });

    if (candidates.length !== 1) {
        throw new Error('PHOTO_CONTEXT_UNAVAILABLE');
    }

    const form = candidates[0];

    const revision = Number(
        form.querySelector(
            'input[name="revision"]'
        )?.value
    );

    const csrf = form.querySelector(
        'input[name="csrf_token"]'
    )?.value;

    if (
        revision !== state.revision
        || typeof csrf !== 'string'
        || !/^[a-f0-9]{64}$/i.test(csrf)
    ) {
        throw new Error('PHOTO_CONTEXT_CHANGED');
    }

    return {revision, csrf};
}
