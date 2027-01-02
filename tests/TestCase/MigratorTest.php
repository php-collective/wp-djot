<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpDjot\Migration\Migrator;

class MigratorTest extends TestCase
{
    private Migrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrator = new Migrator();

        // Reset global test data
        global $wp_test_posts, $wp_test_meta, $wp_test_comments, $wp_test_comment_meta;
        $wp_test_posts = [];
        $wp_test_meta = [];
        $wp_test_comments = [];
        $wp_test_comment_meta = [];
    }

    public function testAnalyzeDetectsHtml(): void
    {
        $this->createPost(1, '<p>This is <strong>HTML</strong> content</p>');

        $result = $this->migrator->analyze(1);

        $this->assertTrue($result['has_html']);
        $this->assertFalse($result['has_gutenberg']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testAnalyzeDetectsMarkdown(): void
    {
        $this->createPost(2, "# Heading\n\nThis is **bold** and *italic* text.\n\n- Item 1\n- Item 2");

        $result = $this->migrator->analyze(2);

        $this->assertTrue($result['has_markdown']);
        $this->assertFalse($result['has_gutenberg']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testAnalyzeDetectsGutenberg(): void
    {
        $content = '<!-- wp:paragraph --><p>Block content</p><!-- /wp:paragraph -->';
        $this->createPost(3, $content);

        $result = $this->migrator->analyze(3);

        $this->assertTrue($result['has_gutenberg']);
        $this->assertFalse($result['can_auto_migrate']);
        // Gutenberg(3) + HTML(2) = 5 → medium
        $this->assertEquals('medium', $result['complexity']);
    }

    public function testAnalyzeDetectsShortcodes(): void
    {
        $this->createPost(4, 'Some text [gallery ids="1,2,3"] more text [video src="test.mp4"]');

        $result = $this->migrator->analyze(4);

        $this->assertTrue($result['has_shortcodes']);
        $this->assertContains('gallery', $result['shortcodes']);
        $this->assertContains('video', $result['shortcodes']);
    }

    public function testAnalyzePlainText(): void
    {
        $this->createPost(5, 'Just plain text without any markup.');

        $result = $this->migrator->analyze(5);

        $this->assertFalse($result['has_html']);
        $this->assertFalse($result['has_markdown']);
        $this->assertFalse($result['has_gutenberg']);
        $this->assertFalse($result['has_shortcodes']);
        $this->assertEquals('none', $result['complexity']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testAnalyzeNonExistentPost(): void
    {
        $result = $this->migrator->analyze(999);

        $this->assertFalse($result['can_auto_migrate']);
        $this->assertEquals('unknown', $result['complexity']);
    }

    public function testAnalyzeComplexityLevels(): void
    {
        // None - plain text (0)
        $this->createPost(10, 'Plain text');
        $this->assertEquals('none', $this->migrator->analyze(10)['complexity']);

        // Low - just HTML (2)
        $this->createPost(11, '<p>Simple HTML</p>');
        $this->assertEquals('low', $this->migrator->analyze(11)['complexity']);

        // Medium - HTML(2) + shortcode(1) = 3
        $this->createPost(12, '<p>HTML</p> [gallery]');
        $this->assertEquals('medium', $this->migrator->analyze(12)['complexity']);

        // Medium - Gutenberg(3) + HTML(2) = 5 (still medium, <=5)
        $this->createPost(13, '<!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph -->');
        $this->assertEquals('medium', $this->migrator->analyze(13)['complexity']);

        // High - Gutenberg(3) + HTML(2) + 2 shortcodes(2) = 7
        $this->createPost(14, '<!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph --> [gallery] [video]');
        $this->assertEquals('high', $this->migrator->analyze(14)['complexity']);
    }

    public function testMigrateDryRun(): void
    {
        $original = '<p>This is <strong>HTML</strong> content</p>';
        $this->createPost(20, $original);

        $result = $this->migrator->migrate(20, dryRun: true);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('Dry run', $result['message']);
        $this->assertEquals($original, $result['original']);
        $this->assertNotEmpty($result['converted']);

        // Verify content was NOT changed
        global $wp_test_posts;
        $this->assertEquals($original, $wp_test_posts[20]->post_content);
    }

    public function testMigrateActual(): void
    {
        $original = '<p>This is <strong>HTML</strong> content</p>';
        $this->createPost(21, $original);

        $result = $this->migrator->migrate(21, dryRun: false);

        $this->assertTrue($result['success']);

        // Verify backup was created
        global $wp_test_meta;
        $this->assertEquals($original, $wp_test_meta[21]['_wpdjot_original_content']);

        // Verify content was changed
        global $wp_test_posts;
        $this->assertNotEquals($original, $wp_test_posts[21]->post_content);
    }

    public function testMigrateRejectsHighComplexity(): void
    {
        $this->createPost(22, '<!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph -->');

        $result = $this->migrator->migrate(22, dryRun: false, force: false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('complexity', $result['message']);
    }

    public function testMigrateForceHighComplexity(): void
    {
        $this->createPost(23, '<!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph -->');

        $result = $this->migrator->migrate(23, dryRun: false, force: true);

        $this->assertTrue($result['success']);
    }

    public function testMigrateNonExistentPost(): void
    {
        $result = $this->migrator->migrate(999);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found', $result['message']);
    }

    public function testRollback(): void
    {
        $original = '<p>Original content</p>';
        $this->createPost(30, $original);

        // Migrate first
        $this->migrator->migrate(30, dryRun: false);

        // Then rollback
        $result = $this->migrator->rollback(30);

        $this->assertTrue($result['success']);

        // Verify content was restored
        global $wp_test_posts;
        $this->assertEquals($original, $wp_test_posts[30]->post_content);

        // Verify backup was removed
        global $wp_test_meta;
        $this->assertArrayNotHasKey('_wpdjot_original_content', $wp_test_meta[30] ?? []);
    }

    public function testRollbackNoBackup(): void
    {
        $this->createPost(31, 'Some content');

        $result = $this->migrator->rollback(31);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No backup', $result['message']);
    }

    public function testDetectsVariousHtmlTags(): void
    {
        $htmlCases = [
            '<div>content</div>',
            '<span class="test">text</span>',
            '<a href="url">link</a>',
            '<img src="image.jpg">',
            '<h1>Heading</h1>',
            '<ul><li>item</li></ul>',
            '<table><tr><td>cell</td></tr></table>',
            '<strong>bold</strong>',
            '<em>italic</em>',
            '<br>',
            '<hr>',
        ];

        foreach ($htmlCases as $i => $html) {
            $this->createPost(100 + $i, $html);
            $result = $this->migrator->analyze(100 + $i);
            $this->assertTrue($result['has_html'], "Failed to detect HTML in: {$html}");
        }
    }

    public function testDetectsVariousMarkdownPatterns(): void
    {
        $markdownCases = [
            '# Heading',
            '## Subheading',
            '**bold text**',
            '*italic text*',
            '[link text](http://example.com)',
            '- list item',
            '* list item',
            '1. numbered item',
            '```code block```',
            '> blockquote',
        ];

        foreach ($markdownCases as $i => $md) {
            $this->createPost(200 + $i, $md);
            $result = $this->migrator->analyze(200 + $i);
            $this->assertTrue($result['has_markdown'], "Failed to detect Markdown in: {$md}");
        }
    }

    public function testShortcodeProtection(): void
    {
        $content = '<p>Text before</p> [gallery ids="1,2,3"] <p>Text after</p>';
        $this->createPost(40, $content);

        $result = $this->migrator->migrate(40, dryRun: true);

        // Shortcode should be preserved in output
        $this->assertStringContainsString('[gallery ids="1,2,3"]', $result['converted']);
    }

    public function testPlaceholderTokenInContentIsNotClobbered(): void
    {
        // A literal that matches the legacy deterministic placeholder shape must
        // survive untouched: the per-run nonce keeps real tokens distinct from it.
        $content = '<p>Text before [gallery ids="1,2,3"] and a literal '
            . 'WPDJOTSHORTCODE0MARK token in prose.</p>';
        $this->createPost(42, $content);

        $result = $this->migrator->migrate(42, dryRun: true);

        $this->assertStringContainsString('[gallery ids="1,2,3"]', $result['converted']);
        $this->assertStringContainsString('WPDJOTSHORTCODE0MARK', $result['converted']);
    }

    public function testSelfClosingShortcode(): void
    {
        $this->createPost(41, 'Text [br/] more text');

        $result = $this->migrator->analyze(41);

        $this->assertTrue($result['has_shortcodes']);
        $this->assertContains('br', $result['shortcodes']);
    }

    public function testEnclosingShortcode(): void
    {
        $this->createPost(42, '[caption]Image caption here[/caption]');

        $result = $this->migrator->analyze(42);

        $this->assertTrue($result['has_shortcodes']);
        $this->assertContains('caption', $result['shortcodes']);
    }

    public function testMixedHtmlAndMarkdown(): void
    {
        // Content with both HTML and Markdown
        $content = "<div class=\"wrapper\">\n\n# Heading\n\nThis is **bold** and *italic*.\n\n</div>";
        $this->createPost(50, $content);

        $result = $this->migrator->analyze(50);

        $this->assertTrue($result['has_html']);
        $this->assertTrue($result['has_markdown']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testMixedContentMigration(): void
    {
        // Content with both HTML and Markdown
        $content = '<p>HTML paragraph with **markdown bold**</p>';
        $this->createPost(51, $content);

        $result = $this->migrator->migrate(51, dryRun: true);

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['converted']);
    }

    public function testPreservesNewlinesInHtmlMigration(): void
    {
        $content = "<p>Paragraph 1</p>\n\n<p>Paragraph 2</p>\n\n<p>Paragraph 3</p>";
        $this->createPost(60, $content);

        $result = $this->migrator->migrate(60, dryRun: true);

        $this->assertTrue($result['success']);
        // Should have newlines between converted paragraphs
        $this->assertStringContainsString("\n", $result['converted']);
    }

    public function testPreservesNewlinesInMarkdownMigration(): void
    {
        $content = "# Heading\n\nParagraph 1\n\nParagraph 2";
        $this->createPost(61, $content);

        $result = $this->migrator->migrate(61, dryRun: true);

        $this->assertTrue($result['success']);
        // Converted content should preserve structure
        $this->assertStringContainsString("\n", $result['converted']);
    }

    public function testPreservesCodeBlockNewlinesInMigration(): void
    {
        $content = "```php\nline1\nline2\nline3\n```";
        $this->createPost(62, $content);

        $result = $this->migrator->migrate(62, dryRun: true);

        $this->assertTrue($result['success']);
        // Code block content should preserve internal newlines
        $converted = $result['converted'];
        $this->assertStringContainsString('line1', $converted);
        $this->assertStringContainsString('line2', $converted);
        $this->assertStringContainsString('line3', $converted);
    }

    public function testPreservesListNewlinesInMigration(): void
    {
        $content = "<ul>\n<li>Item 1</li>\n<li>Item 2</li>\n<li>Item 3</li>\n</ul>";
        $this->createPost(63, $content);

        $result = $this->migrator->migrate(63, dryRun: true);

        $this->assertTrue($result['success']);
        // Should convert to Djot list format
        $converted = $result['converted'];
        $this->assertStringContainsString('Item 1', $converted);
        $this->assertStringContainsString('Item 2', $converted);
        $this->assertStringContainsString('Item 3', $converted);
    }

    public function testSecondMigrationKeepsTheBackup(): void
    {
        global $wp_test_posts, $wp_test_comments;
        $original = '<p>Hello <strong>Berlin</strong></p>';
        $this->createPost(70, $original);
        $this->createComment(70, $original);

        $this->assertTrue($this->migrator->migrate(70)['success']);
        $this->assertTrue($this->migrator->migrateComment(70)['success']);

        $this->assertFalse($this->migrator->migrate(70, force: true)['success']);
        $this->assertFalse($this->migrator->migrateComment(70)['success']);
        $this->assertSame('Hello *Berlin*', trim($wp_test_posts[70]->post_content));
        $this->assertSame('Hello *Berlin*', trim($wp_test_comments[70]->comment_content));

        $this->migrator->rollback(70);
        $this->migrator->rollbackComment(70);
        $this->assertSame($original, $wp_test_posts[70]->post_content);
        $this->assertSame($original, $wp_test_comments[70]->comment_content);

        // A rollback makes the next migration possible again
        $this->assertTrue($this->migrator->migrate(70)['success']);
    }

    public function testMigrationKeepsALegacyBackup(): void
    {
        global $wp_test_meta;
        $this->createPost(71, 'Hello *Berlin*');
        $wp_test_meta[71]['_wp_djot_original_content'] = '<b>Hello</b>';

        $this->assertFalse($this->migrator->migrate(71)['success']);
        $this->assertArrayNotHasKey('_wpdjot_original_content', $wp_test_meta[71]);
    }

    public function testFailedMigrationLeavesNoBackup(): void
    {
        global $wp_test_meta, $wp_test_update_error;
        $this->createPost(72, '<p>Hello</p>');

        $wp_test_update_error = true;
        try {
            $this->assertFalse($this->migrator->migrate(72)['success']);
        } finally {
            $wp_test_update_error = false;
        }

        $this->assertSame([], $wp_test_meta[72]);
        $this->assertTrue($this->migrator->migrate(72)['success']);
    }

    public function testMigrationStopsWithoutABackup(): void
    {
        global $wp_test_posts, $wp_test_comments, $wp_test_meta_error;
        $this->createPost(60, '<p>One</p>');
        $wp_test_comments[60] = (object)['comment_ID' => 60, 'comment_content' => '<p>One</p>'];

        $wp_test_meta_error = true;
        $post = $this->migrator->migrate(60);
        $comment = $this->migrator->migrateComment(60);
        $wp_test_meta_error = false;

        $this->assertFalse($post['success']);
        $this->assertFalse($comment['success']);
        $this->assertSame('<p>One</p>', $wp_test_posts[60]->post_content);
        $this->assertSame('<p>One</p>', $wp_test_comments[60]->comment_content);
    }

    public function testEmptyOriginalCountsAsBackup(): void
    {
        $this->createPost(61, '');

        $this->assertTrue($this->migrator->migrate(61)['success']);
        $this->assertFalse($this->migrator->migrate(61)['success']);
        $this->assertTrue($this->migrator->rollback(61)['success']);
    }

    public function testLongLinesSurviveTheMixedConversion(): void
    {
        $sample = str_repeat('x', 1_100_000);
        $this->createPost(62, "<p>**test**</p>\n\n```json\n" . $sample . "\n```");

        $result = $this->migrator->migrate(62, true);

        $this->assertTrue($result['success']);
        $this->assertTrue(trim($result['converted'] ?? '') === "*test*\n\n```json\n" . $sample . "\n```");
    }

    public function testLongAttributesSurviveWithoutJit(): void
    {
        $jit = (string)ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        try {
            $this->createPost(63, '<p>**Hello** <img src=data:image/png;base64,' . str_repeat('A', 1_100_000) . '> trailing.</p>');
            $result = $this->migrator->migrate(63, true);
        } finally {
            ini_set('pcre.jit', $jit);
        }

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith('*Hello*', $result['converted'] ?? '');
        $this->assertStringEndsWith('trailing.', trim($result['converted'] ?? ''));
    }

    public function testMigrationAndRollbackKeepBackslashes(): void
    {
        global $wp_test_posts, $wp_test_comments;
        $original = 'See C:\Users\Ada\Notes and \\server "quoted"';
        $this->createPost(73, $original);
        $this->createComment(73, $original);

        $this->migrator->migrate(73);
        $this->migrator->migrateComment(73);
        $this->assertSame($original, $wp_test_posts[73]->post_content);
        $this->assertSame($original, $wp_test_comments[73]->comment_content);

        $this->migrator->rollback(73);
        $this->migrator->rollbackComment(73);
        $this->assertSame($original, $wp_test_posts[73]->post_content);
        $this->assertSame($original, $wp_test_comments[73]->comment_content);
    }

    public function testShortcodesInsideBlocksAreRestored(): void
    {
        $content = "<!-- wp:shortcode -->\n[gallery ids=\"1\"]\n<!-- /wp:shortcode -->\n\n<p>a</p>\n\n[video src=\"b\"]";
        $this->createPost(74, $content);

        $converted = $this->migrator->migrate(74, dryRun: true, force: true)['converted'];

        $this->assertStringContainsString("<!-- wp:shortcode -->\n[gallery ids=\"1\"]\n<!-- /wp:shortcode -->", $converted);
        $this->assertStringContainsString('[video src="b"]', $converted);
        $this->assertStringNotContainsString('WPDJOT', $converted);
    }

    #[DataProvider('provideMixedContent')]
    public function testMixedContentKeepsItsStructure(string $content, string $expected): void
    {
        $this->createPost(75, $content);
        $this->createComment(75, $content);

        $this->assertSame($expected, $this->migrator->migrate(75, dryRun: true)['converted']);
        $this->assertSame($expected, $this->migrator->migrateComment(75, dryRun: true)['converted']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideMixedContent(): array
    {
        return [
            'list after a heading' => ["<h2>News</h2>\n\n- one\n- two", "## News\n\n- one\n- two"],
            'no blank lines' => ["<h2>A</h2>\n- one\n- two\n<p>after</p>\n**b**", "## A\n\n- one\n- two\n\nafter\n\n*b*"],
            'Markdown inside a paragraph' => ['<p>Text with **bold** and `a*b`</p>', 'Text with *bold* and `a*b`'],
            'Markdown inside a div' => [
                "<div class=\"wrapper\">\n\n# Heading\n\nThis is **bold**.\n\n</div>",
                "::: wrapper\n# Heading\n\nThis is *bold*.\n:::",
            ],
            'nested divs' => [
                "<div class=\"a\">\n<div class=\"b\">\n\n- x\n\n</div>\n</div>",
                ":::: a\n::: b\n- x\n:::\n::::",
            ],
            'inline elements' => [
                "**b** <a href=\"/x\">y *z*</a><br>\n<strong>c </strong>d <span class=\"k\">s</span>\n\n- e",
                "*b* [y _z_](/x)\\\n*c* d [s]{.k}\n\n- e",
            ],
            'HTML in code' => [
                "<p>a</p>\n\n```html\n<p>b</p>\n\n<b>c</b>\n```\n\n`<br>` **d**",
                "a\n\n```html\n<p>b</p>\n\n<b>c</b>\n```\n\n`<br>` *d*",
            ],
            'HTML in list items and quotes' => [
                "- <p>x **y**</p>\n- z\n\n  <ul><li>k</li><li>j</li></ul>\n\n> <p>q</p>",
                "- x *y*\n\n- z\n\n  - k\n  - j\n\n> q",
            ],
            'quote with blocks' => [
                "<p>a</p>\n\n<blockquote>\n\n- b\n- c\n\nd\n\n</blockquote>",
                "a\n\n> - b\n> - c\n>\n> d",
            ],
            'missing end tag' => ["<p>One\n\n- two", "One\n\n- two"],
            'end of a tag inside an attribute' => ['<p title="A > B">Hello **there**!</p>', "{title=\"A > B\"}\nHello *there*!"],
            'indented elements in a div' => [
                "<div>\n    <p>One</p>\n\n    <p>**two**</p>\n</div>",
                "One\n\n*two*",
            ],
            'comments' => [
                "<p>**a**</p>\n\n<!-- editorial\n\nnote -->\n\n<!--more-->\n\nb `<!-- c -->`",
                "*a*\n\n<!--more-->\n\nb `<!-- c -->`",
            ],
            'comment in a list item' => [
                "<p>**a**</p>\n\n- item\n\n    <!-- editorial -->\n    next",
                "*a*\n\n- item\n\n    next",
            ],
            'comment before text in a list item' => [
                "<p>**a**</p>\n\n- item\n\n  <!-- editorial -->next",
                "*a*\n\n- item\n\n  next",
            ],
            'element behind a fence in a list item' => [
                "<p>**a**</p>\n\n- ~~~\n  x\n\n<p>out</p>\n\n<!-- editor -->",
                "*a*\n\n- ~~~\n  x\n\nout",
            ],
            'element behind a fence below a list item' => [
                "<p>**a**</p>\n\n- b\n\n  ~~~html\n  <b>c</b>\n    ~~~\n\n<p>out</p>",
                "*a*\n\n- b\n\n  ~~~html\n  <b>c</b>\n    ~~~\n\nout",
            ],
            'element in a fence in a fence below a list item' => [
                "<p>**a**</p>\n\n- b\n\n  ~~~\n      ~~~\n  <b>x</b>\n  ~~~",
                "*a*\n\n- b\n\n  ~~~\n      ~~~\n  <b>x</b>\n  ~~~",
            ],
            'element behind a fence in a wide list item' => [
                "<p>**a**</p>\n\n10. ~~~html\n    x\n       ~~~\n\n    <p>out</p>",
                "*a*\n\n10. ~~~html\n    x\n       ~~~\n\n    out",
            ],
            'element in a fence in a fence' => [
                "<p>**a**</p>\n\n~~~html\n    ~~~\n<b>x</b>\n~~~",
                "*a*\n\n~~~html\n    ~~~\n<b>x</b>\n~~~",
            ],
            'comment after a comparison' => ["<p>**a**</p>\n\nx<y\n\n<!-- <p>draft</p> -->", "*a*\n\nx<y"],
            'comment between two lines' => ["<p>**a**</p>\n\nText\n<!-- note -->\nmore", "*a*\n\nText\nmore"],
            'comment that starts with more' => ["<p>**a**</p>\n\n<!--More info for editors-->\n\nb", "*a*\n\nb"],
            'comment with indented elements' => [
                "<p>**a**</p>\n\n<!-- old\n\n    <p>draft</p>\n-->\n\nb",
                "*a*\n\nb",
            ],
            'elements in a nested list' => [
                "<p>**a**</p>\n\n- b\n\n    - <em>c</em>\n\n        <em>d</em>",
                "*a*\n\n- b\n\n    - _c_\n\n        _d_",
            ],
            'indented code without HTML' => ["<p>**a**</p>\n\n    x < 1\n\nb", "*a*\n\n```\nx < 1\n```\n\nb"],
            'fence in a list item' => [
                "<p>**a**</p>\n\n- ~~~ html\n  <b>x</b> <!-- y -->\n  ~~~\n\n<p>b</p>",
                "*a*\n\n- ~~~ html\n  <b>x</b> <!-- y -->\n  ~~~\n\nb",
            ],
            'indented comment in a div' => [
                "<div>\n    <p>**a**</p>\n\n    <!-- note -->\n    <p>b</p>\n</div>",
                "*a*\n\nb",
            ],
            'missing end tag around an element' => [
                '<div><div>**text**</div><p>More **test**</p>',
                "*text*\n\nMore *test*",
            ],
            'elements without a Djot form' => ["**news**\n\n<section><p>Detail</p></section>", "*news*\n\nDetail"],
            'pipe in a table cell' => [
                '<table><tr><th>**what** | `a|b` here</th><th>B</th></tr></table>',
                "| *what* \\| `a|b` here | B |\n|---|---|",
            ],
            'line break in a table' => ["| a<br>b | *c* |\n|---|---|\n| 1 | 2 |", "| a b | _c_ |\n|---|---|\n| 1 | 2 |"],
        ];
    }

    #[DataProvider('provideCommentsWithoutHtml')]
    public function testCommentsAreRemovedWithoutHtml(string $content, string $expected): void
    {
        $this->createPost(77, $content);
        $this->createComment(77, $content);

        $this->assertSame($expected, trim($this->migrator->migrate(77, dryRun: true)['converted'] ?? ''));
        $this->assertSame($expected, trim($this->migrator->migrateComment(77, dryRun: true)['converted'] ?? ''));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCommentsWithoutHtml(): array
    {
        return [
            'Markdown' => ["# T\n\n<!-- note -->\n\n**b**", "# T\n\n*b*"],
            'in a line' => ['**a** <!-- note -->b', '*a* b'],
            'in a list' => ["- **a**\n\n    <!-- note -->\n    b", "- *a*\n\n    b"],
            'plain text' => ["a\n\n<!-- note -->\n\nb", "a\n\n\nb"],
            'markers' => ["**a**\n\n<!--more-->\n\nb\n\n<!--nextpage-->\n\nc", "*a*\n\n<!--more-->\n\nb\n\n<!--nextpage-->\n\nc"],
            'code' => ["**a** `<!-- b -->`\n\n```\n<!-- c -->\n```", "*a* `<!-- b -->`\n\n```\n<!-- c -->\n```"],
            'two comments around text' => ["<!-- one -->Body\n\nb **c**\n\n<!-- two -->", "Body\n\nb *c*"],
            'escaped comment' => ['**a** \<!-- b -->', '*a* \<!-- b -->'],
            'comment tags in code' => ['**a** `<!--` and `-->` b', '*a* `<!--` and `-->` b'],
            'comment without an end in code' => ['**a** `<!--`', '*a* `<!--`'],
            'Markdown between comment tags in code' => ["`<!--` **a**\n\n`-->` <!-- c -->b", "`<!--` *a*\n\n`-->` b"],
            'two comments and a backtick' => ["**a**\n\n<!-- b -->`\t<!-- c -->d", "*a*\n\n\\`\td"],
            'escaped backslash before a comment' => ['**a** \\\\<!-- b -->c', '*a* \\\\c'],
            'comment tags in a comment in code' => ["**a**\n\n```\n<!-- <!-- b --> -->\n```", "*a*\n\n```\n<!-- <!-- b --> -->\n```"],
            'indented text in a comment in plain text' => ["a\n\n<!-- b\n\n    <c>\n-->\n\nd", "a\n\n\nd"],
            'escaped backslash before a comment with code' => ['**a** \\\\<!--`b` -->c', '*a* \\\\c'],
            'comment with code' => ['**a** <!-- `b` -->c', '*a* c'],
            'indented code' => ["**a**\n\n    <!-- b -->", "*a*\n\n```\n<!-- b -->\n```"],
            'indented code in a quote' => ["**a**\n\n>     <!-- b -->", "*a*\n\n> ```\n> <!-- b -->\n> ```"],
            'indented code in a list' => ["**a**\n\n-     <!-- b -->", "*a*\n\n- ```\n  <!-- b -->\n  ```"],
            'indented code below a heading' => ["# A\n    <!-- b -->", "# A\n\n```\n<!-- b -->\n```"],
            'plain code' => ['a `<!-- b -->` <!-- c -->d', 'a `<!-- b -->` d'],
            'noteaser, which Djot would print' => ["**a**\n\n<!--more--><!--noteaser-->\n\nb", "*a*\n\n<!--more-->\n\nb"],
            'indented code without a comment' => [
                "**a** <!-- note -->\n\n    <section>",
                "*a* \n\n```\n<section>\n```",
            ],
        ];
    }

    #[DataProvider('provideUncertainContent')]
    public function testUncertainPlacesStopTheMigration(string $content, string $quote): void
    {
        global $wp_test_posts, $wp_test_comments, $wp_test_meta;
        $this->createPost(76, $content);
        $this->createComment(76, $content);

        $post = $this->migrator->migrate(76, force: true);
        $comment = $this->migrator->migrateComment(76);

        $this->assertFalse($post['success']);
        $this->assertFalse($comment['success']);
        $this->assertStringContainsString($quote, $post['message']);
        $this->assertSame($content, $wp_test_posts[76]->post_content);
        $this->assertSame($content, $wp_test_comments[76]->comment_content);
        $this->assertSame([], $wp_test_meta);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideUncertainContent(): array
    {
        return [
            'comment that can be code' => ["<p>**a**</p>\n\n    <!-- <p>example</p> -->", '<!-- <p>example</p> -->'],
            'at the start' => ["    <!-- example -->text\n\n<p>**a**</p>", '<!-- example -->text'],
            'element that can be code' => ["<p>**a**</p>\n\nSee:\n\n    <div>\n      <b>x</b>\n    </div>", '<div>'],
            'element behind a tab' => ["<p>**a**</p>\n\n\t<div>x</div>", '<div>x</div>'],
            'code in a list item' => ["<p>**a**</p>\n\n- b\n\n      <em>c</em>", '<em>c</em>'],
            'second line of code' => ["<p>**a**</p>\n\n    x\n    <em>c</em>", '<em>c</em>'],
            'comment that can start in code' => ['**a** `<!--` b --> c', '<!--` b -->'],
            'comment that can start in a fence' => ["**a**\n\n~~~\n<!--\n~~~\n\nb\n\n~~~\n-->\n~~~\n\n<!--\n~~~\n-->", '<!--'],
            'comment that starts in indented code' => ["**a**\n\n    <!-- b\n\nc -->", '<!-- b'],
            'indented comment in plain text' => ["a\n\n    <!-- b\n\nc --> d", '<!-- b'],
            'comment start in code and its end behind a comment' => ["```\n<!--\n```\n\n<!-- b -->c --> d", '<!-- b -->c'],
            'comment start between escaped backticks' => ['**a** \` b `<!--` c \` --> d', '<!--` c'],
            'indented tag behind a comment in plain text' => ["a\n\n<!-- b\n\n    -->\n    <x>c", '<x>c'],
            'comment start in code over two lines' => ["**a** `b\n\\\\<!--` c `-->", '<!--` c'],
            'code before a comment with code' => ['**a** `b` <!-- `c` -->d', '<!-- `c` -->d'],
            'backtick in a heading before a comment' => ["## b ` c\n**a** `<!--` d `--> e", '<!--` d'],
            'comment start behind a comment in code' => ['**a** `b <!-- c --> <!--` d `--> e', '<!--` d'],
            'attribute with spaces' => ['**a** <span title= "<!--">b</span> <!-- c -->d', '<!--">b</span> <!-- c -->'],
            'attribute with an apostrophe' => ['**a** <span title="it\'s > <!--">b</span> -->d', '<!--">b</span> -->'],
            'Markdown with a comment without an end' => ["**a**\n\n<!-- b", '<!-- b'],
            'comment without an end' => ["<p>**a**</p>\n\n<!-- b", '<!-- b'],
            'comment opener in an attribute' => ['**a** <span title="<!--">b</span> <!-- c -->d', '<!--">b</span> <!-- c -->'],
        ];
    }

    private function createPost(int $id, string $content): void
    {
        global $wp_test_posts;
        $wp_test_posts[$id] = (object)[
            'ID' => $id,
            'post_content' => $content,
            'post_type' => 'post',
            'post_status' => 'publish',
        ];
    }

    private function createComment(int $id, string $content): void
    {
        global $wp_test_comments;
        $wp_test_comments[$id] = (object)[
            'comment_ID' => $id,
            'comment_content' => $content,
            'comment_approved' => '1',
        ];
    }

    // Comment migration tests

    public function testAnalyzeCommentDetectsHtml(): void
    {
        $this->createComment(1, '<p>This is <strong>HTML</strong> comment</p>');

        $result = $this->migrator->analyzeComment(1);

        $this->assertTrue($result['has_html']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testAnalyzeCommentDetectsMarkdown(): void
    {
        $this->createComment(2, '**bold** and *italic*');

        $result = $this->migrator->analyzeComment(2);

        $this->assertTrue($result['has_markdown']);
        $this->assertTrue($result['can_auto_migrate']);
    }

    public function testAnalyzeCommentNonExistent(): void
    {
        $result = $this->migrator->analyzeComment(999);

        $this->assertFalse($result['can_auto_migrate']);
        $this->assertEquals('unknown', $result['complexity']);
    }

    public function testMigrateCommentDryRun(): void
    {
        $original = '<p>Comment with <strong>HTML</strong></p>';
        $this->createComment(10, $original);

        $result = $this->migrator->migrateComment(10, dryRun: true);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('Dry run', $result['message']);

        // Verify content was NOT changed
        global $wp_test_comments;
        $this->assertEquals($original, $wp_test_comments[10]->comment_content);
    }

    public function testMigrateCommentActual(): void
    {
        $original = '<p>Comment with <strong>HTML</strong></p>';
        $this->createComment(11, $original);

        $result = $this->migrator->migrateComment(11, dryRun: false);

        $this->assertTrue($result['success']);

        // Verify backup was created
        global $wp_test_comment_meta;
        $this->assertEquals($original, $wp_test_comment_meta[11]['_wpdjot_original_comment']);

        // Verify content was changed
        global $wp_test_comments;
        $this->assertNotEquals($original, $wp_test_comments[11]->comment_content);
    }

    public function testRollbackComment(): void
    {
        $original = '<p>Original comment</p>';
        $this->createComment(20, $original);

        // Migrate first
        $this->migrator->migrateComment(20, dryRun: false);

        // Then rollback
        $result = $this->migrator->rollbackComment(20);

        $this->assertTrue($result['success']);

        // Verify content was restored
        global $wp_test_comments;
        $this->assertEquals($original, $wp_test_comments[20]->comment_content);

        // Verify backup was removed
        global $wp_test_comment_meta;
        $this->assertArrayNotHasKey('_wpdjot_original_comment', $wp_test_comment_meta[20] ?? []);
    }

    public function testRollbackCommentNoBackup(): void
    {
        $this->createComment(21, 'Some comment');

        $result = $this->migrator->rollbackComment(21);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No backup', $result['message']);
    }
}
