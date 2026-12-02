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
