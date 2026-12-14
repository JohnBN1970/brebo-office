(() => {
  'use strict';
  // Old dossier fragment links continue to reach their corresponding page.
  const params = new URLSearchParams(location.search);
  const fragment = location.hash.slice(1);
  const tab = fragment.startsWith('woning-') ? 'woningen' : fragment;
  if (!params.has('tab') && !params.has('opname_id') && !params.has('pdok_q') && !document.getElementById(fragment) && tab) {
    const link = Array.from(document.querySelectorAll('.office-building-tabs a')).find(a => new URL(a.href).searchParams.get('tab') === tab);
    if (link) {
      const target = new URL(link.href);
      target.hash = fragment;
      location.replace(target.href);
      return;
    }
  }
  const map = document.querySelector('[data-building-map]');
  if (!map) return;
  const section = map.closest('section');
  const img = map.querySelector('[data-map-image]');
  const overlay = map.querySelector('[data-map-overlay]');
  const scaleInput = section.querySelector('[data-map-scale]');
  const form = section.querySelector('[data-zone-form]');
  const x = Number(map.dataset.x), y = Number(map.dataset.y), R = 6378137;
  const rad = Math.PI / 180;
  const [minLat,maxLat,minLon,maxLon] = map.dataset.country === 'be' ? [50.55,51.6,2.45,6.5] : [50.7,53.8,3,7.4];
  let scale = 1;
  const project = (lat, lon) => [R * lon * rad, R * Math.log(Math.tan(Math.PI / 4 + lat * rad / 2))];
  const draw = (circle, lat, lon, radius) => {
    if (![lat, lon, radius].every(Number.isFinite) || lat < minLat || lat > maxLat || lon < minLon || lon > maxLon || radius <= 0) {
      circle.setAttribute('visibility', 'hidden'); return;
    }
    const [px, py] = project(lat, lon);
    circle.removeAttribute('visibility');
    circle.setAttribute('cx', String(400 + (px - x) * 2 / scale));
    circle.setAttribute('cy', String(250 - (py - y) * 2 / scale));
    circle.setAttribute('r', String(radius * 2 / scale / Math.cos(lat * rad)));
  };
  const draft = overlay.querySelector('[data-zone-preview]');
  let drafting = false;
  if (form && form.hasAttribute('data-zone-edit')) drafting = true;
  const redraw = () => {
    overlay.querySelectorAll('[data-zone-lat]').forEach(c => draw(c, Number(c.dataset.zoneLat), Number(c.dataset.zoneLon), Number(c.dataset.zoneRadius)));
    if (form && draft && drafting) draw(draft, form.elements.latitude.valueAsNumber, form.elements.longitude.valueAsNumber, form.elements.radius_metres.valueAsNumber);
    else if (draft) draft.setAttribute('visibility', 'hidden');
  };
  scaleInput.addEventListener('change', () => {
    scale = Number(scaleInput.value);
    const url = new URL(img.src);
    url.searchParams.set('bbox', [x - 200 * scale, y - 125 * scale, x + 200 * scale, y + 125 * scale].join(','));
    img.src = url.href;
    redraw();
  });
  if (form) {
    redraw();
    form.addEventListener('input', () => { drafting = true; redraw(); });
    form.addEventListener('reset', () => {
      drafting = false;
      redraw();
      form.querySelector('[data-map-notice]').textContent = '';
    });
    map.classList.add('office-building-map-editable');
    map.addEventListener('click', event => {
      const rect = map.getBoundingClientRect();
      if (!rect.width || !rect.height) return;
      const px = x + ((event.clientX - rect.left) / rect.width - .5) * 400 * scale;
      const py = y - ((event.clientY - rect.top) / rect.height - .5) * 250 * scale;
      const lon = px / R / rad;
      const lat = (2 * Math.atan(Math.exp(py / R)) - Math.PI / 2) / rad;
      if (lat < minLat || lat > maxLat || lon < minLon || lon > maxLon) return;
      form.elements.latitude.value = lat.toFixed(7);
      form.elements.longitude.value = lon.toFixed(7);
      drafting = true;
      redraw();
      form.querySelector('[data-map-notice]').textContent = 'Middelpunt geselecteerd. Sla de zone op om deze vast te leggen.';
    });
  }
})();
