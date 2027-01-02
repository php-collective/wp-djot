<?php

declare(strict_types=1);

namespace WpDjot;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Djot\DjotConverter;
use Djot\Event\RenderEvent;
use WP_CLI;
use WP_Post;
use WpDjot\Admin\Settings;
use WpDjot\Blocks\DjotBlock;
use WpDjot\CLI\MigrateCommand;
use WpDjot\Shortcodes\DjotShortcode;

/**
 * Main plugin class.
 */
class Plugin
{
    /**
     * A code block or code span, for the modifiers "ms". Uses the groups 1 and 2.
     *
     * @var string
     */
    private const CODE_PATTERN = '^[ \t>]*(?:(?:[-*+]|\d+[.)])[ \t]+)?(`{3,}|~{3,})[^`\n]*+\n(?:(?![ \t>]*\1[`~]*[ \t\r]*$)[^\n]*+(?:\n|\z))*+[^\n]*+'
        . '|(?<!`)(`+)(?!`)(?:[^`\n]++|\n(?![ \t\r]*\n)|(?!\2(?!`))`++)*+\2(?!`)';

    /**
     * Shortcodes of the content being converted, by placeholder.
     *
     * @var array<string, string>
     */
    private array $shortcodes = [];

    private int $shortcodeCount = 0;

    private Converter $converter;

    private Settings $settings;

    private DjotShortcode $shortcode;

    private DjotBlock $block;

    /**
     * @var array<string, mixed>
     */
    private array $options;

    /**
     * Initialize the plugin.
     */
    public function init(): void
    {
        $this->options = $this->getOptions();
        $this->converter = Converter::fromSettings();
        $this->shortcode = new DjotShortcode($this->converter);

        // Register shortcode
        $this->shortcode->register($this->options['shortcode_tag']);

        // Register content filters
        $this->registerFilters();

        // Register converter customizations
        $this->registerConverterFilters();

        // Admin settings
        if (is_admin()) {
            $this->settings = new Settings();
            $this->settings->init();
        }

        // Register WP-CLI commands
        $this->registerCliCommands();

        // Register Gutenberg block
        $this->block = new DjotBlock($this->converter);
        $this->block->init();

        // Enqueue assets
        add_action('wp_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Register WP-CLI commands.
     */
    private function registerCliCommands(): void
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            return;
        }

        WP_CLI::add_command('djot', MigrateCommand::class);
    }

    /**
     * Register converter customizations via WordPress filters.
     *
     * Adds support for video embeds via oEmbed.
     */
    private function registerConverterFilters(): void
    {
        add_filter('wpdjot_converter', [$this, 'customizeConverter'], 10, 2);
    }

    /**
     * Customize the Djot converter with additional rendering rules.
     *
     * @param \Djot\DjotConverter $converter
     * @param string $context
     */
    public function customizeConverter(DjotConverter $converter, string $context): DjotConverter
    {
        // Video embed support - convert image syntax with video URLs to oEmbed
        $converter->on('render.image', function (RenderEvent $event): void {
            $this->handleVideoEmbed($event);
        });

        return $converter;
    }

