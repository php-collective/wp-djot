<?php

declare(strict_types=1);

namespace WpDjot\Parser;

use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
use Djot\Node\Block\Paragraph;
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
     * @var \WeakMap<\Djot\Node\Block\Div, string> The missing closing fence by group.
     */
    private WeakMap $unclosedGroups;

    public function __construct(
        bool $collectWarnings = false,
        bool $strictMode = false,
        bool $markdownMode = false,
        private readonly bool $keepSource = false,
    ) {
        parent::__construct(
            collectWarnings: $collectWarnings,
            strictMode: $strictMode,
            blocksInterruptParagraphs: $markdownMode,
            nestedListsWithoutBlankLine: $markdownMode,
        );
        $this->unclosedGroups = new WeakMap();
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

        $children = $parent->getChildren();
        $block = end($children);
        $opener = $this->fencedBlockParser->parseCodeFenceOpener($lines[$start]);
        if ($opener === null || !$block instanceof CodeBlock) {
            return $count;
        }

        $body = array_slice($lines, $start + 1, $count - 1);
        $last = end($body);
        $closed = $last !== false && $this->fencedBlockParser->isCodeFenceCloser($last, $opener['char'], $opener['length']);
        $closer = $closed ? trim((string)array_pop($body)) : $opener['fence'];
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

        $children = $parent->getChildren();
        $div = end($children);
        if ($div instanceof Div && $this->isGroup($div)) {
            $div->setAttribute('data-djot-src', implode("\n", [...$attributeLines, ...array_slice($lines, $start, $count)]));
            if ($div->getSource() === null) {
                // It ends with the block around it, not with a fence.
                $this->unclosedGroups[$div] = $this->fencedBlockParser->parseDivFenceOpener($lines[$start])['fence'] ?? ':::';
            }
        }

        return $count;
    }

    private function isGroup(Node $node): bool
    {
        return $node instanceof Div && ($node->hasClass('tabs') || $node->hasClass('code-group'));
    }

    /**
     * Add the closing fence, and before it the one of a code block that is still open.
     */
    private function closeGroup(string $source, string $closer): string
    {
        $closed = $source . "\n" . $closer;
        if ($this->isOneBlock($closed)) {
            return $closed;
        }

        $code = null;
        foreach (explode("\n", $source) as $line) {
            if ($code === null) {
                $code = $this->fencedBlockParser->parseCodeFenceOpener($line);
            } elseif ($this->fencedBlockParser->isCodeFenceCloser($line, $code['char'], $code['length'])) {
                $code = null;
            }
        }

        return $code === null ? $closed : $source . "\n" . $code['indent'] . $code['fence'] . "\n" . $closer;
    }

    private function isOneBlock(string $source): bool
    {
        $children = (new self())->parse($source . "\n\nx")->getChildren();

        return ($children[1] ?? null) instanceof Paragraph;
    }

    /**
     * A group is saved as text, so it needs its closing fence and the definitions it uses. The editor drops
     * definitions elsewhere, as they have no HTML. Groups inside a group are part of its text.
     */
    private function completeGroups(Node $node): void
    {
        foreach ($node->getChildren() as $child) {
            if (!$this->isGroup($child)) {
                $this->completeGroups($child);

                continue;
            }

            $source = (string)$child->getAttribute('data-djot-src');
            if ($child instanceof Div && isset($this->unclosedGroups[$child])) {
                $source = $this->closeGroup($source, $this->unclosedGroups[$child]);
            }
            $definitions = array_filter(
                $this->definitionsUsedIn($child),
                static fn (string $start): bool => !preg_match('/^[ \t>]*' . preg_quote($start, '/') . '/m', $source),
                ARRAY_FILTER_USE_KEY,
            );
            $child->setAttribute('data-djot-src', implode("\n\n", [$source, ...array_values($definitions)]));
        }
    }

    /**
     * @return array<string, string> The definitions by their start, as in `[label]:`.
     */
    private function definitionsUsedIn(Node $node): array
    {
        $definitions = [];
        $label = $node instanceof Link || $node instanceof Image ? $node->getReferenceLabel() : null;
        $reference = $label === null ? null : $this->references[$label] ?? null;
        // A heading has the line -1 and stays in the document.
        if ($reference !== null && $reference->line >= 0) {
            $attributes = '';
            foreach ($reference->attributes as $name => $value) {
                $attributes .= ($attributes === '' ? '' : ' ') . $name . '="' . addcslashes($value, '"\\') . '"';
            }
            $definitions["[{$label}]:"] = ($attributes === '' ? '' : "{{$attributes}}\n") . "[{$label}]: {$reference->url}";
        }
        if ($node instanceof Abbreviation) {
            $text = $node->getChildren()[0] ?? null;
            $short = $text instanceof Text ? $text->getContent() : '';
            if (isset($this->abbreviations[$short])) {
                $definitions["*[{$short}]:"] = "*[{$short}]: {$this->abbreviations[$short]}";
            }
        }
        foreach ($node->getChildren() as $child) {
            $definitions += $this->definitionsUsedIn($child);
        }

        return $definitions;
    }
}
