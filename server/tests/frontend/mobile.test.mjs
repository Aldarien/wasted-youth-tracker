import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import test from 'node:test';

const css = await readFile(new URL('../../resources/styles/wasted.css', import.meta.url), 'utf8');
const viewsDir = new URL('../../resources/views/', import.meta.url);
const views = (await readdir(viewsDir)).filter((f) => f.endsWith('.twig'));

test('every page template declares a responsive viewport', async () => {
  for (const f of views) {
    const src = await readFile(new URL(f, viewsDir), 'utf8');
    if (!src.includes('<html')) continue;
    assert.match(src, /name="viewport" content="width=device-width, initial-scale=1"/, f);
    assert.match(src, /<!DOCTYPE html>/i, `${f} needs a doctype (no quirks mode)`);
  }
});

test('no inline style attributes in parent UI templates (strict CSP)', async () => {
  for (const f of views.filter((v) => v !== 'report-body.twig' && v !== 'report-email.txt.twig')) {
    const src = await readFile(new URL(f, viewsDir), 'utf8');
    assert.doesNotMatch(src, /\sstyle="/, f);
  }
});

test('tables scroll inside their own box on small screens', () => {
  assert.match(css, /@media \(max-width: 820px\)\s*{[^@]*\.config-table\s*{[^}]*overflow-x: auto/);
});

test('controls and nav links are at least 44px tall', () => {
  assert.match(css, /button,\s*input\[type="submit"\],\s*select,[^{]*{\s*min-height: 44px/);
  assert.match(css, /\.header-links a,[^{]*{[^}]*min-height: 44px/);
});