    /**
     * Handle video embeds using WordPress oEmbed.
     *
     * Converts image syntax with video attribute to embedded players:
     * ![Optional caption](https://www.youtube.com/watch?v=VIDEO_ID){video}
     * ![Optional caption](https://www.youtube.com/watch?v=VIDEO_ID){video width=650 height=400}
     */
    public function handleVideoEmbed(RenderEvent $event): void
    {
        /** @var \Djot\Node\Inline\Image $node */
        $node = $event->getNode();

        // Only process images with video attribute
        if ($node->getAttribute('video') === null) {
            return;
        }

        $url = $node->getSource();

        // Get width/height from attributes
        $width = $node->getAttribute('width');
        $height = $node->getAttribute('height');

        // Build oEmbed args
        $args = [];
        if ($width) {
            $args['width'] = (int)$width;
        }
        if ($height) {
            $args['height'] = (int)$height;
        }

        // Try to get oEmbed HTML from WordPress
        $embedHtml = wp_oembed_get($url, $args);
        if (!$embedHtml) {
            return;
        }

        // Get alt text for optional caption
        $alt = $node->getAlt();

        // Build original Djot source for round-trip preservation
        $djotSrc = '![' . $alt . '](' . $url . '){video';
        if ($width) {
            $djotSrc .= ' width=' . $width;
        }
        if ($height) {
            $djotSrc .= ' height=' . $height;
        }
        $djotSrc .= '}';
        $escapedDjotSrc = htmlspecialchars($djotSrc, ENT_QUOTES, 'UTF-8');

        // Wrap in figure if there's a caption (alt text)
        if ($alt) {
            $embedHtml = '<figure class="wpdjot-embed" data-djot-src="' . $escapedDjotSrc . '">'
                . $embedHtml
                . '<figcaption>' . esc_html($alt) . '</figcaption>'
                . '</figure>';
        } else {
            $embedHtml = '<div class="wpdjot-embed" data-djot-src="' . $escapedDjotSrc . '">' . $embedHtml . '</div>';
        }

        $event->setHtml($embedHtml);
        $event->preventDefault();
    }

    /**
     * Register content filters based on settings.
     *
     * We run at priority 5 (before wptexturize/wpautop at 10) to get clean content.
     * Our HTML output uses <pre><code> which these filters respect and skip.
     */
    private function registerFilters(): void
    {
        if ($this->options['enable_posts'] || $this->options['enable_pages']) {
            add_filter('the_content', [$this, 'filterContent'], 5);
            // After wpautop, before WordPress runs the shortcodes at 11
            add_filter('the_content', [$this, 'restoreShortcodes'], 10);
        }

        // The block renders through its own callback whatever the content
        // options say, so its excerpt has to as well: core drops a dynamic
        // block and leaves the excerpt empty. filterExcerpt() bails out on a
        // post this plugin does not own.
        add_filter('get_the_excerpt', [$this, 'filterExcerpt'], 5, 2);

        if ($this->options['enable_comments']) {
            add_filter('comment_text', [$this, 'filterComment'], 5);
        }
    }

    /**
     * Filter post/page content.
     */
    public function filterContent(string $content): string
    {
        // A protected post arrives as WordPress's password form, not as Djot.
        if (!$this->shouldFilterContent() || post_password_required()) {
            return $content;
        }

        // WordPress puts this anchor in place of <!--more-->. Djot would print it as text.
        $content = preg_replace('#(?:' . self::CODE_PATTERN . ')(*SKIP)(*FAIL)|<span id="more-\d+"></span>#ms', '', $content) ?? $content;

        // Skip if content contains rendered Djot blocks (already processed by Gutenberg)
        if (str_contains($content, 'wpdjot-block-rendered')) {
            // Only process {djot}...{/djot} blocks outside of rendered blocks
            return $this->processContent($content, false);
        }

        // Skip if content contains Gutenberg blocks - let do_blocks() handle them at priority 9
        if (str_contains($content, '<!-- wp:')) {
            return $content;
        }

        // Process full content as Djot using configured post profile
        if ($this->options['process_full_content']) {
            $html = $this->converter->convertArticle($this->protectShortcodes($content));

            // An attribute, such as the label of an image, cannot hold a shortcode with quotes
            return preg_match('/<[^<>]*WPDJOTSHORTCODE[0-9a-f]{12}N/', $html) === 1 ? $this->converter->convertArticle($content) : $html;
        }

        // Only process {djot}...{/djot} blocks
        return $this->processContent($content, false);
    }

