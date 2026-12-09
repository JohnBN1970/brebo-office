(() => {
  'use strict';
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
