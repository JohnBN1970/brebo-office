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

;(() => {
  function calendar() {
    const root=document.querySelector('#agenda[data-matrix]');
    if(!root)return;
    const source=root.querySelector('.cal-days');
    const days=Array.from(source.children);
    const el=(tag,cls='',text='')=>{
      const n=document.createElement(tag); n.className=cls; n.textContent=text; return n;
    };
    const params=new URLSearchParams(location.search);
    const group=params.get('view')==='group';
    const month=root.dataset.matrix==='month';
    const people=new Map(), seen=new Set(), events=[];
    const minutes=s=>Number(s.slice(11,13))*60+Number(s.slice(14,16));
    const clock=m=>String(Math.floor(m/60)).padStart(2,'0')+':'+String(m%60).padStart(2,'0');
    for(const a of source.querySelectorAll('a[data-from]')){
      const key=new URL(a.href).searchParams.get('event');
      if(seen.has(key))continue;
      seen.add(key);
      const data=a.dataset, members=Object.entries(JSON.parse(data.people));
      if(!members.length)members.push(['none','Zonder deelnemer']);
      for(const [id,name] of members)people.set(id,name);
      events.push({a,key,...data,ids:members.map(([id])=>id),info:a.parentElement.textContent});
    }
    const nav=root.querySelector('.cal-controls');
    const legend=el('div','cal-key');
    for(const [kind,name] of Object.entries({project:'Project',sales:'Sales',internal:'Intern',survey:'Opname / inspectie',private:'Privé',conflict:'Overlap'}))
      legend.append(el('span','cal-'+kind,name));
    const wrap=el('div','cal-scroll');
    wrap.tabIndex=0;
    source.before(legend,wrap);
    let all=false,drag=null;
    const move=(event,date,m)=>{
      const url=new URL(event.a.href);
      const end=drag.resize;
      url.searchParams.set(end?'extend':'move',date+'T'+clock(m));
      url.searchParams.set('version',event.rev);
      location.assign(url.href);
    };
    function card(event,conflict){
      const a=el('a','cal-block cal-'+(conflict?'conflict':event.kind));
      a.href=event.a.href;
      a.title=event.info;
      a.append(el('b','',(conflict?'Overlap · ':'')+event.from.slice(11)+'–'+event.to.slice(11)),el('span','',event.label));
      if(event.owner==='1'&&!month){
        const grip=el('span','cal-grip','↕');
        grip.title='Sleep om de eindtijd te wijzigen';
        grip.draggable=true; a.draggable=true;
        a.append(grip);
        a.addEventListener('dragstart',e=>{
          drag={event,resize:e.target===grip};
          e.dataTransfer.setData('text/plain',event.key);
          e.dataTransfer.effectAllowed='move';
        });
        a.addEventListener('dragend',()=>{drag=null;});
      }else a.draggable=false;
      return a;
    }
    function slot(day,m){
      const url=new URL(day.dataset.new,document.baseURI);
      url.searchParams.set('hour',String(Math.floor(m/60)));
      url.searchParams.set('half',String(m%60===30?1:0));
      const a=el('a','cal-slot','+');
      a.href=url.href;
      a.title='Afspraak '+day.dataset.date+' '+clock(m);
      a.setAttribute('aria-label',a.title);
      return a;
    }
    function draw(){
      const table=el('table','cal-table'+(month?' cal-month':''));
      const head=table.createTHead().insertRow(),body=table.createTBody();
      const th=(row,label)=>row.append(el('th','',label));
      if(month){
        ['Ma','Di','Wo','Do','Vr','Za','Zo'].forEach(x=>th(head,x));
        let row;
        days.forEach((day,i)=>{
          if(i%7===0)row=body.insertRow();
          const td=row.insertCell(),date=day.dataset.date;
          const link=slot(day,540);
          link.textContent=date.slice(8)+'-'+date.slice(5,7)+' ＋';td.append(link);
          if(date===root.dataset.day)td.className='cal-current';
          for(const event of events)if(event.from<date+'T24:00'&&event.to>date+'T00:00')td.append(card(event,false));
        });
      }else{
        let first=all?0:420,last=all?1440:1020;
        const cols=[];
        for(const day of days){
          const date=day.dataset.date;
          const items=events.filter(e=>e.from<date+'T24:00'&&e.to>date+'T00:00').map(e=>{
            const start=e.from.slice(0,10)<date?0:minutes(e.from);
            const end=e.to.slice(0,10)>date?1440:minutes(e.to);
            const low=Math.floor(start/30)*30,high=Math.max(low+30,Math.ceil(end/30)*30);
            first=Math.min(first,low);last=Math.max(last,high);
            return {...e,start,end,low,high};
          }).sort((a,b)=>a.start-b.start);
          const present=new Set(items.flatMap(e=>e.ids));
          for(const [id,name] of group&&present.size?[...people].filter(([key])=>present.has(key)):[['','']]){
            const lanes=[[]], subset=items.filter(e=>!id||e.ids.includes(id));
            for(const item of subset){
              const conflict=subset.some(o=>o!==item&&o.start<item.end&&item.start<o.end);
              let lane=lanes.find(l=>!l.length||l[l.length-1].high<=item.low);
              if(!lane){lane=[];lanes.push(lane);}
              lane.push({...item,conflict});
            }
            for(const lane of lanes)cols.push({day,name,lane});
          }
        }
        th(head,'Tijd');
        for(const c of cols)th(head,c.day.querySelector('h3').textContent+' '+c.name);
        for(let m=first;m<last;m+=30){
          const row=body.insertRow();th(row,clock(m));
          for(const {day,lane} of cols){
            const item=lane.find(e=>e.low<=m&&e.high>m);
            if(item&&item.low!==m)continue;
            const td=row.insertCell();
            if(day.dataset.date===root.dataset.day)td.className='cal-current';
            if(item){td.rowSpan=(item.high-m)/30;td.append(card(item,item.conflict));}
            else td.append(slot(day,m));
            td.addEventListener('dragover',e=>{if(drag)e.preventDefault();});
            td.addEventListener('drop',e=>{
              if(!drag)return;
              e.preventDefault();
              const box=td.getBoundingClientRect();
              const offset=Math.min(td.rowSpan-1,Math.max(0,Math.floor((e.clientY-box.top)/box.height*td.rowSpan)));
              move(drag.event,day.dataset.date,m+30*offset);
            });
          }
        }
      }
      wrap.replaceChildren(table);
      source.hidden=true;
    }
    if(!month){
      const toggle=el('button','','24 uur');
      toggle.type='button';
      toggle.onclick=()=>{all=!all;toggle.textContent=all?'Werkdag':'24 uur';draw();};
      nav.append(toggle);
    }
    draw();
    if(location.hash==='#appointment')root.querySelector('#appointment')?.scrollIntoView();
    const context=root.querySelector('select[name=context]');
    const editor=root.querySelector('input[name=subject]')?.form;
    if(context&&editor){
      const button=context.form.querySelector('button');
      button.hidden=true;
      context.addEventListener('change',async()=>{
        const choice=context.value;
        const oldVisibility=editor.elements.visibility.value;
        const submit=editor.querySelector('button');
        submit.disabled=true;
        button.hidden=false;
        button.textContent='Bezig met laden…';
        button.disabled=true;
        try{
          const url=new URL(location.href);
          url.searchParams.set('context',choice);
          const response=await fetch(url,{credentials:'same-origin'});
          const doc=new DOMParser().parseFromString(await response.text(),'text/html');
          const next=doc.querySelector('#appointment input[name=subject]')?.form;
          if(context.value!==choice)return;
          if(!response.ok||!next||next.elements.context.value!==choice)throw Error();
          for(const selector of ['fieldset','select[name=visibility]','p strong']){
            editor.querySelector(selector).replaceWith(next.querySelector(selector));
          }
          editor.elements.context.value=choice;
          if(oldVisibility==='private')editor.elements.visibility.value='private';
          submit.disabled=false; button.hidden=true;
        }catch{
          if(context.value===choice){button.disabled=false;button.textContent='Laden mislukt · pagina opnieuw laden';}
        }
      });
      editor.addEventListener('submit',e=>{if(context.value!==editor.elements.context.value)e.preventDefault();});
    }
    if(editor&&params.get('version')===editor.elements.rev.value&&params.get('event')===editor.elements.event.value){
      const start=editor.elements.start,end=editor.elements.end;
      const duration=end.valueAsNumber-start.valueAsNumber;
      const target=params.get('move')||params.get('extend');
      if(target&&/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(target)&&days.some(d=>d.dataset.date===target.slice(0,10))){
        if(params.has('move')){
          start.value=target;
          if(start.value)end.valueAsNumber=start.valueAsNumber+duration;
        }else end.value=target;
        editor.prepend(el('strong','','Controleer de nieuwe tijden en sla de afspraak op.'));
      }
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',calendar);
  else calendar();
})();

;(() => {
  'use strict';
  function estimate(value) {
    const parts = /^(\d{1,13})(?:[,.](\d{1,2}))?$/.exec(value.trim());
    return parts ? BigInt(parts[1])*100n + BigInt((parts[2] || '').padEnd(2,'0')) : null;
  }
  function euro(amount) {
    const n = amount < 0n ? -amount : amount;
    return (amount < 0n ? '−' : '')+'€ '+(n/100n).toLocaleString('nl-NL')+','+String(n%100n).padStart(2,'0');
  }
  function init() {
    for (const box of document.querySelectorAll('details[data-cost-scenario]')) {
      const fields = Array.from(box.querySelectorAll('input[data-estimate]'));
      const output = box.querySelector('output');
      const {posted,budget,contract} = box.dataset;
      function update() {
        const values = fields.map(field => estimate(field.value));
        const invalid = fields.some((field,i) => field.value.trim() && values[i] === null);
        if (invalid || values.includes(null)) {
          output.textContent = invalid ? 'Gebruik positieve bedragen of 0, zonder duizendtallenpunten en met maximaal twee decimalen.' :
            'Vul alle vier bedragen in om het scenario te berekenen.';
          return;
        }
        const remaining = values.reduce((a,b) => a+b,0n);
        const cost = BigInt(posted)+remaining;
        const balance = BigInt(budget)-cost;
        output.textContent = [
          'Nog te boeken '+euro(remaining),
          'Eindkosten '+euro(cost),
          balance < 0n ? 'Boven begroting '+euro(-balance) : 'Budget over '+euro(balance),
          contract === '' ? 'Eindresultaat onbekend zonder opdrachtsom' : 'Eindresultaat '+euro(BigInt(contract)-cost)
        ].join(' · ');
      }
      box.addEventListener('input',update);
      box.querySelector('[data-reset-estimate]').addEventListener('click',() => {
        for (const field of fields) field.value = field.hasAttribute('data-automatic-order') ? field.defaultValue : '';
        update();
      });
      update();
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',init);
  else init();
})();
