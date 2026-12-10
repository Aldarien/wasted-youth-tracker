import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/scripts/index.js', import.meta.url), 'utf8');

function load(document, confirm = () => true) {
  const context = { document, confirm };
  vm.createContext(context);
  vm.runInContext(source, context);
  return context;
}

test('setup tolerates pages without the activity table', () => {
  const context = load({ querySelector: () => null });
  assert.doesNotThrow(() => context.setup());
});

test('submitWithUiState preserves the selected user', () => {
  const hiddenInputs = [];
  const form = {
    appendChild(input) {
      hiddenInputs.push(input);
    },
  };
  const context = load({
    querySelector(selector) {
      if (selector === '#idUsers') {
        return { value: 'u1' };
      }
      return null;
    },
    createElement() {
      return {};
    },
  });

  context.submitWithUiState({ type: 'submit', form });

  assert.deepEqual(hiddenInputs, [{ type: 'hidden', name: 'selectedUser', value: 'u1' }]);
});

function tabPage(saved) {
  const store = new Map(saved ? [['wyt.tab', saved]] : []);
  const mk = (tab, selected) => ({
    dataset: { tab }, selected, tabIndex: 0, listeners: {},
    setAttribute(name, value) { if (name === 'aria-selected') this.selected = value === 'true'; },
    addEventListener(name, fn) { this.listeners[name] = fn; },
  });
  const tabs = [mk('devices-panel', true), mk('rules-panel', false), mk('sites-panel', false)];
  const panels = tabs.map((t) => ({ id: t.dataset.tab, hidden: false }));
  const document = {
    querySelectorAll: (s) => (s === '.section-tab' ? tabs : s === '.workspace-panel' ? panels : []),
    querySelector: (s) => (s === '.section-tab[aria-selected="true"]' ? tabs.find((t) => t.selected) || null : null),
  };
  const sessionStorage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) };
  const context = { document, sessionStorage };
  vm.createContext(context);
  vm.runInContext(source, context);
  return { context, tabs, panels, store };
}

test('the tab the parent was on is opened again after a form action reloads the page', () => {
  const { context, panels } = tabPage('rules-panel');
  context.setup();
  assert.deepEqual(panels.map((p) => p.hidden), [true, false, true]);
});

test('an unknown remembered tab falls back to the default one', () => {
  const { context, panels } = tabPage('gone-panel');
  context.setup();
  assert.deepEqual(panels.map((p) => p.hidden), [false, true, true]);
});

test('clicking a tab remembers it for the next page load', () => {
  const { context, tabs, store } = tabPage(null);
  context.setup();
  tabs[2].listeners.click();
  assert.equal(store.get('wyt.tab'), 'sites-panel');
});

test('a child page remembers its tab apart from the console', () => {
  const { context, tabs, store } = tabPage('rules-panel');
  context.location = { pathname: '/children/kevin' };
  context.setup();
  assert.equal(store.get('wyt.tab'), 'rules-panel', 'the console tab is left alone');
  tabs[2].listeners.click();
  assert.equal(store.get('wyt.tab'), 'rules-panel');
  assert.equal(store.get('wyt.tab/children/kevin'), 'sites-panel');
});

function attentionPage() {
  const store = new Map();
  const mkRow = (key) => {
    const button = { hidden: true, listeners: {}, addEventListener(n, fn) { this.listeners[n] = fn; } };
    return { dataset: { dismissKey: key }, hidden: false, button, querySelector: () => button };
  };
  const rows = [mkRow('kevin|Chrome'), mkRow('kevin|limit Total')];
  const section = { hidden: false, querySelectorAll: () => rows.filter((r) => !r.hidden) };
  const document = {
    querySelectorAll: (s) => (s === '.attention-row' ? rows : []),
    querySelector: (s) => (s === '.needs-attention' ? section : null),
  };
  const localStorage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) };
  const context = { document, localStorage };
  vm.createContext(context);
  vm.runInContext(source, context);
  return { context, rows, section, store };
}

test('every needs-attention line gets a Dismiss and hides itself', () => {
  const { context, rows } = attentionPage();
  context.setup();
  assert.deepEqual(rows.map((r) => r.button.hidden), [false, false]);
  rows[1].button.listeners.click();
  assert.deepEqual(rows.map((r) => r.hidden), [false, true]);
});

test('dismissing a second line keeps the first one hidden, and the card goes with the last', () => {
  const { context, rows, section, store } = attentionPage();
  context.setup();
  rows[0].button.listeners.click();
  rows[1].button.listeners.click();
  assert.equal(Object.keys(JSON.parse(store.get('wyt.dismissedAttention'))).length, 2);
  assert.equal(section.hidden, true);
});

function activityPage(saved) {
  const store = new Map(saved ? [['wyt.activity', saved]] : []);
  const box = {
    id: 'activity-7', shown: 0, listeners: {},
    addEventListener(name, fn) { this.listeners[name] = fn; },
    showPopover() { this.shown += 1; },
  };
  const document = {
    querySelector: () => null,
    querySelectorAll: (s) => (s === '.activity-popover' ? [box] : []),
  };
  const sessionStorage = {
    getItem: (k) => store.get(k) ?? null,
    setItem: (k, v) => store.set(k, v),
    removeItem: (k) => store.delete(k),
  };
  const context = { document, sessionStorage };
  vm.createContext(context);
  vm.runInContext(source, context);
  context.setup();
  return { box, store };
}

