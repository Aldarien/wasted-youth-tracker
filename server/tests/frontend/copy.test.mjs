import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../../resources/scripts/copy.js', import.meta.url), 'utf8');

function load() {
  const context = { setTimeout: () => 0 };
  vm.createContext(context);
  vm.runInContext(source, context);
  return context;
}

function page(text) {
  const button = {
    hidden: true,
    innerHTML: '<svg></svg>',
    // As in a browser: writing text replaces whatever markup the button had.
    get textContent() { return this.innerHTML.replace(/<[^>]*>/g, ''); },
    set textContent(value) { this.innerHTML = value; },
    handlers: {},
    attributes: { 'data-copy-target': 'token' },
    getAttribute(name) { return this.attributes[name] ?? null; },
    addEventListener(name, fn) { this.handlers[name] = fn; },
  };
  const doc = {
    querySelectorAll: () => [button],
    getElementById: () => ({ textContent: '  ' + text + '\n' }),
  };
  return { button, doc };
}

test('a copy button is shown and copies the trimmed text through the clipboard API', async () => {
  const { button, doc } = page('abc-123');
  let copied = null;
  load().setupCopyButtons(doc, { clipboard: { writeText: async (t) => { copied = t; } } });
  assert.equal(button.hidden, false);
  button.handlers.click();
  await new Promise((r) => setImmediate(r));
  assert.equal(copied, 'abc-123');
  assert.equal(button.textContent, 'Copied');
});

test('without the clipboard API the text is copied with a selection', async () => {
  const { button, doc } = page('http://server');
  const area = { setAttribute() {}, style: {}, select() {} };
  let copied = null;
  doc.createElement = () => area;
  doc.body = { appendChild(a) { copied = a.value; }, removeChild() {} };
  doc.execCommand = () => true;
  load().setupCopyButtons(doc, {});
  button.handlers.click();
  await new Promise((r) => setImmediate(r));
  assert.equal(copied, 'http://server');
  assert.equal(button.textContent, 'Copied');
});

test('a failed copy tells the user to copy by hand', async () => {
  const { button, doc } = page('x');
  load().setupCopyButtons(doc, { clipboard: { writeText: async () => { throw new Error('denied'); } } });
  button.handlers.click();
  await new Promise((r) => setImmediate(r));
  assert.equal(button.textContent, 'Select and copy by hand');
});

test('the feedback is taken from the button, so it can be translated', async () => {
  const { button, doc } = page('x');
  button.attributes['data-copied'] = 'Copiado';
  load().setupCopyButtons(doc, { clipboard: { writeText: async () => {} } });
  button.handlers.click();
  await new Promise((r) => setImmediate(r));
  assert.equal(button.textContent, 'Copiado');
});

test('the icon comes back after the feedback', async () => {
  const { button, doc } = page('x');
  let restore = null;
  const context = { setTimeout: (fn) => { restore = fn; } };
  vm.createContext(context);
  vm.runInContext(source, context);
  context.setupCopyButtons(doc, { clipboard: { writeText: async () => {} } });
  button.handlers.click();
  await new Promise((r) => setImmediate(r));
  assert.equal(button.innerHTML, 'Copied');
  restore();
  assert.equal(button.innerHTML, '<svg></svg>');
});

test('a button whose target is missing stays hidden', () => {
  const { button, doc } = page('x');
  doc.getElementById = () => null;
  load().setupCopyButtons(doc, {});
  assert.equal(button.hidden, true);
});
