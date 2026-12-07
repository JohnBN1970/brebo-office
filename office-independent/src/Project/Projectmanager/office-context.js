(() => {
    const context = window.OFFICE_PM;
    const native = context.office;
    const links = {
        project: '/office-test/projecten/detail?id=' + context.project.id,
        documents: '/office-test/documenten?project_id=' + context.project.id,
        upload: '/office-test/documenten/nieuw?project_id=' + context.project.id,
    };

    function link(parent, text, href) {
        const node = el('a', text);
        node.href = href;
        parent.append(node);
    }

    function panel(title) {
        const node = el('section');
        node.className = 'panel';
        node.append(el('h3', title));
        bodyBox.append(node);
        return node;
    }

    function display(title, values, unavailable) {
        const node = panel(title);
        if (!values?.length) {
            node.append(el('p', values ? 'Geen gegevens vastgelegd.' : unavailable));
            return;
        }
        const list = el('ul');
        values.forEach(value => list.append(el('li', value)));
        node.append(list);
    }

    function projectContext() {
        const box = panel('Projectgegevens uit Office');
        box.append(el('p', [context.project.code, context.project.status, native.client].filter(Boolean).join(' · ')));
        link(box, 'Projectdossier openen', links.project);
        display('Gebouwen', native.buildings?.map(item => item.building_name), 'Gebouwgegevens tijdelijk niet beschikbaar.');
        display('Projectteam', native.team?.map(item => [item.display_name, item.role_label].filter(Boolean).join(' · ')), 'Projectteam tijdelijk niet beschikbaar.');
    }

    function officePlanning() {
        display('Projectplanning in Office', native.plan?.map(item =>
            [item.title, item.planned_start + ' t/m ' + item.planned_end, item.status].join(' · ')
        ), 'Office-planning tijdelijk niet beschikbaar.');
    }

    function financeContext() {
        display('Dienstverlening BREBO · Office', native.serviceFinance?.map(item =>
            [
                item.contract.contract_number || 'Contract ' + item.contract.id,
                money(Number(item.value.current)),
                'Termijnen ' + money(Number(item.planned_terms_total)),
            ].join(' · ')
        ), 'Financiële gegevens zijn voor dit account niet beschikbaar.');
        if (native.serviceFinance) {
            const box = panel('Financieel dossier');
            link(box, 'Dienstverlening en termijnen openen in Office', links.project + '&tab=werkbegroting');
        }
    }

    async function contractRequest(parameters = {}, data, token) {
        const url = new URL(location.href);
        url.searchParams.set('api', '1');
        url.searchParams.set('type', 'contract_version');
        Object.entries(parameters).forEach(([name, value]) => url.searchParams.set(name, value));
        const response = await fetch(url, data ? {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': token},
            body: JSON.stringify(data),
        } : {});
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Contractversies tijdelijk niet beschikbaar.');
        return result;
    }

    async function contractView() {
        const box = el('section');
        bodyBox.replaceChildren(el('h2', 'Aannemingsovereenkomst'), box);
        box.className = 'panel';
        link(box, 'Projectdocumenten openen', links.documents);
        const status = el('p', 'Contractversies laden…');
        status.setAttribute('role', 'status');
        box.append(status);
        let result;
        try {
            result = await contractRequest();
            status.textContent = result.records.length ? '' : 'Geen contractversies vastgelegd.';
        } catch (error) {
            status.textContent = error.message;
            return;
        }

        for (const record of [...result.records].reverse()) {
            const contract = JSON.parse(record.payload);
            const card = el('article');
            card.append(el('h3', record.title), el('p', [contract.status, contract.contractor, contract.offer].filter(Boolean).join(' · ')));
            if (contract.notes) card.append(el('p', contract.notes));
            const download = new URL(location.href);
            download.searchParams.set('document', contract.documentId);
            link(card, 'Origineel downloaden', download.href);
            const history = el('details');
            history.append(el('summary', 'Wijzigingshistorie'));
            history.ontoggle = async () => {
                if (!history.open || history.children.length > 1) return;
                try {
                    const log = await contractRequest({history: record.record_key});
                    log.history.forEach(entry => history.append(el('p', [
                        'Revisie ' + entry.revision, entry.action, entry.created_at, 'Medewerker ' + entry.operator_id,
                    ].join(' · '))));
                } catch (error) {
                    history.append(el('p', error.message));
                }
            };
            card.append(history);
            box.append(card);
        }
        if (!result.canManage) return;
        const form = el('form');
        box.append(form);
        function field(label, node, required = false) {
            const wrapper = el('label', label);
            node.required = required;
            wrapper.append(node);
            form.append(wrapper);
            return node;
        }
        link(form, 'Contract uploaden in Office Documenten', links.upload);
        const doc = field('Origineel projectdocument', el('select'), true);
        doc.add(new Option('Kies een projectdocument', ''));
        native.documents?.forEach(item => doc.add(new Option(item.title, item.id)));
        if (!native.documents?.length) form.append(el('p', 'Open dit tabblad opnieuw nadat het document in Office is geregistreerd.'));
        const version = field('Contractversie / referentie', el('input'), true);
        version.maxLength = 255;
        const phase = field('Documentstatus', el('select'), true);
        ['Concept', 'Ter ondertekening', 'Ondertekend'].forEach(value => phase.add(new Option(value)));
        const contractor = field('Aannemer', el('input'));
        const offer = field('Offerteversie', el('input'));
        const notes = field('Gecontroleerde afspraken', el('textarea'));
        const submit = el('button', 'Contractversie bewaren');
        submit.disabled = !native.documents?.length;
        form.append(submit);
        form.onsubmit = async event => {
            event.preventDefault();
            submit.disabled = true;
            const documentId = Number(doc.value);
            try {
                await contractRequest({}, {
                    type: 'contract_version', key: crypto.randomUUID(), title: version.value.trim(),
                    revision: 0, documentId,
                    payload: {documentId, status: phase.value, contractor: contractor.value, offer: offer.value, notes: notes.value},
                }, result.csrf);
                if (area === 'Overeenkomst') {
                    await contractView();
                    const current = bodyBox.querySelector('[role=status]');
                    if (current) current.textContent = 'Contractversie opgeslagen.';
                }
            } catch (error) {
                status.textContent = error.message;
            } finally {
                submit.disabled = false;
            }
        };
    }

    const renderCanvas = render;
    render = function renderOfficeProjectmanager() {
        renderCanvas();
        if (area === 'Overzicht') projectContext();
        if (area === 'Planning') officePlanning();
        if (area === 'Financieel dashboard') financeContext();
        if (area === 'Overeenkomst') void contractView();
    };
})();
