<?php

declare(strict_types=1);

namespace WpDjot\Migration;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Closure;
use Djot\Converter\HtmlToDjot;
use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use RuntimeException;

/**
 * Converts content that mixes HTML and Markdown.
 *
 * Each converter escapes the markup of the other one, so they must not see the same text twice:
 * HTML elements are converted on their own and stand as one word in the Markdown.
 */
class MixedContentConverter
{
    /**
     * @var string
     */
    private const BLOCK_TAGS = 'p|div|h[1-6]|ul|ol|table|blockquote|pre|hr|dl|figure|'
        . 'section|article|aside|header|footer|main|nav|details|summary|address|form|fieldset';

    /**
     * @var string
     */
    private const CONTAINER_TAGS = 'div|blockquote|section|article|aside|header|footer|main|nav|details|form|fieldset';

    /**
     * Rest of a tag behind its name. A quoted attribute can contain the end character.
     *
     * @var string
     */
    private const TAG_REST = '(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>';

    /**
     * A code block or code span, for the modifiers "ms". A fence in a quote or list item ends with it.
     *
     * @var string
     */
    private const CODE = '^(?<quote>[ \t]*>)?(?<indent>[ \t>]*)(?<item>' . self::LIST_ITEM . '[ \t]+)?'
        . '(?<fence>(?<mark>[`~])\g{mark}{2,})(?!(?<=`)[^\n]*`)[^\n]*+\n'
        . '(?:(?!' . self::FENCE_END . ')(?(<quote>)(?=[ \t]*>))(?(<item>)(?=[ \t>]|$))[^\n]*+(?:\n|\z))*+(?:' . self::FENCE_END . ')?+'
        . '|(?<!`)(?<ticks>`+)(?!`)(?:[^`\n]++|\n(?![ \t]*\n)|(?!\g{ticks}(?!`))`++)*+\g{ticks}(?!`)';

    /**
     * @var string
     */
    private const FENCE_END = '(?(<quote>)[ \t>]*|(?: {0,3}|\g{indent}(?(<item>)[ \t]{0,8}| {0,3})))\g{fence}\g{mark}*+[ \t]*$';

    /**
     * A comment outside code that WordPress does not read.
     *
     * @var string
     */
    private const COMMENT = '(?<!\\\\)(?:\\\\\\\\)*+\K<!--(?!more\b|nextpage-->|\s*\/?wp:)';

    /**
     * @var string
     */
    private const LITERAL_TAGS = 'pre|code|script|style';

    /**
     * @var int
     */
    private const MAX_DEPTH = 20;

    /**
     * @var string
     */
    private const LIST_ITEM = '(?:[-*+]|\d{1,9}[.)])';

    /**
     * @var string
     */
    private const MARK = 'WPDJOTCOMMENT';

    /**
     * @var int
     */
    private const MAX_PASSES = 6;

    private string $token = '';

    private int $tokens = 0;

    public function __construct(
        private HtmlToDjot $htmlConverter,
        private MarkdownToDjot $markdownConverter,
    ) {
    }

    public function convert(string $content): string
    {
        // Hash of the content: no content can contain its own token.
        $this->token = 'WPDJOTHTML' . substr(md5($content), 0, 12);
        $this->tokens = 0;

        $content = $this->removeComments($content, function (string $marked): string {
            $this->checkIndentation($marked);

            return $this->convertFlow($marked, 0);
        });
        $this->checkIndentation($content);

        return trim($this->convertFlow($content, 0), "\n");
    }

