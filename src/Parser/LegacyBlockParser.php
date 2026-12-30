<?php

declare(strict_types=1);

namespace WpDjot\Parser;

use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\RawBlock;
use Djot\Node\Document;
use Djot\Node\Inline\Abbreviation;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use WeakMap;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The djot parser with the older fence spellings of {@see LegacyFencedBlockParser}.
 *
 * For the visual editor it can put the authored lines of code blocks, tabs
 * and code groups into their `data-djot-src` attribute.
 */
class LegacyBlockParser extends BlockParser
{
    /**
     * @var \WeakMap<\Djot\Node\Node, string> The missing closing fence of divs, code and raw blocks.
     */
    private WeakMap $missingFences;

    /**
     * @var \WeakMap<\Djot\Node\Node, array{int, int}> First and last source line of the groups.
     */
    private WeakMap $groupLines;

    /**
     * @var \WeakMap<\Djot\Node\Node, string> The label of the definition that a link or image uses.
     */
    private WeakMap $labels;

    /**
     * @var array<string, int>
     */
    private array $abbreviationLines = [];

    public function __construct(
        bool $collectWarnings = false,
        bool $strictMode = false,
        private readonly bool $markdownMode = false,
        private readonly bool $keepSource = false,
    ) {
        parent::__construct(
            collectWarnings: $collectWarnings,
            strictMode: $strictMode,
            blocksInterruptParagraphs: $markdownMode,
            nestedListsWithoutBlankLine: $markdownMode,
        );
        $this->missingFences = new WeakMap();
        $this->groupLines = new WeakMap();
        $this->labels = new WeakMap();
        $this->fencedBlockParser = new LegacyFencedBlockParser();
    }

    public function parse(string $input): Document
    {
        $document = parent::parse($input);
        if ($this->keepSource) {
            $this->completeGroups($document);
        }

        return $document;
    }

    public function deferReference(Link $node, string $label, int $line, int $column): void
    {
        parent::deferReference($node, $label, $line, $column);
        $this->labels[$node] = $label;
    }

    public function transferDeferredReference(Link $link, Image $image): void
    {
        parent::transferDeferredReference($link, $image);
        if (isset($this->labels[$link])) {
            $this->labels[$image] = $this->labels[$link];
        }
    }