    /**
     * Replace each Djot shortcode outside code with a placeholder. Its body is Djot too, and the
     * handler would convert the HTML of this pass once more.
     */
    private function protectShortcodes(string $content): string
    {
        $tag = $this->shortcodeTag();
        if (!str_contains($content, '[' . $tag)) {
            return $content;
        }

        // A link [djot](url) or a span [djot]{.class} is no shortcode, unless an end tag follows
        $name = preg_quote($tag, '#');
        $link = '\[' . $name . '\](?:\([^\s()]+\)|\{[^{}\n]+\})'
            . '(?!(?:[^\[]++|\[(?!/?' . $name . '[\s\]]))*+\[/' . $name . '\])';
        // Same length, so the offsets fit the content
        $searchable = $content;
        foreach ([self::CODE_PATTERN, $link] as $pattern) {
            $searchable = preg_replace_callback(
                '#' . $pattern . '#ms',
                static fn (array $matches): string => str_replace('[', ' ', $matches[0]),
                $searchable,
            ) ?? $searchable;
        }
        // A reference with the name of the shortcode: [text][djot] is a link
        if (preg_match('#^[ \t]*\[' . $name . '\]:(?![^\n]*\[/' . $name . '\])[ \t]*\S*\s*?$#m', $searchable) === 1) {
            return $content;
        }
        preg_match_all('/' . get_shortcode_regex([$tag]) . '/s', $searchable, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $key = 'WPDJOTSHORTCODE' . substr(md5($content), 0, 12) . 'N';
        $result = '';
        $cursor = 0;
        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            $hasBody = ($match[5][1] ?? -1) >= 0;
            $before = strlen($match[1][0]);
            $after = strlen($match[6][0] ?? '');
            $isEscaped = $before + $after === 2;
            if (!$hasBody || $isEscaped) {
                continue;
            }
            // With a second start tag it is not certain where the shortcode starts
            if (preg_match('#\[' . $name . '[\s\]]#', $match[5][0]) === 1) {
                return $content;
            }
            // A single outer bracket belongs to the text around the shortcode
            $offset += $before;
            $length = strlen($text) - $before - $after;
            // The text of a heading becomes its id
            $lineBreak = strrpos($content, "\n", $offset - strlen($content));
            $lineStart = $lineBreak === false ? 0 : $lineBreak + 1;
            if (preg_match('/\G[ \t>]*#{1,6}[ \t]/', $content, $heading, 0, $lineStart)) {
                continue;
            }
            $placeholder = $key . $this->shortcodeCount++ . 'MARK';
            $this->shortcodes[$placeholder] = substr($content, $offset, $length);
            $result .= substr($content, $cursor, $offset - $cursor) . $placeholder;
            $cursor = $offset + $length;
        }

        return $result . substr($content, $cursor);
    }

    /**
     * Put the shortcodes back for WordPress to run them.
     */
    public function restoreShortcodes(string $content): string
    {
        if ($this->shortcodes === [] || !str_contains($content, 'WPDJOTSHORTCODE')) {
            return $content;
        }

        // The filter can run nested, so take only the shortcodes of this content
        return preg_replace_callback(
            '#WPDJOTSHORTCODE[0-9a-f]{12}N\d+MARK#',
            function (array $matches): string {
                $shortcode = $this->shortcodes[$matches[0]] ?? $matches[0];
                unset($this->shortcodes[$matches[0]]);

                return $shortcode;
            },
            // A shortcode renders a div, which a paragraph cannot contain
            preg_replace('#<p>((?:WPDJOTSHORTCODE[0-9a-f]{12}N\d+MARK\s*)+)</p>#', '$1', $content) ?? $content,
        ) ?? $content;
    }

    /**
     * The registered tag: DjotShortcode::register() falls back to the default when the setting is blank.
     */
    private function shortcodeTag(): string
    {
        $tag = (string)$this->options['shortcode_tag'];

        return $tag !== '' ? $tag : 'djot';
    }

