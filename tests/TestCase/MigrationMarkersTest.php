<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpDjot\Migration\Migrator;
use WpDjot\Plugin;

/**
 * WordPress reads some comments from the stored content, so a migration has to keep them.
 */
class MigrationMarkersTest extends TestCase
{
    #[DataProvider('provideContent')]
    public function testMigrationKeepsWordPressMarkers(string $content, string $expected): void
    {
        $GLOBALS['wp_test_meta'] = [];
        $GLOBALS['wp_test_posts'] = [5 => (object)['ID' => 5, 'post_content' => $content]];

        $result = (new Migrator())->migrate(5, true);

        $this->assertSame($expected, trim($result['converted'] ?? ''));
    }

    public function testReaderCommentsHaveNoMarkers(): void
    {
        $GLOBALS['wp_test_comments'] = [5 => (object)['comment_ID' => 5, 'comment_content' => '<p>a<!--more-->b</p>']];

        $this->assertSame('ab', trim((new Migrator())->migrateComment(5, true)['converted'] ?? ''));
    }

    private static function block(string $djot): string
    {
        return '<!-- wp:wpdjot/djot ' . json_encode(['content' => $djot], JSON_HEX_TAG) . ' /-->';
    }

    #[DataProvider('provideExcerpts')]
    public function testExcerptEndsAtTheFirstMarker(string $content, string $expected): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['post'] = (object)['ID' => 1, 'post_type' => 'post', 'post_content' => $content];
        try {
            $plugin = new Plugin();
            $plugin->init();
            $excerpt = $plugin->filterExcerpt('');
        } finally {
            unset($GLOBALS['post']);
        }

        $this->assertSame($expected, trim($excerpt));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideExcerpts(): array
    {
        return [
            'more' => ["a\n\n<!--more-->\n\nb", 'a'],
            'more with a text' => ["a\n\n<!--more Read on-->\n\nb", 'a'],
            'page' => ["a\n\n<!--nextpage-->\n\nb", 'a'],
            'incomplete marker' => ["a `<!--more` b", 'a &lt;!--more b'],
            'more between blocks' => [
                self::block('a') . "\n<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n" . self::block('b'),
                'a',
            ],
            'page between blocks' => [
                self::block('a') . "\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n" . self::block('b'),
                'a',
            ],
            'page block at the start' => [
                "<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n" . self::block('a'),
                'a',
            ],
            'code in a block' => [self::block('a `<!--nextpage-->` b'), 'a &lt;!--nextpage--&gt; b'],
            'more in a block' => [self::block("a\n\n<!--more-->\n\nb"), 'a'],
            'page at the start' => ["<!--nextpage-->\n\na\n\n<!--nextpage-->\n\nb", 'a'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideContent(): array
    {
        return [
            'more' => ["<p>a</p>\n\n<!--more-->\n\n<p>b</p>", "a\n\n<!--more-->\n\nb"],
            'more with a text' => ["<p>a</p>\n<!--more Read \"on\" & on-->\n<p>b</p>", "a\n\n<!--more Read \"on\" & on-->\n\nb"],
            'more in a paragraph' => ['<p>a <!--more-->b <em>c</em></p>', 'a <!--more-->b _c_'],
            'more in a paragraph of its own' => ['<p>a</p><p><!--more--></p><p>b</p>', "a\n\n<!--more-->\n\nb"],
            'more in a div' => ['<div><p>a</p><!--more--><p>b</p></div>', "a\n\n<!--more-->\n\nb"],
            'more with Markdown characters' => ['<p>a</p><!--more Read *this*--><p>b</p>', "a\n\n<!--more Read *this*-->\n\nb"],
            'more with brackets' => ['<p>a</p><!--more [Read on]--><p>b</p>', "a\n\n<!--more [Read on]-->\n\nb"],
            'more in a shortcode' => ['<p>a</p>[x]<!--more-->[/x]<p>b</p>', "a\n\n[x]<!--more-->[/x]\n\nb"],
            'noteaser, which Djot would print' => ["<p>a</p>\n<!--more--><!--noteaser-->\n<p>b</p>", "a\n\n<!--more-->\n\nb"],
            'pages' => [
                "<p>a</p>\n<!--nextpage-->\n<p>b</p>\n<!--nextpage-->\n<p>c</p>",
                "a\n\n<!--nextpage-->\n\nb\n\n<!--nextpage-->\n\nc",
            ],
            'in a list' => ['<ul><li>a</li><!--more--><li>b</li></ul>', "- a\n- <!--more-->\n- b"],
            'other comments' => ["<p>a</p>\n<!-- more --><!--More--><!-- note -->\n<p>b</p>", "a\n\nb"],
        ];
    }
}
