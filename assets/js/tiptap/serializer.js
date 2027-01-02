/**
 * Djot Serializer for Tiptap/ProseMirror
 *
 * Converts a Tiptap/ProseMirror JSON document to Djot markup.
 *
 * @example
 * ```js
 * import { serializeToDjot } from 'djot-grammars/tiptap'
 *
 * const editor = new Editor({ ... })
 *
 * // Get Djot output
 * const djotText = serializeToDjot(editor.getJSON())
 * ```
 */

/**
 * Serialize a Tiptap/ProseMirror JSON document to Djot markup
 *
 * @param {Object} doc - The document JSON from editor.getJSON()
 * @param {Set<string>|null} loadedBlocks - JSON of each block that carried its source when loaded.
 *   Blocks missing from it were edited, so their stored source is not reused.
 * @returns {string} Djot markup
 */
export function serializeToDjot(doc, loadedBlocks = null) {
    let output = '';
    // Ids of the headings written so far or kept as authored
    const headingIds = new Set();

    function serializeNode(node, depth = 0) {
        if (!node) return;

        switch (node.type) {
            case 'doc':
                collectKeptHeadingIds(node);
                (node.content || []).forEach((child, i) => {
                    serializeNode(child, depth);
                    // Add blank line between all blocks to keep them separate
                    if (i < (node.content || []).length - 1) {
                        output += '\n';
                    }
                });
                break;

            case 'djotFrontmatter':
                if (node.attrs?.djotSrc) {
                    output += node.attrs.djotSrc;
                    if (!node.attrs.djotSrc.endsWith('\n')) {
                        output += '\n';
                    }
                }
                break;

            case 'paragraph':
                if (canUseRoundTripSource(node)) {
                    output += ensureTrailingNewline(node.attrs.djotSrc);
                    break;
                }
                output += serializeInline(node.content) + '\n';
                break;

            case 'heading':
                if (canUseRoundTripSource(node)) {
                    output += ensureTrailingNewline(node.attrs.djotSrc);
                    break;
                }
                const authored = node.attrs?.djotLevel;
                const level = authored?.rendered === node.attrs?.level ? authored.source : node.attrs?.level || 1;
                const trailing = trailingAttributes(node);
                const id = headingId(trailing);
                output += '#'.repeat(level) + ' ' + serializeInline(node.content).trimEnd();
                // Both halves of a split heading carry the source
                if (trailing && !headingIds.has(id)) {
                    output += ' ' + trailing;
                }
                if (id) {
                    headingIds.add(id);
                }
                output += '\n';
                break;

            case 'bulletList':
            case 'orderedList':
            case 'taskList':
                // Check if list is "loose" - only from the parsed attribute
                // Having nested lists does NOT make a list loose in Djot
                const isLoose = node.attrs?.loose || false;
                let num = node.attrs?.start || 1;
                (node.content || []).forEach((item, i) => {
                    const indent = '  '.repeat(depth);
                    if (node.type === 'bulletList') {
                        output += indent + '- ';
                    } else if (node.type === 'orderedList') {
                        output += indent + num + '. ';
                        num++;
                    } else if (node.type === 'taskList') {
                        const checked = item.attrs?.checked ? 'x' : ' ';
                        output += indent + '- [' + checked + '] ';
                    }
                    serializeListItem(item, depth);
                    // Add blank line between items in loose lists
                    if (isLoose && i < (node.content || []).length - 1) {
                        output += '\n';
                    }
                });
                break;

            case 'blockquote':
                // Serialize each child block with proper blank line separation
                (node.content || []).forEach((child, i) => {
                    const childText = serializeNodeToString(child);
                    // Prefix each line with >
                    childText.split('\n').forEach(line => {
                        output += '> ' + line + '\n';
                    });
                    // Add blank line between blocks (> followed by empty line)
                    if (i < (node.content || []).length - 1) {
                        output += '>\n';
                    }
                });
                break;

            case 'codeBlock':
                // If we have the original Djot source, use it (for round-trip support)
                if (node.attrs?.djotSrc && isUnchanged(node)) {
                    output += ensureTrailingNewline(node.attrs.djotSrc);
                } else {
                    const codeContent = plainText(node.content);
                    const opener = (node.attrs?.djotSrc || '').match(/^(`{3,}|~{3,})(.*)/);
                    // Use languageRaw (with Torchlight options) if available, otherwise language
                    const info = opener ? opener[2] : String(node.attrs?.languageRaw || node.attrs?.language || '');
                    const fence = opener
                        ? findSafeCodeFence(codeContent, opener[1].length, opener[1][0])
                        : findSafeCodeFence(codeContent);
                    output += fence + info + '\n';
                    output += codeContent + '\n';
                    output += fence + '\n';
                }
                break;

            case 'djotMermaid':
                // Mermaid diagrams - use djotSrc if available
                if (node.attrs?.djotSrc) {
                    output += node.attrs.djotSrc;
                    if (!node.attrs.djotSrc.endsWith('\n')) {
                        output += '\n';
                    }
                } else {
                    output += '```mermaid\n';
                    output += (node.content || []).map(c => c.text || '').join('') + '\n';
                    output += '```\n';
                }
                break;

            case 'djotEmbed':
                // Output the original Djot source directly
                if (node.attrs?.djotSrc) {
                    output += node.attrs.djotSrc + '\n';
                }
                break;

            case 'horizontalRule':
                output += '---\n';
                break;

            case 'hardBreak':
                output += '\\\n';
                break;

            case 'image':
                const imgAlt = node.attrs?.alt || '';
                const imgSrc = node.attrs?.src || '';
                output += '![' + imgAlt + '](' + imgSrc + ')\n';
                break;

            case 'table':
                serializeTable(node);
                break;

            case 'definitionList':
                serializeDefinitionList(node);
                break;

            case 'djotDiv':
                const divClass = node.attrs?.class || '';
                output += ':::' + (divClass ? ' ' + divClass : '') + '\n';
                // Serialize children with blank line separation (like doc level)
                (node.content || []).forEach((child, i) => {
                    serializeNode(child, depth);
                    // Add blank line between all blocks to keep them separate
                    if (i < (node.content || []).length - 1) {
                        output += '\n';
                    }
                });
                output += ':::\n';
                break;

            case 'djotCodeGroup':
                // If we have the original source, use it
                if (node.attrs?.djotSrc) {
                    output += node.attrs.djotSrc + '\n';
                } else {
                    // Try to reconstruct from HTML
                    output += serializeCodeGroupFromHtml(node.attrs?.htmlContent || '');
                }
                break;

            case 'djotTabs':
                // If we have the original source, use it
                if (node.attrs?.djotSrc) {
                    output += node.attrs.djotSrc + '\n';
                } else {
                    // Try to reconstruct from HTML
                    output += serializeTabsFromHtml(node.attrs?.htmlContent || '');
                }
                break;

            default:
                // Log unknown node types for debugging
                console.warn('Serializer: Unknown node type:', node.type, node);
                // Try to serialize children if present
                if (node.content) {
                    (node.content || []).forEach(child => serializeNode(child, depth));
                }
                break;
        }
    }

    /**
     * The trailing {#id} of a heading, which is not part of its editable text
     */
    function trailingAttributes(heading) {
        return (heading.attrs?.djotSrc || '').match(/^#.*\s(\{[^{}]*\})\s*$/)?.[1] || '';
    }

    function headingId(attributes) {
        return attributes.match(/#([^\s}]+)/)?.[1];
    }

    function collectKeptHeadingIds(node) {
        if (node.type === 'heading' && canUseRoundTripSource(node)) {
            const id = headingId(trailingAttributes(node));
            if (id) {
                headingIds.add(id);
            }
        }
        (node.content || []).forEach(collectKeptHeadingIds);
    }

    function serializeTable(table) {
        const rows = table.content || [];
        if (rows.length === 0) return;

        // Dashes per column of the original separator
        const colWidths = table.attrs?.colWidths || [];
        const lines = layoutTable(rows);

        // A merged cell knows only the alignment of its first column, so the others come from the rows below
        let below = [];
        for (let i = lines.length - 1; i >= 0; i--) {
            const { alignments, isHeader, spanAlignments } = lines[i];
            below = lines[i].texts.map((text, column) => (column in alignments ? alignments[column] : below[column]));
            lines[i].alignments = below.map((align, column) => (align === undefined ? spanAlignments[column] : align));
            if (isHeader) {
                below = [];
            }
        }

        lines.forEach(({ texts, alignments, isHeader }, rowIndex) => {
            // A space before the dashes would turn the separator into a data row
            const separator = '|' + texts.map((text, i) => {
                const align = alignments[i];
                return (align === 'left' || align === 'center' ? ':' : '')
                    + '-'.repeat(Math.max(1, colWidths[i] || 3))
                    + (align === 'right' || align === 'center' ? ':' : '');
            }).join('|') + '|\n';

            // Without a header row, a leading separator carries the alignment
            if (rowIndex === 0 && !isHeader && alignments.some(Boolean)) {
                output += separator;
            }
            output += '| ' + texts.join(' | ') + ' |\n';
            if (isHeader) {
                output += separator;
            }
        });
    }

    /**
     * Lay the cells out on a grid, with `<` and `^` for the columns a merged cell covers
     */
    function layoutTable(rows) {
        const lines = [];
        // Rows still covered by a cell above, per column
        const spanned = [];
        // Alignment of the cell that fills or covers the column
        const spanAlignments = [];
        rows.forEach(row => {
            const cells = row.content || [];
            const texts = [];
            const alignments = [];
            const fillSpanned = () => {
                while (spanned[texts.length] > 0) {
                    spanned[texts.length]--;
                    texts.push('^');
                }
            };

            cells.forEach(cell => {
                fillSpanned();
                const column = texts.length;
                const colspan = cell.attrs?.colspan || 1;
                alignments[column] = cell.attrs?.align || null;
                texts.push(serializeCell(cell), ...Array(colspan - 1).fill('<'));
                for (let i = column; i < column + colspan; i++) {
                    spanned[i] = (cell.attrs?.rowspan || 1) - 1;
                    spanAlignments[i] = alignments[column];
                }
            });
            fillSpanned();
            lines.push({
                texts,
                alignments,
                spanAlignments: [...spanAlignments],
                isHeader: cells.length > 0 && cells.every(cell => cell.type === 'tableHeader'),
            });
        });

        return lines;
    }

    function serializeCell(cell) {
        return (cell.content || [])
            .map(block => serializeInline(block.content, true))
            .join(' ')
            .replace(/\\?\n/g, ' ');
    }

    function serializeDefinitionList(dl) {
        const children = dl.content || [];
        let afterDescription = false;
        children.forEach(child => {
            if (child.type === 'definitionTerm') {
                // Add blank line before term if we just finished a description
                if (afterDescription) {
                    output += '\n';
                }
                output += ': ' + serializeInline(child.content) + '\n';
                afterDescription = false;
            } else if (child.type === 'definitionDescription') {
                output += '\n';
                (child.content || []).forEach(block => {
                    if (block.type === 'paragraph') {
                        output += '  ' + serializeInline(block.content) + '\n';
                    } else {
                        // For other block types, serialize with indentation
                        const blockText = serializeNodeToString(block);
                        blockText.split('\n').filter(l => l).forEach(line => {
                            output += '  ' + line + '\n';
                        });
                    }
                });
                afterDescription = true;
            }
        });
    }

    function serializeNodeToString(node) {
        const oldOutput = output;
        output = '';
        serializeNode(node);
        const result = output;
        output = oldOutput;
        return result.trim();
    }

    function serializeListItem(item, depth) {
        const content = item.content || [];
        content.forEach((child, i) => {
            if (child.type === 'paragraph' && i === 0) {
                output += serializeInline(child.content) + '\n';
                // Check what follows this paragraph
                const nextChild = content[i + 1];
                if (nextChild) {
                    // Always add blank line before nested list (required by Djot syntax)
                    // This doesn't make it loose since the following content is a list marker
                    output += '\n';
                }
            } else if (['bulletList', 'orderedList', 'taskList'].includes(child.type)) {
                serializeNode(child, depth + 1);
                // Add blank line after nested list if followed by more content
                if (i < content.length - 1) {
                    output += '\n';
                }
            } else {
                // Any further block has to be indented to stay inside the item
                const indent = '  '.repeat(depth + 1);
                serializeNodeToString(child).split('\n').forEach(line => {
                    output += (line ? indent + line : '') + '\n';
                });
                if (i < content.length - 1) {
                    output += '\n';
                }
            }
        });
    }

    function serializeInline(content, inTable = false) {
        return serializeMarked((content || []).map(node => ({ node, marks: inlineMarks(node) })), inTable);
    }

    /**
     * Wrap each run of nodes that share a mark once, widest run outermost.
     */
    function serializeMarked(items, inTable) {
        let result = '';
        let i = 0;

        while (i < items.length) {
            let widest = null;
            let end = i;
            items[i].marks.forEach(mark => {
                let j = i + 1;
                while (j < items.length && items[j].marks.some(m => m.key === mark.key)) {
                    j++;
                }
                if (j > end) {
                    end = j;
                    widest = mark;
                }
            });

            if (!widest) {
                result += serializeInlineNode(items[i].node, inTable);
                i++;
                continue;
            }

            const run = items.slice(i, end).map(({ node, marks }) => ({
                node,
                marks: marks.filter(m => m.key !== widest.key),
            }));
            result += widest.wrap(serializeMarked(run, inTable), plainText(run.map(item => item.node)));
            i = end;
        }

        return result;
    }

    function serializeInlineNode(node, inTable) {
        if (node.type === 'text') {
            const text = node.text || '';
            const marks = node.marks || [];
            if (marks.some(m => m.type === 'code')) {
                return serializeCode(text);
            }
            if (isAutolink(node)) {
                return '<' + text + '>';
            }
            return inTable ? text.replace(/\|/g, '\\|') : text;
        }
        if (node.type === 'hardBreak') {
            return '\\\n';
        }
        if (node.type === 'image') {
            return '![' + (node.attrs?.alt || '') + '](' + (node.attrs?.src || '') + ')';
        }
        if (node.type === 'djotFootnote') {
            return '[^' + (node.attrs?.label || 'note') + ']';
        }
        return '';
    }

    function serializeCode(text) {
        const fence = '`'.repeat(longestRun(text, '`') + 1);
        const pad = text.startsWith('`') || text.endsWith('`') ? ' ' : '';
        return fence + pad + text + pad + fence;
    }

    function isAutolink(node) {
        const link = (node.marks || []).find(m => m.type === 'link');
        return Boolean(link?.attrs?.djotAutolink) && node.text === link.attrs.href
            && !node.marks.some(m => m.type === 'code');
    }

    /**
     * The marks of a node that wrap its text, outermost first.
     */
    function inlineMarks(node) {
        const marks = node.marks || [];
        const find = type => marks.find(m => m.type === type);
        const result = [];
        const add = (key, wrap) => result.push({ key, wrap });

        const dfn = find('djotDefinition');
        const abbr = find('djotAbbreviation');
        const abbrTitle = abbr?.attrs?.title || '';
        if (dfn || abbrTitle) {
            const attrs = [];
            if (dfn) attrs.push(dfn.attrs?.title ? 'dfn="' + dfn.attrs.title + '"' : 'dfn');
            if (abbrTitle) attrs.push('abbr="' + abbrTitle + '"');
            add('semantic ' + attrs.join(' '), t => '[' + t + ']{' + attrs.join(' ') + '}');
        }

        if (find('djotKbd')) {
            add('kbd', t => '[' + t + ']{kbd}');
        }

        const span = find('djotSpan');
        if (span) {
            const className = span.attrs?.class || 'class';
            add('span ' + className, t => '[' + t + ']{.' + className + '}');
        }

        // Heading references take precedence over regular links
        const headingRef = find('djotHeadingRef');
        const link = find('link');
        if (headingRef) {
            const ref = headingRef.attrs?.headingRef || '';
            // If display text differs from heading, use [[Heading|display]] syntax
            add('ref ' + ref, (t, plain) => (ref && ref !== plain ? '[[' + ref + '|' + t + ']]' : '[[' + (ref || t) + ']]'));
        } else if (link && !isAutolink(node)) {
            add('link ' + link.attrs?.href, t => '[' + t + '](' + linkDestination(link.attrs?.href) + ')');
        }

        if (find('bold')) add('bold', t => delimit('*', t));
        if (find('italic')) add('italic', t => delimit('_', t));
        if (find('highlight')) add('highlight', t => '{=' + t + '=}');
        // <del> is parsed as the strike mark of Tiptap
        if (find('djotDelete') || find('strike')) add('delete', t => '{-' + t + '-}');
        if (find('djotInsert')) add('insert', t => '{+' + t + '+}');
        if (find('superscript')) add('superscript', t => delimit('^', t));
        if (find('subscript')) add('subscript', t => delimit('~', t));

        return result;
    }

    /**
     * A backslash escapes, a backtick starts code, and an unmatched parenthesis ends the destination early.
     */
    function linkDestination(href) {
        let depth = 0;
        for (const char of String(href)) {
            depth += char === '(' ? 1 : char === ')' ? -1 : 0;
            if (depth < 0) break;
        }
        return String(href).replace(depth === 0 ? /[\\`]/g : /[\\`()]/g, '\\$&');
    }

    /**
     * A bare delimiter next to whitespace is literal text, the braced form is not.
     */
    function delimit(char, text) {
        return /^\s|\s$/.test(text) ? '{' + char + text + char + '}' : char + text + char;
    }

    function isUnchanged(node) {
        return !loadedBlocks || loadedBlocks.has(JSON.stringify(node));
    }

    function canUseRoundTripSource(node) {
        if (!node.attrs?.djotSrc || !node.attrs?.djotPlain) {
            return false;
        }

        return isUnchanged(node) && plainText(node.content) === node.attrs.djotPlain;
    }

    function ensureTrailingNewline(value) {
        return value.endsWith('\n') ? value : value + '\n';
    }

    function plainText(content) {
        return (content || []).map(node => {
            if (node.type === 'text') {
                return node.text || '';
            }
            if (node.type === 'hardBreak') {
                return '\n';
            }
            if (node.content) {
                return plainText(node.content);
            }
            return '';
        }).join('');
    }

    /**
     * Reconstruct code-group Djot from HTML
     * HTML structure: <div class="code-group"><input><label>Tab</label>...<div class="code-group-panel"><pre><code>...</code></pre></div>...
     */
    function serializeCodeGroupFromHtml(html) {
        if (!html) return '';

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const container = doc.querySelector('.code-group');
        if (!container) return html; // Fallback to raw HTML

        let result = '::: code-group\n';

        // Get tab labels
        const labels = container.querySelectorAll('label.code-group-label');
        const panels = container.querySelectorAll('.code-group-panel');

        panels.forEach((panel, i) => {
            const pre = panel.querySelector('pre');
            const code = panel.querySelector('code');
            if (!code) return;

            // Get language from class
            const langMatch = (code.className || '').match(/language-(\w+)/);
            const lang = langMatch ? langMatch[1] : '';

            // Get tab label
            const tabLabel = labels[i] ? labels[i].textContent.trim() : '';

            // Get code content and find safe fence
            const codeContent = (code.textContent || '').trim();
            const fence = findSafeCodeFence(codeContent);

            // Build code fence with safe marker
            result += fence + ' ' + lang;
            if (tabLabel) {
                result += ' [' + tabLabel + ']';
            }
            result += '\n';
            result += codeContent + '\n';
            result += fence + '\n\n';
        });

        // Remove trailing blank line before closing
        result = result.trimEnd() + '\n';
        result += ':::\n';
        return result;
    }

    /**
     * Convert HTML element to Djot markup
     */
    function htmlElementToDjot(element, indent = '') {
        let result = '';

        for (const child of element.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                const text = child.textContent.trim();
                if (text) {
                    result += indent + text + '\n';
                }
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                const tag = child.tagName.toLowerCase();

                if (tag === 'p') {
                    result += indent + (child.textContent || '').trim() + '\n\n';
                } else if (tag === 'h1' || tag === 'h2' || tag === 'h3' || tag === 'h4' || tag === 'h5' || tag === 'h6') {
                    const level = parseInt(tag.charAt(1));
                    result += indent + '#'.repeat(level) + ' ' + (child.textContent || '').trim() + '\n\n';
                } else if (tag === 'ul') {
                    for (const li of child.querySelectorAll(':scope > li')) {
                        result += indent + '- ' + (li.textContent || '').trim() + '\n';
                    }
                    result += '\n';
                } else if (tag === 'ol') {
                    let num = 1;
                    for (const li of child.querySelectorAll(':scope > li')) {
                        result += indent + num + '. ' + (li.textContent || '').trim() + '\n';
                        num++;
                    }
                    result += '\n';
                } else if (tag === 'table') {
                    const rows = child.querySelectorAll('tr');
                    // First pass: collect all cell texts and find max widths
                    const allRowTexts = [];
                    const colWidths = [];
                    rows.forEach(row => {
                        const cells = row.querySelectorAll('th, td');
                        const cellTexts = Array.from(cells).map((c, colIndex) => {
                            let cellContent = '';
                            for (const node of c.childNodes) {
                                if (node.nodeType === Node.TEXT_NODE) {
                                    cellContent += node.textContent;
                                } else if (node.nodeType === Node.ELEMENT_NODE) {
                                    const nodeName = node.tagName.toLowerCase();
                                    if (nodeName === 'code') {
                                        cellContent += '`' + node.textContent + '`';
                                    } else if (nodeName === 'strong' || nodeName === 'b') {
                                        cellContent += '*' + node.textContent + '*';
                                    } else if (nodeName === 'em' || nodeName === 'i') {
                                        cellContent += '_' + node.textContent + '_';
                                    } else {
                                        cellContent += node.textContent;
                                    }
                                }
                            }
                            const text = cellContent.trim();
                            colWidths[colIndex] = Math.max(colWidths[colIndex] || 3, text.length);
                            return text;
                        });
                        allRowTexts.push(cellTexts);
                    });
                    // Second pass: output with correct separator widths
                    allRowTexts.forEach((cellTexts, rowIndex) => {
                        result += indent + '| ' + cellTexts.join(' | ') + ' |\n';
                        if (rowIndex === 0) {
                            const separator = colWidths.map(() => '---').join('|');
                            result += indent + '|' + separator + '|\n';
                        }
                    });
                    result += '\n';
                } else if (tag === 'pre') {
                    const code = child.querySelector('code');
                    const langMatch = code ? (code.className || '').match(/language-(\w+)/) : null;
                    const lang = langMatch ? langMatch[1] : '';
                    // Get code content, preserving newlines
                    const codeEl = code || child;
                    // Check for line spans (Torchlight format)
                    const lineSpans = codeEl.querySelectorAll('.line');
                    let codeContent;
                    if (lineSpans.length > 0) {
                        // Extract text from each line span
                        codeContent = Array.from(lineSpans).map(span => span.textContent).join('\n');
                    } else {
                        // Use textContent directly - it preserves newlines
                        codeContent = codeEl.textContent || '';
                    }
                    // Use safe fence that doesn't conflict with content backticks
                    const fence = findSafeCodeFence(codeContent);
                    result += indent + fence + (lang ? ' ' + lang : '') + '\n';
                    result += codeContent;
                    if (!codeContent.endsWith('\n')) result += '\n';
                    result += indent + fence + '\n\n';
                } else if (tag === 'blockquote') {
                    const inner = htmlElementToDjot(child, '');
                    inner.trim().split('\n').forEach(line => {
                        result += indent + '> ' + line + '\n';
                    });
                    result += '\n';
                } else {
                    // Recurse for other elements (div, etc.)
                    result += htmlElementToDjot(child, indent);
                }
            }
        }

        return result;
    }

    /**
     * Reconstruct tabs Djot from HTML
     * HTML structure: <div class="tabs"><input><label>Tab</label>...<div class="tabs-panel">...</div>...
     */
    function serializeTabsFromHtml(html) {
        if (!html) return '';

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');
        const container = doc.querySelector('.tabs');
        if (!container) return html; // Fallback to raw HTML

        let result = ':::: tabs\n\n';

        // Get tab labels and panels
        const labels = container.querySelectorAll('label.tabs-label');
        const panels = container.querySelectorAll('.tabs-panel');

        panels.forEach((panel, i) => {
            const tabLabel = labels[i] ? labels[i].textContent.trim() : 'Tab ' + (i + 1);

            result += '::: tab\n';
            // Add heading as the tab label (djot-php extracts this)
            result += '### ' + tabLabel + '\n\n';
            // Convert panel content to Djot
            result += htmlElementToDjot(panel);
            result += ':::\n\n';
        });

        result += '::::\n';
        return result;
    }

    serializeNode(doc);
    return output.trim();
}

/**
 * Escape special Djot characters in text
 *
 * @param {string} text - Plain text to escape
 * @returns {string} Escaped text safe for Djot
 */
export function escapeDjot(text) {
    return text
        .replace(/\\/g, '\\\\')
        .replace(/\*/g, '\\*')
        .replace(/_/g, '\\_')
        .replace(/\[/g, '\\[')
        .replace(/\]/g, '\\]')
        .replace(/\{/g, '\\{')
        .replace(/\}/g, '\\}')
        .replace(/\^/g, '\\^')
        .replace(/~/g, '\\~')
        .replace(/`/g, '\\`');
}

function longestRun(text, char) {
    let longest = 0;
    let current = 0;
    for (const c of text) {
        current = c === char ? current + 1 : 0;
        longest = Math.max(longest, current);
    }
    return longest;
}

/**
 * Find a safe code fence that doesn't conflict with content
 *
 * @param {string} content - The code content to check
 * @param {number} minLength - Minimum fence length (default 3)
 * @param {string} char - Fence character
 * @returns {string} A fence that's safe to use
 */
function findSafeCodeFence(content, minLength = 3, char = '`') {
    return char.repeat(Math.max(minLength, longestRun(content, char) + 1));
}

export default serializeToDjot;