    /**
     * Filter excerpt for archive pages.
     *
     * Renders Djot content and extracts plain text for excerpts.
     *
     * @param string $excerpt
     * @param \WP_Post|int|null $post The post of the excerpt, which can differ from the current one
     */
    public function filterExcerpt(string $excerpt, mixed $post = null): string
    {
        $post = get_post($post);
        $isEnabled = match ($post->post_type ?? null) {
            'post' => (bool)$this->options['enable_posts'],
            'page' => (bool)$this->options['enable_pages'],
            default => $this->options['enable_posts'] || $this->options['enable_pages'],
        };

        // If there's already a manual excerpt, use it
        if ($excerpt !== '') {
            if (!$isEnabled) {
                return $excerpt;
            }

            // Still process it as Djot in case it contains markup
            $html = $this->converter->convertExcerpt($excerpt, $post->post_type ?? null);

            // Strip tags for clean excerpt
            return wp_strip_all_tags($html);
        }

        // Get the post content and generate excerpt from it
        if (!$post) {
            return $excerpt;
        }

        // With the content filters off this runs only to rescue a block
        // excerpt; anything else is not this plugin's to rewrite.
        if (
            !$isEnabled
            && !has_block('wpdjot/djot', $post) && !has_block('wp-djot/djot', $post)
        ) {
            return $excerpt;
        }

        $content = $post->post_content;
        // WordPress ignores a page break at the start, and sees none inside a block
        $isPlain = !str_contains($content, '<!-- wp:');
        if ($isPlain) {
            $content = (string)preg_replace('/^\s*<!--nextpage-->/', '', $content);
        }

        // Extract Djot content from Gutenberg blocks if present
        $content = $this->extractDjotContent($content);

        // Only the text before the first "Read more" or page break
        $content = (string)preg_replace('/<!--(?:more[^\n]*?' . ($isPlain ? '|nextpage' : '') . ')-->.*+/s', '', $content);

        // Convert Djot to HTML (without TOC/permalinks)
        $html = $this->converter->convertExcerpt($content, $post->post_type);

        // Strip HTML tags to get plain text
        $text = wp_strip_all_tags($html);

        // Trim to excerpt length (default 55 words)
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter
        $excerptLength = (int)apply_filters('excerpt_length', 55);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter
        $excerptMore = apply_filters('excerpt_more', ' [&hellip;]');

        $words = explode(' ', $text, $excerptLength + 1);
        if (count($words) > $excerptLength) {
            array_pop($words);
            $text = implode(' ', $words) . $excerptMore;
        }

        return $text;
    }

    /**
     * Extract Djot content from Gutenberg blocks or raw content.
     */
    private function extractDjotContent(string $content): string
    {
        // The attributes cannot contain the end of the comment, WordPress escapes it there
        if (preg_match_all('/<!-- wp:(?:wp-djot|wpdjot)\/djot (\{.+?\}) \/-->/s', $content, $matches)) {
            $djotParts = [];
            foreach ($matches[1] as $json) {
                $data = json_decode($json, true);
                if (is_string($data['content'] ?? null)) {
                    $djotParts[] = $data['content'];
                }
            }
            if ($djotParts) {
                return implode("\n\n", $djotParts);
            }
        }

        // Return original content if no blocks found
        return $content;
    }

    /**
     * Filter comment content (uses comment profile with safe mode).
     *
     * Comment profile restrictions:
     * - No headings (prevents disrupting page structure)
     * - No images (prevents spam/inappropriate content)
     * - No tables (too complex for comments)
     * - No raw HTML (XSS prevention)
     * - Links get rel="nofollow ugc" (SEO spam prevention)
     */
    public function filterComment(string $content): string
    {
        // Process full comment as Djot with comment profile
        if ($this->options['process_full_comments']) {
            return $this->converter->convertComment($content);
        }

        // Only process {djot}...{/djot} blocks
        return $this->processContent($content, true);
    }

    /**
     * Process content with Djot converter.
     *
     * @param string $content
     * @param bool $isComment Whether this is comment content (uses comment profile)
     */
    private function processContent(string $content, bool $isComment): string
    {
        return $this->converter->convertRegions($content, $isComment);
    }

    /**
     * Check if current content should be filtered.
     */
    private function shouldFilterContent(): bool
    {
        // Feeds are rendered: unrendered source would reach wptexturize, which curls the code fences.
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }

        // Skip archive pages (home, category, tag, search, author, date archives)
        // These show excerpts/teasers where Djot processing would break the "Read more" link.
        // A feed carries the whole post.
        if (!is_singular() && !is_feed()) {
            return false;
        }

