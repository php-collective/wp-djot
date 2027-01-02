<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use Djot\Node\Inline\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use WpDjot\Converter;
use WpDjot\Parser\LegacyBlockParser;

class ConverterTest extends TestCase
{
    private Converter $converter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->converter = new Converter(safeMode: false);
    }

    protected function tearDown(): void
    {
        global $wp_test_options, $wp_test_locale;
        $wp_test_options = null;
        $wp_test_locale = null;
        parent::tearDown();
    }

    public function testPreservesInternalNewlines(): void
    {
        $djot = "# Heading\n\nParagraph 1\n\nParagraph 2";

        $html = $this->converter->convert($djot);

        // Should have separate paragraphs
        $this->assertStringContainsString('<h1>', $html);
        $this->assertStringContainsString('Paragraph 1', $html);
        $this->assertStringContainsString('Paragraph 2', $html);
        // Two separate paragraphs, not merged
        $this->assertEquals(2, substr_count($html, '<p>'));
    }

    public function testNumericReferenceLabelsDoNotCrashParser(): void
    {
        $converter = new DjotConverter();

        $html = $converter->convert("[1]: https://example.com\n\nPlain text\n");

        $this->assertSame("<p>Plain text</p>\n", $html);
    }

    public function testHeadingIdsAreAsciiFolded(): void
    {
        // djot 0.1.29 changed the default slugger to keep non-ASCII characters.
        // wp-djot pins the legacy ASCII-folded ids via AsciiHeadingIdsExtension so
        // existing anchor and permalink URLs keep resolving after the upgrade.
        $html = $this->converter->convertArticle("# Über Café\n");

        $this->assertStringContainsString('id="Uber-Cafe"', $html);
        $this->assertStringNotContainsString('id="Über-Café"', $html);
    }

    public function testPreservesCodeBlockNewlines(): void
    {
        $djot = "```\nline1\nline2\nline3\n```";

        $html = $this->converter->convert($djot);

        $this->assertStringContainsString('<code>', $html);
        // Newlines should be preserved inside code block
        $this->assertStringContainsString("line1\nline2\nline3", $html);
    }

    public function testPreservesListNewlines(): void
    {
        $djot = "- Item 1\n- Item 2\n- Item 3";

        $html = $this->converter->convert($djot);

        $this->assertStringContainsString('<ul>', $html);
        $this->assertEquals(3, substr_count($html, '<li>'));
    }

    public function testNormalizesWindowsLineEndings(): void
    {
        $djot = "Line 1\r\n\r\nLine 2";

        $html = $this->converter->convert($djot);

        // Should still create two paragraphs
        $this->assertEquals(2, substr_count($html, '<p>'));
    }

    public function testNormalizesOldMacLineEndings(): void
    {
        $djot = "Line 1\r\rLine 2";

        $html = $this->converter->convert($djot);

        // Should still create two paragraphs
        $this->assertEquals(2, substr_count($html, '<p>'));
    }

    public function testTrimsLeadingTrailingWhitespace(): void
    {
        $djot = "\n\n  # Heading  \n\n";

        $html = $this->converter->convert($djot);

        $this->assertStringContainsString('<h1>', $html);
        $this->assertStringContainsString('Heading', $html);
    }

    public function testBlockquoteNewlines(): void
    {
        $djot = "> Line 1\n> Line 2\n>\n> Line 3";

        $html = $this->converter->convert($djot);

        $this->assertStringContainsString('<blockquote>', $html);
    }

    public function testPreservesMultipleBlankLines(): void
    {
        // In Djot, multiple blank lines between paragraphs should still result in separate paragraphs
        $djot = "Paragraph 1\n\n\n\nParagraph 2";

        $html = $this->converter->convert($djot);

        $this->assertEquals(2, substr_count($html, '<p>'));
    }

    public function testDivBlockNewlines(): void
    {
        $djot = "::: note\nLine 1\n\nLine 2\n:::";

        $html = $this->converter->convert($djot);

        $this->assertStringContainsString('class="note"', $html);
    }

    public function testSafeModePreservesNewlines(): void
    {
        $safeConverter = new Converter(safeMode: true);
        $djot = "# Heading\n\nParagraph 1\n\nParagraph 2";

        $html = $safeConverter->convert($djot);

        $this->assertEquals(2, substr_count($html, '<p>'));
    }

    public function testAbbreviationRendering(): void
    {
        // Test the abbreviation rendering logic directly using DjotConverter
        $djotConverter = new DjotConverter(safeMode: false);

        // Add the abbreviation handler (same logic as Plugin::customizeConverter)
        $djotConverter->getRenderer()->on('render.span', function (RenderEvent $event): void {
            $node = $event->getNode();
            $abbr = $node->getAttribute('abbr');

            if ($abbr === null) {
                return;
            }

            $attrStr = ' title="' . htmlspecialchars((string)$abbr, ENT_QUOTES, 'UTF-8') . '"';

            foreach ($node->getAttributes() as $key => $value) {
                if ($key === 'abbr') {
                    continue;
                }
                $attrStr .= ' ' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
                    . '="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '"';
            }

            $children = '';
            foreach ($node->getChildren() as $child) {
                if ($child instanceof Text) {
                    $children .= htmlspecialchars($child->getContent(), ENT_NOQUOTES, 'UTF-8');
                }
            }

            $event->setHtml('<abbr' . $attrStr . '>' . $children . '</abbr>');
            $event->preventDefault();
        });

        $djot = '[CSS]{abbr="Cascading Style Sheets"}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<abbr', $html);
        $this->assertStringContainsString('title="Cascading Style Sheets"', $html);
        $this->assertStringContainsString('>CSS</abbr>', $html);
    }

    public function testAbbreviationWithAdditionalAttributes(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);

        $djotConverter->getRenderer()->on('render.span', function (RenderEvent $event): void {
            $node = $event->getNode();
            $abbr = $node->getAttribute('abbr');

            if ($abbr === null) {
                return;
            }

            $attrStr = ' title="' . htmlspecialchars((string)$abbr, ENT_QUOTES, 'UTF-8') . '"';

            foreach ($node->getAttributes() as $key => $value) {
                if ($key === 'abbr') {
                    continue;
                }
                $attrStr .= ' ' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
                    . '="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '"';
            }

            $children = '';
            foreach ($node->getChildren() as $child) {
                if ($child instanceof Text) {
                    $children .= htmlspecialchars($child->getContent(), ENT_NOQUOTES, 'UTF-8');
                }
            }

            $event->setHtml('<abbr' . $attrStr . '>' . $children . '</abbr>');
            $event->preventDefault();
        });

        $djot = '[HTML]{abbr="HyperText Markup Language" .tech-term}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<abbr', $html);
        $this->assertStringContainsString('title="HyperText Markup Language"', $html);
        $this->assertStringContainsString('class="tech-term"', $html);
        $this->assertStringContainsString('>HTML</abbr>', $html);
    }

    public function testSpanWithoutAbbrRemainsSpan(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);

        $djotConverter->getRenderer()->on('render.span', function (RenderEvent $event): void {
            $node = $event->getNode();
            $abbr = $node->getAttribute('abbr');

            if ($abbr === null) {
                return;
            }

            $event->setHtml('<abbr>test</abbr>');
            $event->preventDefault();
        });

        $djot = '[regular text]{.highlight}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<span', $html);
        $this->assertStringContainsString('class="highlight"', $html);
        $this->assertStringNotContainsString('<abbr', $html);
    }

    public function testKbdRendering(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);
        $this->addSemanticSpanHandler($djotConverter);

        $djot = '[Ctrl+C]{kbd=""}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<kbd', $html);
        $this->assertStringContainsString('>Ctrl+C</kbd>', $html);
    }

    public function testKbdWithClass(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);
        $this->addSemanticSpanHandler($djotConverter);

        $djot = '[Ctrl+V]{kbd="" .shortcut}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<kbd', $html);
        $this->assertStringContainsString('class="shortcut"', $html);
        $this->assertStringContainsString('>Ctrl+V</kbd>', $html);
    }

    public function testDfnRendering(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);
        $this->addSemanticSpanHandler($djotConverter);

        $djot = '[API]{dfn=""}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<dfn', $html);
        $this->assertStringContainsString('>API</dfn>', $html);
        $this->assertStringNotContainsString('title=', $html);
    }

    public function testDfnWithTitle(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);
        $this->addSemanticSpanHandler($djotConverter);

        $djot = '[API]{dfn="Application Programming Interface"}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<dfn', $html);
        $this->assertStringContainsString('title="Application Programming Interface"', $html);
        $this->assertStringContainsString('>API</dfn>', $html);
    }

    public function testCombinedDfnAndAbbr(): void
    {
        $djotConverter = new DjotConverter(safeMode: false);
        $this->addSemanticSpanHandler($djotConverter);

        $djot = '[HST]{dfn="" abbr="Hubble Space Telescope"}';
        $html = $djotConverter->convert($djot);

        $this->assertStringContainsString('<dfn>', $html);
        $this->assertStringContainsString('<abbr title="Hubble Space Telescope">HST</abbr>', $html);
        $this->assertStringContainsString('</dfn>', $html);
    }

    public function testTorchlightSpecialLineAttributesAreKsesSafe(): void
    {
        if (!class_exists(\Torchlight\Engine\Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        // The engine glues the class attribute onto the preceding quoted style
        // value on highlight/diff lines (`style="..."class='line ...'`). That
        // markup survives string assertions, but wp_kses drops the mangled
        // attribute run at render time, so the line loses its classes (and
        // with them the gutter padding + accent styles). The extension must
        // emit a space between the attributes.
        $html = $this->converter->convertArticle("``` php\na(); // [tl! highlight]\nb(); // [tl! ++]\nc(); // [tl! --]\n```");

        $this->assertStringContainsString('line-highlight', $html);
        $this->assertStringContainsString('line-add', $html);
        $this->assertStringContainsString('line-remove', $html);
        $this->assertDoesNotMatchRegularExpression('/["\']class=/', $html);
    }

    public function testTorchlightThemeSettingIsApplied(): void
    {
        if (!class_exists(\Torchlight\Engine\Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter(
            safeMode: false,
            torchlightTheme: 'github-dark',
        );

        $html = $converter->convertArticle("``` php\necho 1;\n```");

        $this->assertStringContainsString('github-dark', $html);
        $this->assertStringNotContainsString('github-light', $html);
    }

    public function testTorchlightDarkThemeEnablesDualThemeRendering(): void
    {
        if (!class_exists(\Torchlight\Engine\Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter(
            safeMode: false,
            torchlightTheme: 'github-light',
            torchlightDarkTheme: 'github-dark',
        );

        $html = $converter->convertArticle("``` php\necho 1;\n```");

        // Dual-theme rendering: both palettes in one pass, the dark one as
        // --phiki-dark-* CSS variables the front end can activate.
        $this->assertStringContainsString('github-light', $html);
        $this->assertStringContainsString('github-dark', $html);
        $this->assertStringContainsString('--phiki-dark-color', $html);
    }

    public function testNoneProfileAllowsRawHtml(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'none',
        );

        $html = $converter->convertArticle('`<b>bold</b>`{=html}');

        $this->assertStringContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('&lt;b&gt;', $html);
    }

    public function testFullProfileAllowsRawHtml(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'full',
        );

        $html = $converter->convertArticle('`<b>bold</b>`{=html}');

        $this->assertStringContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('&lt;b&gt;', $html);
    }

    public function testArticleProfileStripsRawHtml(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
        );

        // Article profile disallows raw HTML; disallowed nodes are stripped
        // (not escaped), so the live tag never reaches output and no escaped
        // text is shown either. Surrounding content is preserved.
        $html = $converter->convertArticle('Hello `<b>bold</b>`{=html} world');

        $this->assertStringContainsString('Hello', $html);
        $this->assertStringContainsString('world', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('&lt;b&gt;', $html);
    }

    public function testCommentsNeverAllowRawHtml(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'none', // even with no profile for posts
            commentProfile: 'comment',
        );

        $html = $converter->convertComment('`<script>alert(1)</script>`{=html}');

        // Should be escaped in comments
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testFigureCaptionRendering(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
        );

        $djot = "![Sunset](sunset.jpg)\n^ A beautiful sunset";

        $html = $converter->convertArticle($djot);

        $this->assertStringContainsString('<figure>', $html);
        $this->assertStringContainsString('<figcaption>', $html);
        $this->assertStringContainsString('A beautiful sunset', $html);
    }

    public function testBlockquoteCaptionRendering(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
        );

        $djot = "> Be the change.\n^ Gandhi";

        $html = $converter->convertArticle($djot);

        $this->assertStringContainsString('<figure>', $html);
        $this->assertStringContainsString('<blockquote>', $html);
        $this->assertStringContainsString('<figcaption>', $html);
        $this->assertStringContainsString('Gandhi', $html);
    }

    public function testDefinitionListRendering(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
        );

        $djot = ": Term\n\n  Definition here";

        $html = $converter->convertArticle($djot);

        $this->assertStringContainsString('<dl>', $html);
        $this->assertStringContainsString('<dt>', $html);
        $this->assertStringContainsString('<dd>', $html);
        $this->assertStringContainsString('Term', $html);
        $this->assertStringContainsString('Definition', $html);
    }

    public function testMarkdownModeEnabled(): void
    {
        // Markdown mode makes a single newline a soft break (significantNewlines);
        // rendering it as a visible <br> is the separate post_soft_break knob.
        // The two are decoupled, so both must be set for line breaks to show.
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
            commentProfile: 'comment',
            postSoftBreak: 'br',
            commentSoftBreak: 'newline',
            markdownMode: true,
        );

        $html = $converter->convertArticle("Line 1\nLine 2");

        $this->assertStringContainsString('<br', $html);
    }

    public function testSoftBreakModeSpace(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
            commentProfile: 'comment',
            postSoftBreak: 'space',
            commentSoftBreak: 'newline',
            markdownMode: false,
        );

        $html = $converter->convertArticle("Line 1\nLine 2");

        // Should have space between lines (soft break renders as space)
        $this->assertStringContainsString('Line 1', $html);
        $this->assertStringContainsString('Line 2', $html);
    }

    public function testSmartQuotesDefaultEnglish(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
        );

        $html = $converter->convertArticle('"Hello," she said.');

        // Default English curly quotes (no extension needed)
        $this->assertStringContainsString("\u{201C}Hello,\u{201D}", $html);
    }

    public function testSmartQuotesGerman(): void
    {
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
            smartQuotesLocale: 'de',
        );

        $html = $converter->convertArticle('"Hallo," sagte sie.');

        // German uses „..."/‚...' quotes
        $this->assertStringContainsString("\u{201E}Hallo,\u{201C}", $html);
    }

    public function testSmartQuotesAutoFallback(): void
    {
        // 'auto' with no WordPress context falls back to 'en'
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
            smartQuotesLocale: 'auto',
        );

        $html = $converter->convertArticle('"Hello"');

        // Should use English quotes as fallback when get_locale() returns 'en'
        $this->assertStringContainsString("\u{201C}Hello\u{201D}", $html);
    }

    public function testSmartQuotesAppliedToComments(): void
    {
        $converter = new Converter(
            safeMode: true,
            commentProfile: 'comment',
            smartQuotesLocale: 'de',
        );

        $html = $converter->convertComment('"Hallo"');

        // German quotes should also apply to comments
        $this->assertStringContainsString("\u{201E}Hallo\u{201C}", $html);
    }

    public function testSmartQuotesDefaultsToSiteLocaleForFreshInstall(): void
    {
        global $wp_test_options, $wp_test_locale;
        // Fresh install: no saved smart_quotes_locale; site language is German.
        $wp_test_options = [];
        $wp_test_locale = 'de_DE';

        $converter = Converter::fromSettings();
        $html = $converter->convertArticle('"Hallo"');

        // The new default ('auto') follows the site language, so a German site
        // gets German quotes without the admin picking a locale manually.
        $this->assertStringContainsString("\u{201E}Hallo\u{201C}", $html);
    }

    public function testSmartQuotesAutoRebuildsAfterLocaleSwitch(): void
    {
        global $wp_test_locale;
        $converter = new Converter(
            safeMode: false,
            postProfile: 'article',
            smartQuotesLocale: 'auto',
        );

        $wp_test_locale = 'de_DE';
        $de = $converter->convertArticle('"Hallo"');
        $this->assertStringContainsString("\u{201E}Hallo\u{201C}", $de);

        // A locale switch within the same request (e.g. switch_to_locale()) must
        // produce the new locale's quotes, not the cached first-locale converter.
        $wp_test_locale = 'fr_FR';
        $fr = $converter->convertArticle('"Bonjour"');
        $this->assertStringContainsString("\u{00AB}", $fr);
        $this->assertStringNotContainsString("\u{201E}", $fr);
    }

    public function testTitlelessAbbrRendersAsPlainText(): void
    {
        // HtmlToDjot migrates a title-less <abbr> to [text]{abbr}; the semantic
        // span renderer drops it to plain text (a title-less abbr is meaningless),
        // so rendered output never leaks a <span abbr=""> wrapper or raw {abbr}.
        $converter = new Converter(safeMode: false, postProfile: 'article');

        $html = $converter->convertArticle('[CSS]{abbr}');

        $this->assertStringContainsString('CSS', $html);
        $this->assertStringNotContainsString('<span', $html);
        $this->assertStringNotContainsString('{abbr}', $html);
    }

    public function testFeedLeavesOutPageOnlyMarkup(): void
    {
        $converter = new Converter(tocEnabled: true, tocMinLevel: 1, permalinksEnabled: true, mermaidEnabled: true);
        $djot = "# Title\n\n``` mermaid\ngraph TD; A-->B\n```";

        $GLOBALS['wp_test_is_feed'] = true;
        try {
            $feed = $converter->convertArticle($djot);
        } finally {
            unset($GLOBALS['wp_test_is_feed']);
        }
        $page = $converter->convertArticle($djot);

        foreach (['wpdjot-toc', 'wpdjot-permalink', 'class="mermaid"'] as $marker) {
            $this->assertStringContainsString($marker, $page);
            $this->assertStringNotContainsString($marker, $feed);
        }
        $this->assertStringContainsString('<h1>Title</h1>', $feed);
        $this->assertStringContainsString('graph TD;', html_entity_decode(strip_tags($feed)));
    }

    public function testCommentKeepsSymbolsAsText(): void
    {
        $html = $this->converter->convertComment('Start at 14:17:11 :+1:');

        $this->assertStringContainsString('<p>Start at 14:17:11 :+1:</p>', $html);
    }

    public function testEditorCodeBlockHasNoExtraLine(): void
    {
        $html = $this->converter->convertExcerpt("``` php\necho 1;\n```");

        $this->assertStringContainsString('>echo 1;</code></pre>', $html);
    }

    public function testEditorKeepsTheAuthoredCodeFence(): void
    {
        $html = $this->converter->convertExcerpt("```php app/User.php\necho 1;\n```");

        $this->assertStringContainsString('<code class="language-php">echo 1;</code>', $html);
        $this->assertStringContainsString('data-djot-src="```php app/User.php&#10;', $html);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('editorCodeSourceProvider')]
    public function testEditorGivesEachCodeBlockItsOwnSource(string $djot, array $expected): void
    {
        preg_match_all('/<pre[^>]* data-djot-src="([^"]*)"/', $this->converter->convertExcerpt($djot), $matches);

        $this->assertSame($expected, array_map(static fn (string $source): string => rtrim(html_entity_decode($source)), $matches[1]));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function editorCodeSourceProvider(): array
    {
        return [
            'below a raw block' => ["``` =html\n<b>x</b>\n```\n\n```php a.php\nb\n```", ["```php a.php\nb\n```"]],
            'nested quotes' => ["> > ***\n> > ``` js jsx\n> > a\n> > ```\n\n``` php\nb\n```", ["``` js jsx\na\n```", "``` php\nb\n```"]],
            'list item' => ["- x\n\n  ~~~~ php\n  a\n    b\n  ~~~~", ["~~~~ php\na\n  b\n~~~~"]],
            'longer closing fence' => ["~~~php\na\n~~~~~", ["~~~php\na\n~~~~~"]],
            'unclosed' => ["- ``` php\n  a", ["``` php\na\n```"]],
            'tab indentation' => ["- x\n\n\t``` php\n\ta\n\t```", ["``` php\na\n```"]],
        ];
    }

    public function testEditorKeepsOneSourceForMermaid(): void
    {
        $html = (new Converter(mermaidEnabled: true))->convertExcerpt("~~~ mermaid\nA\n~~~");

        $this->assertStringContainsString('<pre class="mermaid" data-djot-src="~~~ mermaid&#10;A&#10;~~~">', $html);
    }

    #[DataProvider('editorContainerSourceProvider')]
    public function testEditorKeepsTheAuthoredContainer(string $djot, ?string $expected = null): void
    {
        foreach (['', "``` =html\n<b>filtered by the profile</b>\n```\n\n"] as $above) {
            preg_match_all('/<div[^>]* data-djot-src="([^"]*)"[^>]*>/', $this->converter->convertExcerpt($above . $djot), $matches);

            $this->assertSame($expected ?? $djot, html_entity_decode($matches[1][0] ?? ''));
            $this->assertSame(1, substr_count($matches[0][0] ?? '', 'data-djot-src='));
        }
    }

    /**
     * @return array<string, array{0: string, 1?: string}>
     */
    public static function editorContainerSourceProvider(): array
    {
        return [
            'tabs' => [":::: tabs\n::: tab \"A\"\n```php app/User.php\nx\n```\n:::\n::::"],
            'tabs with attributes' => ["{#a .b}\n:::: tabs\n::: tab\n### A\n\nx\n:::\n::::"],
            'raw block in a tab' => [":::: tabs\n::: tab \"A\"\ny\n\n``` =html\n<b>x</b>\n```\n:::\n::::"],
            'code group' => ["::: code-group\n\n```php a.php [A]\nx\n```\n\n:::"],
            'code group with attributes' => ["{#a}\n::: code-group\n``` php [A]\nx\n```\n:::"],
        ];
    }

    #[DataProvider('completedContainerSourceProvider')]
    public function testEditorCompletesTheContainerSource(string $djot, string $expected, bool $markdownMode = false): void
    {
        $converter = new Converter(markdownMode: $markdownMode);
        // The second round must not add anything.
        foreach ([$djot, $expected] as $source) {
            preg_match('/<div[^>]* data-djot-src="([^"]*)"/', $converter->convertExcerpt($source), $matches);

            $this->assertSame($expected, rtrim(html_entity_decode($matches[1] ?? '')));
        }
    }

    #[DataProvider('completedContainerSourceProvider')]
    public function testCompletedContainerSourceHasNoWarnings(string $djot, string $expected, bool $markdownMode = false): void
    {
        $parser = new LegacyBlockParser(collectWarnings: true, markdownMode: $markdownMode);
        $parser->parse(str_contains($djot, '# Intro') ? "# Intro\n\n" . $expected : $expected);

        $this->assertSame([], array_map(static fn (object $warning): string => $warning->getMessage(), $parser->getWarnings()));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: bool}>
     */
    public static function completedContainerSourceProvider(): array
    {
        return [
            'unclosed code group' => ["::: code-group\n``` php [A]\nx\n```", "::: code-group\n``` php [A]\nx\n```\n:::"],
            'unclosed code in it' => ["::: code-group\n``` php [A]\nx", "::: code-group\n``` php [A]\nx\n```\n:::"],
            'unclosed tilde fence with backticks' => ["::: code-group\n~~~ js [`a`]\nx", "::: code-group\n~~~ js [`a`]\nx\n~~~\n:::"],
            'unclosed code after a list' => ["::: code-group\n- ``` js\n  a\n  ```\n~~~ php\nx", "::: code-group\n- ``` js\n  a\n  ```\n~~~ php\nx\n~~~\n:::"],
            'unclosed tab' => [":::: tabs\n::: tab \"A\"\nx", ":::: tabs\n::: tab \"A\"\nx\n:::\n::::"],
            'unclosed raw block in a tab' => [":::: tabs\n::: tab\ny\n\n``` =html\nx", ":::: tabs\n::: tab\ny\n\n``` =html\nx\n```\n:::\n::::"],
            'Markdown mode' => ["::: code-group\ntext\n~~~ php\nx", "::: code-group\ntext\n~~~ php\nx\n~~~\n:::", true],
            'blank lines at the end of unclosed code' => ["> ::: code-group\n> ~~~ php\n> a\n>\n>\n\nOutside", "::: code-group\n~~~ php\na\n\n\n~~~\n:::"],
            'collapsed reference' => [
                ":::: tabs\n::: tab\n[Read][] ![Read][]\n:::\n::::\n\n[Read]: https://example.com",
                ":::: tabs\n::: tab\n[Read][] ![Read][]\n:::\n::::\n\n[Read]: https://example.com",
            ],
            'definition as code' => [
                ":::: tabs\n::: tab\n[Read][r]\n\n```\n[r]: fake\n```\n:::\n::::\n\n[r]: https://example.com",
                ":::: tabs\n::: tab\n[Read][r]\n\n```\n[r]: fake\n```\n:::\n::::\n\n[r]: https://example.com",
            ],
            'later definition wins' => [
                ":::: tabs\n::: tab\n[Read][r]\n\n[r]: /a\n:::\n::::\n\n[r]: /b",
                ":::: tabs\n::: tab\n[Read][r]\n\n[r]: /a\n:::\n::::\n\n[r]: /b",
            ],
            'table caption' => [
                ":::: tabs\n::: tab\n| a |\n^ [Read][r]\n:::\n::::\n\n[r]: /b",
                ":::: tabs\n::: tab\n| a |\n^ [Read][r]\n:::\n::::\n\n[r]: /b",
            ],
            'unclosed without a panel' => ["::: tabs\nOnly text.", "::: tabs\nOnly text.\n:::"],
            'nested div and a definition outside' => [
                "::::: tabs\n:::: tab\n### A\n\n[Read][r]\n\n::: note\nx\n:::\n::::\n:::::\n\n{title=\"A \\\"b\\\"\"}\n[r]: https://example.com",
                "::::: tabs\n:::: tab\n### A\n\n[Read][r]\n\n::: note\nx\n:::\n::::\n:::::\n\n{title=\"A \\\"b\\\"\"}\n[r]: https://example.com",
            ],
            'filtered block and a definition outside' => [
                "[r]: https://example.com\n\n:::: tabs\n::: tab\n[Read][r]\n\n``` =html\n<b>x</b>\n```\n:::\n::::",
                ":::: tabs\n::: tab\n[Read][r]\n\n``` =html\n<b>x</b>\n```\n:::\n::::\n\n[r]: https://example.com",
            ],
            'abbreviation outside' => [
                ":::: tabs\n::: tab\nHTML\n:::\n::::\n\n*[HTML]: Markup",
                ":::: tabs\n::: tab\nHTML\n:::\n::::\n\n*[HTML]: Markup",
            ],
            'definition inside' => [
                ":::: tabs\n::: tab\n[Read][r]\n\n[r]: https://example.com\n:::\n::::",
                ":::: tabs\n::: tab\n[Read][r]\n\n[r]: https://example.com\n:::\n::::",
            ],
            'heading reference' => [
                "# Intro\n\n:::: tabs\n::: tab\n[Intro][]\n:::\n::::",
                ":::: tabs\n::: tab\n[Intro][]\n:::\n::::",
            ],
        ];
    }

    public function testEditorKeepsAGroupThatEndsInACodeOpener(): void
    {
        $markdown = new Converter(markdownMode: true);
        foreach (["::: code-group\n~~~ php [A]", ":::: tabs\n::: tab \"A\"\ntext\n\n~~~ php [A]"] as $djot) {
            foreach ([$this->converter, $markdown] as $converter) {
                preg_match('/<div[^>]* data-djot-src="([^"]*)"/', $converter->convertExcerpt($djot), $matches);

                $this->assertSame($djot, html_entity_decode($matches[1] ?? ''));
            }
        }
    }

    public function testEditorPutsDefinitionsBeforeAGroupThatStaysOpen(): void
    {
        $expected = "[r]: /b\n\n:::: tabs\n::: tab\n[Read][r]\n\n%%%\nx";
        preg_match('/<div[^>]* data-djot-src="([^"]*)"/', $this->converter->convertExcerpt($expected), $matches);

        $this->assertSame($expected, html_entity_decode($matches[1] ?? ''));
    }

    public function testExcerptKeepsTabLabelsApart(): void
    {
        $html = $this->converter->convertExcerpt(":::: tabs\n{label=One}\n::: tab\nx\n:::\n{label=Two}\n::: tab\ny\n:::\n::::");

        $this->assertMatchesRegularExpression('/One\s+Two\s+x/', strip_tags($html));
    }

    public function testPostsHaveNoEventHandlersOnExtensionMarkup(): void
    {
        $converter = new Converter(mermaidEnabled: true);
        $attributes = '{onclick="alert(1)"}' . "\n";

        foreach (
            [
                '[x]{kbd="" onclick="alert(1)"}',
                $attributes . ":::: tabs\n::: tab\n## A\n\nx\n:::\n::::",
                $attributes . "::: code-group\n``` php [a]\nx\n```\n:::",
                $attributes . "``` mermaid\nA-->B\n```",
            ] as $djot
        ) {
            $this->assertStringNotContainsString('onclick', $converter->convertArticle($djot));
        }
    }

    public function testNoLineBreakBetweenTabInputAndLabel(): void
    {
        $html = $this->converter->convertArticle(":::: tabs\n{label=A}\n::: tab\nx\n:::\n{label=B}\n::: tab\ny\n:::\n::::");

        $this->assertStringContainsString(' checked> <label', $html);
        $this->assertStringContainsString('</label> <input', $html);
    }

    public function testQuotedTabTitleBecomesTheLabel(): void
    {
        $html = $this->converter->convertArticle(":::: tabs\n::: tab \"First\"\none\n:::\n::::");

        $this->assertStringContainsString('class="tabs-label">First</label>', $html);
    }

    public function testCodeBlockFilename(): void
    {
        // Use convertArticle() which has TorchlightExtension with filename support
        $djot = "``` php [config.php]\n\$foo = 'bar';\n```";

        $html = $this->converter->convertArticle($djot);

        // Should have data-filename attribute on the pre element
        $this->assertStringContainsString('data-filename="config.php"', $html);
        $this->assertStringContainsString('<code', $html);
        $this->assertStringContainsString('$foo', $html);
    }

    public function testCodeBlockFilenameWithLineNumbers(): void
    {
        $djot = "``` php # [script.php]\necho 'hello';\n```";

        $html = $this->converter->convertArticle($djot);

        $this->assertStringContainsString('data-filename="script.php"', $html);
    }

    public function testCodeBlockFilenameWithSpecialCharacters(): void
    {
        // Filename with special characters (colon)
        $djot = "``` ini [program:worker]\ncommand=php worker.php\n```";

        $html = $this->converter->convertArticle($djot);

        $this->assertStringContainsString('data-filename="program:worker"', $html);
    }

    public function testCodeBlockWithoutFilename(): void
    {
        $djot = "``` php\n\$foo = 'bar';\n```";

        $html = $this->converter->convertArticle($djot);

        // Should NOT have data-filename attribute
        $this->assertStringNotContainsString('data-filename', $html);
    }

    public function testConvertExcerptPreservesRoundTripSourceForHighlightedSafeFenceCodeBlock(): void
    {
        $converter = new Converter(
            safeMode: false,
            mermaidEnabled: true,
        );

        $djot = <<<'DJOT'
### Code Block with Backticks

This tests the safe fence feature - content containing backticks:

```` markdown
Here is how to write a code block in Markdown:

```javascript
console.log("Hello");
```

The triple backticks create a fenced code block.
````
DJOT;

        $html = $converter->convertExcerpt($djot);

        $this->assertStringContainsString('<pre data-djot-src="', $html);
        $this->assertStringContainsString('```` markdown', $html);
        $this->assertStringContainsString('```javascript', $html);
        $this->assertStringContainsString('The triple backticks create a fenced code block.', $html);
        $this->assertStringNotContainsString('Syntax highlighted by Phiki and torchlight.dev', $html);
        $this->assertStringNotContainsString('class=\'line\'', $html);
    }

    /**
     * Add the semantic span handler (same logic as Plugin::customizeConverter)
     */
    private function addSemanticSpanHandler(DjotConverter $converter): void
    {
        $converter->getRenderer()->on('render.span', function (RenderEvent $event): void {
            $node = $event->getNode();

            $abbr = $node->getAttribute('abbr');
            $kbd = $node->getAttribute('kbd');
            $dfn = $node->getAttribute('dfn');

            $excludeAttrs = [];

            $children = '';
            foreach ($node->getChildren() as $child) {
                if ($child instanceof Text) {
                    $children .= htmlspecialchars($child->getContent(), ENT_NOQUOTES, 'UTF-8');
                }
            }

            $content = $children;

            if ($abbr !== null) {
                $abbrTitle = ' title="' . htmlspecialchars((string)$abbr, ENT_QUOTES, 'UTF-8') . '"';
                $content = '<abbr' . $abbrTitle . '>' . $children . '</abbr>';
                $excludeAttrs[] = 'abbr';
            } elseif ($kbd !== null) {
                $content = '<kbd>' . $children . '</kbd>';
                $excludeAttrs[] = 'kbd';
            }

            if ($dfn !== null) {
                $dfnAttr = '';
                if ($dfn !== '' && $dfn !== true) {
                    $dfnAttr = ' title="' . htmlspecialchars((string)$dfn, ENT_QUOTES, 'UTF-8') . '"';
                }
                $content = '<dfn' . $dfnAttr . '>' . $content . '</dfn>';
                $excludeAttrs[] = 'dfn';
            }

            if (!$excludeAttrs) {
                return;
            }

            $remainingAttrs = [];
            foreach ($node->getAttributes() as $key => $value) {
                if (in_array($key, $excludeAttrs, true)) {
                    continue;
                }
                $remainingAttrs[$key] = $value;
            }

            if ($remainingAttrs) {
                $attrStr = '';
                foreach ($remainingAttrs as $key => $value) {
                    $attrStr .= ' ' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
                        . '="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '"';
                }
                $content = '<span' . $attrStr . '>' . $content . '</span>';
            }

            $event->setHtml($content);
            $event->preventDefault();
        });
    }

    public function testPostTypeFilterAppliesToAReusedConverter(): void
    {
        wp_test_reset_filters();
        add_filter('wpdjot_converter_page', static fn (DjotConverter $converter) => $converter->addOutputTransformer(static fn (string $html): string => 'PAGE' . $html));
        $converter = new Converter(safeMode: false);

        try {
            $GLOBALS['post'] = (object)['post_type' => 'post'];
            $this->assertStringNotContainsString('PAGE', $converter->convertArticle('a'));
            $GLOBALS['post'] = (object)['post_type' => 'page'];
            $this->assertStringContainsString('PAGE', $converter->convertArticle('a'));
        } finally {
            unset($GLOBALS['post']);
            wp_test_reset_filters();
        }
    }

    public function testMarkdownModeShowsLineBreaks(): void
    {
        $converter = new Converter(safeMode: false, markdownMode: true);
        $this->assertStringContainsString("One<br>\nTwo", $converter->convertArticle("One\nTwo"));
        $this->assertStringContainsString("One<br>\nTwo", $converter->convertComment("One\nTwo"));
        $this->assertStringNotContainsString('<br>', $converter->convertExcerpt("One\nTwo"));

        $converter = new Converter(safeMode: false, markdownMode: true, postSoftBreak: 'space');
        $this->assertStringContainsString('One Two', $converter->convertArticle("One\nTwo"));
    }

    public function testAllowedHtmlKeepsTheAttributesOfWordPress(): void
    {
        $allowed = Converter::getAllowedHtml();

        $this->assertTrue($allowed['ul']['id'] ?? false);
        $this->assertTrue($allowed['ul']['class'] ?? false);
        $this->assertTrue($allowed['pre']['id'] ?? false);
    }

    #[RunInSeparateProcess]
    public function testRawHtmlIsEscapedWhenWordPressForbidsIt(): void
    {
        define('DISALLOW_UNFILTERED_HTML', true);
        $GLOBALS['wp_test_options']['wpdjot_settings'] = ['post_profile' => 'full'];
        $raw = "``` =html\n<b>x</b>\n```";

        $this->assertStringContainsString('&lt;b&gt;', Converter::fromSettings()->convertArticle($raw));

        // Comments stay lenient when they share the profile of the posts
        $GLOBALS['wp_test_options']['wpdjot_settings'] = ['post_profile' => 'comment', 'comment_profile' => 'comment'];
        $converter = Converter::fromSettings();
        $converter->convertArticle('a');
        $this->assertStringContainsString('open', $converter->convertComment("```\nopen"));
    }
}
