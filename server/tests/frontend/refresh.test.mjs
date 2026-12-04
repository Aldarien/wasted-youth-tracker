import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/scripts/index.js', import.meta.url), 'utf8');

function page({ tab = 'history', focused = null, typed = false, closedBox = false, response = {}, nextHtml = 'new' } = {}) {
  const panel = {
    id: tab,
    innerHTML: 'old',
    contains: (element) => element.inPanel === true,
    querySelectorAll: (s) => (s.startsWith('input') && typed ? [{ value: 'x', defaultValue: '', closest: () => (closedBox ? {} : null) }] : []),
  };
  const selected = { dataset: { tab } };
  const timers = [];
  const fetched = [];
  const context = {
    document: {
      hidden: false,
      activeElement: focused,
      querySelector: (s) => (s === '.section-tab[aria-selected="true"]' ? selected : null),
      querySelectorAll: () => [],
      getElementById: (id) => (id === tab ? panel : null),
    },
    location: { href: '/children/kevin', pathname: '/children/kevin' },
    setInterval: (fn, ms) => timers.push(ms),
    fetch: async (url) => {
      fetched.push(url);
      return { ok: true, redirected: false, text: async () => 'page', ...response };
    },
    DOMParser: class {
      parseFromString() {
        return { getElementById: () => ({ innerHTML: nextHtml }) };
      }
    },
  };
  vm.createContext(context);
  vm.runInContext(source, context);
  return { context, panel, timers, fetched };
}

test('setup starts the refresh', () => {
  const { context, timers } = page();
  context.setup();
  assert.deepEqual(timers, [15000]);
});

test('the shown live tab gets the new content', async () => {
  for (const tab of ['dashboard', 'now', 'history']) {
    const { context, panel, fetched } = page({ tab });
    await context.refreshLivePanel();
    assert.equal(panel.innerHTML, 'new', tab);
    assert.deepEqual(fetched, ['/children/kevin']);
  }
});

test('other tabs, a field in use and typed text are left alone', async () => {
  for (const options of [{ tab: 'limits' }, { focused: { tagName: 'SELECT', inPanel: true } }, { typed: true }]) {
    const { context, panel, fetched } = page(options);
    await context.refreshLivePanel();
    assert.equal(panel.innerHTML, 'old');
    assert.equal(fetched.length, 0);
  }
});

test('a clicked tab or button does not stop the refresh', async () => {
  for (const focused of [{ tagName: 'BUTTON' }, { tagName: 'BUTTON', inPanel: true }]) {
    const { context, panel } = page({ focused });
    await context.refreshLivePanel();
    assert.equal(panel.innerHTML, 'new');
  }
});

test('text left in a closed sort box does not stop the refresh', async () => {
  const { context, panel } = page({ typed: true, closedBox: true });
  await context.refreshLivePanel();
  assert.equal(panel.innerHTML, 'new');
});

test('an expired session or an error leaves the page as it is', async () => {
  for (const response of [{ redirected: true }, { ok: false }, { text: async () => { throw new Error('gone'); } }]) {
    const { context, panel } = page({ response });
    await context.refreshLivePanel();
    assert.equal(panel.innerHTML, 'old');
  }
});
