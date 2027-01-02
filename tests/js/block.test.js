/**
 * The Djot block in Visual mode, run with React and the shipped editor.
 */

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { resolve } from 'node:path';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
vi.setConfig({ testTimeout: 20000, hookTimeout: 20000 });

const WAIT = { timeout: 15000 };

let block;

beforeAll(async () => {
  const passThrough = ({ children }) => React.createElement('div', null, children);
  const components = new Proxy({}, {
    get: (target, name) => (name === 'Button'
      ? ({ children, onClick }) => React.createElement('button', { onClick }, children)
      : passThrough),
  });
  window.wpdjotBlockData = {
    visualEditorMode: 'enabled_default',
    assetsUrl: resolve(process.cwd(), 'assets') + '/',
    version: 'test',
  };
  window.wp = {
    blocks: { registerBlockType: (name, settings) => { block = settings; } },
    data: { useDispatch: () => ({}) },
    components,
    blockEditor: {
      useBlockProps: () => ({}),
      PlainText: ({ value, onChange }) => React.createElement('textarea', { value, onChange: e => onChange(e.target.value) }),
      BlockControls: passThrough,
      InspectorControls: passThrough,
    },
    i18n: { __: text => text },
    element: React,
    apiFetch: vi.fn(async ({ data }) => ({ html: '<p>' + data.content.replace(/\s+/g, ' ') + '</p>' })),
  };
  await import('../../assets/blocks/djot/index.js');
});

describe('Djot block in Visual mode', () => {
  let root;
  let host;
  let content;
  let writes;
  let setContent;

  beforeEach(() => {
    host = document.body.appendChild(document.createElement('div'));
    root = createRoot(host);
    writes = [];
  });

  afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
  });

  async function mount(initial) {
    function Harness() {
      const [value, setValue] = React.useState(initial);
      content = value;
      setContent = setValue;
      return React.createElement(block.edit, {
        attributes: { content: value },
        setAttributes: attributes => {
          writes.push(attributes.content);
          setValue(attributes.content);
        },
      });
    }
    await act(async () => root.render(React.createElement(Harness)));
    await settle();
  }

  async function settle() {
    await vi.waitFor(async () => {
      await act(async () => {});
      expect(host.querySelector('.wpdjot-visual-loading')).toBeNull();
      expect(host.querySelector('.ProseMirror')).not.toBeNull();
    }, WAIT);
  }

  const editor = () => host.querySelector('.ProseMirror').editor;
  const click = label => act(async () => {
    [...host.querySelectorAll('button')].find(b => b.textContent === label).click();
  });

  it('writes a typed change at once', async () => {
    await mount('Before');
    await act(async () => { editor().commands.insertContentAt(7, ' changed'); });
    expect(content).toBe('Before changed');
  });

  it('does not write without an edit', async () => {
    await mount('One\ntwo');
    await act(async () => { editor().commands.setTextSelection(3); });
    await click('Preview');
    await click('Visual');
    await settle();
    await click('Write');
    expect(writes).toEqual([]);
    expect(content).toBe('One\ntwo');
  });

  it('restores the authored source when the edit is undone', async () => {
    await mount('One\ntwo');
    await act(async () => { editor().commands.insertContentAt(1, 'X'); });
    expect(content).toBe('XOne two');
    await act(async () => { editor().commands.undo(); });
    expect(content).toBe('One\ntwo');
  });

  it('keeps the change when Escape leaves Visual mode', async () => {
    await mount('Before');
    await act(async () => { editor().commands.insertContentAt(7, ' changed'); });
    await act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })); });
    expect(host.querySelector('textarea').value).toBe('Before changed');
  });

  it('shows content that an undo of the block editor brings back', async () => {
    await mount('Before');
    await act(async () => { editor().commands.insertContentAt(7, ' changed'); });
    writes = [];
    await act(async () => setContent('Before'));
    await settle();
    expect(editor().getText()).toBe('Before');
    expect(writes).toEqual([]);
  });

  it('lets the block editor undo only when the visual editor has nothing to undo', async () => {
    await mount('Before');
    await act(async () => { editor().commands.insertContentAt(7, ' changed'); });
    const outer = vi.fn();
    host.addEventListener('keydown', outer);
    const undo = () => act(async () => {
      editor().view.dom.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true, cancelable: true }));
    });
    await undo();
    expect(content).toBe('Before');
    expect(outer).not.toHaveBeenCalled();
    await undo();
    expect(outer).toHaveBeenCalledTimes(1);
  });

  it('warns again when the block editor brings back other lossy content', async () => {
    await mount('Before');
    window.wp.apiFetch.mockResolvedValueOnce({ html: '<p>Lost</p>' });
    await act(async () => setContent('Lossy'));
    await vi.waitFor(async () => {
      await act(async () => {});
      expect(host.textContent).toContain('Continue Anyway');
    }, WAIT);
    await click('Continue Anyway');
    window.wp.apiFetch.mockResolvedValueOnce({ html: '<p>Gone</p>' });
    await act(async () => setContent('Other'));
    await vi.waitFor(async () => {
      await act(async () => {});
      expect(host.textContent).toContain('Continue Anyway');
    }, WAIT);
  });

  it('warns when a table separator the parser rejects would change', async () => {
    window.wp.apiFetch.mockResolvedValueOnce({ html: '<table><tr><th>a</th></tr></table>' });
    await act(async () => root.render(null));
    const { edit } = block;
    await act(async () => root.render(React.createElement(edit, { attributes: { content: '| a |\n| --- |' }, setAttributes: () => {} })));
    await vi.waitFor(async () => {
      await act(async () => {});
      expect(host.textContent).toContain('Continue Anyway');
    }, WAIT);
  });
});
