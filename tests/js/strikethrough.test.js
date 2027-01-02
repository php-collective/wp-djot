/**
 * Strikethrough in the Djot block has to write Djot's deletion, {-text-}.
 * {~text~} is subscript.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest';

let block;
let states;
let cursor;
let content;
let textarea;

const element = (type, props, ...children) => ({ type, props: props || {}, children });

function render() {
  cursor = 0;
  return block.edit({
    attributes: { content },
    setAttributes: attributes => { content = attributes.content; },
  });
}

function find(node, test) {
  if (Array.isArray(node)) {
    return node.map(child => find(child, test)).find(Boolean);
  }
  if (!node?.props) {
    return undefined;
  }
  return test(node) ? node : find(node.children, test);
}

const button = part => find(render(), node => node.props.label?.includes(part)).props;

describe('Strikethrough in the Djot block', () => {
  beforeEach(async () => {
    states = [];
    content = 'one two';
    textarea = document.body.appendChild(document.createElement('textarea'));
    textarea.value = content;
    textarea.setSelectionRange(4, 7);
    window.wpdjotBlockData = {};
    window.scrollTo = () => {};
    window.wp = {
      blocks: { registerBlockType: (name, settings) => { block = settings; } },
      data: { useDispatch: () => ({}) },
      components: new Proxy({}, { get: (target, name) => name }),
      blockEditor: { useBlockProps: () => ({}), PlainText: 'PlainText' },
      i18n: { __: text => text },
      apiFetch: vi.fn(() => Promise.reject(new Error('offline'))),
      element: {
        createElement: element,
        useEffect: () => {},
        useCallback: callback => callback,
        // Every DOM ref leads to the textarea
        useRef: value => ({ current: value ?? { querySelector: () => textarea } }),
        useState: initial => {
          const index = cursor++;
          states[index] ??= { value: initial };
          return [states[index].value, value => { states[index].value = value; }];
        },
      },
    };
    vi.resetModules();
    await import('../../assets/blocks/djot/index.js');
  });

  it('writes a deletion with the toolbar button', () => {
    button('Strikethrough').onClick();
    expect(content).toBe('one {-two-}');
  });

  it('names the same markup in the label', () => {
    expect(button('Strikethrough').label).toBe('Strikethrough ({-text-})');
  });

  it('writes a deletion with Ctrl+Shift+X', () => {
    const { onKeyDown } = find(render(), node => node.props.onKeyDown).props;
    onKeyDown({ key: 'X', ctrlKey: true, shiftKey: true, preventDefault() {}, stopPropagation() {} });
    expect(content).toBe('one {-two-}');
  });

  it('writes a deletion when Markdown is imported without the server', async () => {
    find(render(), node => node.type === 'Button' && String(node.children) === 'Import Markdown').props.onClick();
    const modal = () => find(render(), node => node.type === 'Modal');
    const help = find(modal(), node => node.type === 'p' && String(node.children).startsWith('Converts:'));
    expect(String(help.children)).toContain('~~strike~~ → {-strike-}');

    find(modal(), node => node.props.onChange).props.onChange({ target: { value: 'a ~~b c~~ d' } });
    await vi.waitFor(() => expect(find(modal(), node => node.props.readOnly).props.value).toBe('a {-b c-} d'));
  });

  it('keeps subscript as it is', () => {
    button('Subscript').onClick();
    expect(content).toBe('one ~two~');
  });
});
