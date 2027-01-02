<?php

declare(strict_types=1);

// Define WordPress constants for testing
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Mock WordPress functions for testing
if (!function_exists('get_option')) {
    function get_option(string $key, mixed $default = false): mixed
    {
        global $wp_test_options;

        return $wp_test_options[$key] ?? $default;
    }
}

if (!function_exists('get_locale')) {
    function get_locale(): string
    {
        global $wp_test_locale;

        return $wp_test_locale ?? 'en_US';
    }
}

if (!function_exists('get_post')) {
    function get_post(int|object|null $post = null): ?object
    {
        global $wp_test_posts;

        return is_int($post) ? ($wp_test_posts[$post] ?? null) : ($post ?? $GLOBALS['post'] ?? null);
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta(int $postId, string $key, bool $single = false): mixed
    {
        global $wp_test_meta;

        $value = $wp_test_meta[$postId][$key] ?? null;

        return $single ? $value : [$value];
    }
}

if (!function_exists('wp_slash')) {
    function wp_slash(string|array $value): string|array
    {
        return is_array($value) ? array_map(wp_slash(...), $value) : addslashes($value);
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash(mixed $value): mixed
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

if (!function_exists('add_metadata')) {
    function add_metadata(string $type, int $id, string $key, mixed $value, bool $unique = false): int|false
    {
        global $wp_test_meta_error;
        if (($wp_test_meta_error ?? false) || ($unique && metadata_exists($type, $id, $key))) {
            return false;
        }
        $GLOBALS[$type === 'comment' ? 'wp_test_comment_meta' : 'wp_test_meta'][$id][$key] = wp_unslash($value);

        return 1;
    }
}

if (!function_exists('delete_metadata')) {
    function delete_metadata(string $type, int $id, string $key): bool
    {
        unset($GLOBALS[$type === 'comment' ? 'wp_test_comment_meta' : 'wp_test_meta'][$id][$key]);

        return true;
    }
}

if (!function_exists('metadata_exists')) {
    function metadata_exists(string $type, int $id, string $key): bool
    {
        return isset($GLOBALS[$type === 'comment' ? 'wp_test_comment_meta' : 'wp_test_meta'][$id][$key]);
    }
}

if (!function_exists('update_post_meta')) {
    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        global $wp_test_meta;
        $wp_test_meta[$postId][$key] = wp_unslash($value);

        return true;
    }
}

if (!function_exists('delete_post_meta')) {
    function delete_post_meta(int $postId, string $key): bool
    {
        global $wp_test_meta;
        unset($wp_test_meta[$postId][$key]);

        return true;
    }
}

if (!function_exists('wp_update_post')) {
    function wp_update_post(array $postarr, bool $wpError = false): int|WP_Error
    {
        global $wp_test_posts, $wp_test_update_error;
        if ($wp_test_update_error ?? false) {
            return new WP_Error('db', 'No connection');
        }
        $id = $postarr['ID'];
        if (isset($wp_test_posts[$id])) {
            $wp_test_posts[$id]->post_content = wp_unslash($postarr['post_content']);
        }

        return $id;
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $message;

        public function __construct(string $code = '', string $message = '')
        {
            $this->message = $message;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}

if (!class_exists('WP_Query')) {
    class WP_Query
    {
        public array $posts = [];

        public function __construct(array $args = [])
        {
            global $wp_test_posts;
            $this->posts = array_values($wp_test_posts ?? []);
        }
    }
}

// Comment-related mock functions
if (!function_exists('get_comment')) {
    function get_comment(int $commentId): ?object
    {
        global $wp_test_comments;

        return $wp_test_comments[$commentId] ?? null;
    }
}

if (!function_exists('get_comment_meta')) {
    function get_comment_meta(int $commentId, string $key, bool $single = false): mixed
    {
        global $wp_test_comment_meta;

        $value = $wp_test_comment_meta[$commentId][$key] ?? null;

        return $single ? $value : [$value];
    }
}

if (!function_exists('update_comment_meta')) {
    function update_comment_meta(int $commentId, string $key, mixed $value): bool
    {
        global $wp_test_comment_meta;
        $wp_test_comment_meta[$commentId][$key] = wp_unslash($value);

        return true;
    }
}

if (!function_exists('delete_comment_meta')) {
    function delete_comment_meta(int $commentId, string $key): bool
    {
        global $wp_test_comment_meta;
        unset($wp_test_comment_meta[$commentId][$key]);

        return true;
    }
}

if (!function_exists('wp_update_comment')) {
    function wp_update_comment(array $commentarr, bool $wpError = false): int
    {
        global $wp_test_comments;
        $id = $commentarr['comment_ID'];
        if (isset($wp_test_comments[$id])) {
            $wp_test_comments[$id]->comment_content = wp_unslash($commentarr['comment_content']);
        }

        return $id;
    }
}

if (!function_exists('get_comments')) {
    function get_comments(array $args = []): array
    {
        global $wp_test_comments;

        return array_values($wp_test_comments ?? []);
    }
}

/*
 * A minimal hook registry, so a test can ask what the plugin registered.
 *
 * The excerpt regression lived in registerFilters(), not in the filter body,
 * so a test that only calls the callback would have stayed green through it.
 */
if (!function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        global $wp_test_filters;
        $wp_test_filters[$hook][$priority][] = $callback;

        return true;
    }
}

if (!function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        return add_filter($hook, $callback, $priority, $acceptedArgs);
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        // Only the converter hooks, the others keep their default in these tests
        foreach (str_starts_with($hook, 'wpdjot_converter') ? wp_test_callbacks($hook) : [] as $callback) {
            $value = $callback($value, ...$args);
        }

        return $value;
    }
}

if (!function_exists('add_shortcode')) {
    function add_shortcode(string $tag, callable $callback): void
    {
        global $wp_test_shortcodes;
        $wp_test_shortcodes[$tag] = $callback;
    }
}

if (!function_exists('is_admin')) {
    function is_admin(): bool
    {
        return false;
    }
}

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return esc_html($text);
    }
}

