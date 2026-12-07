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

    async function projectRequest(type, parameters = {}, data, token) {
        const url = new URL(location.href);
        url.searchParams.set('api', '1');
        url.searchParams.set('type', type);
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
            result = await projectRequest('contract_version');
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
                    const log = await projectRequest('contract_version', {history: record.record_key});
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
                await projectRequest('contract_version', {}, {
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

    const financeAreas = {
        'Financieel dashboard': ['depot', 'contractor_term', 'contractor_change'],
        'Bouwdepot': ['depot'],
        'Termijnstaat': ['contractor_term'],
        'Meer- en minderwerk': ['contractor_change'],
        'Betaaladviezen': ['contractor_term'],
        'Financiele rapportage': ['depot', 'contractor_term', 'contractor_change'],
    };
    const financeNames = {depot: 'Bouwdepot en projectbudget', contractor_term: 'Termijnen aannemer', contractor_change: 'Meer- en minderwerk aannemer'};
    const termSteps = {
        Concept: ['Gecontroleerd'],
        Gecontroleerd: ['Geadviseerd'],
        Geadviseerd: ['Akkoord opdrachtgever', 'Afgewezen'],
        'Akkoord opdrachtgever': ['Extern betaald'],
    };
    const amounts = {
        Gecontroleerd: ['checked', 'Gecontroleerd bedrag (€)'],
        Geadviseerd: ['advice', 'Geadviseerd bedrag (€)'],
        'Extern betaald': ['paid', 'Extern betaald bedrag (€)'],
    };
    const evidence = {
        Gecontroleerd: ['checkReference', 'Referentie controlestaat'],
        Geadviseerd: ['adviceReference', 'Referentie betaaladvies'],
        'Akkoord opdrachtgever': ['decisionReference', 'Referentie akkoord opdrachtgever'],
        Afgewezen: ['decisionReference', 'Referentie afwijzing opdrachtgever'],
        'Extern betaald': ['paymentReference', 'Referentie externe betalingsbevestiging'],
    };
    let financeViewRequest = 0;

    async function contractorFinance() {
        const view = area;
        const requestId = ++financeViewRequest;
        bodyBox.replaceChildren(el('h2', view));
        if (view === 'Financieel dashboard' || view === 'Financiele rapportage') financeContext();
        const feedback = el('p', 'Financiële registratie laden…');
        feedback.setAttribute('role', 'status');
        bodyBox.append(feedback);
        let responses;
        try {
            responses = await Promise.all(financeAreas[view].map(type => projectRequest(type)));
        } catch (error) {
            feedback.textContent = error.message;
            return;
        }
        if (area !== view || financeViewRequest !== requestId) return;
        feedback.textContent = '';

        function addField(form, caption, value = '', type = 'text') {
            const wrapper = el('label', caption);
            const field = el('input');
            field.type = type;
            field.value = value;
            field.required = true;
            if (type === 'number') {
                field.min = '0';
                field.step = '0.01';
            } else {
                field.maxLength = 255;
            }
            wrapper.append(field);
            form.append(wrapper);
            return field;
        }

        function attachSubmit(form, label, api, type, record, readInput) {
            const button = el('button', label);
            form.append(button);
            form.onsubmit = async event => {
                event.preventDefault();
                const {title, payload} = readInput();
                button.disabled = true;
                try {
                    await projectRequest(type, {}, {
                        type, key: record?.record_key || (type === 'depot' ? 'main' : crypto.randomUUID()),
                        title, payload, revision: Number(record?.revision || 0),
                    }, api.csrf);
                    if (area === view && financeViewRequest === requestId) {
                        await contractorFinance();
                        const result = bodyBox.querySelector('[role=status]');
                        if (result && !result.textContent) result.textContent = 'Financiële registratie opgeslagen.';
                    }
                } catch (error) {
                    feedback.textContent = error.message;
                    feedback.scrollIntoView({block: 'nearest'});
                } finally {
                    button.disabled = false;
                }
            };
        }

        const terms = responses[financeAreas[view].indexOf('contractor_term')]?.records.map(record => JSON.parse(record.payload)) || [];
        const confirmed = terms.filter(t => t.state === 'Extern betaald').reduce((n, t) => n + Math.round(Number(t.paid) * 100), 0);
        const openAdvice = terms.filter(t => ['Geadviseerd', 'Akkoord opdrachtgever'].includes(t.state)).reduce((n, t) => n + Math.round(Number(t.advice) * 100), 0);
        if (financeAreas[view].includes('contractor_term')) {
            const box = panel('Financiële stand aannemer');
            box.append(el('p', 'Extern bevestigd betaald ' + money(confirmed / 100)), el('p', 'Open betaaladviezen ' + money(openAdvice / 100)));
        }

        financeAreas[view].forEach((type, i) => {
            const api = responses[i];
            const box = panel(financeNames[type]);
            if (type === 'depot') {
                const record = api.records[0];
                const values = record ? JSON.parse(record.payload) : {};
                if (record) {
                    box.append(el('p', 'Projectbudget ' + money(Number(values.budget))),
                        el('p', 'Vastgelegd bouwdepot ' + money(Number(values.deposit))),
                        el('p', values.reference));
                    if (financeAreas[view].includes('contractor_term')) {
                        box.append(el('p', 'Resterend depot na bevestigde betalingen ' + money((Math.round(Number(values.deposit) * 100) - confirmed) / 100)));
                    }
                }
                if (!api.canFinanceWrite || view === 'Financiele rapportage') return;
                const form = el('form');
                box.append(form);
                const budget = addField(form, 'Projectbudget (€)', values.budget, 'number');
                const deposit = addField(form, 'Vastgelegd bouwdepot (€)', values.deposit, 'number');
                const reference = addField(form, 'Referentie budget en depot', values.reference);
                attachSubmit(form, 'Budget en depot opslaan', api, type, record, () => ({
                    title: 'Bouwdepot en projectbudget',
                    payload: {budget: Number(budget.value).toFixed(2), deposit: Number(deposit.value).toFixed(2), reference: reference.value.trim()},
                }));
                return;
            }

            const isTerm = type === 'contractor_term';
            for (const record of api.records) {
                const entry = JSON.parse(record.payload);
                const card = el('article');
                card.append(el('h4', record.title), el('p', [entry.kind, entry.state, money(Number(entry.amount)), entry.reference].filter(Boolean).join(' · ')));
                for (const [field, caption] of [...Object.values(amounts), ...new Map(Object.values(evidence).map(pair => [pair[0], pair])).values()]) {
                    if (entry[field]) card.append(el('p', caption + ' · ' + (field in {checked:1, advice:1, paid:1} ? money(Number(entry[field])) : entry[field])));
                }
                box.append(card);
                const steps = isTerm ? termSteps[entry.state] : entry.state === 'Concept' ? ['Akkoord opdrachtgever', 'Afgewezen'] : null;
                if (!api.canFinanceWrite || !steps || view === 'Financiele rapportage') continue;
                for (const next of steps) {
                    const details = el('details');
                    details.append(el('summary', next === 'Extern betaald' ? 'Externe betalingsbevestiging vastleggen' : next));
                    const form = el('form');
                    details.append(form);
                    card.append(details);
                    const amountField = amounts[next];
                    const number = amountField ? addField(form, amountField[1], '', 'number') : null;
                    const [field, caption] = evidence[next];
                    const reference = addField(form, caption);
                    attachSubmit(form, 'Vastlegging bewaren', api, type, record, () => {
                        const payload = {...entry, state: next, [field]: reference.value.trim()};
                        if (amountField) payload[amountField[0]] = Number(number.value).toFixed(2);
                        return {title: record.title, payload};
                    });
                }
            }

            if (!api.canFinanceWrite || !['Termijnstaat', 'Meer- en minderwerk'].includes(view)) return;
            const form = el('form');
            box.append(form);
            const title = addField(form, isTerm ? 'Termijnnummer en omschrijving' : 'Wijzigingsnummer en omschrijving');
            const reference = addField(form, isTerm ? 'Referentie termijnstaat / contract' : 'Referentie wijzigingsvoorstel / contract');
            const amount = addField(form, 'Bedrag (€)', '', 'number');
            const kind = el('select');
            if (!isTerm) {
                const label = el('label', 'Soort wijziging');
                kind.add(new Option('Meerwerk'));
                kind.add(new Option('Minderwerk'));
                label.append(kind);
                form.append(label);
            }
            attachSubmit(form, isTerm ? 'Termijnstaat registreren' : 'Wijzigingsvoorstel registreren', api, type, null, () => ({
                title: title.value.trim(),
                payload: {reference: reference.value.trim(), amount: Number(amount.value).toFixed(2), state: 'Concept', ...(!isTerm && {kind: kind.value})},
            }));
        });
    }

    const persistCanvas = officeStorage.setItem.bind(officeStorage);
    officeStorage.setItem = function persistWithSchedule(projectKey, value) {
        const toggle = bodyBox.querySelector('[data-pm-schedule-dispatch]');
        if (projectKey === key + ':reportSchedule' && toggle) {
            value = JSON.stringify({...JSON.parse(value), dispatch: toggle.checked});
        }
        try {
            persistCanvas(projectKey, value);
        } catch (error) {
            if (projectKey === key + ':reportSchedule') {
                const state = bodyBox.querySelector('[data-pm-schedule-state]');
                if (state) state.textContent = error.message;
            }
            throw error;
        }
    };

    let managementObserver;
    function managementContext() {
        const form = bodyBox.querySelector('form');
        const schedule = JSON.parse(officeStorage.getItem(key + ':reportSchedule') || 'null');
        const label = el('label');
        const toggle = el('input');
        toggle.type = 'checkbox';
        toggle.dataset.pmScheduleDispatch = '1';
        toggle.checked = schedule?.dispatch === true;
        label.append(toggle, el('span', 'Geplande verzending aanvragen'));
        form.insertBefore(label, form.querySelector('button'));
        const status = el('p', schedule?.dispatch
            ? 'Geplande verzending is aangevraagd. Office-test houdt externe berichten tegen.'
            : 'Rapportagecyclus en ontvangers kunnen per project worden opgeslagen.');
        status.dataset.pmScheduleState = '1';
        status.setAttribute('role', 'status');
        form.append(status);
        if (!context.canManage) for (const field of form.elements) field.disabled = true;

        let totals;
        function augment() {
            const sheet = bodyBox.querySelector('.managementSheet');
            if (!sheet || sheet.dataset.officeFacts) return;
            sheet.dataset.officeFacts = 'true';
            const meetings = loadDocs().filter(item => item.kind === 'Vergaderformulier' && (!item.meetingType || item.meetingType === 'Bouwvergadering'));
            const block = el('section');
            block.append(el('h3', 'GOTIK uit de laatste bouwvergadering'));
            const latest = meetings.sort((a, b) => (b.date || '').localeCompare(a.date || ''))[0];
            if (latest) {
                for (const [field, caption] of gotik) block.append(el('p', caption + ' · ' + (latest[field] || 'Geen bevinding vastgelegd')));
            } else {
                block.append(el('p', 'Geen bouwvergaderingen vastgelegd.'));
            }
            sheet.append(block);
            if (totals) renderFinanceFacts(sheet);
        }
        function renderFinanceFacts(sheet) {
            const metrics = [...sheet.querySelectorAll('.managementMetrics > div')];
            for (const [label, cents] of Object.entries(totals)) {
                const item = metrics.find(node => node.querySelector('small')?.textContent === label);
                if (item) item.querySelector('h3').textContent = money(cents / 100);
            }
            const financial = el('section');
            financial.append(el('h3', 'Financiële stand aannemer'));
            for (const [label, cents] of Object.entries(totals)) financial.append(el('p', label + ' · ' + money(cents / 100)));
            sheet.append(financial);
        }

        augment();
        managementObserver = new MutationObserver(augment);
        managementObserver.observe(bodyBox, {childList:true, subtree:true});
        void Promise.all([projectRequest('contractor_term'), projectRequest('depot')]).then(([terms, depot]) => {
            if (!form.isConnected) return;
            const data = terms.records.map(record => JSON.parse(record.payload));
            totals = {
                'Extern bevestigd betaald': data.filter(t => t.state === 'Extern betaald').reduce((n, t) => n + Math.round(Number(t.paid) * 100), 0),
                'Open betaaladviezen': data.filter(t => ['Geadviseerd', 'Akkoord opdrachtgever'].includes(t.state)).reduce((n, t) => n + Math.round(Number(t.advice) * 100), 0),
            };
            if (depot.records.length) {
                const amounts = JSON.parse(depot.records[0].payload);
                totals.Projectbudget = Math.round(Number(amounts.budget) * 100);
                totals.Bouwdepot = Math.round(Number(amounts.deposit) * 100);
            }
            const sheet = bodyBox.querySelector('.managementSheet');
            if (sheet) renderFinanceFacts(sheet);
        }).catch(() => {
            if (!form.isConnected) return;
            for (const item of bodyBox.querySelectorAll('.managementMetrics > div')) {
                if (['Extern bevestigd betaald', 'Open betaaladviezen'].includes(item.querySelector('small')?.textContent)) {
                    item.querySelector('h3').textContent = 'Niet beschikbaar';
                }
            }
        });
    }

    const renderCanvas = render;
    render = function renderOfficeProjectmanager() {
        managementObserver?.disconnect();
        renderCanvas();
        if (area === 'Overzicht') projectContext();
        if (area === 'Planning') officePlanning();
        if (Object.hasOwn(financeAreas, area)) void contractorFinance();
        if (area === 'Overeenkomst') void contractView();
        if (area === 'Bestuursrapportage' && !source) managementContext();
        if (area === 'Extra uren') {
            bodyBox.replaceChildren(el('h2', 'Extra uren BREBO'));
            link(panel('Geregistreerde inzet'), 'Open Arbeid & Inzet in Office', links.project + '&tab=arbeid-inzet');
        }
    };
})();
