'use strict';
// A dependency-free DOM contract test for the shared drawer controller.
// Real browser / FPM / authenticated acceptance is a separate release gate.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../resources/office-theme.js'), 'utf8');
class Element {
  constructor(tagName) {
    this.tagName = tagName; this.children = []; this.attributes = {}; this.events = {};
    this.dataset = {}; this.hidden = false; this.focused = false;
  }
  append(...children) { this.children.push(...children); }
  setAttribute(name, value) { this.attributes[name] = value; }
  addEventListener(name, callback) { this.events[name] = callback; }
  focus() { this.focused = true; }
}
const createFixture = (url, include = true) => {
  const toggle = new Element('button');
  toggle.dataset.officeImproveUrl = url;
  const body = new Element('body');
  const callbacks = {};
  const root = new Element('html');
  const document = {
    readyState: 'complete', documentElement: root, body,
    querySelector: selector => selector === '[data-office-improve-url]' && include ? toggle : null,
    querySelectorAll: () => [], getElementById: () => null,
    addEventListener() {}, createElement: tag => new Element(tag),
  };
  const window = {
    location: { origin: 'https://office-test.brebobv.nl' },
    matchMedia: () => ({ matches: false, addEventListener() {} }),
    addEventListener: (event, fn) => { callbacks[event] = fn; },
    setInterval: (fn, ms) => { assert.equal(ms, 15000); callbacks.tick = fn; return 1; },
    clearInterval: () => { delete callbacks.tick; },
    setTimeout: fn => { callbacks.timeout = fn; return 2; },
    clearTimeout: () => { delete callbacks.timeout; },
  };
  vm.runInNewContext(source, {
    document, window, URL, localStorage: {getItem: () => null, setItem() {}},
    sessionStorage: {getItem: () => null, setItem() {}, removeItem() {}},
  });
  return {toggle, body, callbacks};
};
const validUrl = '/office-test/instellingen/ontwikkelen/opdracht?pane=1&page=deals&context='+'a'.repeat(64);
const fixture = createFixture(validUrl);
const panel = fixture.body.children[0];
assert.ok(panel && panel.hidden);
const [header, frame] = panel.children;
const close = header.children[1];
assert.equal(frame.src, undefined, 'no eager request');
assert.equal(frame.attributes.sandbox, 'allow-forms allow-same-origin');
assert.equal(frame.attributes.referrerpolicy, 'no-referrer');
fixture.toggle.events.click();
assert.equal(panel.hidden, false);
assert.equal(fixture.toggle.attributes['aria-expanded'], 'true');
assert.equal(frame.src, 'https://office-test.brebobv.nl'+validUrl);
const original = frame;
const form = new Element('form');
const doc = new Element('document');
doc.querySelector = () => form;
const statusFrame = {
  listeners: [],
  addEventListener(event, fn, options) {this.listeners.push({fn, once: !!options?.once});},
  removeEventListener(event, fn) {this.listeners = this.listeners.filter(x => x.fn !== fn);},
  fireLoad() {for (const x of [...this.listeners]) {if (x.once) this.removeEventListener('load',x.fn); x.fn();}},
  src: 'https://office-test.brebobv.nl'+validUrl+'&status=1'};
let refreshes = 0;
const statusUrl = statusFrame.src;
Object.defineProperty(statusFrame, 'src', {get: () => statusUrl, set: value => {assert.equal(value,statusUrl); refreshes++;}});
doc.getElementById = id => id === 'office-development-status' ? statusFrame : null;
frame.contentDocument = doc;
const statusDoc = new Element('document');
statusDoc.getElementById = () => true;
statusDoc.querySelectorAll = () => [];
statusFrame.contentDocument = statusDoc;
frame.events.load();
assert.equal(typeof statusDoc.events.keydown, 'function', 'initial status document supports Escape');
form.events.input();
fixture.callbacks.tick();
assert.equal(refreshes, 1, 'status only refreshed while draft remains');
fixture.callbacks.tick();
assert.equal(refreshes, 1, 'no overlapping refresh');
const refreshedDoc = new Element('document');
refreshedDoc.getElementById = () => true;
refreshedDoc.querySelectorAll = () => [];
statusFrame.contentDocument = refreshedDoc;
statusFrame.fireLoad();
assert.equal(typeof refreshedDoc.events.keydown, 'function', 'refreshed status document supports Escape');
let warned = false;
fixture.callbacks.beforeunload({preventDefault: () => { warned = true; }});
assert.ok(warned, 'dirty request warns before navigation');
let prevented = false;
refreshedDoc.events.keydown({key: 'Escape', preventDefault: () => { prevented = true; }, stopPropagation() {}});
assert.ok(prevented && panel.hidden && fixture.toggle.focused);
assert.equal(fixture.callbacks.tick, undefined, 'closed drawer stops polling');
fixture.toggle.events.click();
assert.equal(panel.children[1], original, 'do not remount form or lose draft');
close.events.click();
assert.equal(panel.hidden, true);
form.events.submit();
warned = false;
fixture.callbacks.beforeunload({preventDefault: () => { warned = true; }});
assert.equal(warned, true, 'waiting for save confirmation');
form.dataset.requestDirty = '1';
frame.events.load();
warned = false;
fixture.callbacks.beforeunload({preventDefault: () => { warned = true; }});
assert.equal(warned, true, 'server retained duplicate or validation draft');
form.dataset.requestDirty = '';
frame.events.load();
warned = false;
fixture.callbacks.beforeunload({preventDefault: () => { warned = true; }});
assert.equal(warned, false, 'fresh form after confirmed save');
assert.equal(createFixture('https://example.invalid'+validUrl).body.children.length, 0);
assert.equal(createFixture('/office-test/finance?pane=1&page=deals&context='+'a'.repeat(64)).body.children.length, 0);
assert.equal(createFixture(validUrl, false).body.children.length, 0);
console.log('OFFICE_DEVELOPMENT_PANEL_DOM_CONTRACT=PASS');
