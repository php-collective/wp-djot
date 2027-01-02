/**
 * Visual editor: what an edit writes back to the Djot source.
 *
 * Uses the shipped DjotKit and the HTML djot-php renders for the editor.
 */

import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { initVisualEditor } from '../../assets/js/tiptap/visual-editor.js';

describe('Visual editor serialization', () => {
  let container;
  let instance;

  beforeEach(() => {
    container = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    instance?.destroy();
    instance = null;
    container.remove();
  });

  async function load(html, onChange) {
    instance = await initVisualEditor(container, html, onChange);
    return instance.editor;
  }

  const paragraph = '<p data-djot-src="Before" data-djot-plain="Before">Before</p>';

  describe('code blocks', () => {
    const code = '<pre data-djot-src="~~~~ php {1}&#10;old&#10;~~~~"><code class="language-php">old</code></pre>';

    it('keeps the source of an unchanged block', async () => {
      await load(code + paragraph);
      expect(instance.getDjot()).toBe('~~~~ php {1}\nold\n~~~~\n\nBefore');
    });

    it('saves edited code inside the original fence', async () => {
      const editor = await load(code);
      editor.commands.insertContentAt({ from: 1, to: 4 }, 'new');
      expect(instance.getDjot()).toBe('~~~~ php {1}\nnew\n~~~~');
    });

    it('lengthens the fence when the new code contains it', async () => {
      const editor = await load(code);
      editor.commands.insertContentAt({ from: 1, to: 4 }, '~~~~');
      expect(instance.getDjot()).toBe('~~~~~ php {1}\n~~~~\n~~~~~');
    });

    it('returns to the original source after an undo', async () => {
      const editor = await load(code);
      editor.commands.insertContentAt({ from: 1, to: 4 }, 'new');
      editor.commands.undo();
      expect(instance.getDjot()).toBe('~~~~ php {1}\nold\n~~~~');
    });

    it('keeps a code block and a second paragraph inside their list item', async () => {
      await load('<ul><li><p>a</p><p>b</p></li><li><p>c</p>' + code + '</li></ul>');
      expect(instance.getDjot()).toBe('- a\n\n  b\n\n- c\n\n  ~~~~ php {1}\n  old\n  ~~~~');
    });
  });

  describe('formatting without a text change', () => {
    it.each([
      ['toggleBold', '*Before*'],
      ['toggleItalic', '_Before_'],
      ['toggleStrike', '{-Before-}'],
      ['toggleBulletList', '- Before'],
      ['toggleCodeBlock', '```\nBefore\n```'],
    ])('%s', async (command, expected) => {
      const editor = await load(paragraph);
      editor.chain().selectAll()[command]().run();
      expect(instance.getDjot()).toBe(expected);
    });

    it('turns a paragraph into a heading', async () => {
      const editor = await load(paragraph);
      editor.commands.toggleHeading({ level: 2 });
      expect(instance.getDjot()).toBe('## Before');
    });

    it('wraps a run with inner formatting once', async () => {
      const editor = await load('<p data-djot-src="Call _x_ or [y](/z) now" data-djot-plain="Call x or y now">Call <em>x</em> or <a href="/z">y</a> now</p>');
      editor.chain().selectAll().toggleBold().run();
      expect(instance.getDjot()).toBe('*Call _x_ or [y](/z) now*');
    });

    it('keeps the link and the formatting of a code span', async () => {
      const editor = await load('<p data-djot-src="See [`foo`](/help) now" data-djot-plain="See foo now">See <a href="/help"><code>foo</code></a> now</p>');
      editor.chain().setTextSelection({ from: 1, to: 4 }).toggleBold().run();
      expect(instance.getDjot()).toBe('*See* [`foo`](/help) now');
      editor.chain().selectAll().setBold().run();
      expect(instance.getDjot()).toBe('*See [`foo`](/help) now*');
    });

    it('keeps the authored level and the id of a heading', async () => {
      const editor = await load('<h2 data-djot-source-level="1" data-djot-src="# Title {#x}" data-djot-plain="Title">Title </h2>');
      editor.chain().setTextSelection({ from: 1, to: 6 }).toggleBold().run();
      expect(instance.getDjot()).toBe('# *Title* {#x}');
    });

    it('does not repeat the id when a heading is split', async () => {
      const editor = await load('<h2 data-djot-src="## ab {#x}" data-djot-plain="ab">ab</h2>');
      editor.chain().setTextSelection(2).splitBlock().run();
      expect(instance.getDjot()).toBe('## a {#x}\n\n## b');
    });

    it('does not repeat the id when one half of a split heading is the original', async () => {
      const editor = await load('<h1 data-djot-src="# ab {#x}" data-djot-plain="ab">ab</h1>');
      editor.commands.insertContentAt(3, 'cd');
      editor.chain().setTextSelection(3).splitBlock().run();
      expect(instance.getDjot()).toBe('# ab {#x}\n\n# cd');
    });

    it('keeps a class that two headings share', async () => {
      const editor = await load('<h1 data-djot-src="# a {.n}" data-djot-plain="a">a</h1><h1 data-djot-src="# b {.n}" data-djot-plain="b">b</h1>');
      editor.commands.insertContentAt(5, 'c');
      editor.commands.insertContentAt(2, 'c');
      expect(instance.getDjot()).toBe('# ac {.n}\n\n# bc {.n}');
    });

    it.each([
      ['<h2 data-djot-source-level="1" data-djot-src="# T" data-djot-plain="T">T</h2>'],
      ['<p>T</p>'],
      ['<h6 data-djot-source-level="6" data-djot-src="###### T" data-djot-plain="T">T</h6>'],
    ])('saves the heading level picked in the toolbar: %s', async html => {
      const editor = await load(html);
      editor.chain().setTextSelection(1).toggleHeading({ level: 3 }).run();
      expect(instance.getDjot()).toBe('### T');
    });

    it('keeps the link of an automatic link turned into code', async () => {
      const url = 'https://example.com';
      const editor = await load(`<p><a href="${url}" data-djot-autolink="1">${url}</a></p>`);
      editor.chain().selectAll().toggleCode().run();
      expect(instance.getDjot()).toBe('[`' + url + '`](' + url + ')');
    });

    it.each([
      ['https://e.org/a)b', 'https://e.org/a\\)b'],
      ['https://e.org/a_(b)', 'https://e.org/a_(b)'],
      ['https://e.org/?q=a\\)b', 'https://e.org/?q=a\\\\\\)b'],
      ['https://e.org/?q=a\\_`b', 'https://e.org/?q=a\\\\_\\`b'],
    ])('escapes the destination of a link: %s', async (url, destination) => {
      const editor = await load(`<p><a href="${url}" data-djot-autolink="1">${url}</a></p>`);
      editor.chain().selectAll().toggleCode().run();
      expect(instance.getDjot()).toContain('](' + destination + ')');
    });

    it('ignores an invalid authored heading level', async () => {
      const editor = await load('<h2 data-djot-source-level="-1" data-djot-src="## T" data-djot-plain="T">T</h2>');
      editor.commands.insertContentAt(2, 'c');
      expect(instance.getDjot()).toBe('## Tc');
    });

    it('uses braces when the marked text ends in a space', async () => {
      const editor = await load('<p data-djot-src="one two" data-djot-plain="one two">one two</p>');
      editor.chain().setTextSelection({ from: 1, to: 5 }).toggleBold().run();
      expect(instance.getDjot()).toBe('{*one *}two');
    });
  });

  describe('tables', () => {
    it('keeps headers, alignment and separator widths', async () => {
      await load('<table data-djot-col-widths="5,6"><tr><th style="text-align: left;">City</th><th style="text-align: right;">Count</th></tr><tr><td style="text-align: left;">Zürich</td><td style="text-align: right;">3</td></tr></table>');
      expect(instance.getDjot()).toBe('| City | Count |\n|:-----|------:|\n| Zürich | 3 |');
    });

    it('does not invent a header row', async () => {
      await load('<table><tr><td>a</td><td>b</td></tr></table>');
      expect(instance.getDjot()).toBe('| a | b |');
    });

    it('keeps the alignment of a table without a header', async () => {
      await load('<table data-djot-col-widths="3,3"><tr><td style="text-align: center;">a</td><td>b</td></tr></table>');
      expect(instance.getDjot()).toBe('|:---:|---|\n| a | b |');
    });

    it('escapes pipes outside code', async () => {
      await load('<table><tr><td>a | <code>x|y</code></td></tr></table>');
      expect(instance.getDjot()).toBe('| a \\| `x|y` |');
    });

    it('writes merged cells', async () => {
      await load('<table><tr><th>A</th><th>B</th><th>C</th></tr><tr><td rowspan="2">1</td><td colspan="2">2</td></tr><tr><td>3</td><td>4</td></tr></table>');
      expect(instance.getDjot()).toBe('| A | B | C |\n|---|---|---|\n| 1 | 2 | < |\n| ^ | 3 | 4 |');
    });
  });

  it('keeps the alignment below a merged header cell', async () => {
    await load('<table data-djot-col-widths="3,3"><tr><th colspan="2" style="text-align: left;">A</th></tr><tr><td style="text-align: left;">1</td><td style="text-align: right;">2</td></tr></table>');
    expect(instance.getDjot()).toBe('| A | < |\n|:---|---:|\n| 1 | 2 |');
  });

  it('writes a row that is covered completely', async () => {
    await load('<table><tr><td rowspan="2" colspan="2">1</td></tr><tr><td>a</td><td>b</td></tr><tr><td rowspan="2" colspan="2">2</td></tr></table>');
    expect(instance.getDjot()).toBe('| 1 | < |\n| ^ | ^ |\n| a | b |\n| 2 | < |\n| ^ | ^ |');
  });

  it('keeps a completely covered row when a cell is edited', async () => {
    const editor = await load('<table><tr><td rowspan="2" colspan="2">1</td></tr><tr><td>a</td><td>b</td></tr><tr><td rowspan="2" colspan="2">2</td></tr></table>');
    editor.commands.insertContentAt(4, '!');
    expect(instance.getDjot()).toBe('| !1 | < |\n| ^ | ^ |\n| a | b |\n| 2 | < |\n| ^ | ^ |');
  });

  it('keeps the alignment when every row spans the same columns', async () => {
    await load('<table data-djot-col-widths="3,3"><tr><th colspan="2" style="text-align: left;">A</th></tr><tr><td colspan="2" style="text-align: left;">1</td></tr></table>');
    expect(instance.getDjot()).toBe('| A | < |\n|:---|:---|\n| 1 | < |');
  });

  it('keeps two editors apart', async () => {
    await load(paragraph);
    const other = await initVisualEditor(document.createElement('div'), '<p>Other</p>');
    expect(instance.getDjot()).toBe('Before');
    other.destroy();
    expect(instance.getDjot()).toBe('Before');
  });
});
