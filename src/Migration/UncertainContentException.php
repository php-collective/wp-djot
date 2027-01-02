<?php

declare(strict_types=1);

namespace WpDjot\Migration;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;

/**
 * Stops a migration that could turn code into markup or remove visible text.
 */
class UncertainContentException extends RuntimeException
{
    /**
     * @param string $text Content from the uncertain place on. The message quotes its first line.
     */
    public function __construct(public readonly string $text)
    {
        $line = trim(substr($text, 0, strcspn($text, "\n")));

        parent::__construct(
            'It is not certain whether this is code, a comment or formatted text: "' . preg_replace('/^(.{80}).+$/u', '$1...', $line)
            . '". Put code in a fenced block, or indent the line by less than four spaces, and migrate again.',
        );
    }

    public function withText(string $text): self
    {
        return new self($text);
    }
}
