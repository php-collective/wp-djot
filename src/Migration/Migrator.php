<?php

declare(strict_types=1);

namespace WpDjot\Migration;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Djot\Converter\HtmlToDjot;
use Djot\Converter\MarkdownToDjot;
use RuntimeException;
use WP_Query;

/**
 * Handles migration of WordPress content to Djot format.
 */
class Migrator
{
    private HtmlToDjot $htmlConverter;

    private MarkdownToDjot $markdownConverter;

    private MixedContentConverter $mixedConverter;

    private string $backupMetaKey = '_wpdjot_original_content';

    private string $commentBackupMetaKey = '_wpdjot_original_comment';

    /**
     * Legacy meta keys for backward compatibility.
     */
    private string $legacyBackupMetaKey = '_wp_djot_original_content';

    private string $legacyCommentBackupMetaKey = '_wp_djot_original_comment';

    public function __construct()
    {
        $this->htmlConverter = new HtmlToDjot();
        $this->markdownConverter = new MarkdownToDjot();
        $this->mixedConverter = new MixedContentConverter($this->htmlConverter, $this->markdownConverter);
    }

    /**
     * Analyze a post's content to determine migration complexity.
     *
     * @return array{
     *     post_id: int,
     *     has_html: bool,
     *     has_markdown: bool,
     *     has_shortcodes: bool,
     *     has_gutenberg: bool,
     *     shortcodes: array<string>,
     *     complexity: string,
     *     can_auto_migrate: bool
     * }
     */
    public function analyze(int $postId): array
    {
        $post = get_post($postId);
        if (!$post) {
            return [
                'post_id' => $postId,
                'has_html' => false,
                'has_markdown' => false,
                'has_shortcodes' => false,
                'has_gutenberg' => false,
                'shortcodes' => [],
                'complexity' => 'unknown',
                'can_auto_migrate' => false,
            ];
        }

        $content = $post->post_content;

        $hasHtml = $this->detectHtml($content);
        $hasMarkdown = $this->detectMarkdown($content);
        $hasGutenberg = $this->detectGutenberg($content);
        $shortcodes = $this->detectShortcodes($content);
        $hasShortcodes = (bool)$shortcodes;

        // Determine complexity
        $complexityScore = 0;
        if ($hasHtml) {
            $complexityScore += 2;
        }
        if ($hasMarkdown) {
            $complexityScore += 1;
        }
        if ($hasGutenberg) {
            $complexityScore += 3;
        }
        if ($hasShortcodes) {
            $complexityScore += count($shortcodes);
        }

        $complexity = match (true) {
            $complexityScore === 0 => 'none',
            $complexityScore <= 2 => 'low',
            $complexityScore <= 5 => 'medium',
            default => 'high',
        };

        // Can auto-migrate if no Gutenberg and no complex shortcodes
        $canAutoMigrate = !$hasGutenberg && $complexityScore <= 5;

        return [
            'post_id' => $postId,
            'has_html' => $hasHtml,
            'has_markdown' => $hasMarkdown,
            'has_shortcodes' => $hasShortcodes,
            'has_gutenberg' => $hasGutenberg,
            'shortcodes' => $shortcodes,
            'complexity' => $complexity,
            'can_auto_migrate' => $canAutoMigrate,
        ];
    }