test('saving in an activity box brings the box back after the page reloads, once', () => {
  const first = activityPage();
  assert.equal(first.box.shown, 0);
  first.box.listeners.submit();
  assert.equal(first.store.get('wyt.activity'), 'activity-7');

  const reloaded = activityPage('activity-7');
  assert.equal(reloaded.box.shown, 1);
  assert.equal(reloaded.store.has('wyt.activity'), false);
});

function devicesPage(saved) {
  const store = new Map(saved ? [['wyt.accounts', saved]] : []);
  const list = {
    id: 'accounts-3', open: false, listeners: {},
    addEventListener(name, fn) { this.listeners[name] = fn; },
  };
  const document = {
    querySelector: () => null,
    querySelectorAll: (s) => (s === 'details.device-accounts' ? [list] : []),
  };
  const sessionStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, v),
    removeItem: (k) => store.delete(k),
  };
  const context = { document, sessionStorage };
  vm.createContext(context);
  vm.runInContext(source, context);
  context.setup();
  return { list, store };
}

test('after deciding on an account its list is open again, once', () => {
  const first = devicesPage();
  assert.equal(first.list.open, false);
  first.list.listeners.submit();
  assert.equal(first.store.get('wyt.accounts'), 'accounts-3');

  const reloaded = devicesPage('accounts-3');
  assert.equal(reloaded.list.open, true);
  assert.equal(reloaded.store.has('wyt.accounts'), false);
});

function builderPage(response) {
  const field = { value: 'typed' };
  const result = { dataset: { failed: 'no preview' }, className: '', textContent: '', innerHTML: '',
    querySelector: () => (result.innerHTML ? { dataset: { pattern: 'built' } } : null) };
  const control = (extra) => ({ listeners: {}, addEventListener(name, fn) { this.listeners[name] = fn; }, ...extra });
  const parts = {
    '.builder-mode': control({ value: 'starts' }),
    '.builder-words': control({ value: 'a, b' }),
    '.builder-whole': control({ checked: true }),
    '.builder-build': control(),
    '.builder-preview': control(),
    '.builder-result': result,
  };
  const builder = {
    querySelector: (s) => parts[s],
    closest: () => ({ querySelector: () => field }),
  };
  const document = {
    querySelector: () => null,
    querySelectorAll: (s) => (s === '.pattern-builder' ? [builder] : []),
  };
  const asked = [];
  const fetch = (url) => {
    asked.push(url);
    return Promise.resolve({ ok: response.status === 200, status: response.status, redirected: false,
      text: () => Promise.resolve(response.body) });
  };
  const context = { document, fetch, URLSearchParams };
  vm.createContext(context);
  vm.runInContext(source, context);
  context.setup();
  return { parts, field, result, asked };
}

test('building a pattern asks with the choices and fills the new pattern field', async () => {
  const page = builderPage({ status: 200, body: '<div></div>' });
  await page.parts['.builder-build'].listeners.click();

  assert.equal(page.asked[0], '/patterns/preview?mode=starts&words=a%2C+b&whole=1');
  assert.equal(page.field.value, 'built');
});

test('a typed pattern can be tried, and a refusal is shown as text', async () => {
  const page = builderPage({ status: 400, body: 'That pattern is not valid: typed' });
  await page.parts['.builder-preview'].listeners.click();

  assert.equal(page.asked[0], '/patterns/preview?regex=typed');
  assert.equal(page.result.textContent, 'That pattern is not valid: typed');
  assert.equal(page.field.value, 'typed');
});


function patternFieldPage(status, body) {
  const message = { hidden: true, textContent: '' };
  const form = { dataset: { invalid: 'Not valid' }, querySelector: () => message };
  const field = {
    value: '*a', validity: '', listeners: {},
    addEventListener(name, fn) { this.listeners[name] = fn; },
    setCustomValidity(text) { this.validity = text; },
    closest: () => form,
  };
  const document = {
    querySelector: () => null,
    querySelectorAll: (s) => (s === '.pattern-row input[name="regex"]' ? [field] : []),
  };
  const asked = [];
  const timers = [];
  const answer = { status, body };
  const fetch = (url) => {
    asked.push(url);
    return Promise.resolve({ status: answer.status, redirected: false, text: () => Promise.resolve(answer.body) });
  };
  const context = {
    document, fetch, URLSearchParams,
    setTimeout: (fn) => timers.push(fn), clearTimeout: (id) => { timers[id - 1] = null; },
  };
  vm.createContext(context);
  vm.runInContext(source, context);
  context.setup();
  const type = async (value) => {
    field.value = value;
    field.listeners.input();
    const due = timers.splice(0).filter(Boolean);
    for (const timer of due) await timer();
  };
  return { field, message, asked, answer, type };
}

test('a pattern is checked while typing; an invalid one is explained and cannot be saved', async () => {
  const page = patternFieldPage(400, 'nothing to repeat');
  await page.type('*a');

  assert.equal(page.asked[0], '/patterns/check?regex=*a');
  assert.equal(page.field.validity, 'Not valid: nothing to repeat');
  assert.equal(page.message.textContent, 'Not valid: nothing to repeat');
  assert.equal(page.message.hidden, false);

  page.answer.status = 204;
  await page.type('a');
  assert.equal(page.field.validity, '');
  assert.equal(page.message.hidden, true);
});
