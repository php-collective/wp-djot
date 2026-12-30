<?php

declare(strict_types=1);

namespace WpDjot\Parser;

use Djot\Parser\Block\FencedBlockParser;
use Djot\Parser\Utility\AttributeParser;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Also opens the fences that djot-php accepted before 0.1.35.
 *
 * Without this, a code fence with extra words turns into inline code and a div
 * fence with more than a class name into text, in posts that rendered before.
 */
class LegacyFencedBlockParser extends FencedBlockParser
{
    /**
     * Keeps the language, the line number option and the `[filename]`. Other words never had an effect.
     *
     * @return array{fence: string, char: string, length: int, info: string, indent: string}|null
     */
    public function parseCodeFenceOpener(string $line): ?array
    {
        $opener = parent::parseCodeFenceOpener($line);
        if (
            $opener !== null
            || !preg_match('/^(?<fence>\s*(?:`{3,}|~{3,})\s*)(?<language>[^\s=`~]\S*)\s+(?<rest>.*)$/', $line, $m)
            || str_contains($m['language'] . $m['rest'], '`')
        ) {
            return $opener;
        }

        $lineNumbers = preg_match('/(?:^|\s)(#(?:=\d+)?)(?=\s|$)/', $m['rest'], $number) ? ' ' . $number[1] : '';
        $filename = preg_match('/(?:^|\s)(\[[^\]]+\])\s*$/', $m['rest'], $file) ? ' ' . $file[1] : '';

        return parent::parseCodeFenceOpener($m['fence'] . $m['language'] . $lineNumbers . $filename)
            ?? parent::parseCodeFenceOpener($m['fence'] . $m['language']);
    }

    /**
     * More words are more classes, as before. Anything else can only be meant as the title.
     *
     * @return array{fence: string, length: int, className: string, attributes: array<string, string>}|null
     */
    public function parseDivFenceOpener(string $line): ?array
    {
        $opener = parent::parseDivFenceOpener($line);
        if (
            $opener !== null
            || !preg_match('/^[ \t]*(?<fence>:{3,})\s*(?<class>[^\s:{"\'\[]\S*)(?:\s+(?<rest>\S.*))?\s*$/', $line, $m)
        ) {
            return $opener;
        }

        $className = $m['class'];
        $rest = rtrim($m['rest'] ?? '');
        $attributes = [];
        if (preg_match('/^\{.*\}$/', $rest)) {
            $attributes = AttributeParser::parse(substr($rest, 1, -1));
            $className .= ' ' . ($attributes['class'] ?? '');
            unset($attributes['class']);
        } elseif (preg_match('/^(?:[\w-]++(?:\s++[\w-]++)*+)?$/', $rest)) {
            $className .= ' ' . $rest;
        } else {
            $name = $m['class'] === 'tab' ? 'label' : 'title';
            $attributes[$name] = (string)preg_replace('/^(["\'\[])(.*)["\'\]]$/', '$2', $rest);
        }

        return [
            'fence' => $m['fence'],
            'length' => strlen($m['fence']),
            'className' => rtrim($className),
            'attributes' => $attributes,
        ];
    }
}
