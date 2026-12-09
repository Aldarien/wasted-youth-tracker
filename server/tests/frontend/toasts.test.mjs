import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/scripts/toasts.js', import.meta.url), 'utf8');

function load() {
  const context = {};
  vm.createContext(context);
  vm.runInContext(source, context);
  return context;
}

function toast(id) {
  const close = { hidden: true, listeners: {}, addEventListener(n, fn) { this.listeners[n] = fn; } };
  return {
    hidden: false, close,
    getAttribute: () => id,
    querySelector: () => close,
  };
}

function storage(initial) {
  const data = new Map(initial ? [['wyt.dismissedAlerts', initial]] : []);
  return { data, getItem: (k) => data.get(k) ?? null, setItem: (k, v) => data.set(k, v) };
}

test('close buttons are shown and hiding a toast is remembered', () => {
  const a = toast(1);
  const b = toast(2);
  const s = storage(null);
  load().setupToasts({ querySelectorAll: () => [a, b] }, s);
  assert.equal(a.close.hidden, false);
  a.close.listeners.click();
  assert.equal(a.hidden, true);
  assert.equal(b.hidden, false);
  assert.equal(s.data.get('wyt.dismissedAlerts'), '["1"]');
});

test('a toast hidden before the reload stays hidden', () => {
  const a = toast(1);
  const b = toast(2);
  load().setupToasts({ querySelectorAll: () => [a, b] }, storage('["1"]'));
  assert.equal(a.hidden, true);
  assert.equal(b.hidden, false);
});

test('broken or missing storage never hides a toast', () => {
  const a = toast(3);
  load().setupToasts({ querySelectorAll: () => [a] }, storage('{not json'));
  assert.equal(a.hidden, false);
  const b = toast(4);
  load().setupToasts({ querySelectorAll: () => [b] }, null);
  assert.equal(b.hidden, false);
  assert.equal(b.close.hidden, false);
});

function element(html) {
  return { innerHTML: html, focused: false, contains(other) { return other === this.focusTarget; } };
}

function page({ banner, list, active = null, hidden = false } = {}) {
  const counts = [{ textContent: '' }, { textContent: '' }];
  const elements = { 'alerts-live': banner, 'open-alerts': list };
  return {
    counts, hidden, activeElement: active,
    getElementById: (id) => elements[id] ?? null,
    querySelectorAll: (selector) => (selector === '.alert-count' ? counts : []),
  };
}

test('new alerts replace the banner and the list and update the counts in the header', () => {
  const banner = element('');
  const list = element('<p>No open alerts.</p>');
  const doc = page({ banner, list });
  load().applyAlertUpdate(doc, { count: 2, banner: '<div class="toast"></div>', list: '<table></table>' });
  assert.equal(banner.innerHTML, '<div class="toast"></div>');
  assert.equal(list.innerHTML, '<table></table>');
  assert.deepEqual(doc.counts.map((c) => c.textContent), [' (2)', ' (2)']);
});

test('no open alerts empties the counts', () => {
  const doc = page({ banner: element('x'), list: null });
  load().applyAlertUpdate(doc, { count: 0, banner: '', list: '' });
  assert.deepEqual(doc.counts.map((c) => c.textContent), ['', '']);
});

test('the list is left alone while a button or field in it has the focus', () => {
  const list = element('<table>old</table>');
  const focused = {};
  list.focusTarget = focused;
  const banner = element('');
  const doc = page({ banner, list, active: focused });
  load().applyAlertUpdate(doc, { count: 1, banner: '<div class="toast"></div>', list: '<table>new</table>' });
  assert.equal(list.innerHTML, '<table>old</table>');
  assert.equal(banner.innerHTML, '<div class="toast"></div>');
});

test('a toast of the new banner that was hidden before stays hidden', () => {
  const doc = page({ banner: element('') });
  const hiddenToast = toast(7);
  doc.querySelectorAll = (selector) => (selector === '.alert-count' ? [] : [hiddenToast]);
  load().applyAlertUpdate(doc, { count: 1, banner: '<div></div>', list: '' }, storage('["7"]'));
  assert.equal(hiddenToast.hidden, true);
});

test('the page is asked for the alerts and what it answers is put in place', async () => {
  const banner = element('');
  const doc = page({ banner });
  const asked = [];
  const answer = { ok: true, redirected: false, json: async () => ({ count: 1, banner: '<b></b>', list: '' }) };
  await load().refreshAlerts(doc, (url) => { asked.push(url); return Promise.resolve(answer); });
  assert.deepEqual(asked, ['/alerts/live']);
  assert.equal(banner.innerHTML, '<b></b>');
});

test('an expired session, an error or no connection leaves the page as it is', async () => {
  const banner = element('keep');
  const doc = page({ banner });
  const context = load();
  await context.refreshAlerts(doc, () => Promise.resolve({ ok: true, redirected: true, json: async () => ({ count: 1, banner: 'login', list: '' }) }));
  await context.refreshAlerts(doc, () => Promise.resolve({ ok: false, redirected: false, json: async () => ({}) }));
  await context.refreshAlerts(doc, () => Promise.reject(new Error('offline')));
  assert.equal(banner.innerHTML, 'keep');
});

test('a hidden tab does not ask', async () => {
  const doc = page({ banner: element(''), hidden: true });
  let asked = 0;
  await load().refreshAlerts(doc, () => { asked++; return Promise.resolve({}); });
  assert.equal(asked, 0);
});
