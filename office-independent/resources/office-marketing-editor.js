(() => {
  'use strict';
  // Progressive enhancement: the original bounded textarea stays the only
  // submitted value. Invalid imported rows remain visible as raw text.
  function enhancePlanRows(field, config) {
    if (!field || field.matches(':disabled')) return;
    const rawLabel = field.closest('label');
    if (!rawLabel) return;
    const rows = field.value.split(/\r\n|\r|\n/).filter(line => line.trim() !== '')
      .map(line => line.split('|').map(value => value.trim()));
    if (rows.length > 100 || rows.some(row => !config.widths.includes(row.length))) return;
    if (config.category && rows.some(row => !['media','werkzaamheden'].includes(row[0]))) return;
    const wrapper = document.createElement('section');
    wrapper.className = 'mk-plan-row-editor mk-field-wide';
    wrapper.dataset.planRowEditor = field.name;
    const heading = document.createElement('h3');
    heading.textContent = config.title;
    wrapper.append(heading);
    const description = document.createElement('p');
    description.className = 'mk-note';
    description.textContent = config.help;
    wrapper.append(description);
    const list = document.createElement('div');
    list.className = 'mk-plan-row-list';
    wrapper.append(list);
    const actions = document.createElement('div');
    actions.className = 'mk-actions';
    const button = text => {
      const node = document.createElement('button');
      node.type = 'button';
      node.textContent = text;
      return node;
    };
    const add = button('Regel toevoegen');
    add.dataset.planAdd = '';
    const raw = button('Bewerk als tekst');
    actions.append(add,raw);
    wrapper.append(actions);
    const sync = () => {
      const lines = [...list.children].map(row => {
        const controls = [...row.querySelectorAll('input,select')];
        controls.forEach(control => control.setCustomValidity(control.value.includes('|') ? 'Gebruik geen verticale streep in een regelveld.' : ''));
        return controls.map(control => control.value).join(' | ');
      });
      field.value = lines.join('\n');
      field.dispatchEvent(new Event('input',{bubbles:true}));
      add.disabled = list.children.length >= 100;
    };
    const append = values => {
      const row = document.createElement('div');
      row.className = 'mk-plan-input-row';
      row.dataset.planRow = '';
      const grid = document.createElement('div');
      grid.className = 'mk-editor-grid';
      config.fields.forEach((spec,index) => {
        const label = document.createElement('label');
        label.className = 'mk-field';
        label.append(document.createTextNode(spec[0]));
        let control;
        if (config.category && index === 0) {
          control = document.createElement('select');
          for (const value of ['media','werkzaamheden']) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = value === 'media' ? 'Media' : 'Werkzaamheden';
            control.append(option);
          }
          control.value = values[index] || 'media';
        } else {
          control = document.createElement('input');
          control.type = 'text';
          control.maxLength = spec[1];
          if (spec[2]) control.inputMode = spec[2];
          if (spec[3]) control.placeholder = spec[3];
          control.value = values[index] ?? '';
        }
        control.dataset.planField = String(index);
        control.addEventListener('input',sync);
        label.append(control);
        grid.append(label);
      });
      const remove = button('Verwijder regel');
      remove.dataset.planRemove = '';
      remove.addEventListener('click',() => {
        row.remove();
        sync();
        add.focus();
      });
      row.append(grid,remove);
      list.append(row);
      return row;
    };
    rows.forEach(append);
    add.disabled = list.children.length >= 100;
    add.addEventListener('click',() => {
      if (list.children.length >= 100) return;
      const row = append([]);
      sync();
      row.querySelector('input,select')?.focus();
    });
    raw.addEventListener('click',() => {
      wrapper.remove();
      rawLabel.hidden = false;
      field.focus();
    });
    rawLabel.before(wrapper);
    rawLabel.hidden = true;
  }
  const initialize = () => {
  const form = document.querySelector('[data-marketing-editor]');
  if (!form) return;
  const type = form.elements.namedItem('content_type');
  const sections = form.querySelectorAll('[data-content-section]');
  function showChannel() {
    sections.forEach(section => {
      section.hidden = !section.dataset.contentSection.split(' ').includes(type.value);
    });
  }
  if (type) {
    type.addEventListener('change', showChannel);
    showChannel();
  }
  for (const [name, maximum] of [['headlines', 30], ['descriptions', 90]]) {
    const field = form.elements.namedItem(name);
    if (!field) continue;
    const feedback = document.createElement('small');
    feedback.className = 'mk-length-feedback';
    feedback.id = `mk-${name}-length`;
    field.setAttribute('aria-describedby', feedback.id);
    field.parentElement.append(feedback);
    const update = () => {
      const lines = field.value.split(/\r?\n/).filter(line => line.trim() !== '');
      const oversized = lines.map((line, index) => Array.from(line.trim()).length > maximum ? index + 1 : null).filter(Boolean);
      feedback.textContent = oversized.length ? `Te lang: regel ${oversized.join(', ')}. Maximaal ${maximum} tekens per regel.`
        : `${lines.length} ${lines.length === 1 ? 'regel' : 'regels'}. Maximaal ${maximum} tekens per regel.`;
      feedback.dataset.state = oversized.length ? 'warning' : 'ok';
    };
    field.addEventListener('input', update);
    update();
  }
  if (type?.value === 'annual_plan') {
    enhancePlanRows(form.elements.namedItem('plan_budget'),{
      title:'Begrotingsregels (€ excl. btw)', widths:[3], category:true,
      help:'Voeg afzonderlijke kostenregels toe. Bedragen worden server-side in exacte centen gecontroleerd.',
      fields:[['Soort',20],['Omschrijving',160],['Gepland bedrag in euro',12,'decimal','0,00']]
    });
    enhancePlanRows(form.elements.namedItem('plan_campaigns'),{
      title:'Campagneperiodes en mediatoewijzing', widths:[5,6],
      help:'Een intake-campagne-ID is optioneel. Het is geen Google Ads- of Meta-ID.',
      fields:[['Begindatum',10,'text','JJJJ-MM-DD'],['Einddatum',10,'text','JJJJ-MM-DD'],
        ['Campagnenaam',160],['Mediabudget in euro',12,'decimal','0,00'],['Toelichting',500],['Intake-campagne-ID',19,'numeric']]
    });
  }
  let dirty = false;
  form.addEventListener('input', () => { dirty = true; });
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', event => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
  else initialize();
})();
