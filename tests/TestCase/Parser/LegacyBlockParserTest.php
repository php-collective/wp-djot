<?php

declare(strict_types=1);

namespace WpDjot\Test\TestCase\Parser;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpDjot\Parser\LegacyBlockParser;

class LegacyBlockParserTest extends TestCase
{
    #[DataProvider('sameAsCurrentProvider')]
    public function testOldSpellingRendersLikeTheCurrentOne(string $old, string $current): void
    {
        $this->assertSame((new DjotConverter())->convert($current), $this->convert($old));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sameAsCurrentProvider(): array
    {
        return [
            'path after the language' => ["```php app/User.php\nx\n```", "```php\nx\n```"],
            'highlighted lines' => ["``` php {2,4-5}\nx\n```", "``` php\nx\n```"],
            'line numbers survive' => ["``` php #=9 {2}\nx\n```", "``` php #=9\nx\n```"],
            'filename survives' => ["~~~ php {2} [a b.php]\nx\n~~~", "~~~ php [a b.php]\nx\n~~~"],
            'code in a list' => ["- ``` js jsx\n  x\n  ```", "- ``` js\n  x\n  ```"],
            'code in a lettered list' => ["a. ``` js jsx\n   x\n   ```", "a. ``` js\n   x\n   ```"],
            'code in a quote' => ["> ``` js jsx\n> x\n> ```", "> ``` js\n> x\n> ```"],
            'code after a thematic break' => ["***\n``` js jsx\nx\n```", "***\n``` js\nx\n```"],
            'more classes' => ["::: note wide -big 2x\nx\n:::", "{.wide .-big .2x}\n::: note\nx\n:::"],
            'class with a colon' => ["::: md:wide\nx\n:::", "{class=\"md:wide\"}\n:::\nx\n:::"],
            'more classes with a colon' => ["::: note md:wide w-1/2\nx\n:::", "{class=\"md:wide w-1/2\"}\n::: note\nx\n:::"],
            'quoted title' => ["::: note \"My title\"\nx\n:::", "{title=\"My title\"}\n::: note\nx\n:::"],
            'title with a quote' => ["::: note It's 5\" wide\nx\n:::", "{title=\"It's 5\\\" wide\"}\n::: note\nx\n:::"],
            'tab label' => [":::: tabs\n::: tab [One]\nx\n:::\n::::", ":::: tabs\n{label=\"One\"}\n::: tab\nx\n:::\n::::"],
            'attributes behind the class' => ["::: note {#a .b}\nx\n:::", "{#a .b}\n::: note\nx\n:::"],
            'div in a list' => ["- ::: note wide\n  x\n  :::", "- {.wide}\n  ::: note\n  x\n  :::"],
            'div in a quote' => ["> ::: note wide\n> x\n> :::", "> {.wide}\n> ::: note\n> x\n> :::"],
            'below an attribute line' => ["{#a}\n::: note wide\nx\n:::", "{#a}\n{.wide}\n::: note\nx\n:::"],
        ];
    }

    public function testTildeFenceMayHoldBackticks(): void
    {
        $this->assertStringContainsString('language-js [`test`]">x', $this->convert("~~~ js [`test`]\nx\n~~~"));
        $this->assertStringContainsString('<code class="language-js">', $this->convert("~~~ js `a`\nx\n~~~"));
        $this->assertStringContainsString('language-`js` [f]', $this->convert("~~~ `js` [f]\nx\n~~~"));
        $this->assertStringNotContainsString('<pre>', $this->convert("``` js `a`\nx\n```"));
    }

    #[DataProvider('unchangedProvider')]
    public function testRendersCurrentSyntaxAsDjotDoes(string $djot): void
    {
        $this->assertSame((new DjotConverter())->convert($djot), $this->convert($djot));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unchangedProvider(): array
    {
        return [
            'current code options' => ["``` php #=5 [src/a b.php]\nx\n```"],
            'raw block' => ["``` =html\n<b>x</b>\n```"],
            'plain div' => ["::: note\nx\n:::"],
            'fence lines inside code' => ["````\n> ```\n::: note wide\n``` php app/User.php\n````"],
            'inline code' => ['```a b``` and `c`'],
            'inside a paragraph' => ["text\n::: note wide\nx\n:::"],
            'code inside a paragraph' => ["text\n``` a b c\nx```"],
        ];
    }

    public function testMarkdownModeInterruptsTheParagraph(): void
    {
        $this->assertStringContainsString(
            '<div class="note wide">',
            $this->convert("text\n::: note wide\nx\n:::", true),
        );
    }

    private function convert(string $djot, bool $markdownMode = false): string
    {
        return (new DjotConverter(parser: new LegacyBlockParser(markdownMode: $markdownMode)))->convert($djot);
    }
}