    /**
     * @param array<string> $lines
     */
    protected function extractAbbreviations(array $lines): void
    {
        parent::extractAbbreviations($lines);
        $this->abbreviationLines = [];
        foreach ($lines as $number => $line) {
            if (preg_match('/^\*\[([^\]]+)\]:(?=[ \t]|$)/', $line, $matches)) {
                $this->abbreviationLines[$matches[1]] = $number;
            }
        }
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseRawBlock(Node $parent, array $lines, int $start): ?int
    {
        $count = parent::tryParseRawBlock($parent, $lines, $start);
        if ($count === null || !$this->keepSource) {
            return $count;
        }

        $opener = $this->fencedBlockParser->parseRawBlockOpener($lines[$start]);
        $block = $this->lastChild($parent);
        if (
            $opener !== null && $block instanceof RawBlock
            && ($count === 1 || !$this->fencedBlockParser->isCodeFenceCloser($lines[$start + $count - 1], '`', $opener['length']))
        ) {
            $this->missingFences[$block] = $opener['indent'] . str_repeat('`', $opener['length']);
        }

        return $count;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCodeBlock(Node $parent, array $lines, int $start): ?int
    {
        $count = parent::tryParseCodeBlock($parent, $lines, $start);
        if ($count === null || !$this->keepSource) {
            return $count;
        }

        $block = $this->lastChild($parent);
        $opener = $this->fencedBlockParser->parseCodeFenceOpener($lines[$start]);
        if ($opener === null || !$block instanceof CodeBlock) {
            return $count;
        }

        $body = array_slice($lines, $start + 1, $count - 1);
        $last = end($body);
        $closed = $last !== false && $this->fencedBlockParser->isCodeFenceCloser($last, $opener['char'], $opener['length']);
        $closer = $closed ? trim((string)array_pop($body)) : $opener['fence'];
        if (!$closed) {
            $this->missingFences[$block] = $opener['indent'] . $opener['fence'];
        }
        $indent = strlen($opener['indent']);
        $body = array_map(fn (string $line): string => $this->fencedBlockParser->removeIndent($line, $indent), $body);
        // Tabs and definition lists can shift the lines, then only the parsed content is right.
        if (implode('', array_map(static fn (string $line): string => $line . "\n", $body)) === $block->getContent()) {
            $block->setAttribute('data-djot-src', implode("\n", [ltrim($lines[$start]), ...$body, $closer]));
        }

        return $count;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDiv(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $attributeLines = $this->pendingAttributeSourceLines;
        $count = parent::tryParseDiv($parent, $lines, $start, $lineMap);
        if ($count === null || !$this->keepSource) {
            return $count;
        }

        $div = $this->lastChild($parent);
        if (!$div instanceof Div) {
            return $count;
        }

        if ($div->getSource() === null) {
            $this->missingFences[$div] = $this->fencedBlockParser->parseDivFenceOpener($lines[$start])['fence'] ?? ':::';
        }
        if ($this->isGroup($div)) {
            $div->setAttribute('data-djot-src', implode("\n", [...$attributeLines, ...array_slice($lines, $start, $count)]));
            $last = $start + $count - 1;
            $this->groupLines[$div] = $lineMap === null ? [$start, $last] : [$lineMap[$start] ?? -1, $lineMap[$last] ?? -1];
        }

        return $count;
    }

    private function isGroup(Node $node): bool
    {
        return $node instanceof Div && ($node->hasClass('tabs') || $node->hasClass('code-group'));
    }

    /**
     * Add the closing fences of the group and of the blocks at its end that are still open. Null if that is not enough, as
     * after an open comment.
     */
    private function closeGroup(Node $group, string $source): ?string
    {
        $fences = [];
        $shortest = PHP_INT_MAX;
        $node = $group;
        while (isset($this->missingFences[$node])) {
            $fence = $this->missingFences[$node];
            $isDiv = $node instanceof Div;
            // A fence that is not shorter would close the div around it.
            if (!$isDiv || strlen($fence) < $shortest) {
                array_unshift($fences, $fence);
            }
            $last = $this->lastChild($node);
            if (!$isDiv || $last === null) {
                break;
            }
            $shortest = min($shortest, strlen($fence));
            $node = $last;
        }

        $closed = $source . "\n" . implode("\n", $fences);
        if ($this->isOneBlock($closed)) {
            return $closed;
        }

        // On the last line an opener such as `~~~ php [file]` is text, and it opens a block once a line follows.
        $opener = $this->fencedBlockParser->parseCodeFenceOpener(substr($source, (int)strrpos("\n" . $source, "\n")));
        if ($opener === null || $opener['info'] === '') {
            return null;
        }
        $closed = $source . "\n" . implode("\n", [$opener['indent'] . $opener['fence'], ...$fences]);

        return $this->isOneBlock($closed) ? $closed : null;
    }

    private function isOneBlock(string $source): bool
    {
        $children = (new self(markdownMode: $this->markdownMode))->parse($source . "\n\nx")->getChildren();

        return ($children[1] ?? null) instanceof Paragraph;
    }

    /**
     * Not with end(), which copies the list for every block.
     */
    private function lastChild(Node $node): ?Node
    {
        $children = $node->getChildren();

        return $children === [] ? null : $children[array_key_last($children)];
    }

    /**
     * A group is saved as text, so it needs its closing fence and the definitions it uses. The editor drops
     * definitions elsewhere, as they have no HTML. Groups inside a group are part of its text.
     */
    private function completeGroups(Node $node): void
    {
        foreach ($node->getNestedNodes() as $child) {
            if (!isset($this->groupLines[$child])) {
                $this->completeGroups($child);

                continue;
            }

            $source = (string)$child->getAttribute('data-djot-src');
            $definitions = array_values($this->definitionsOutside($child, ...$this->groupLines[$child]));
            $parts = [$source, ...$definitions];
            if (isset($this->missingFences[$child])) {
                $closed = $this->closeGroup($child, $source);
                // A group that stays open would swallow what follows.
                $parts = $closed === null ? [...$definitions, rtrim($source, "\n")] : [$closed, ...$definitions];
            }
            $child->setAttribute('data-djot-src', implode("\n\n", $parts));
        }
    }

    /**
     * @return array<string, string>
     */
    private function definitionsOutside(Node $node, int $first, int $last): array
    {
        $definitions = [];
        $label = $this->labels[$node] ?? '';
        $reference = $this->references[$label] ?? null;
        // A heading has the line -1 and stays in the document.
        if ($reference !== null && $reference->line >= 0 && ($reference->line < $first || $reference->line > $last)) {
            $attributes = [];
            foreach ($reference->attributes as $name => $value) {
                $attributes[] = $name . '="' . addcslashes($value, '"\\') . '"';
            }
            $definitions["[{$label}]"] = ($attributes === [] ? '' : '{' . implode(' ', $attributes) . "}\n")
                . "[{$label}]: {$reference->url}";
        }
        if ($node instanceof Abbreviation) {
            $text = $node->getChildren()[0] ?? null;
            $short = $text instanceof Text ? $text->getContent() : '';
            $line = $this->abbreviationLines[$short] ?? null;
            if ($line !== null && ($line < $first || $line > $last)) {
                $definitions["*[{$short}]"] = "*[{$short}]: {$this->abbreviations[$short]}";
            }
        }
        foreach ($node->getNestedNodes() as $child) {
            $definitions += $this->definitionsOutside($child, $first, $last);
        }

        return $definitions;
    }
}