    /**
     * Migrate a single post to Djot format.
     *
     * @return array{success: bool, message: string, original?: string, converted?: string}
     */
    public function migrate(int $postId, bool $dryRun = false, bool $force = false): array
    {
        $post = get_post($postId);
        if (!$post) {
            return [
                'success' => false,
                'message' => "Post {$postId} not found",
            ];
        }

        // The backup holds the only copy of the original
        if ($this->getBackup('post', $postId) !== null) {
            return [
                'success' => false,
                'message' => "Post {$postId} was already migrated. Roll it back before migrating it again.",
            ];
        }

        $analysis = $this->analyze($postId);

        if (!$force && !$analysis['can_auto_migrate']) {
            return [
                'success' => false,
                'message' => "Post {$postId} has high complexity ({$analysis['complexity']}). Use --force to migrate anyway.",
            ];
        }

        $original = $post->post_content;
        try {
            $converted = $this->convert($original, $analysis);
        } catch (RuntimeException $exception) {
            return [
                'success' => false,
                'message' => "Failed to convert post {$postId}: " . $exception->getMessage(),
            ];
        }

        if ($dryRun) {
            return [
                'success' => true,
                'message' => "Dry run: Post {$postId} would be converted",
                'original' => $original,
                'converted' => $converted,
            ];
        }

        if (!$this->addBackup('post', $postId, $this->backupMetaKey, $original)) {
            return [
                'success' => false,
                'message' => "Failed to back up post {$postId}. Its content was not changed.",
            ];
        }

        // Update post
        $result = wp_update_post([
            'ID' => $postId,
            'post_content' => wp_slash($converted),
        ], true);

        if (is_wp_error($result)) {
            delete_metadata('post', $postId, $this->backupMetaKey);

            return [
                'success' => false,
                'message' => "Failed to update post {$postId}: " . $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'message' => "Post {$postId} migrated successfully",
            'original' => $original,
            'converted' => $converted,
        ];
    }

    /**
     * Rollback a migrated post to its original content.
     */
    public function rollback(int $postId): array
    {
        $backup = $this->getBackup('post', $postId);
        if ($backup === null) {
            return [
                'success' => false,
                'message' => "No backup found for post {$postId}",
            ];
        }

        $result = wp_update_post([
            'ID' => $postId,
            'post_content' => wp_slash($backup['content']),
        ], true);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => "Failed to rollback post {$postId}: " . $result->get_error_message(),
            ];
        }

        // Remove backup after successful rollback
        // delete_post_meta() would use the parent of a revision
        delete_metadata('post', $postId, $backup['key']);

