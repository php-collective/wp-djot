<?php

declare(strict_types=1);

namespace WpDjot\Migration;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Djot\Converter\HtmlToDjot;

/**
 * Keeps the comments WordPress reads from the stored content: the "Read more" and page breaks.
 */
class WordPressHtmlToDjot extends HtmlToDjot
{
    public function convert(string $html): string
    {
        // Hash of the content: no content can contain its own token.
        $token = 'WPDJOTCOMMENT' . substr(md5($html), 0, 12) . 'N';
        $comments = [];
        $protected = preg_replace_callback(
            '/<!--(?:more.*?|noteaser|nextpage)-->/',
            static function (array $matches) use ($token, &$comments): string {
                $placeholder = $token . count($comments) . 'MARK';
                $comments[$placeholder] = $matches[0];

                return $placeholder;
            },
            $html,
        );

        return strtr(parent::convert($protected ?? $html), $comments);
    }
}