    /**
     * Remove the HTML comments, which Djot would print. Only the converted content tells whether a
     * comment starts in code, so each one is marked and looked up there. Without the removed
     * comments the rest can read differently, so this repeats until nothing changes.
     *
     * @param string $content
     * @param \Closure(string): string $convert
     *
     * @throws \RuntimeException If it is not certain what belongs to a comment
     */
    public function removeComments(string $content, Closure $convert): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $key = self::MARK . substr(md5($content), 0, 12);
        // Comment tags that are text in code, by mark: L for a start, R for its end
        $literals = [];
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            [$marked, $comments] = $this->markComments($content, $key . 'P' . $pass . 'N');
            if ($comments === [] && $literals === []) {
                return $content;
            }
            try {
                $djot = $convert($marked);
            } catch (UncertainContentException $exception) {
                throw new UncertainContentException(strtr(strtr($exception->text, $comments), $literals));
            }
            [$inCode, $inText] = $this->findMarks($djot);
            $visible = array_intersect_key($literals, $inText);
            foreach ($visible as $mark => $tag) {
                $partner = strtr($mark, 'LR', 'RL');
                if ($tag === '-->' && !isset($visible[$partner])) {
                    throw new UncertainContentException(strtr(strtr((string)strstr($marked, $partner), $comments), $literals));
                }
                if (isset($literals[$partner])) {
                    $visible[$partner] = $literals[$partner];
                }
            }
            if ($comments === [] && $visible === []) {
                return strtr($content, $literals);
            }
            $literals = array_diff_key($literals, $visible);
            $content = strtr($this->resolveComments($marked, $comments, $inCode, $key . 'P' . $pass, $literals), $visible);
        }

        throw new UncertainContentException(strtr((string)strstr($content, $key), $literals));
    }

    /**
     * Remove the comments outside code, and replace the start of the others with a mark.
     *
     * @param string $marked
     * @param array<string, string> $comments
     * @param array<string, int> $inCode
     * @param string $key
     * @param array<string, string> $literals
     *
     * @throws \WpDjot\Migration\UncertainContentException
     */
    private function resolveComments(string $marked, array $comments, array $inCode, string $key, array &$literals): string
    {
        $kept = [];
        $offset = 0;
        foreach ($comments as $mark => $comment) {
            $position = (int)strpos($marked, $mark, $offset);
            if (isset($inCode[substr($mark, 4, -3)])) {
                $number = count($kept);
                $start = $key . 'L' . $number . 'E';
                $literals[$start] = '<!--';
                $kept[$mark] = $start . substr($comment, 4);
                if (str_ends_with($comment, '-->')) {
                    $end = $key . 'R' . $number . 'E';
                    $literals[$end] = '-->';
                    $kept[$mark] = $start . substr($comment, 4, -3) . $end;
                }
            } elseif ($this->splitsLiteral($comment) || $this->canStartInside($marked, $offset, $position, $comment)) {
                throw new UncertainContentException(strtr(strtr(substr($marked, $position), $comments), $literals));
            }
            $offset = $position + strlen($mark);
        }

        $mark = '<!--' . self::MARK . '\w+-->';

        return strtr($this->replace(
            '/^[ \t]*(' . $mark . ')[ \t]*(?:\n|\z)|(' . $mark . ')/m',
            static fn (array $matches): string => isset($kept[$matches[2] ?? $matches[1]]) ? $matches[0] : '',
            $marked,
        ), $kept);
    }

    /**
     * @return array{array<string, int>, array<string, int>} The marks that Djot prints in code, and as text
     */
    private function findMarks(string $djot): array
    {
        $pattern = '/' . self::MARK . '[0-9a-f]{12}P\d+[NLR]\d+E/';
        preg_match_all($pattern, $djot, $all);
        preg_match_all($pattern, $this->collectText((new DjotConverter())->parse($djot)), $text);

        return [array_flip(array_diff($all[0], $text[0])), array_flip($text[0])];
    }

    /**
     * @param string $content
     * @param string $key
     *
     * @return array{string, array<string, string>} The content with marks, and the comments by mark
     */
    private function markComments(string $content, string $key): array
    {
        $comments = [];
        $mark = static function (array $matches) use (&$comments, $key): string {
            $mark = '<!--' . $key . count($comments) . 'E-->';
            $comments[$mark] = $matches[0];

            return $mark;
        };
        // No comment behind the last end tag has an end
        $end = strrpos($content, '-->');
        $end = $end === false ? 0 : $end + 3;
        $marked = $this->replace('/' . self::COMMENT . '.*?-->/s', $mark, substr($content, 0, $end));

        return [$marked . $this->replace('/' . self::COMMENT . '/', $mark, substr($content, $end)), $comments];
    }

    /**
     * Whether a comment can start in code or in an attribute, so that it covers visible text, or has no end.
     *
     * @param string $marked
     * @param int $offset End of the previous comment
     * @param int $position
     * @param string $comment
     */
    private function canStartInside(string $marked, int $offset, int $position, string $comment): bool
    {
        $inner = substr($comment, 4, -3);
        if (!str_ends_with($comment, '-->') || str_contains($inner, '<!--') || str_contains($inner, '~~~')) {
            return true;
        }
        if (str_contains($inner, '`')) {
            // A code span does not cross a blank line
            $blank = strrpos($marked, "\n\n", $position - strlen($marked));
            $paragraph = substr($marked, $blank === false ? 0 : $blank, $position - (int)$blank);
            if (str_contains($paragraph, '`') || str_contains($inner, '\\`') || str_contains($this->removeCode($inner), '`')) {
                return true;
            }
        }
        $tag = (string)strrchr(substr($marked, $offset, $position - $offset), '<');

        return preg_match('/^<[a-z][^"\']*=\s*["\']/i', $tag) === 1 && preg_match('/^<[a-z]' . self::TAG_REST . '/i', $tag) !== 1;
    }

    /**
     * Whether a comment contains only one of two comment tags found in code.
     */
    private function splitsLiteral(string $comment): bool
    {
        preg_match_all('/' . self::MARK . '[0-9a-f]{12}P\d+[LR]\d+E/', $comment, $matches);
        foreach ($matches[0] as $mark) {
            if (!str_contains($comment, strtr($mark, 'LR', 'RL'))) {
                return true;
            }
        }

        return false;
    }

    private function removeCode(string $text): string
    {
        return $this->replace('/' . self::CODE . '/ms', static fn (): string => '', $text);
    }

    private function collectText(Node $node): string
    {
        $text = $node instanceof Text ? $node->getContent() : '';
        foreach ($node->getChildren() as $child) {
            $text .= $this->collectText($child);
        }

        return $text;
    }

    /**
     * Refuse HTML outside of elements that is indented like code. Four spaces after a blank line
     * can be code, but also layout or a part of a list.
     *
     * @throws \WpDjot\Migration\UncertainContentException
     */
    public function checkIndentation(string $content): void
    {
        $searchable = $this->replace(
            '/' . self::CODE . '/ms',
            static fn (array $matches): string => str_replace('<', ' ', $matches[0]),
            $content,
        );
        $elements = $this->findElements($searchable, self::BLOCK_TAGS, true);
        // Columns at which the content of the open list items starts
        $lists = [];
        $canBeCode = true;
        $next = 0;
        $offset = 0;
        foreach (explode("\n", $searchable) as $line) {
            $start = $offset;
            $offset += strlen($line) + 1;
            while (isset($elements[$next]) && $elements[$next][1] <= $start) {
                $next++;
            }
            if (isset($elements[$next]) && $elements[$next][0] < $start) {
                $canBeCode = false;

                continue;
            }
            if (trim($line) === '') {
                $canBeCode = true;

                continue;
            }

            $indent = 0;
            foreach (str_split(substr($line, 0, strspn($line, " \t"))) as $character) {
                $indent += $character === "\t" ? 4 - $indent % 4 : strlen($character);
            }
            while ($lists !== [] && $indent < end($lists)) {
                array_pop($lists);
            }
            if ($indent >= (end($lists) ?: 0) + 4) {
                if ($canBeCode && preg_match('/<[a-z\/!]/i', $line)) {
                    throw new UncertainContentException(substr($content, $start));
                }

                continue;
            }
            $canBeCode = false;
            if (preg_match('/^[ \t]*(' . self::LIST_ITEM . '[ \t]+)/', $line, $matches)) {
                $lists[] = $indent + strlen($matches[1]);
            }
        }
    }

    private function convertFlow(string $content, int $depth): string
    {
        $blocks = [];
        $hasList = preg_match('/^[ \t>]*' . self::LIST_ITEM . '[ \t]/m', $content) === 1;
        if ($depth > 0 && !$hasList) {
            $content = $this->replace('/^[ \t]+(?=<!--' . self::MARK . ')/m', static fn (): string => '', $content);
        }
        $markdown = '';
        $cursor = 0;
        foreach ($this->findElements($content, self::BLOCK_TAGS, true) as [$start, $end]) {
            $token = $this->createToken('BLOCK');
            $blocks[$token] = trim($this->convertBlock(substr($content, $start, $end - $start), $depth), "\n");
            $text = $this->openBlock(substr($content, $cursor, $start - $cursor));
            // Indentation inside an element is layout, unless a list gives it a meaning
            $markdown .= ($depth > 0 && !$hasList ? rtrim($text, " \t") : $text) . $token;
            $markdown .= match (preg_match('/\G[ \t]*(\n?)[ \t]*(\n?|\z)/', $content, $gap, 0, $end) ? strlen($gap[1] . $gap[2]) : 0) {
                0 => $end === strlen($content) ? '' : "\n\n",
                1 => "\n",
                default => '',
            };
            $cursor = $end;
        }
        $markdown .= substr($content, $cursor);

        return $this->restoreBlocks($this->convertInline($markdown, $depth), $blocks);
    }

    /**
     * End the text before a block with a blank line, unless only indentation, a list or a quote marker
     * precedes the block on its line.
     */
    private function openBlock(string $text): string
    {
        $lineStart = (int)strrpos("\n" . $text, "\n");
        $before = rtrim(substr($text, 0, $lineStart), " \t");
        $prefix = substr($text, $lineStart);
        if (preg_match('/^[ \t>]*(?:' . self::LIST_ITEM . '[ \t]+)?$/', $prefix) !== 1) {
            return rtrim($text, " \t") . "\n\n";
        }

        return trim($prefix) !== '' || trim($before) === '' || str_ends_with($before, "\n\n")
            ? $text
            : $before . "\n" . $prefix;
    }

    private function convertBlock(string $html, int $depth): string
    {
        if (!$this->hasMarkdown($html) || stripos($html, '<pre') === 0) {
            return $this->htmlConverter->convert($html);
        }

        if ($depth < self::MAX_DEPTH && preg_match('/^<(' . self::CONTAINER_TAGS . ')\b' . self::TAG_REST . '/i', $html, $matches)) {
            $closeStart = (int)strripos($html, '</' . $matches[1]);
            $isClosed = $closeStart >= strlen($matches[0]) && strpos($html, '>', $closeStart) === strlen($html) - 1;
            $converted = $isClosed ? $this->convertContainer(
                $matches[0],
                substr($html, strlen($matches[0]), $closeStart - strlen($matches[0])),
                substr($html, $closeStart),
                $depth,
            ) : null;
            if ($converted !== null) {
                return $converted;
            }
        }

        $texts = [];
        $literal = 0;
        $tables = 0;
        $result = '';
        $parts = preg_split('/(<\/?[a-z]' . self::TAG_REST . '|<[^<>]*+>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts ?: throw new RuntimeException(preg_last_error_msg()) as $index => $part) {
            if ($index % 2 === 1) {
                if (preg_match('/^<(\/?)(?:' . self::LITERAL_TAGS . ')\b/i', $part, $matches)) {
                    $literal = max(0, $literal + ($matches[1] === '' ? 1 : -1));
                }
                if (preg_match('/^<(\/?)table\b/i', $part, $matches)) {
                    $tables += $matches[1] === '' ? 1 : -1;
                }
                $result .= $part;

                continue;
            }

            $text = trim($part);
            if ($literal > 0 || !$this->hasInlineMarkdown($text)) {
                $result .= $part;

                continue;
            }
            $token = $this->createToken('TEXT');
            $converted = trim($this->markdownConverter->convert((string)preg_replace('/\s+/', ' ', $text)));
            $texts[$token] = $tables > 0 ? $this->escapePipes($converted) : $converted;
            $result .= str_replace($text, $token, $part);
        }

        return strtr($this->htmlConverter->convert($result), $texts);
    }

    /**
     * Escape the pipes that would end a table cell. In code they do not.
     */
    private function escapePipes(string $djot): string
    {
        return $this->replace(
            '/(?<!`)(`+)(?!`).+?(?<!`)\1(?!`)|\\\\.|\|/s',
            static fn (array $matches): string => $matches[0] === '|' ? '\|' : $matches[0],
            $djot,
        );
    }

    private function convertContainer(string $open, string $content, string $close, int $depth): ?string
    {
        $token = $this->createToken('BLOCK');
        $converted = trim($this->htmlConverter->convert($open . '<p>' . $token . '</p>' . $close), "\n");
        if (!str_contains($converted, $token)) {
            return null;
        }
        $inner = trim($this->convertFlow($content, $depth + 1), "\n");

        // The fence of the outer div has to be longer than the fences inside
        if (preg_match_all('/^[ \t>]*(:{3,})/m', $inner, $fences)) {
            $length = max(array_map(strlen(...), $fences[1])) + 1;
            $converted = (string)preg_replace('/^:{3,}/m', str_repeat(':', $length), $converted);
        }

        return $this->restoreBlocks($converted, [$token => $inner]);
    }

    /**
     * Convert Markdown with inline HTML.
     */
    private function convertInline(string $markdown, int $depth): string
    {
        $tokens = [];
        $result = '';
        $cursor = 0;
        foreach ($this->findElements($markdown, '(?!(?:' . self::BLOCK_TAGS . ')\b)[a-z][a-z0-9]*', false) as [$start, $end, $openEnd, $closeStart]) {
            $open = substr($markdown, $start, $openEnd - $start);
            $text = substr($markdown, $cursor, $start - $cursor);
            $cursor = $end;
            if (preg_match('/^<br\b/i', $open)) {
                $lineBreak = strrpos($markdown, "\n", $start - strlen($markdown));
                $lineStart = $lineBreak === false ? 0 : $lineBreak + 1;
                // A table row cannot hold a line break
                if (preg_match('/\G[ \t>]*\|/', $markdown, $row, 0, $lineStart)) {
                    $result .= $text . ' ';

                    continue;
                }
                $result .= rtrim($text, ' ') . "\\\n";
                $cursor += strspn($markdown, " \t", $cursor);
                $cursor += strspn($markdown, "\n", $cursor, 1);

                continue;
            }

            $inner = substr($markdown, $openEnd, max(0, $closeStart - $openEnd));
            $token = $this->createToken('INLINE');
            $tokens[$token] = $this->convertElement($open, $inner, substr($markdown, $closeStart, $end - $closeStart), $depth);
            // Spaces at the edge of an element separate words
            $result .= $text
                . (preg_match('/^\s/', $inner) ? ' ' : '')
                . $token
                . (preg_match('/\s$/', $inner) ? ' ' : '');
        }
        $result .= substr($markdown, $cursor);

        return strtr($this->markdownConverter->convert($result), $tokens);
    }

    private function convertElement(string $open, string $inner, string $close, int $depth): string
    {
        $inner = trim($inner);
        if (
            $depth < self::MAX_DEPTH
            && $this->hasInlineMarkdown($inner)
            && !preg_match('/^<(?:' . self::LITERAL_TAGS . ')\b/i', $open)
        ) {
            $token = $this->createToken('TEXT');
            $converted = trim($this->htmlConverter->convert($open . $token . $close));
            if (str_contains($converted, $token)) {
                $inner = (string)preg_replace('/\s+/', ' ', $inner);

                return str_replace($token, trim($this->convertInline($inner, $depth + 1)), $converted);
            }
        }

        // A start tag without content is its own end
        return trim($this->htmlConverter->convert($close === $open ? $open : $open . $inner . $close));
    }

    /**
     * Find the outermost elements outside code, in document order.
     *
     * @param string $content
     * @param string $names Pattern of the tag names
     * @param bool $blocks Whether an element can span blank lines. Without an end tag, it ends at the next one.
     *
     * @throws \RuntimeException
     *
     * @return list<array{int, int, int, int}> Start, end, end of the start tag, start of the end tag
     */
    private function findElements(string $content, string $names, bool $blocks): array
    {
        $hidden = $this->replace(
            '/' . self::CODE . '/ms',
            static fn (array $matches): string => str_replace('<', ' ', $matches[0]),
            $content,
        );
        if (preg_match_all('/<(\/?)(' . $names . ')\b' . self::TAG_REST . '/i', $hidden, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        // Pair the tags in one pass: open[name] holds the indexes of the start tags still open.
        $ends = [];
        $open = [];
        $position = 0;
        foreach ($tags as $index => $tag) {
            $name = strtolower($tag[2][0]);
            if (!$blocks && preg_match('/\n[ \t]*\n/', substr($hidden, $position, $tag[0][1] - $position))) {
                $open = [];
            }
            $position = $tag[0][1];
            if ($tag[1][0] !== '') {
                if (($open[$name] ?? []) !== []) {
                    $ends[array_pop($open[$name])] = $index;
                }
            } elseif (in_array($name, ['hr', 'br', 'img'], true) || str_ends_with($tag[0][0], '/>')) {
                $ends[$index] = $index;
            } else {
                $open[$name][] = $index;
            }
        }

        $elements = [];
        $cursor = 0;
        foreach ($tags as $index => $tag) {
            $start = $tag[0][1];
            if ($start < $cursor || $tag[1][0] !== '') {
                continue;
            }
            $openEnd = $start + strlen($tag[0][0]);
            if (isset($ends[$index])) {
                $close = $tags[$ends[$index]][0];
                $elements[] = [$start, $close[1] + strlen($close[0]), $openEnd, $close[1]];
            } elseif ($blocks) {
                $end = preg_match('/\n[ \t]*\n/', $content, $blank, PREG_OFFSET_CAPTURE, $openEnd) ? $blank[0][1] : strlen($content);
                $elements[] = [$start, $end, $openEnd, $end];
            } else {
                continue;
            }
            $cursor = $elements[count($elements) - 1][1];
        }

        return $elements;
    }

    /**
     * @param string $djot
     * @param array<string, string> $blocks
     */
    private function restoreBlocks(string $djot, array $blocks): string
    {
        preg_match_all('/' . $this->token . 'BLOCK\d+MARK/', $djot, $tokens, PREG_OFFSET_CAPTURE);
        $result = '';
        $cursor = 0;
        foreach ($tokens[0] as [$token, $start]) {
            if (!isset($blocks[$token])) {
                continue;
            }
            $text = substr($djot, $cursor, $start - $cursor);
            $result .= $text;
            // Later lines continue the quote or list item the block stands in
            $lineBreak = strrpos($text, "\n");
            $indent = (string)preg_replace('/[^\s>]/', ' ', $lineBreak === false ? $text : substr($text, $lineBreak + 1));
            foreach (explode("\n", $blocks[$token]) as $index => $line) {
                $result .= match (true) {
                    $index === 0 => $line,
                    $line === '' => "\n" . rtrim($indent),
                    default => "\n" . $indent . $line,
                };
            }
            $cursor = $start + strlen($token);
        }

        return $result . substr($djot, $cursor);
    }

    /**
     * @param string $pattern
     * @param callable(array<string>): string $callback
     * @param string $subject
     *
     * @throws \RuntimeException If PCRE gives up, which would otherwise empty the content
     */
    private function replace(string $pattern, callable $callback, string $subject): string
    {
        return preg_replace_callback($pattern, $callback, $subject) ?? throw new RuntimeException(preg_last_error_msg());
    }

    private function createToken(string $kind): string
    {
        return $this->token . $kind . $this->tokens++ . 'MARK';
    }

    private function hasMarkdown(string $text): bool
    {
        return $this->hasInlineMarkdown($text)
            || preg_match('/^[ \t]*(?:#{1,6}[ \t]|' . self::LIST_ITEM . '[ \t]|>|`{3}|~{3})/m', $text) === 1;
    }

    private function hasInlineMarkdown(string $text): bool
    {
        return preg_match('/\*[^*\s]|(?<!\w)_[^_\s]|__|`[^`]|\]\(|~~/', $text) === 1;
    }
}