        return [
            'success' => true,
            'message' => "Post {$postId} rolled back successfully",
        ];
    }

    /**
     * Get posts that can be migrated.
     *
     * @param array{post_type?: (string | array<string>), limit?: int, offset?: int} $args
     *
     * @return array<\WP_Post>
     */
    public function getPostsToMigrate(array $args = []): array
    {
        $defaults = [
            'post_type' => ['post', 'page'],
            'limit' => -1,
            'offset' => 0,
        ];

        $args = array_merge($defaults, $args);

        $query = new WP_Query([
            'post_type' => $args['post_type'],
            'post_status' => 'any',
            'posts_per_page' => $args['limit'],
            'offset' => $args['offset'],
            'meta_query' => [
                [
                    'key' => $this->backupMetaKey,
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key' => $this->legacyBackupMetaKey,
                    'compare' => 'NOT EXISTS',
                ],
            ],
        ]);

        return $query->posts;
    }

    /**
     * Get posts that have been migrated (have backups).
     *
     * @return array<\WP_Post>
     */
    public function getMigratedPosts(): array
    {
        $query = new WP_Query([
            'post_type' => ['post', 'page'],
            'post_status' => 'any',
            'posts_per_page' => -1,
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key' => $this->backupMetaKey,
                    'compare' => 'EXISTS',
                ],
                [
                    'key' => $this->legacyBackupMetaKey,
                    'compare' => 'EXISTS',
                ],
            ],
        ]);

        return $query->posts;
    }

    /**
     * Convert a post, but keep the comments that WordPress reads from its content: "Read more" and page breaks.
     *
     * They go first and come back last, because a marker can contain brackets and a shortcode can contain a marker.
     *
     * @param string $content
     * @param array<string, mixed> $analysis
     */
    private function convert(string $content, array $analysis): string
    {
        $token = 'WPDJOTMARKER' . substr(md5($content), 0, 12) . 'N';
        $markers = [];
        $protected = preg_replace_callback('/<!--(?:more.*?|nextpage)-->/', static function (array $matches) use (&$markers, $token): string {
            $placeholder = $token . count($markers) . 'MARK';
            $markers[$placeholder] = $matches[0];

            return $placeholder;
        }, $content) ?? $content;

        return strtr($this->convertContent($protected, $analysis), $markers);
    }

    /**
     * Convert content to Djot format.
     *
     * @param string $content
     * @param array<string, mixed> $analysis
     */
    private function convertContent(string $content, array $analysis): string
    {
        // Content-derived nonce keeps placeholder tokens unique to this conversion, so
        // content that happens to contain a placeholder-shaped literal cannot collide
        // with a token during the restore below. A self-referential
        // collision (content embedding the hash of itself) is not constructable. md5
        // never throws and stays hex, so the token is free of characters djot escapes.
        $nonce = substr(md5($content), 0, 12);

        // Preserve shortcodes
        $shortcodePlaceholders = [];
        $content = $this->protectShortcodes($content, $shortcodePlaceholders, $nonce);

        // Preserve Gutenberg blocks (if any)
        $blockPlaceholders = [];
        $content = $this->protectGutenbergBlocks($content, $blockPlaceholders, $nonce);

        $content = $this->convertMarkup($content, $analysis);

        // Blocks first: they can contain shortcode placeholders
        return strtr(strtr($content, $blockPlaceholders), $shortcodePlaceholders);
    }

    /**
     * @param string $content
     * @param array<string, mixed> $analysis
     */
    private function convertMarkup(string $content, array $analysis): string
    {
        if ($analysis['has_html']) {
            return $analysis['has_markdown'] ? $this->mixedConverter->convert($content) : $this->htmlConverter->convert($content);
        }

        if (str_contains($content, '<!--')) {
            $convert = function (string $text) use ($analysis): string {
                if ($analysis['has_markdown']) {
                    return $this->markdownConverter->convert($text);
                }
                $this->mixedConverter->checkIndentation($text);

                return $text;
            };

            return $convert($this->mixedConverter->removeComments($content, $convert));
        }

        return $analysis['has_markdown'] ? $this->markdownConverter->convert($content) : $content;
    }

    /**
     * @param string $type 'post' or 'comment'
     * @param int $id
     *
     * @return array{key: string, content: string}|null
     */
    private function getBackup(string $type, int $id): ?array
    {
        $keys = $type === 'post'
            ? [$this->backupMetaKey, $this->legacyBackupMetaKey]
            : [$this->commentBackupMetaKey, $this->legacyCommentBackupMetaKey];
        foreach ($keys as $key) {
            if (metadata_exists($type, $id, $key)) {
                $content = $type === 'post' ? get_post_meta($id, $key, true) : get_comment_meta($id, $key, true);

                return ['key' => $key, 'content' => (string)$content];
            }
        }

        return null;
    }

    /**
     * Store the original, unless a backup exists by now.
     */
    private function addBackup(string $type, int $id, string $key, string $content): bool
    {
        // WordPress removes one level of slashes from everything it stores
        return add_metadata($type, $id, $key, wp_slash($content), true) !== false;
    }

    /**
     * @param string $content
     * @param array<string, string> $placeholders
     * @param string $nonce
     */
    private function protectShortcodes(string $content, array &$placeholders, string $nonce): string
    {
        // Offset after each end tag per name. A search from every start tag would read to the end again and again.
        $ends = [];
        preg_match_all('/\[\/([a-zA-Z_][a-zA-Z0-9_-]*)\]/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $ends[$match[1][0]][] = $match[0][1] + strlen($match[0][0]);
        }

        $result = '';
        $cursor = 0;
        $next = [];
        $pattern = '/\[([a-zA-Z_][a-zA-Z0-9_-]*)(?:\s[^\]]*)?(\/?)\]/';
        // Nothing behind the last bracket can be a shortcode
        $searchable = substr($content, 0, (int)strrpos(' ' . $content, ']'));
        while (preg_match($pattern, $searchable, $match, PREG_OFFSET_CAPTURE, $cursor)) {
            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $name = $match[1][0];
            if ($match[2][0] === '') {
                $next[$name] ??= 0;
                while (isset($ends[$name][$next[$name]]) && $ends[$name][$next[$name]] <= $end) {
                    $next[$name]++;
                }
                $end = $ends[$name][$next[$name]] ?? $end;
            }

            $placeholder = 'WPDJOTSHORTCODE' . $nonce . count($placeholders) . 'MARK';
            $placeholders[$placeholder] = substr($content, $start, $end - $start);
            $result .= substr($content, $cursor, $start - $cursor) . $placeholder;
            $cursor = $end;
        }

        return $result . substr($content, $cursor);
    }

    /**
     * @param string $content
     * @param array<string, string> $placeholders
     * @param string $nonce
     *
     * @throws \RuntimeException
     */
    private function protectGutenbergBlocks(string $content, array &$placeholders, string $nonce): string
    {
        // Match Gutenberg block comments
        $pattern = '/<!--\s*wp:[^>]+-->.*?<!--\s*\/wp:[^>]+-->/s';

        $result = preg_replace_callback($pattern, function (array $matches) use (&$placeholders, $nonce): string {
            $placeholder = 'WPDJOTBLOCK' . $nonce . count($placeholders) . 'MARK';
            $placeholders[$placeholder] = $matches[0];

            return $placeholder;
        }, $content);

        return $result ?? throw new RuntimeException(preg_last_error_msg());
    }

    private function detectHtml(string $content): bool
    {
        // Check for common HTML tags (not just < which could be comparison)
        return (bool)preg_match('/<(p|div|span|a|img|h[1-6]|ul|ol|li|table|strong|em|br|hr)[^>]*>/i', $content);
    }

    private function detectMarkdown(string $content): bool
    {
        $patterns = [
            '/^#{1,6}\s/m', // Headers
            '/\*\*[^*]+\*\*/', // Bold
            '/\*[^*]+\*/', // Italic
            '/\[.+\]\(.+\)/', // Links
            '/^[-*+]\s/m', // Unordered lists
            '/^\d+\.\s/m', // Ordered lists
            '/^```/m', // Code blocks
            '/^>/m', // Blockquotes
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }

    private function detectGutenberg(string $content): bool
    {
        return str_contains($content, '<!-- wp:');
    }

    /**
     * @return array<string>
     */
    private function detectShortcodes(string $content): array
    {
        preg_match_all('/\[([a-zA-Z_][a-zA-Z0-9_-]*)/', $content, $matches);

        return array_unique($matches[1]);
    }

    /**
     * Analyze a comment's content to determine migration complexity.
     *
     * @return array{
     *     comment_id: int,
     *     has_html: bool,
     *     has_markdown: bool,
     *     complexity: string,
     *     can_auto_migrate: bool
     * }
     */
    public function analyzeComment(int $commentId): array
    {
        $comment = get_comment($commentId);
        if (!$comment) {
            return [
                'comment_id' => $commentId,
                'has_html' => false,
                'has_markdown' => false,
                'complexity' => 'unknown',
                'can_auto_migrate' => false,
            ];
        }

        $content = $comment->comment_content;

        $hasHtml = $this->detectHtml($content);
        $hasMarkdown = $this->detectMarkdown($content);

        // Comments are simpler - no Gutenberg or shortcodes typically
        $complexityScore = 0;
        if ($hasHtml) {
            $complexityScore += 2;
        }
        if ($hasMarkdown) {
            $complexityScore += 1;
        }

        $complexity = match (true) {
            $complexityScore === 0 => 'none',
            $complexityScore <= 2 => 'low',
            default => 'medium',
        };

        return [
            'comment_id' => $commentId,
            'has_html' => $hasHtml,
            'has_markdown' => $hasMarkdown,
            'complexity' => $complexity,
            'can_auto_migrate' => true, // Comments are always auto-migratable
        ];
    }

    /**
     * Migrate a single comment to Djot format.
     *
     * @return array{success: bool, message: string, original?: string, converted?: string}
     */
    public function migrateComment(int $commentId, bool $dryRun = false): array
    {
        $comment = get_comment($commentId);
        if (!$comment) {
            return [
                'success' => false,
                'message' => "Comment {$commentId} not found",
            ];
        }

        // The backup holds the only copy of the original
        if ($this->getBackup('comment', $commentId) !== null) {
            return [
                'success' => false,
                'message' => "Comment {$commentId} was already migrated. Roll it back before migrating it again.",
            ];
        }

        $analysis = $this->analyzeComment($commentId);
        $original = $comment->comment_content;

        try {
            $converted = $this->convertMarkup($original, $analysis);
        } catch (RuntimeException $exception) {
            return [
                'success' => false,
                'message' => "Failed to convert comment {$commentId}: " . $exception->getMessage(),
            ];
        }

        if ($dryRun) {
            return [
                'success' => true,
                'message' => "Dry run: Comment {$commentId} would be converted",
                'original' => $original,
                'converted' => $converted,
            ];
        }

        if (!$this->addBackup('comment', $commentId, $this->commentBackupMetaKey, $original)) {
            return [
                'success' => false,
                'message' => "Failed to back up comment {$commentId}. Its content was not changed.",
            ];
        }

        // Update comment
        $result = wp_update_comment([
            'comment_ID' => $commentId,
            'comment_content' => wp_slash($converted),
        ], true);

        if (is_wp_error($result)) {
            delete_comment_meta($commentId, $this->commentBackupMetaKey);

            return [
                'success' => false,
                'message' => "Failed to update comment {$commentId}: " . $result->get_error_message(),
            ];
        }

        return [
            'success' => true,
            'message' => "Comment {$commentId} migrated successfully",
            'original' => $original,
            'converted' => $converted,
        ];
    }

    /**
     * Rollback a migrated comment to its original content.
     *
     * @return array{success: bool, message: string}
     */
    public function rollbackComment(int $commentId): array
    {
        $backup = $this->getBackup('comment', $commentId);
        if ($backup === null) {
            return [
                'success' => false,
                'message' => "No backup found for comment {$commentId}",
            ];
        }

        $result = wp_update_comment([
            'comment_ID' => $commentId,
            'comment_content' => wp_slash($backup['content']),
        ], true);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => "Failed to rollback comment {$commentId}: " . $result->get_error_message(),
            ];
        }

        // Remove backup after successful rollback
        delete_comment_meta($commentId, $backup['key']);

        return [
            'success' => true,
            'message' => "Comment {$commentId} rolled back successfully",
        ];
    }

    /**
     * Get comments that can be migrated.
     *
     * @param array{limit?: int, offset?: int, post_id?: int} $args
     *
     * @return array<\WP_Comment>
     */
    public function getCommentsToMigrate(array $args = []): array
    {
        $defaults = [
            'limit' => -1,
            'offset' => 0,
        ];

        $args = array_merge($defaults, $args);

        $queryArgs = [
            'status' => 'approve',
            'number' => $args['limit'] === -1 ? 0 : $args['limit'],
            'offset' => $args['offset'],
            'meta_query' => [
                [
                    'key' => $this->commentBackupMetaKey,
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key' => $this->legacyCommentBackupMetaKey,
                    'compare' => 'NOT EXISTS',
                ],
            ],
        ];

        if (isset($args['post_id'])) {
            $queryArgs['post_id'] = $args['post_id'];
        }

        return get_comments($queryArgs);
    }

    /**
     * Get comments that have been migrated (have backups).
     *
     * @return array<\WP_Comment>
     */
    public function getMigratedComments(): array
    {
        return get_comments([
            'status' => 'approve',
            'number' => 0,
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key' => $this->commentBackupMetaKey,
                    'compare' => 'EXISTS',
                ],
                [
                    'key' => $this->legacyCommentBackupMetaKey,
                    'compare' => 'EXISTS',
                ],
            ],
        ]);
    }
}
