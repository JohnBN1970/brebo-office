(() => {
  'use strict';
  const key = 'brebo-office-theme';
  const media = window.matchMedia('(prefers-color-scheme: dark)');
  let mode = 'system';
  try { const saved = localStorage.getItem(key); if (['day', 'night', 'system'].includes(saved)) mode = saved; } catch (_) {}
  const apply = () => {
    document.documentElement.dataset.officeTheme = mode === 'system' ? (media.matches ? 'night' : 'day') : mode;
    document.querySelectorAll('[data-office-mode]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.officeMode === mode)));
  };
  apply();
  document.addEventListener('DOMContentLoaded', apply);
  document.addEventListener('click', event => {
    const button = event.target.closest('[data-office-mode]');
    if (!button || !['day', 'night', 'system'].includes(button.dataset.officeMode)) return;
    mode = button.dataset.officeMode;
    try { localStorage.setItem(key, mode); } catch (_) {}
    apply();
  });
  media.addEventListener('change', apply);
  window.addEventListener('storage', event => {
    if (event.key !== key) return;
    mode = ['day', 'night', 'system'].includes(event.newValue) ? event.newValue : 'system';
    apply();
  });
})();

/*
 * Office-test role preview persists across Office pages and browser tabs.
 * This is a visual preference only: never read this value in PHP ACL or grants.
 */
(() => {
  'use strict';
  const key = 'brebo-office-role-preview';
  const valid = picker => Array.from(picker.options).map(option => option.value);
  const read = picker => {
    const options = valid(picker);
    try {
      const saved = localStorage.getItem(key);
      if (saved && options.includes(saved)) return saved;
      // Migrate previous per-tab preference from the old role preview.
      const old = sessionStorage.getItem(key);
      if (old && options.includes(old)) {
        localStorage.setItem(key, old);
        return old;
      }
    } catch (_) {}
    return 'actual';
  };
  const init = () => {
    const picker = document.getElementById('office-role-preview');
    const status = document.getElementById('office-role-preview-status');
    if (!picker || !status) return;
    const display = () => {
      const option = picker.options[picker.selectedIndex];
      const label = option ? option.textContent.trim() : 'Eigen account';
      document.body.dataset.officePreviewRole = picker.value;
      const groups = document.querySelectorAll('.office-global-nav-v2 [data-office-nav-area]');
      const focus = option?.dataset.officePreviewGroups || '*';
      const filter = picker.value !== 'actual' && focus !== '*';
      const areas = new Set(focus.split(','));
      for (const group of groups) {
        // Keep the current route visible; never add links or alter authorization.
        group.hidden = filter && !areas.has(group.dataset.officeNavArea)
          && !group.querySelector('[aria-current="page"]');
      }
      status.textContent = picker.value === 'actual'
        ? 'Eigen account · werkelijke rechten'
        : 'Voorbeeld: ' + label + (groups.length ? (filter ? ' · menufocus' : ' · volledig menu') : ' · geen menufilter op deze pagina') + ' · rechten ongewijzigd';
      status.title = 'Functiegerichte menufocus op bestaande toegang; geen wijziging van toegangsrechten';
      status.setAttribute('data-office-preview-active', String(picker.value !== 'actual'));
    };
    const restore = () => {
      picker.value = read(picker);
      display();
    };
    picker.addEventListener('change', () => {
      try {
        localStorage.setItem(key, picker.value);
        sessionStorage.removeItem(key);
      } catch (_) {}
      display();
    });
    window.addEventListener('storage', event => {
      if (event.key === key) restore();
    });
    // Back-forward cache restores a page without a fresh DOMContentLoaded.
    window.addEventListener('pageshow', restore);
    restore();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();

/* Native, keyboard-accessible compact navigation without changing server ACL. */
(() => {
  'use strict';
  const init = () => {
    const viewport = window.matchMedia('(max-width: 760px)');
    const menus = document.querySelectorAll('.office-menu-disclosure');
    if (!menus.length) return;
    const sync = () => menus.forEach(menu => { menu.open = !viewport.matches; });
    sync();
    viewport.addEventListener('change', sync);
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();


/* Sandbox only: keep the current page and its forms mounted while editing a request. */
(() => {
  'use strict';
  const init = () => {
    const toggle = document.querySelector('[data-office-improve-url]');
    if (!toggle || document.getElementById('office-improve-panel')) return;
    let url;
    try {
      url = new URL(toggle.dataset.officeImproveUrl, window.location.origin);
      if (url.origin !== window.location.origin ||
          url.pathname !== '/office-test/instellingen/ontwikkelen/opdracht' ||
          url.searchParams.get('pane') !== '1' ||
          !/^[a-z-]+$/.test(url.searchParams.get('page') || '') ||
          !/^[a-f0-9]{64}$/.test(url.searchParams.get('context') || '')) return;
    } catch (_) { return; }
    const panel = document.createElement('section');
    panel.id = 'office-improve-panel';
    panel.className = 'office-improve-panel';
    panel.hidden = true;
    panel.setAttribute('role', 'region');
    panel.setAttribute('aria-labelledby', 'office-improve-heading');
    const header = document.createElement('header');
    header.className = 'office-improve-header';
    const title = document.createElement('strong');
    title.id = 'office-improve-heading';
    title.textContent = 'Verbeteren · Sandbox';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'office-improve-close';
    close.textContent = 'Sluiten';
    close.setAttribute('aria-label', 'Ontwikkelzijbalk inklappen');
    header.append(title, close);
    const frame = document.createElement('iframe');
    frame.title = 'Ontwikkelopdracht voor dit scherm';
    frame.setAttribute('sandbox', 'allow-forms allow-same-origin');
    frame.setAttribute('referrerpolicy', 'no-referrer');
    panel.append(header, frame);
    document.body.append(panel);
    let loaded = false;
    let dirty = false;
    let timer = null;
    let pending = false;
    let generation = 0;
    const refreshStatus = () => {
      if (panel.hidden || document.hidden || pending) return;
      try {
        const doc = frame.contentDocument;
        const status = doc?.getElementById('office-development-status');
        if (!status) return;
        const target = new URL(status.src, window.location.origin);
        const expected = new URL(url.href);
        expected.searchParams.set('status', '1');
        if (target.href !== expected.href) return;
        // A separate frame navigation never touches the form.
        const message = doc.getElementById('office-development-status-message');
        const prior = status.contentDocument;
        const scroll = prior?.scrollingElement?.scrollTop || 0;
        const expanded = new Set();
        for (const article of prior?.querySelectorAll('article[data-request-id]') || []) {
          [...article.querySelectorAll('details')].forEach((detail, i) => {
            if (detail.open) expanded.add(article.dataset.requestId + ':' + i);
          });
        }
        pending = true;
        const epoch = ++generation;
        const done = () => {
          if (epoch !== generation) return;
          pending = false;
          window.clearTimeout(timeout);
          try {
            const next = status.contentDocument;
            if (!next?.getElementById('development-status-content')) throw Error('status unavailable');
            for (const article of next.querySelectorAll('article[data-request-id]')) {
              [...article.querySelectorAll('details')].forEach((detail, i) => {
                detail.open = expanded.has(article.dataset.requestId + ':' + i);
              });
            }
            if (next.scrollingElement) next.scrollingElement.scrollTop = scroll;
            if (message) message.textContent = 'Voortgang bijgewerkt.';
          } catch (_) {
            if (message) message.textContent = 'Status niet actueel. Controleer je sessie of open de actuele Sandbox-pagina opnieuw.';
          }
        };
        const timeout = window.setTimeout(() => {
          if (epoch !== generation) return;
          ++generation;
          pending = false;
          status.removeEventListener('load', done);
          if (message) message.textContent = 'Status niet actueel. Opnieuw proberen bij de volgende controle.';
        }, 12000);
        status.addEventListener('load', done, {once: true});
        status.src = expected.href;
      } catch (_) { pending = false; /* preserve form */ }
    };
    const setOpen = open => {
      panel.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      if (open) {
        if (!loaded) { loaded = true; frame.src = url.href; }
        else refreshStatus();
        if (timer === null) timer = window.setInterval(refreshStatus, 15000);
        close.focus();
      } else {
        // Do not remove/reload the frame: even unsaved request input remains intact.
        if (timer !== null) { window.clearInterval(timer); timer = null; }
        toggle.focus();
      }
    };
    toggle.addEventListener('click', () => setOpen(panel.hidden));
    close.addEventListener('click', () => setOpen(false));
    const escape = event => {
      if (event.key === 'Escape' && !panel.hidden) {
        event.preventDefault();
        event.stopPropagation();
        setOpen(false);
      }
    };
    panel.addEventListener('keydown', escape);
    frame.addEventListener('load', () => {
      try {
        ++generation;
        pending = false;
        const doc = frame.contentDocument;
        if (!doc) return;
        doc.addEventListener('keydown', escape);
        const status = doc.getElementById('office-development-status');
        if (status) {
          // A nested browsing context does not bubble keyboard events to its parent.
          const bindStatusEscape = () => {
            try { status.contentDocument?.addEventListener('keydown', escape); }
            catch (_) { /* inaccessible status document */ }
          };
          status.addEventListener('load', bindStatusEscape);
          bindStatusEscape();
        }
        const form = doc.querySelector('form');
        if (form) {
          // A validation/duplicate response carries the retained draft back.
          // Only a freshly loaded empty form clears the unsaved-input warning.
          dirty = form.dataset.requestDirty === '1';
          form.addEventListener('input', () => { dirty = true; });
          form.addEventListener('change', () => { dirty = true; });
          form.addEventListener('submit', () => { dirty = true; });
        }
      } catch (_) { /* browser blocks inaccessible frame; keep the main page untouched */ }
    });
    window.addEventListener('beforeunload', event => {
      if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();

/* Central, read-only notification bell. Review count is not a personal unread count. */
(() => {
  'use strict';
  const init = () => {
    const bell = document.querySelector('[data-office-notifications]');
    if (!bell || window.location.origin !== 'https://office-test.brebobv.nl') return;
    const actor = bell.dataset.officeNotifications;
    if (!/^[1-9][0-9]{0,18}$/.test(actor)) return;
    const badge = bell.querySelector('[data-notification-count]');
    const status = bell.querySelector('[data-notification-status]');
    const list = bell.querySelector('[data-notification-items]');
    const summary = bell.querySelector('summary');
    const sound = bell.querySelector('[data-notification-sound]');
    if (!badge || !status || !list || !summary || !sound) return;
    const url = '/office-test/?onsite_notifications=1';
    const kinds = new Set(['Voortgangsmelding','Vraag','Gebrekmelding','Veiligheidsmelding','Materiaalaanvraag','Gereedmelding','Projectmelding']);
    const eventPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
    let pending = false, generation = 0, latest = null, newest = new Set(), ringTimer = null, audio = null, soundOn = false;
    const statusText = value => { if (status.textContent !== value) status.textContent = value; };
    const silence = () => {
      soundOn = false;
      sound.setAttribute('aria-pressed','false');
      sound.textContent = 'Geluid uit';
    };
    const stopRing = () => {
      bell.dataset.ringing = 'false';
      if (ringTimer !== null) window.clearTimeout(ringTimer);
      ringTimer = null;
    };
    const clear = message => {
      list.replaceChildren(); badge.hidden = true; badge.textContent = '';
      summary.setAttribute('aria-label','Meldingen');
      statusText(message); stopRing();
    };
    const ring = () => {
      stopRing();
      // A new animation begins only for a new arrival, not on every refresh.
      void bell.offsetWidth;
      bell.dataset.ringing = 'true';
      ringTimer = window.setTimeout(stopRing,2200);
      if (!soundOn || !audio || audio.state !== 'running' || document.hidden || !document.hasFocus()) return;
      try {
        const oscillator = audio.createOscillator(), gain = audio.createGain(), now = audio.currentTime;
        oscillator.type = 'sine'; oscillator.frequency.setValueAtTime(740,now);
        gain.gain.setValueAtTime(0.0001,now); gain.gain.exponentialRampToValueAtTime(0.06,now+0.025);
        gain.gain.exponentialRampToValueAtTime(0.0001,now+0.28);
        oscillator.connect(gain); gain.connect(audio.destination); oscillator.start(now); oscillator.stop(now+0.3);
      } catch (_) { silence(); }
    };
    sound.addEventListener('click', async () => {
      if (soundOn) { silence(); if (audio) { try { await audio.suspend(); } catch (_) {} } return; }
      try {
        const Audio = window.AudioContext || window.webkitAudioContext;
        if (!Audio) throw Error('audio unavailable');
        audio = audio || new Audio();
        await audio.resume(); if (audio.state !== 'running') throw Error('audio blocked');
        soundOn = true; sound.setAttribute('aria-pressed','true'); sound.textContent = 'Geluid aan';
      } catch (_) { silence(); statusText('Geluid niet beschikbaar; visuele meldingen blijven werken.'); }
    });
    const dateFormat = new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',dateStyle:'short',timeStyle:'short'});
    const valid = data => data && data.available === true && data.operator === actor &&
      Number.isSafeInteger(data.pending) && data.pending >= 0 && Array.isArray(data.items) &&
      data.items.length <= 20 && data.items.length === Math.min(data.pending,20) &&
      new Set(data.items.map(x => x && x.event)).size === data.items.length &&
      data.items.every(x => x && eventPattern.test(x.event) && typeof x.event === 'string' &&
        typeof x.project === 'string' && /^[1-9][0-9]{0,18}$/.test(x.project) &&
        typeof x.title === 'string' && kinds.has(x.kind) && typeof x.received_at === 'string' &&
        /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(x.received_at) && Number.isFinite(Date.parse(x.received_at)));
    const paint = data => {
      // Do not ring for an existing backlog when first opening a page, or for an older row
      // becoming visible because a newer report was reviewed.
      const fresh = latest !== null && data.items.some(x => x.received_at > latest || (x.received_at === latest && !newest.has(x.event)));
      const max = data.items.reduce((m,x) => x.received_at > m ? x.received_at : m,'');
      if (latest === null || max > latest) { latest = max; newest = new Set(); }
      data.items.forEach(x => { if (x.received_at === latest) newest.add(x.event); });
      badge.hidden = data.pending === 0;
      badge.textContent = data.pending > 99 ? '99+' : String(data.pending);
      summary.setAttribute('aria-label',data.pending ? 'Meldingen: '+data.pending+' nog te beoordelen' : 'Meldingen: geen openstaande OnSite-meldingen');
      statusText(data.pending ? data.pending+' OnSite-meldingen te beoordelen'+(data.pending>20?' · nieuwste 20':'') : 'Geen openstaande OnSite-meldingen.');
      const fragment = document.createDocumentFragment();
      for (const item of data.items) {
        const li = document.createElement('li'), a = document.createElement('a'), detail = document.createElement('small');
        a.href = '/office-test/projecten/onsite-meldingen?id='+encodeURIComponent(item.project)+'#melding-'+item.event;
        a.textContent = item.kind;
        detail.textContent = item.title+' · '+dateFormat.format(new Date(item.received_at));
        li.append(a,detail); fragment.append(li);
      }
      if (Array.isArray(data.agenda) && data.agenda.length) {
        const group = document.createElement('details'), heading = document.createElement('summary');
        const row = document.createElement('li');
        heading.textContent = 'Afspraken komende 24 uur ('+data.agenda.length+')';
        group.append(heading);
        for (const appointment of data.agenda) {
          const link = document.createElement('a');
          link.href = '/office-test/?agenda='+encodeURIComponent(appointment.day)+'&event='+encodeURIComponent(appointment.key)+'#appointment';
          link.textContent = appointment.text;
          group.append(link,document.createElement('br'));
        }
        row.append(group); fragment.prepend(row);
        badge.hidden = false;
        badge.textContent = String(data.pending + data.agenda.length);
        summary.setAttribute('aria-label','Meldingen en afspraken: '+badge.textContent);
      }
      list.replaceChildren(fragment);
      if (fresh && !bell.open) ring();
    };
    const refresh = async () => {
      if (pending || document.hidden) return;
      pending = true;
      const epoch = generation;
      const controller = new AbortController();
      const timeout = window.setTimeout(() => controller.abort(),10000);
      try {
        const response = await window.fetch(url,{method:'GET',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal});
        if (!response.ok || !(response.headers.get('content-type')||'').includes('application/json')) throw Error('feed unavailable');
        const data = await response.json();
        if (epoch !== generation || document.hidden) return;
        if (!valid(data)) throw Error('invalid feed');
        paint(data);
      } catch (_) {
        if (epoch === generation && !document.hidden) clear('Meldingen tijdelijk niet beschikbaar.');
      } finally {
        window.clearTimeout(timeout); pending = false;
        if (epoch !== generation && !document.hidden) void refresh();
      }
    };
    bell.addEventListener('toggle', () => { if (bell.open) { stopRing(); void refresh(); } });
    document.addEventListener('visibilitychange', () => {
      generation++;
      if (document.hidden) clear('Meldingen ophalen…'); else void refresh();
    });
    window.addEventListener('pageshow', () => { void refresh(); });
    window.setInterval(refresh,30000);
    void refresh();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',init);
  else init();
})();
