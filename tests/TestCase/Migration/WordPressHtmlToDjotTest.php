<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase\Migration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpDjot\Migration\Migrator;

/**
 * WordPress reads some comments from the stored content, so a migration has to keep them.
 */
class WordPressHtmlToDjotTest extends TestCase
{
    #[DataProvider('provideContent')]
    public function testMigrationKeepsWordPressMarkers(string $content, string $expected): void
    {
        $GLOBALS['wp_test_meta'] = [];
        $GLOBALS['wp_test_posts'] = [5 => (object)['ID' => 5, 'post_content' => $content]];

        $result = (new Migrator())->migrate(5, true);

        $this->assertSame($expected, trim($result['converted'] ?? ''));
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
            'noteaser' => ["<p>a</p>\n<!--more--><!--noteaser-->\n<p>b</p>", "a\n\n<!--more--><!--noteaser-->\n\nb"],
            'pages' => [
                "<p>a</p>\n<!--nextpage-->\n<p>b</p>\n<!--nextpage-->\n<p>c</p>",
                "a\n\n<!--nextpage-->\n\nb\n\n<!--nextpage-->\n\nc",
            ],
            'in a list' => ['<ul><li>a</li><!--more--><li>b</li></ul>', "- a\n- <!--more-->\n- b"],
            'other comments' => ["<p>a</p>\n<!-- more --><!--More--><!-- note -->\n<p>b</p>", "a\n\nb"],
        ];
    }
}
