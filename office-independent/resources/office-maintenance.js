(() => {
  'use strict';
  document.querySelectorAll('[data-mjop-add-member]').forEach(button => {
    button.addEventListener('click', () => {
      const form = button.closest('form');
      const body = form?.querySelector('[data-mjop-members]');
      const template = form?.querySelector('[data-mjop-member-template]');
      if (!body || !template || body.rows.length >= 500) return;
      const indices = [...body.querySelectorAll('input[name]')].map(input => Number(input.name.match(/\[members\]\[(\d+)\]/)?.[1] ?? -1));
      const index = Math.max(-1, ...indices) + 1;
      const fragment = template.content.cloneNode(true);
      fragment.querySelectorAll('[name]').forEach(input => { input.name = input.name.replace('__index__', String(index)); });
      body.appendChild(fragment);
      body.lastElementChild?.querySelector('input:not([type="hidden"])')?.focus();
    });
  });
  document.addEventListener('click', event => {
    const button = event.target.closest('[data-mjop-remove-member]');
    if (button) button.closest('tr')?.remove();
  });
  document.querySelectorAll('[data-mjop-scope-key]').forEach(key => {
    const member = key.closest('form')?.querySelector('[data-mjop-scope-member]');
    if (!member) return;
    const refresh = (reset = false) => {
      if (reset) member.selectedIndex = 0;
      member.disabled = key.value === '';
      member.querySelectorAll('[data-allocation-key]').forEach(option => {
        const available = option.dataset.allocationKey === key.value;
        option.hidden = !available;
        option.disabled = !available;
      });
    };
    key.addEventListener('change', () => refresh(true));
    refresh();
  });
  document.querySelectorAll('[data-mjop-period]').forEach(widget => {
    const from = widget.querySelector('[data-mjop-period-from]');
    const to = widget.querySelector('[data-mjop-period-to]');
    const status = widget.querySelector('[data-mjop-period-status]');
    const start = Number(widget.dataset.periodStart);
    const end = Number(widget.dataset.periodEnd);
    if (!from || !to || !Number.isInteger(start) || !Number.isInteger(end)) return;
    const refresh = () => {
      const lower = from.value === '' ? start : Number(from.value);
      const upper = Number(to.value);
      let error = '';
      if ((from.value === '') !== (to.value === '')) error = 'Vul zowel vanaf als tot en met in, of laat beide jaren leeg.';
      else if (from.value !== '' && (!Number.isInteger(lower) || !Number.isInteger(upper) || lower < start || upper > end || lower > upper || upper - lower + 1 > 60)) error = `Kies een geldige periode van maximaal 60 jaar binnen ${start}–${end}.`;
      to.setCustomValidity(error);
      widget.querySelectorAll('[data-mjop-period-years]').forEach(button => {
        const years = Number(button.dataset.mjopPeriodYears);
        const available = Number.isInteger(lower) && lower >= start && lower + years - 1 <= end;
        button.disabled = !available;
        button.title = available ? `${lower}–${lower + years - 1}` : 'Deze periode past niet binnen de opgeslagen planhorizon. Breid zo nodig eerst de planinstellingen uit.';
        button.setAttribute('aria-pressed', String(from.value !== '' && to.value !== '' && !error && upper - lower + 1 === years));
      });
      widget.querySelector('[data-mjop-period-full]')?.setAttribute('aria-pressed', String(from.value === '' && to.value === ''));
      if (status) status.textContent = error || (from.value === '' ? `Volledige opgeslagen planperiode: ${start}–${end}.` : `Gekozen periode: ${lower}–${upper} (${upper - lower + 1} jaar). Pas deze keuze toe met de formulierknop.`);
    };
    from.addEventListener('input', refresh);
    to.addEventListener('input', refresh);
    widget.querySelectorAll('[data-mjop-period-years]').forEach(button => button.addEventListener('click', () => {
      const lower = from.value === '' ? start : Number(from.value);
      const upper = lower + Number(button.dataset.mjopPeriodYears) - 1;
      if (!Number.isInteger(lower) || lower < start || upper > end) return;
      from.value = String(lower);
      to.value = String(upper);
      refresh();
    }));
    widget.querySelector('[data-mjop-period-full]')?.addEventListener('click', () => { from.value = ''; to.value = ''; refresh(); });
    refresh();
  });
  document.querySelectorAll('[data-mjop-source]').forEach(select => {
    select.addEventListener('change', () => {
      const source = select.selectedOptions[0];
      if (!source?.value) return;
      const form = select.closest('form');
      for (const key of ['name', 'code', 'quantity', 'unit', 'classification']) {
        const field = form?.elements.namedItem(`entity[${key}]`);
        if (field && source.dataset[key] !== undefined) field.value = source.dataset[key];
      }
    });
  });

  // Search/display controls never change computed year totals or saved measures.
  document.querySelectorAll('[data-mjop-board-controls]').forEach(controls => {
    const root = document.querySelector('#mjop-planning-board');
    if (!root) return;
    const search = controls.querySelector('[data-mjop-board-search]');
    const major = controls.querySelector('[data-mjop-board-major]');
    const rows = [...root.querySelectorAll('[data-mjop-board-row]')];
    const headings = [...root.querySelectorAll('[data-mjop-board-head]')];
    const subtotals = [...root.querySelectorAll('[data-mjop-board-subtotal]')];
    const count = root.querySelector('[data-mjop-board-count]');
    const update = () => {
      const phrase = (search?.value || '').trim().toLocaleLowerCase('nl');
      const code = major?.value || '';
      const visibleCodes = new Set();
      let visible = 0;
      rows.forEach(row => {
        const matchCode = !code || row.dataset.mjopBoardMajor === code;
        const matchText = !phrase || (row.dataset.mjopBoardText || '').includes(phrase);
        const show = matchCode && matchText;
        row.hidden = !show;
        if (show) { visible++; visibleCodes.add(row.dataset.mjopBoardMajor || ''); }
      });
      headings.forEach(row => { row.hidden = !visibleCodes.has(row.dataset.mjopBoardHead || ''); });
      subtotals.forEach(row => { row.hidden = !visibleCodes.has(row.dataset.mjopBoardSubtotal || ''); });
      if (count) count.textContent = visible + ' van ' + rows.length + ' maatregelen zichtbaar. Jaartotalen blijven ongewijzigd.';
    };
    search?.addEventListener('input', update);
    major?.addEventListener('change', update);
    update();
  });

})();