        // Check post type
        $postType = get_post_type();

        if ($postType === 'post' && $this->options['enable_posts']) {
            return true;
        }

        if ($postType === 'page' && $this->options['enable_pages']) {
            return true;
        }

        return false;
    }

    /**
     * Whether the current request should enqueue Mermaid.
     * Default is a main-query content sniff (posts are already in memory) that
     * errs on loading; a prose mention costs one extra script load. The
     * wpdjot_load_mermaid filter can override this for other sources.
     */
    private function pageNeedsMermaid(): bool
    {
        global $wp_query;

        $needed = false;
        // Post content only renders on singular views (shouldFilterContent
        // skips archives/feeds). Djot emitted through the shortcode or the
        // wpdjot_to_html() template tag (widgets, page builders, custom
        // templates) is outside the main query - sites doing that with
        // diagrams force-load via the wpdjot_load_mermaid filter below.
        foreach (is_singular() ? (array)($wp_query->posts ?? []) : [] as $post) {
            // Custom main queries can return ids (fields => 'ids'); resolve
            // through the post cache.
            $post = $post instanceof WP_Post ? $post : get_post($post);
            if ($post instanceof WP_Post && str_contains($post->post_content, 'mermaid')) {
                $needed = true;

                break;
            }
        }

        /**
         * Filter whether the Mermaid library is enqueued for this request.
         * Return true to force-load it (e.g. for mermaid rendered outside the
         * main query - widgets, page builders).
         *
         * @param bool $needed Result of the main-query content sniff.
         */
        return (bool)apply_filters('wpdjot_load_mermaid', $needed);
    }

    /**
     * Enqueue frontend assets.
     */

    /**
     * Cache-busting version for a plugin asset: the file's mtime, so upgrades
     * and hotfixes that do not bump the plugin version still invalidate CDN
     * and browser caches. Falls back to the plugin version.
     */
    public static function assetVersion(string $relative): string
    {
        $mtime = @filemtime(WPDJOT_PLUGIN_DIR . $relative);

        return $mtime ? (string)$mtime : WPDJOT_VERSION;
    }

    /**
     * Whether the current front-end view renders any Djot, so the stylesheet
     * is worth loading. Filterable via `wpdjot_enqueue_styles` for surfaces the
     * detection cannot see (e.g. a [djot] shortcode injected by a widget or
     * page builder outside the queried post content).
     */
    private function shouldEnqueueStyles(): bool
    {
        return (bool)apply_filters('wpdjot_enqueue_styles', $this->pageUsesDjot());
    }

    /**
     * Content sniff mirroring pageNeedsMermaid(): walk the queried posts and
     * report whether anything on this view renders Djot.
     */
    private function pageUsesDjot(): bool
    {
        // Comment Djot needs the stylesheet on any singular page that shows the
        // comment toolbar (its preview renders into .djot-content) or already
        // displays rendered Djot comments - independent of whether the post
        // itself is Djot.
        if (
            is_singular()
            && $this->options['enable_comments']
            && (comments_open() || (int)get_comments_number() > 0)
        ) {
            return true;
        }

        // Dynamic Djot blocks and the [djot] shortcode are rendered by core's
        // do_blocks()/do_shortcode() on the_content, so they also render on
        // archive/home listings that show full post content - not only singular
        // views. Scan the whole queried loop for them.
        $tag = $this->shortcodeTag();
        foreach ($this->queriedPosts() as $post) {
            if (
                has_block('wpdjot/djot', $post)
                || has_block('wp-djot/djot', $post)
                || has_shortcode($post->post_content, $tag)
                // A synced/reusable block (core/block) only stores a reference
                // here; do_blocks() resolves and renders the referenced block
                // later, which may contain Djot. We cannot cheaply see inside,
                // so enqueue conservatively when any reusable block is present.
                || has_block('core/block', $post)
            ) {
                return true;
            }
        }

        // Inline {djot}...{/djot} blocks and whole-post conversion only render
        // on singular views (shouldFilterContent skips archives/feeds).
        if (!is_singular()) {
            return false;
        }
        $post = get_post();
        if (!$post instanceof WP_Post) {
            return false;
        }
        if (str_contains($post->post_content, '{djot}')) {
            return true;
        }

        return $this->options['process_full_content'] && $this->typeRendersDjot($post->post_type);
    }

    /**
     * The posts the current request will display: the single queried post on a
     * singular view, or the main query's loop on an archive/home listing (so a
     * Djot block or [djot] shortcode inside any listed post is detected).
     *
     * @return array<int, \WP_Post>
     */
    private function queriedPosts(): array
    {
        if (is_singular()) {
            $post = get_post();

            return $post instanceof WP_Post ? [$post] : [];
        }

        global $wp_query;

        $result = [];
        foreach ((array)($wp_query->posts ?? []) as $post) {
            // Custom main queries can return ids (fields => 'ids'); resolve
            // through the post cache.
            $post = $post instanceof WP_Post ? $post : get_post($post);
            if ($post instanceof WP_Post) {
                $result[] = $post;
            }
        }

        return $result;
    }

    /**
     * Whether whole-content Djot rendering is enabled for this post type. Only
     * posts and pages are filtered (see shouldFilterContent).
     */
    private function typeRendersDjot(string $postType): bool
    {
        if ($postType === 'post') {
            return (bool)$this->options['enable_posts'];
        }
        if ($postType === 'page') {
            return (bool)$this->options['enable_pages'];
        }

        return false;
    }

    public function enqueueAssets(): void
    {
        // The stylesheet used to load on every front-end view. Only enqueue it
        // where Djot is actually rendered (a Djot post/block, a [djot]
        // shortcode in the queried content, or a comment preview) so non-Djot
        // pages ship no extra CSS.
        if ($this->shouldEnqueueStyles()) {
            wp_enqueue_style(
                'djot-markup',
                WPDJOT_PLUGIN_URL . 'assets/css/djot.css',
                [],
                self::assetVersion('assets/css/djot.css'),
            );
        }

        // Code block enhancements (copy button)
        // Note: Syntax highlighting is handled server-side by Torchlight
        wp_enqueue_script(
            'wpdjot-code-blocks',
            WPDJOT_PLUGIN_URL . 'assets/js/code-blocks.js',
            [],
            self::assetVersion('assets/js/code-blocks.js'),
            ['in_footer' => true, 'strategy' => 'defer'],
        );

        // Heading permalink copy-to-clipboard
        if ($this->options['permalinks_enabled']) {
            $copyJs = 'document.addEventListener("click",function(e){'
                . 'var a=e.target.closest(".wpdjot-permalink");'
                . 'if(!a)return;'
                . 'e.preventDefault();'
                . 'var hash=a.getAttribute("href");'
                . 'history.replaceState(null,null,hash);'
                . 'navigator.clipboard.writeText(location.href);'
                . '});';
            wp_register_script('wpdjot-permalink', false, [], (string)WPDJOT_VERSION, ['in_footer' => true]);
            wp_enqueue_script('wpdjot-permalink');
            wp_add_inline_script('wpdjot-permalink', $copyJs);
        }

        // Mermaid.js for diagram rendering: ~2MB even minified, so load it
        // only when something in the main query can actually use it (its raw
        // source mentions mermaid). Rendering happens after
        // wp_enqueue_scripts, but the queried posts' source is already
        // available here - same content-sniff approach as wp-carve.
        if ($this->options['mermaid_enabled'] && $this->pageNeedsMermaid()) {
            wp_enqueue_script(
                'mermaid',
                WPDJOT_PLUGIN_URL . 'assets/js/vendor/mermaid.min.js',
                [],
                self::assetVersion('assets/js/vendor/mermaid.min.js'),
                ['in_footer' => true, 'strategy' => 'defer'],
            );

            // Scheme-aware init: pick the mermaid theme from the effective
            // color scheme (a site toggle via html[data-theme] wins over the
            // OS preference) and re-render on scheme changes - a fixed
            // "default" theme rendered unreadable diagrams on dark pages.
            $mermaidInit = 'document.addEventListener("DOMContentLoaded",function(){'
                . 'if(typeof mermaid==="undefined"){return;}'
                . 'function stash(){document.querySelectorAll("pre.mermaid").forEach(function(n){if(n.dataset.djotSource===undefined){n.dataset.djotSource=n.textContent;}if(n.getAttribute("data-processed")==="djot-defer"){n.removeAttribute("data-processed");}});}'
                . 'function dark(){var t=document.documentElement.dataset.theme;if(t==="dark"){return true;}if(t==="light"){return false;}return !!(window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches);}'
                . 'function render(){mermaid.initialize({startOnLoad:false,theme:dark()?"dark":"default"});mermaid.run({nodes:document.querySelectorAll("pre.mermaid")});}'
                . 'function rerender(){var ns=document.querySelectorAll("pre.mermaid");if(!ns.length){return;}ns.forEach(function(n){if(n.dataset.djotSource===undefined){return;}n.removeAttribute("data-processed");n.innerHTML="";n.textContent=n.dataset.djotSource;});render();}'
                . 'function later(){setTimeout(rerender,300);}'
                . 'stash();render();'
                . 'document.addEventListener("wpdjot:scheme-change",later);'
                . 'document.addEventListener("wpcarve:scheme-change",later);'
                . 'var q=window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)");'
                . 'if(q){if(q.addEventListener){q.addEventListener("change",later);}else if(q.addListener){q.addListener(later);}}'
                . '});';
            // Park diagrams before the vendor script loads: mermaid auto-runs
            // on DOMContentLoaded and would race the source stash (a later
            // scheme-change re-render then feeds rendered SVG back to mermaid
            // as "source" - the visible "Syntax error in text" bomb).
            $mermaidPark = 'document.querySelectorAll("pre.mermaid").forEach(function(n){'
                . 'if(n.dataset.djotSource===undefined){'
                . 'n.dataset.djotSource=n.textContent;'
                . 'n.setAttribute("data-processed","djot-defer");'
                . '}});';
            wp_add_inline_script('mermaid', $mermaidPark, 'before');
            wp_add_inline_script('mermaid', $mermaidInit);
        }

        // Comment toolbar (when comments are enabled in settings)
        if ($this->options['enable_comments']) {
            wp_enqueue_script(
                'wpdjot-comment-toolbar',
                WPDJOT_PLUGIN_URL . 'assets/js/comment-toolbar.js',
                [],
                WPDJOT_VERSION,
                ['in_footer' => true, 'strategy' => 'defer'],
            );

            // Pass REST API settings to JavaScript for preview
            wp_localize_script('wpdjot-comment-toolbar', 'wpDjotSettings', [
                'restUrl' => rest_url(),
                'nonce' => wp_create_nonce('wp_rest'),
            ]);
        }
    }

    /**
     * Get plugin options with defaults.
     *
     * @return array<string, mixed>
     */
    private function getOptions(): array
    {
        $defaults = [
            'enable_posts' => true,
            'enable_pages' => true,
            'enable_comments' => true,
            'process_full_content' => true,
            'process_full_comments' => true,
            'safe_mode' => true,
            'post_profile' => 'article',
            'comment_profile' => 'comment',
            'markdown_mode' => false,
            'post_soft_break' => 'newline',
            'comment_soft_break' => 'newline',
            'shortcode_tag' => 'djot',
            'heading_shift' => 0,
            'mermaid_enabled' => false,
            'toc_enabled' => false,
            'toc_position' => 'top',
            'toc_min_level' => 2,
            'toc_max_level' => 4,
            'toc_list_type' => 'ul',
            'permalinks_enabled' => false,
            'smart_quotes_locale' => 'auto',
            'visual_editor_mode' => 'disabled',
        ];

        $options = get_option('wpdjot_settings', []);

        return array_merge($defaults, (array)$options);
    }
}