if (!function_exists('is_feed')) {
    function is_feed(): bool
    {
        return $GLOBALS['wp_test_is_feed'] ?? false;
    }
}

if (!function_exists('has_block')) {
    function has_block(string $blockName, mixed $post = null): bool
    {
        $content = is_object($post) ? ($post->post_content ?? '') : (string)$post;

        return str_contains($content, '<!-- wp:' . $blockName . ' ');
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
    {
        $text = (string)preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text);

        return trim($text);
    }
}

if (!function_exists('get_post_type')) {
    function get_post_type(): string|false
    {
        return $GLOBALS['post']->post_type ?? false;
    }
}

if (!function_exists('is_singular')) {
    function is_singular(): bool
    {
        return true;
    }
}

if (!function_exists('post_password_required')) {
    function post_password_required(): bool
    {
        return false;
    }
}

if (!function_exists('get_shortcode_regex')) {
    /**
     * @param array<string> $tagnames
     */
    function get_shortcode_regex(array $tagnames): string
    {
        $tags = implode('|', array_map('preg_quote', $tagnames));

        return '\\[(\\[?)(' . $tags . ')(?![\\w-])([^\\]]*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
    }
}

if (!function_exists('wp_kses_allowed_html')) {
    function wp_kses_allowed_html(string $context): array
    {
        return [
            'ul' => ['type' => true, 'class' => true, 'id' => true],
            'pre' => ['width' => true, 'class' => true, 'id' => true],
        ];
    }
}

if (!function_exists('wp_kses')) {
    function wp_kses(string $content, array|string $allowed): string
    {
        return $allowed === 'pre_comment_content' ? strip_tags($content, '<a><code><em><strong>') : $content;
    }
}

if (!function_exists('get_block_wrapper_attributes')) {
    function get_block_wrapper_attributes(array $attributes): string
    {
        return 'class="' . $attributes['class'] . '"';
    }
}

if (!function_exists('wptexturize')) {
    function wptexturize(string $text): string
    {
        return $text;
    }
}

if (!function_exists('wpautop')) {
    function wpautop(string $text): string
    {
        return '<p>' . trim($text) . '</p>';
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can(string $capability): bool
    {
        return true;
    }
}

if (!function_exists('is_multisite')) {
    function is_multisite(): bool
    {
        return isset($GLOBALS['wp_test_sites']);
    }
}

if (!function_exists('get_sites')) {
    /**
     * @param array<string, mixed> $args
     *
     * @return array<int>
     */
    function get_sites(array $args): array
    {
        return array_slice(array_keys($GLOBALS['wp_test_sites']), 0, ($args['number'] ?? 100) ?: null);
    }
}

if (!function_exists('switch_to_blog')) {
    function switch_to_blog(int $id): void
    {
        $GLOBALS['wp_test_site'] = $id;
    }
}

if (!function_exists('restore_current_blog')) {
    function restore_current_blog(): void
    {
        $GLOBALS['wp_test_site'] = 1;
    }
}

if (!function_exists('delete_option')) {
    function delete_option(string $key): void
    {
        unset($GLOBALS['wp_test_sites'][$GLOBALS['wp_test_site'] ?? 1]);
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /**
         * @param array<string, mixed> $params
         */
        public function __construct(private array $params)
        {
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public function __construct(public mixed $data, public int $status = 200)
        {
        }
    }
}

/** Every callback registered for a hook, flattened in priority order. */
function wp_test_callbacks(string $hook): array
{
    global $wp_test_filters;
    $byPriority = $wp_test_filters[$hook] ?? [];
    ksort($byPriority);
    $flat = [];
    foreach ($byPriority as $callbacks) {
        foreach ($callbacks as $callback) {
            $flat[] = $callback;
        }
    }

    return $flat;
}

/** Reset the registry between tests. */
function wp_test_reset_filters(): void
{
    global $wp_test_filters, $wp_test_shortcodes;
    $wp_test_filters = [];
    $wp_test_shortcodes = [];
}
