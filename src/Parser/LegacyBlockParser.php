<?php

declare(strict_types=1);

namespace WpDjot\Parser;

use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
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
        if ($div instanceof Div && ($div->hasClass('tabs') || $div->hasClass('code-group'))) {
            $source = [...$attributeLines, ...array_slice($lines, $start, $count)];
            if ($div->getSource() === null) {
                // It ends with the block around it, not with a fence.
                $source[] = (string)($this->fencedBlockParser->parseDivFenceOpener($lines[$start])['fence'] ?? ':::');
            }
            $div->setAttribute('data-djot-src', implode("\n", $source));
        }

        return $count;
    }
}
