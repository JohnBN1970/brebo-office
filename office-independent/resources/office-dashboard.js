(() => {
  'use strict';
  const list = document.querySelector('[data-widget-order]');
  let dragged;
  list?.addEventListener('dragstart', event => { dragged = event.target.closest('li'); });
  list?.addEventListener('dragover', event => event.preventDefault());
  list?.addEventListener('drop', event => { event.preventDefault(); const target = event.target.closest('li'); if (dragged && target && dragged !== target) list.insertBefore(dragged, target); dragged = null; });
  list?.addEventListener('click', event => {
    const button = event.target.closest('[data-move]'); if (!button) return;
    const row = button.closest('li');
    if (button.dataset.move === 'up' && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
    if (button.dataset.move === 'down' && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
    button.focus();
  });
  const strategy = document.querySelector('[data-strategy-board]');
  if (strategy) {
    const rows = strategy.querySelector('[data-strategy-rows]');
    const status = strategy.querySelector('[data-strategy-status]');
    const clear = () => rows.replaceChildren();
    strategy.querySelector('[data-strategy-fullscreen]')?.addEventListener('click', async () => {
      try { if (!document.fullscreenElement) await strategy.requestFullscreen(); else await document.exitFullscreen(); }
      catch (_) { status.textContent = 'Volledig scherm niet beschikbaar.'; }
    });
    let refreshing = false;
    const date = value => typeof value === 'string' && (value === '' || /^20\d{2}-\d{2}-\d{2}$/.test(value));
    const refresh = async () => {
      if (refreshing || document.hidden) return;
      refreshing = true; clear(); status.textContent = 'Planning vernieuwen…';
      try {
        const url = new URL(location.href); url.searchParams.set('format','json');
        const response = await fetch(url,{cache:'no-store',credentials:'same-origin',redirect:'error',signal:AbortSignal.timeout(15000)});
        if (!response.ok) throw new Error('unavailable');
        const data = await response.json();
        if (!data || !Array.isArray(data.rows) || typeof data.available !== 'boolean' || !Number.isInteger(data.year) || !date(data.today)) throw new Error('invalid');
        if (document.hidden) return;
        const fragment = document.createDocumentFragment();
        for (const m of data.rows) {
          if (!m || typeof m.label !== 'string' || !/^[\p{L}][\p{L}\p{M} \-’]{1,119}$/u.test(m.label)
              || !['start','end','actual_start','expected','done'].every(k=>date(m[k]))
              || !Array.isArray(m.months) || m.months.length !== 12 || !m.months.every(x=>['planned','empty'].includes(x))
              || !['gepland','in uitvoering','op schema','aandacht nodig','vertraagd','afgerond'].includes(m.status)) throw new Error('invalid row');
          const tr = document.createElement('tr');
          const add = (tag,text) => {const e=document.createElement(tag);e.textContent=text;tr.append(e);return e;};
          add('th',m.label).scope='row';
          for (const phase of m.months) add('td',phase==='planned'?'●':'').dataset.phase=phase;
          add('td',m.start+' – '+m.end);
          for (const k of ['actual_start','expected','done']) add('td',m[k]||'—');
          add('td',m.status.charAt(0).toUpperCase()+m.status.slice(1)).dataset.goalStatus=m.status;
          fragment.append(tr);
        }
        if(data.available) rows.replaceChildren(fragment);
        const headers = strategy.querySelectorAll('thead th');
        for (let i=1;i<=12;i++) {
          const el=headers[i];if(!el)continue;
          if(data.today.slice(0,7)===String(data.year)+'-'+String(i).padStart(2,'0'))el.dataset.currentMonth='yes';
          else delete el.dataset.currentMonth;
        }
        status.textContent=!data.available?'Strategische planning niet beschikbaar.':(!data.rows.length?'Nog geen vrijgegeven doelstellingen.':'Peildatum '+data.today+(data.limited?' · Weergavelimiet bereikt.':''));
      } catch (_) { clear(); status.textContent='Planning niet beschikbaar. Open Office opnieuw.'; }
      finally { refreshing=false; }
    };
    setInterval(refresh,60000);
    document.addEventListener('visibilitychange',()=>{if(document.hidden)clear();else refresh();});
    return;
  }
  const monitor = document.querySelector('[data-wallboard]');
  if (!monitor) return;
  const status = monitor.querySelector('[role=status]');
  document.querySelector('[data-fullscreen]')?.addEventListener('click', async () => {
    try { if (!document.fullscreenElement) await monitor.requestFullscreen(); else await document.exitFullscreen(); }
    catch (_) { status.textContent = 'Volledig scherm niet beschikbaar in deze browser.'; }
  });
  let refreshing = false;
  let cycle = false;
  document.querySelector('[data-present]')?.addEventListener('click', event => { cycle = !cycle; event.currentTarget.setAttribute('aria-pressed', String(cycle)); });
  const refresh = async () => {
    if (refreshing || document.hidden) return;
    refreshing = true;
    const grid = monitor.querySelector('.office-dash-grid');
    // Clear stale values before network I/O, including after revoked sessions.
    grid.replaceChildren(); status.textContent = 'Gegevens vernieuwen…';
    try {
      const url = new URL(location.href); url.searchParams.set('format', 'json');
      if (cycle) {
        const ids = (monitor.dataset.boards || '').split(',').filter(Boolean);
        const next = ids[(ids.indexOf(url.searchParams.get('board') || 'main') + 1) % ids.length];
        if (next) url.searchParams.set('board', next);
      }
      const response = await fetch(url, {cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: AbortSignal.timeout(15000)});
      if (!response.ok) throw new Error('unavailable');
      const data = await response.json();
      if (!Array.isArray(data.widgets)) throw new Error('invalid');
      if (document.hidden) return;
      const cards = document.createDocumentFragment();
      for (const widget of data.widgets) {
        if (!widget || !['available', 'zero', 'unavailable'].includes(widget.state)) throw new Error('invalid state');
        const article = document.createElement('article'); article.className = 'office-dash-card'; article.dataset.tone = widget.tone; article.dataset.dataState = widget.state;
        for (const [tag, text] of [['span', widget.label], ['strong', widget.value], ['small', widget.note]]) { const el = document.createElement(tag); el.textContent = text; article.append(el); }
        if (widget.state === 'zero' || widget.state === 'unavailable') {
          const label = document.createElement('span');
          label.className = 'office-dash-data-label';
          label.textContent = widget.state === 'zero' ? 'Nul voor deze selectie' : 'Bron niet beschikbaar';
          article.append(label);
        }
        if (widget.visual?.kind === 'project-status' && Array.isArray(widget.visual.parts)) {
          const parts = widget.visual.parts;
          const valid = parts.length === 3 && parts.every(part => Number.isInteger(part.count) && part.count >= 0 && ['other','waiting','critical'].includes(part.tone));
          const total = valid ? parts.reduce((sum, part) => sum + part.count, 0) : 0;
          if (total > 0) {
            const graphic = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            graphic.setAttribute('class', 'office-dash-mini-chart');
            graphic.setAttribute('viewBox', '0 0 100 14');
            graphic.setAttribute('preserveAspectRatio', 'none');
            graphic.setAttribute('role', 'img');
            graphic.setAttribute('aria-label', parts.map(part => part.label + ': ' + part.count).join(', '));
            let offset = 0;
            for (const part of parts) {
              if (!part.count) continue;
              const segment = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
              segment.dataset.status = part.tone;
              segment.setAttribute('class', 'office-dash-status-segment');
              segment.setAttribute('x', String(offset));
              segment.setAttribute('y', '0');
              segment.setAttribute('width', String(100 * part.count / total));
              segment.setAttribute('height', '14');
              offset += 100 * part.count / total;
              graphic.append(segment);
            }
            article.append(graphic);
          }
        }
        if (widget.visual?.kind === 'quality-counts' && Array.isArray(widget.visual.parts)) {
          const parts = widget.visual.parts;
          if (parts.length > 0 && parts.length <= 3 && parts.every(part => Number.isInteger(part.count) && part.count >= 0 && ['waiting', 'critical'].includes(part.tone) && typeof part.label === 'string')) {
            const summary = document.createElement('div');
            summary.className = 'office-dash-mini-quality';
            summary.setAttribute('aria-label', 'Kwaliteitsstatus');
            for (const part of parts) {
              const line = document.createElement('div');
              const dot = document.createElement('span');
              dot.className = 'office-dash-status-dot';
              dot.dataset.status = part.tone;
              const label = document.createElement('span');
              label.textContent = part.label;
              const count = document.createElement('strong');
              count.textContent = String(part.count);
              line.append(dot, label, count);
              summary.append(line);
            }
            article.append(summary);
          }
        }
        cards.append(article);
      }
      grid.replaceChildren(cards);
      grid.dataset.columns = String([1, 2, 3].includes(data.columns) ? data.columns : 3);
      url.searchParams.delete('format'); history.replaceState(null, '', url);
      status.textContent = data.updated;
    } catch (_) { grid.replaceChildren(); status.textContent = 'Niet beschikbaar. De sessie kan verlopen zijn; open Office opnieuw.'; }
    finally { refreshing = false; }
  };
  setInterval(refresh, 60000);
  document.addEventListener('visibilitychange', () => { if (document.hidden) monitor.querySelector('.office-dash-grid').replaceChildren(); else refresh(); });
})();
