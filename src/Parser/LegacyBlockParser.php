<?php

declare(strict_types=1);

namespace WpDjot\Parser;

use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
use Djot\Node\Document;
use Djot\Node\Node;
use Djot\Parser\BlockParser;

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
        $this->fencedBlockParser = new LegacyFencedBlockParser();
    }

    public function parse(string $input): Document
    {
        $document = parent::parse($input);
        if ($this->keepSource) {
            $this->keepGroupSources($document);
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
     * An unclosed group, or one that uses definitions from outside, has no source here. The extensions rebuild it.
     */
    private function keepGroupSources(Node $node): void
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Div && ($child->hasClass('tabs') || $child->hasClass('code-group'))) {
                $source = $child->getSource();
                if ($source !== null) {
                    $child->setAttribute('data-djot-src', $source);
                } elseif ($child->hasClass('code-group')) {
                    $this->dropCodeSources($child);
                }
            }
            $this->keepGroupSources($child);
        }
    }

    /**
     * The code group extension would write the attribute into the rebuilt source.
     */
    private function dropCodeSources(Div $group): void
    {
        foreach ($group->getChildren() as $child) {
            if ($child instanceof CodeBlock) {
                $child->removeAttribute('data-djot-src');
            }
        }
    }
}
