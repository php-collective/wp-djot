<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WpDjot\Blocks\DjotBlock;
use WpDjot\Converter;
use WpDjot\Plugin;

/**
 * What the plugin registers, and which posts it will rewrite.
 *
 * The excerpt regression lived in registerFilters() rather than in the filter
 * body: the hook was never added when both content options were off, so a
 * block post's archive excerpt fell through to core, which drops a dynamic
 * block and leaves nothing. A test that only called filterExcerpt() would have
 * stayed green through it, which is why these assert the registry.
 */
class PluginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_test_reset_filters();
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['post'] = self::post('First article');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['post']);
        parent::tearDown();
    }

    private static function post(string $content, string $type = 'post'): object
    {
        return (object)['ID' => 1, 'post_type' => $type, 'post_content' => $content];
    }

    private static function inner(string $html): string
    {
        return trim((string)preg_replace('#^<div class="djot-content">(.*)</div>$#s', '$1', trim($html)));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function pluginWith(array $options): Plugin
    {
        $GLOBALS['wp_test_options']['wpdjot_settings'] = $options;
        $plugin = new Plugin();
        $plugin->init();

        return $plugin;
    }

    private function registersExcerptFilter(Plugin $plugin): bool
    {
        foreach (wp_test_callbacks('get_the_excerpt') as $callback) {
            if (is_array($callback) && $callback[0] === $plugin && $callback[1] === 'filterExcerpt') {
                return true;
            }
        }

        return false;
    }

    public function testExcerptFilterIsRegisteredWhenContentFiltersAreOn(): void
    {
        $plugin = $this->pluginWith(['enable_posts' => true, 'enable_pages' => false]);

        $this->assertTrue($this->registersExcerptFilter($plugin));
    }

    /**
     * The regression. A block renders through its own callback whatever the
     * content options say, so its excerpt has to be rescued whatever they say
     * too.
     */
    public function testExcerptFilterIsRegisteredWhenContentFiltersAreOff(): void
    {
        $plugin = $this->pluginWith(['enable_posts' => false, 'enable_pages' => false]);

        $this->assertTrue(
            $this->registersExcerptFilter($plugin),
            'a block post gets no excerpt at all when this hook is missing',
        );
    }

    public function testContentFilterStaysGatedOnTheOptions(): void
    {
        $plugin = $this->pluginWith(['enable_posts' => false, 'enable_pages' => false]);

        $registered = false;
        foreach (wp_test_callbacks('the_content') as $callback) {
            if (is_array($callback) && $callback[0] === $plugin && $callback[1] === 'filterContent') {
                $registered = true;
            }
        }

        $this->assertFalse($registered, 'the content filter is what the options are for');
    }

    public function testExcerptUsesTheRequestedPost(): void
    {
        $plugin = $this->pluginWith([]);

        $this->assertSame('Second article', $plugin->filterExcerpt('', self::post('Second article')));
        $this->assertSame('First article', $plugin->filterExcerpt(''));
    }

    public function testManualExcerptStaysWhenThePostTypeIsNotConverted(): void
    {
        $excerpt = '<p>Price *includes* tax</p>';

        $off = $this->pluginWith(['enable_posts' => false, 'enable_pages' => false]);
        $this->assertSame($excerpt, $off->filterExcerpt($excerpt, self::post('x')));

        $posts = $this->pluginWith(['enable_posts' => true, 'enable_pages' => false]);
        $this->assertSame($excerpt, $posts->filterExcerpt($excerpt, self::post('x', 'page')));
        $this->assertSame('Price includes tax', trim($posts->filterExcerpt('Price *includes* tax', self::post('x'))));
    }

    public function testExcerptReadsBlocksWithFurtherAttributes(): void
    {
        $content = '<!-- wp:wpdjot/djot {"content":"First"} /-->' . "\n"
            . '<!-- wp:wpdjot/djot {"content":"Second {.x}","align":"wide","style":{"color":{}}} /-->' . "\n"
            . '<!-- wp:wp-djot/djot {"align":"wide","content":"Third"} /-->';

        $excerpt = $this->pluginWith([])->filterExcerpt('', self::post($content));

        $this->assertMatchesRegularExpression('/^First\s+Second\s.*Third$/s', $excerpt);
    }

    public function testReadMoreAnchorStaysInCode(): void
    {
        $anchor = '<span id="more-42"></span>';

        $html = $this->pluginWith([])->filterContent("~~~\n{$anchor}\n~~~\n\n`{$anchor}`\n\na\n\n{$anchor}\n\nb");

        $this->assertSame(2, substr_count(html_entity_decode($html), $anchor));
        $this->assertStringContainsString("<p>a</p>\n<p>b</p>", $html);
    }

    public function testDjotShortcodeIsLeftToItsHandler(): void
    {
        $plugin = $this->pluginWith([]);
        $shortcode = "[djot class=\"k\"]\n# H\n\n- *a*\n[/djot]";

        $html = $plugin->restoreShortcodes($plugin->filterContent("*x*\n\n{$shortcode}\n\ny [djot]*z*[/djot]"));

        $this->assertSame("<p><strong>x</strong></p>\n{$shortcode}\n<p>y [djot]*z*[/djot]</p>", self::inner($html));
    }

    public function testAdjacentShortcodesAreRestored(): void
    {
        $plugin = $this->pluginWith([]);
        $source = '[djot]a[/djot][djot]b[/djot]';

        $this->assertSame($source, self::inner($plugin->restoreShortcodes($plugin->filterContent($source))));
    }

    #[DataProvider('provideShortcodes')]
    public function testShortcodeBodyStaysDjot(string $source): void
    {
        $plugin = $this->pluginWith([]);

        $this->assertStringContainsString($source, $plugin->restoreShortcodes($plugin->filterContent('a ' . $source)));
    }

    /**
     * @return array<array{string}>
     */
    public static function provideShortcodes(): array
    {
        return [
            ['[djot](note) *hello*[/djot]'],
            ['[djot]{.red}' . "\n" . '*hello*[/djot]'],
            ['[note: [djot]*note*[/djot]]'],
        ];
    }

    public function testEndTagInCodeDoesNotTurnALinkIntoAShortcode(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->restoreShortcodes($plugin->filterContent('[djot](/docs) `[/djot]` and [djot]*hi*[/djot]'));

        $this->assertStringContainsString('<a href="/docs">djot</a>', $html);
        $this->assertStringContainsString('<code>[/djot]</code> and [djot]*hi*[/djot]', $html);
    }

    public function testShortcodeAtTheEdgeOfALink(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->restoreShortcodes($plugin->filterContent("[see [djot]*x*[/djot]](/a)\n\n[[djot]*y*[/djot] z](/b)\n\n[w [djot]*x*[/djot]]{.k}"));

        $this->assertStringContainsString('<a href="/a">see [djot]*x*[/djot]</a>', $html);
        $this->assertStringContainsString('<a href="/b">[djot]*y*[/djot] z</a>', $html);
        $this->assertStringContainsString('<span class="k">w [djot]*x*[/djot]</span>', $html);
    }

    #[DataProvider('provideContentLeftToDjot')]
    public function testShortcodesAreLeftToDjot(string $content): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->filterContent($content);

        $this->assertSame(Converter::fromSettings()->convertArticle($content), $html);
        $this->assertSame($html, $plugin->restoreShortcodes($html));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideContentLeftToDjot(): array
    {
        return [
            'image label' => ['![see [djot class="k"]*x*[/djot]](/img)'],
            'image label that starts with it' => ['![[djot]*x*[/djot]](/img)'],
            'link in an image label' => ['![a \![see [djot class="k"]*x*[/djot]](/a)](/img)'],
            'image label with a link' => ["![see [link](/a)\n[djot class=\"k\"]*x*[/djot]](/img)"],
            'start tag in an image label' => ['![see [djot]](/img) then [djot]*x*[/djot]'],
            'reference with brackets' => ["[go][djot] and [djot]*x*[/djot]\r\n\r\n[djot]: /posts?filter[year]=2026\r\n"],
            'reference with the same name' => ["[go][djot] and [djot]*x*[/djot]\n\n[djot]: /docs"],
        ];
    }

    public function testShortcodeThatLooksLikeAReferenceOrAnImage(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->restoreShortcodes($plugin->filterContent("\\![see [djot]*x*[/djot]](/a)\n\n[djot]: *hello world*[/djot]\n\n```\n[djot]: /docs\n```"));

        $this->assertStringContainsString('<a href="/a">see [djot]*x*[/djot]</a>', $html);
        $this->assertStringContainsString('[djot]: *hello world*[/djot]', $html);
    }

    public function testShortcodeNextToAnImage(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->restoreShortcodes($plugin->filterContent("![a](/i) [djot]*x*[/djot] [djot]Look![/djot][1](/docs)\n\n`![ [djot]` [djot]*y*[/djot]"));

        $this->assertStringContainsString('<img alt="a" src="/i"> [djot]*x*[/djot] [djot]Look![/djot]<a href="/docs">1</a>', $html);
        $this->assertStringContainsString('[djot]*y*[/djot]', $html);
    }

    public function testLinkNamedLikeTheShortcodeStaysALink(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->restoreShortcodes($plugin->filterContent("[djot](https://djot.net) [djot]{.x}\n\n[djot](/a)\n\n[djot]*b*[/djot]"));

        $this->assertStringContainsString('<a href="https://djot.net">djot</a> <span class="x">djot</span>', $html);
        $this->assertStringContainsString('<a href="/a">djot</a>', $html);
        $this->assertStringContainsString('[djot]*b*[/djot]', $html);
    }

    public function testCodeEndsWithWindowsLineEndings(): void
    {
        $plugin = $this->pluginWith([]);

        $html = $plugin->filterContent("~~~\r\nx\r\n~~~\r\n\r\n<span id=\"more-4\"></span>\r\n\r\n[djot]*b*[/djot]");

        $this->assertStringNotContainsString('more-4', $html);
        $this->assertStringContainsString('[djot]*b*[/djot]', $plugin->restoreShortcodes($html));
    }

    public function testExcerptUsesTheFilterOfItsPostType(): void
    {
        $plugin = $this->pluginWith([]);
        foreach (['post', 'page'] as $type) {
            add_filter('wpdjot_converter_' . $type, static fn ($converter) => $converter->addOutputTransformer(static fn (string $html): string => $type . ' ' . $html));
        }

        $this->assertSame('page a', $plugin->filterExcerpt('', self::post('a', 'page')));
        $this->assertSame('post a', $plugin->filterExcerpt('', self::post('a')));
    }

    public function testShortcodesOfNestedContentAreKeptApart(): void
    {
        $plugin = $this->pluginWith([]);

        $outer = $plugin->filterContent('[djot]*a*[/djot]');
        $inner = $plugin->filterContent('[djot]*b*[/djot]');

        $this->assertSame('[djot]*b*[/djot]', self::inner($plugin->restoreShortcodes($inner)));
        $this->assertSame('[djot]*a*[/djot]', self::inner($plugin->restoreShortcodes($outer)));
    }

    public function testShortcodeInHeadingOrCodeGetsNoPlaceholder(): void
    {
        $html = $this->pluginWith([])->filterContent("# a [djot]b[/djot]\n\n`[djot]c[/djot]`\n\n[[djot]d[/djot]]");

        $this->assertStringNotContainsString('WPDJOTSHORTCODE', $html);
    }

    public function testBlockRendersZero(): void
    {
        $attributes = ['content' => '0'];
        $block = new DjotBlock(Converter::fromSettings());

        ob_start();
        include dirname(__DIR__, 2) . '/assets/blocks/djot/render.php';
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('<p>0</p>', $html);
        $this->assertStringContainsString('<p>0</p>', $block->renderLegacyBlock($attributes));
        $this->assertStringContainsString('<p>0</p>', $block->renderPreview(new WP_REST_Request($attributes))->data['html']);
    }

    public function testCommentPreviewFollowsTheFullCommentSetting(): void
    {
        $request = new WP_REST_Request(['content' => 'I *agree*<script>x</script> {djot}*b*{/djot}']);

        $GLOBALS['wp_test_options']['wpdjot_settings'] = ['process_full_comments' => false];
        $html = (new DjotBlock(Converter::fromSettings()))->renderCommentPreview($request)->data['html'];
        $this->assertStringContainsString('I *agree*', $html);
        $this->assertStringContainsString('<strong>b</strong>', $html);
        $this->assertStringNotContainsString('<script>', $html);

        $GLOBALS['wp_test_options']['wpdjot_settings'] = [];
        $html = (new DjotBlock(Converter::fromSettings()))->renderCommentPreview($request)->data['html'];
        $this->assertStringContainsString('<strong>agree</strong>', $html);
    }

    public function testUninstallReachesEverySite(): void
    {
        $GLOBALS['wp_test_sites'] = array_fill_keys(range(1, 102), true);
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', true);
        }

        include dirname(__DIR__, 2) . '/uninstall.php';

        $this->assertSame([], $GLOBALS['wp_test_sites']);
    }
}
