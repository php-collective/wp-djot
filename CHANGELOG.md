# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- Migrating HTML keeps `<!--more-->` and `<!--nextpage-->`. Before, posts lost
  their "Read more" and page breaks.
- Automatic excerpts end at `<!--more Custom text-->` and at a page break.
- "Strikethrough" in the block toolbar, Ctrl+Shift+X and the Markdown import
  write `{-text-}`. Before, they could write `{~text~}`, which is subscript.
  Existing posts are not changed.
- The block sidebar no longer offers "Visual" when the visual editor is disabled in the settings. The button opened an empty editor.
- A `[djot]` shortcode in a post that is converted as a whole renders its
  content once. Before, readers saw HTML tags such as `<strong>` as text.
- An excerpt requested for another post no longer shows the current post.
- Manual excerpts stay as written when conversion is off for their post type.
- Excerpts include Djot blocks that have attributes besides their content, such
  as a wide alignment.
- Code examples can show the `<span id="more-42"></span>` anchor again.
- "Markdown Compatibility" shows single line breaks, as its description says,
  while the line break setting is on its default. Choose "Space" to hide them.
- The comment preview converts only `{djot}...{/djot}` regions when "Process
  Full Comments" is off, as published comments do.
- Blocks keep the `id` of lists, figures and code blocks.
- A block that contains only `0` is rendered.
- `wpdjot_converter_{post_type}` filters apply when a page shows several post
  types.
- Raw HTML in posts is escaped when `DISALLOW_UNFILTERED_HTML` is set, also with
  the "Full" and "None" profiles.
- Uninstalling on a network removes the settings of every site, not only of the
  first 100.
- Browsers load the current Mermaid file after an update.
- `wp djot migrate` and `wp djot migrate-comments` refuse content that was
  already migrated, also with `--force`. Before, a second run replaced the
  backup with the converted text, so a rollback could not restore the original.
- Migration and rollback keep backslashes.
- Migrating content that mixes HTML and Markdown keeps its lists, headings and
  formatting. Before, the Markdown part came out as escaped text on one line.
- Migrating posts with many shortcodes is much faster.
- Saving a post from Visual mode keeps what was typed. Before, a change only
  reached the post after switching to Write or Preview. Opening Visual mode
  without an edit no longer rewrites the source.
- Visual mode saves edited code blocks, and formatting that leaves the text
  unchanged, such as bold.
- Visual mode keeps table headers, column alignment and merged cells. Since
  1.5.19 a round trip turned the header into an ordinary row.
- Several Djot blocks in one post can be open in Visual mode at the same time.

## [1.5.19] - 2026-12-31

### Security

- Event handlers and `javascript:` URLs are removed from tabs, code groups,
  Mermaid blocks and `kbd`, `abbr` and `dfn` spans. Before, everyone allowed to
  write posts could add a script this way. Comments were not affected.
- Markdown that is pasted or migrated can no longer turn text into live raw HTML.
- Require `php-collective/djot` `^0.1.39`, which contains these fixes.

### Changed

- Djot is parsed as djot.js does. A tab in the indentation of a list counts as
  one column, so lists that mix tabs and spaces can nest differently. See the
  [upgrade guide](https://github.com/php-collective/djot-php/blob/0.1.39/UPGRADE.md#upgrading-to-0139).
- Code and div fences with more than the current syntax allows keep working:
  the first word of ```` ```php app/User.php ```` is the language, and in
  `::: note wide` the second word stays a class. A quoted title, as in
  `::: tab "Overview"`, is now the label of the tab. Before, the tab was
  called "Tab 1".

### Fixed

- Posts are rendered in RSS and Atom feeds. Before, subscribers got the Djot
  source. Feeds leave out the table of contents, heading permalinks and Mermaid
  containers. The `wpdjot_converter` filter gets the context `feed`.
- Password-protected posts keep the WordPress password form, and the anchor
  WordPress sets for `<!--more-->` is no longer printed as text.
- The visual editor no longer mixes up code blocks. If a post had a raw HTML
  block above a code block, saving in visual mode replaced the code with the
  HTML. Tabs also keep their source as written.
- The active tab is highlighted again when the whole post is converted.
  WordPress put a `<br>` between the tab and its label.
- Content beside the tabs or code blocks of a group is kept and styled.
- Comments keep text such as `14:17:11` and `:smile:`.
- `scripts/build.sh` works without a local `composer.lock` and stops if Rector is
  missing.

## [1.5.18] - 2026-07-14

### Security

- Gate and rate-limit the public comment-preview REST endpoint
  (`wpdjot/v1/preview-comment`): it returns 403 when Djot comment rendering is
  disabled and applies a per-IP fixed-window throttle (default 30/minute,
  filterable via `wpdjot_preview_rate_limit` / `wpdjot_preview_rate_window`), so
  an anonymous caller can no longer drive the full pipeline unbounded. Users who
  can edit posts are exempt; input is capped at 20000 characters.
- Require `php-collective/djot` `^0.1.32`, which fixes two raw-HTML XSS paths
  (the `HtmlToDjot` image fallback and raw HTML minted from a foreign code
  fence) and a nested-bracket / nested-`[quote]` denial-of-service (linearized
  from O(n^2)).

### Changed

- Raise the minimum WordPress version to 6.3 (the block uses Block API v3).
- The main stylesheet enqueues only on front-end views that actually render Djot
  (a Djot post/block, a `[djot]` shortcode in the queried content, or a comment
  preview); the `wpdjot_enqueue_styles` filter can force-load it.

### Fixed

- The `[djot]` shortcode is excluded from `wptexturize`, so fence titles such as
  `::: tab "Overview"` keep their straight quotes; `:::` opener lines are also
  straightened before parsing.
- The `convert-markdown` and `convert-html` REST endpoints reject input over
  512 KB with a 413 instead of converting an arbitrarily large paste.

- Plugin CSS/JS cache-bust by file mtime instead of the plugin version, so
  upgrades and hotfixes that do not bump the version still invalidate CDN and
  browser caches (the dark-mode stylesheet shipped but `?ver=1.5.17` kept
  serving the stale copy).
- The release zip wraps everything in the canonical `djot-markup/` folder: a
  root-level zip extracts into a folder named after the zip file on manual
  admin uploads, creating a duplicate plugin beside the existing install
  instead of replacing it.
- All dark-mode surface styles (admonition divs, tabs, code groups, comment
  tabs) honor a site-level `<html data-theme="dark|light">` toggle in both
  directions, matching the code blocks.
- Mermaid re-renders cannot capture already-rendered SVG as "source": an
  inline script stashes and parks every diagram before the vendor script's
  auto-run (data-processed makes it skip the node); the scheme-aware init
  unparks them.
- Mermaid diagrams follow the effective color scheme: the initial render
  picks the mermaid theme from the site toggle (or OS preference) instead of
  always rendering light, and diagrams re-render on scheme changes.
- Dark-mode code themes actually activate: the dual-theme setting rendered
  both palettes into the markup, but no stylesheet rule ever switched to the
  dark set. Code blocks now follow the visitor's `prefers-color-scheme`, and
  a site-level `<html data-theme="dark|light">` toggle wins over the OS in
  both directions.
- Dual-theme style attributes are normalized (the engine glues declarations
  and doubles semicolons - upstream phiki issue 142), scoped to style
  attributes only.
- The dist build no longer fails on the Composer patch hook (the dist
  install now runs --no-scripts and patches explicitly), the patch script
  fails loudly on read/write errors, and the dark-theme CSS covers every
  highlighter span.
- Closing inline delimiters in highlighted fences keep their token scope:
  `scripts/patch-phiki-offsets.php` patches the vendored phiki capture-offset
  recovery (upstream phiki issue 141); wired into the Composer hooks and the
  dist build.

## [1.5.16] - 2026-06-08

### Changed

- Require `php-collective/djot` `^0.1.29`, bringing upstream fixes for empty list items, indented and lazily-wrapped list markers, a tab delimiter after blockquote markers, a block-nesting depth cap, stricter reference/footnote/abbreviation definition whitespace, and improved HtmlToDjot round-trip fidelity.
- Pin ASCII-folded heading IDs via the new `AsciiHeadingIdsExtension`. djot `0.1.29` changed its default slugger to preserve non-ASCII characters; this keeps the transliterated IDs introduced in 1.5.14 (e.g. `Über uns` → `Uber-uns`), so existing in-page anchors and permalinks keep resolving. No anchor changes for existing posts.
- Dropped the redundant `WpMarkdownToDjot` override now that djot converts `<kbd>`, `<abbr>`, and `<dfn>` semantic elements to Djot spans natively.

### Fixed

- Shortcode and Gutenberg block placeholders in the migrate command no longer leak into output as escaped `\{\{...}}` literals. djot `0.1.29` now escapes Djot-significant characters (including braces) in HtmlToDjot text output, which broke the previous `{{...}}` placeholder tokens; they are now brace-free.

## [1.5.15] - 2026-05-27

### Changed

- Require `php-collective/djot` `^0.1.28`, bringing upstream parser fixes for sequential list-item attributes, numeric reference-label warnings, and nested list blocks with deeper indentation or tabs.
- The WordPress.org plugin page now embeds the Djot Markup demo video directly.

### Fixed

- Title-less `<abbr>` tags in Markdown conversion are now preserved as Djot semantic spans instead of being flattened to plain text.
- Added translator comments for token-bearing strings so localized labels that include placeholders or literal syntax are clearer for translators.

## [1.5.14] - 2026-05-21

### Changed

- Require `php-collective/djot` `^0.1.27`. Auto-generated heading IDs are now transliterated to ASCII (e.g. `Über uns` → `Uber-uns`, `café` → `cafe`, `Привет` → `Privet`) so deep-link fragments survive being shared through auto-linkers that truncate or percent-mangle non-ASCII. Anchors for existing non-ASCII headings change — update any hardcoded in-page links.
- Default the smart-quotes locale to `auto` (follow the WordPress site language) for new installs, instead of `en`. The `auto` option already existed; this only changes the default so non-English sites get correct quotes without manual configuration. Installs that already persisted a `smart_quotes_locale` value keep it (defaults only apply when the option is unset).
- Mermaid is now bundled with the plugin instead of being loaded from the jsdelivr CDN, so diagrams work without an external request (better privacy, reliability, and offline support).
- Tested up to WordPress 7.0.

### Fixed

- The PHPUnit suite and PHPStan now actually execute in CI. The `ABSPATH` direct-access guard in `src/functions.php` was terminating both tools during the composer autoload bootstrap (the file was registered under `autoload.files`), so they silently exited `0`. The file is now required from the plugin bootstrap instead of being composer-autoloaded, so its guard no longer runs under CLI. PHPUnit and the official WordPress Plugin Check were added to CI so this cannot regress unnoticed.

## [1.5.13] - 2026-04-13

### Changed

- Bumped `torchlight/engine` to `^1.0`, which pulls `phiki/phiki` from 1.1.6 to 2.2.0. Phiki 2.x tokenizes TextMate grammars with Oniguruma (`mb_ereg_search_pos`) instead of PCRE, so grammars with variable-length lookbehinds (which PCRE2 rejects) no longer fail to compile. The concrete symptom was every shell/bash fenced code block firing `preg_match(): Compilation failed: lookbehind assertion is not fixed length` warnings via the shellscript grammar's `meta.statement.shell` pattern.
- Markdown and djot fenced code blocks now go through the real phiki tokenizer again. The previous `shouldUsePlainCodeFallback()` workaround routed those languages through plain `<pre><code>` solely to dodge the PCRE lookbehind issue and is no longer needed.

### Fixed

- Eliminated the PCRE compile warning flood in `wp-content/debug.log` for any post containing a shell/bash code block.

## [1.5.12] - 2026-04-13

### Added

- Visible parse-warning banner above articles for logged-in editors (line/col + suggestion; regular visitors see nothing)
- Fatal parse errors are now caught and surfaced in the banner; the page still renders via a lenient fallback converter so visitors never see a broken page
- `FrontmatterExtension` registered for articles so YAML/TOML/JSON frontmatter at the top of a post is silently stripped instead of rendering as a thematic break + paragraph

### Changed

- Parse warnings are now collected (`warnings: true`) and errors throw (`strict: true`) in the article path; comments and excerpts stay lenient. Broken posts fall back to a lenient converter without extensions, so blocks like Mermaid / code-group / tabs / heading-reference temporarily won't render in a post with a fatal parse error — the banner tells the author exactly what to fix.
- `Profile::ACTION_STRIP` is now applied to all profiles so extension-provided node types (e.g. Frontmatter) and denied raw HTML in the article profile are removed instead of converted to escaped text

### Fixed

- Inline code containing `>` / `<` (e.g. `` `$foo->bar` ``) no longer renders double-escaped (`&amp;gt;`) when WordPress has already encoded the stored `post_content`
- Convert tabs to 4 spaces in code blocks (TorchlightExtension was bypassing djot-php's conversion — the CHANGELOG entry for 1.5.11 mentioned this fix, but commit `fa3bebe` landed after the `1.5.11` tag so users on 1.5.11 didn't actually get it)

## [1.5.11] - 2026-03-31

### Changed

- Require djot-php ^0.1.24 with improved round-trip support

### Fixed

- Visual editor code block round-trip with backticks in content (e.g., markdown examples)
- Preserve round-trip source for Torchlight-highlighted code blocks
- Use plain code blocks in visual editor round-trip mode for consistency
- Use plain code blocks for admin previews

## [1.5.10] - 2026-03-31

### Added

- Visual diff modal shows exactly what changes when entering visual mode (replaces generic warning)
- Visual editor round-trip tests (vitest)

### Fixed

- Visual editor round-trip for `[[Heading]]` references
- Visual editor round-trip for mermaid code blocks
- Visual editor round-trip for code groups (`::: code-group`)
- Visual editor round-trip for tabs (`:::: tabs`)
- Combined `{dfn abbr="..."}` attributes now serialize correctly

## [1.5.9] - 2026-03-29

### Added

- Mermaid diagram preview rendering in block editor

### Fixed

- Visual editor round-trip for `kbd`, `abbr`, `dfn` semantic spans
- Visual editor round-trip for definition lists

## [1.5.8] - 2026-03-28

### Added

- Mermaid diagram support via `mermaid_enabled` setting
- CodeGroupExtension for tabbed code blocks (`::: code-group`)
- TabsExtension for tabbed content sections (`:::: tabs`)
- HeadingReferenceExtension for `[[Heading Text]]` intra-document links

### Changed

- Upgraded to djot-php 0.1.22
- Switched to upstream HeadingLevelShiftExtension (replaces custom output transformer)
- Switched to upstream SemanticSpanExtension for `kbd`/`abbr`/`dfn` attributes
- Simplified mermaid script loading (always enqueue when enabled)

### Fixed

- wp_kses now allows `id`/`name` on radio inputs and `for` on labels (required for tabs/code-groups)

## [1.5.7] - 2026-03-25

### Added

- Experimental visual editor (WYSIWYG) for Djot blocks powered by Tiptap
- Experimental settings section with visual editor mode options (disabled/enabled/enabled as default)

### Fixed

- Visual editor round-trip preservation for all Djot elements
- Different list types (bullet/ordered/task) colliding without blank lines between them

## [1.5.6] - 2026-03-22

### Fixed

- Task list checkboxes stripped by wp_kses_post
- Dark mode TOC text color missing

## [1.5.5] - 2026-03-16

### Added

- Djot syntax highlighting for code blocks via [djot-grammars](https://github.com/php-collective/djot-grammars)

### Fixed

- Code block filename markers leaking into output

### Changed

- Updated php-collective/djot to 0.1.17

## [1.5.4] - 2026-03-05

### Fixed

- Torchlight line highlighting CSS selectors (annotated lines lose `line` class)

### Changed

- Removed opinionated visual styling (blockquotes, links, tables, hr, images, captions, del/ins) - let themes handle it

## [1.5.3] - 2026-03-04

### Fixed

- PHP 8.2 trait constants compatibility (Rector downgrade)

## [1.5.2] - 2026-03-04

### Fixed

- More aggressive PHP 8.0 downgrade for WordPress.org compatibility

## [1.5.1] - 2026-03-04

### Fixed

- Deployment: remove missing dev dependencies from distribution

## [1.5.0] - 2026-03-03

### Added

- Torchlight Engine integration for advanced code block features
- Inline code annotations: highlight, focus, diff (+/-), and ranges
- Code Annotations panel in block editor sidebar for quick annotation insertion

### Changed

- Code highlighting now powered by Torchlight/Phiki instead of custom CSS/JS
- Simplified code block CSS (Torchlight handles syntax and annotation styling)
- Updated documentation with Torchlight annotation syntax

### Removed

- highlight.js dependency (replaced by server-side Torchlight Engine)
- Code Highlighting settings section (no longer needed)

## [1.4.3] - 2026-02-10

### Fixed

- Vertical spacing in highlighted code blocks

## [1.4.2] - 2026-02-10

### Added

- Code block line numbers (`#` after language, e.g., ``` php #)
- Line number offset (`#=N` to start at specific line)
- Code block line highlighting (`{lines}` syntax, e.g., ``` php {2,4-5})

### Fixed

- Legacy `wp-djot/djot` blocks now editable in Gutenberg again (migrates to `wpdjot/djot` on save)

## [1.4.1] - 2026-02-05

### Fixed

- Exclude Table of Contents and heading permalinks from post excerpts on archive pages

## [1.4.0] - 2026-02-05

### Added

- Automatic Table of Contents generation from headings using djot-php's `TableOfContentsExtension`
- TOC settings: enable/disable, position (top/bottom), min/max heading levels, list type (ul/ol)
- TOC styling with light and dark mode support
- Heading permalinks: clickable `#` symbols on headings, shown on hover, click copies URL to clipboard
- Permalink setting in the Table of Contents section of admin settings
- Locale-aware smart quotes via `SmartQuotesExtension` (20 locales + Auto from site language)
- Smart Quotes setting in Rendering section of admin settings

### Changed

- Bumped `php-collective/djot` dependency to `^0.1.13`

## [1.3.1] - 2026-02-01

### Fixed

- Text domain changed from `djot-markup-for-wp` to `djot-markup` to match plugin slug
- HTML output now properly escaped with `wp_kses_post()`/`wp_kses()` in block rendering and template tags
- Block wrapper attributes properly escaped for Plugin Check compliance
- Non-permitted files (vendor binaries, fuzz dictionaries) excluded from distribution
- Added `markmarkmark` to Contributors list

### Added

- Build script (`scripts/build.sh`) for generating WordPress.org distribution zip

## [1.1.5] - 2025-12-15

### Fixed

- PHPStan strict comparison fix for dfn attribute handling

## [1.1.4] - 2025-12-09

### Fixed

- Dark mode table readability (explicit background colors for all cells)

## [1.1.3] - 2025-12-09

### Added

- Definition list tool in block editor sidebar (insert multiple term/definition pairs)
- Video embed tool in block editor sidebar (YouTube, Vimeo, etc. via WordPress oEmbed)
- "None" profile option for posts/pages (no restrictions, allows raw HTML)
- `wp_djot_converter` filter for customizing the Djot converter instance
- `wp_djot_converter_{post_type}` filter for post-type specific customization
- `wp_djot_htmlpurifier_config` filter for customizing HTMLPurifier configuration
- `wp_djot_allowed_html` filter for customizing wp_kses allowed tags
- Figure/caption support for images, blockquotes, and tables
- Definition list styling in editor preview and frontend
- Video embed syntax: `![caption](url){video}` with optional width/height attributes

### Changed

- Upgrade to djot-php ^0.1.7 (fixes blank line handling, adds Figure/Caption support)
- Import Markdown/HTML now converts semantic elements (kbd, abbr, dfn) to Djot span syntax
- Removed redundant "Allow Raw HTML" setting (use None or Full profile instead)
- Improved editor preview styles (figures, captions, definition lists)

### Fixed

- Link/image insertion now correctly replaces selected text

## [1.1.2] - 2025-12-07

### Added

- Import HTML tool in block editor sidebar (converts HTML to Djot)
- Keyboard shortcuts section in syntax documentation

### Changed

- Upgrade to djot-php ^0.1.5
- Toolbar buttons now insert markers only, placing cursor between them for immediate typing
- Block markup (headings, quotes, lists, code blocks) now inserts prefix without placeholder text
- Simplified semantic attribute syntax (`{kbd}` instead of `{kbd=""}`)
- Frontend scripts now use `defer` loading strategy for better performance
- Updated syntax documentation with semantic elements table

## [1.1.1] - 2025-12-06

### Added

- Rendering Settings section in admin
- Markdown Compatibility mode for users migrating from Markdown (significant newlines)
- Soft break mode settings for posts/pages and comments (invisible, space, or visible `<br>`)
- Interactive task list tool in block editor sidebar
- Scroll sync when switching to preview mode in block editor

### Changed

- Upgrade to djot-php ^0.1.4
- Import Markdown now uses server-side djot-php converter for more accurate results

### Fixed

- Task list checkboxes now render correctly (wp_kses fix for input elements)
- Task list styling now overrides theme styles
- Completed task items now show strikethrough
- Undo/redo now works properly with individual changes (switched to PlainText component)
- ToggleControl deprecation warning fixed

## [1.1.0] - 2025-12-05

### Added

- Comment formatting toolbar with buttons for Bold, Italic, Code, Link, Quote, and Code Block
- Write/Preview tabs for comment toolbar with live Djot preview via REST API
- Syntax highlighting in comment preview using highlight.js
- Excerpt filter to render Djot content on archive pages (homepage, category, tag, etc.)
- Support for extracting Djot content from Gutenberg blocks for excerpts

### Fixed

- Archive pages now properly show excerpts with "Read more" links instead of raw Djot/block markup
- Tab hover styles now properly override theme button styles
- Quote button inserts newline before blockquote when not at start of line

## [1.0.0] - 2025-12-02

### Added

- Initial release
- Full Djot markup syntax support via php-collective/djot
- Configurable content profiles for posts/pages and comments
  - **Full**: All features enabled (trusted content only)
  - **Article**: All formatting, no raw HTML (default for posts)
  - **Comment**: Basic formatting, nofollow links (default for comments)
  - **Minimal**: Text formatting and lists only
- Profile settings in admin under Security Settings
- `[djot]...[/djot]` shortcode for posts and pages
- `{djot}...{/djot}` curly brace syntax for content filtering
- Admin settings page under Settings → WP Djot
- Content settings: enable/disable for posts, pages, comments
- Security settings: safe mode for XSS protection
- Syntax highlighting with highlight.js (12+ themes)
- Advanced settings: custom shortcode tag, filter priority
- Template tags: `wp_djot_to_html()`, `wp_djot_the()`, `wp_djot_has()`
- WordPress filters: `wp_djot_pre_convert`, `wp_djot_post_convert`
- Dark mode CSS support
- Multisite compatible
- Clean uninstall (removes all options)
- Gutenberg block editor support with live preview
  - Native "Djot" block for the block editor
  - REST API endpoint for server-side preview rendering
  - Toggle between edit and preview modes
- WP-CLI migration commands for converting existing content to Djot
  - `wp djot analyze` - Analyze posts for migration complexity
  - `wp djot migrate` - Migrate posts from HTML/Markdown to Djot
  - `wp djot rollback` - Restore posts to original content
  - `wp djot status` - View migration statistics
- Content migration from HTML to Djot (using djot-php HtmlToDjot converter)
- Content migration from Markdown to Djot (using djot-php MarkdownToDjot converter)
- Automatic backup of original content before migration
- Complexity analysis (none, low, medium, high) for migration planning
- Dry-run mode with diff preview
- Batch processing with progress bar
- Preservation of WordPress shortcodes during migration
- Preservation of Gutenberg blocks during migration
- Documentation in `docs/` folder (profiles, WP-CLI, hooks, syntax)

### Security

- Safe mode enabled by default for untrusted content
- Comments always processed with safe mode
- XSS protection via djot-php safe mode

[Unreleased]: https://github.com/php-collective/wp-djot/compare/1.5.19...HEAD
[1.5.19]: https://github.com/php-collective/wp-djot/compare/1.5.18...1.5.19
[1.5.18]: https://github.com/php-collective/wp-djot/compare/1.5.17...1.5.18
[1.5.8]: https://github.com/php-collective/wp-djot/compare/1.5.7...1.5.8
[1.5.7]: https://github.com/php-collective/wp-djot/compare/1.5.6...1.5.7
[1.5.6]: https://github.com/php-collective/wp-djot/compare/1.5.5...1.5.6
[1.5.5]: https://github.com/php-collective/wp-djot/compare/1.5.4...1.5.5
[1.5.4]: https://github.com/php-collective/wp-djot/compare/1.5.3...1.5.4
[1.5.3]: https://github.com/php-collective/wp-djot/compare/1.5.2...1.5.3
[1.5.2]: https://github.com/php-collective/wp-djot/compare/1.5.1...1.5.2
[1.5.1]: https://github.com/php-collective/wp-djot/compare/1.5.0...1.5.1
[1.5.0]: https://github.com/php-collective/wp-djot/compare/1.4.3...1.5.0
[1.4.3]: https://github.com/php-collective/wp-djot/compare/1.4.2...1.4.3
[1.4.2]: https://github.com/php-collective/wp-djot/compare/1.4.1...1.4.2
[1.4.1]: https://github.com/php-collective/wp-djot/compare/1.4.0...1.4.1
[1.4.0]: https://github.com/php-collective/wp-djot/compare/1.3.1...1.4.0
[1.3.1]: https://github.com/php-collective/wp-djot/compare/1.1.5...1.3.1
[1.1.5]: https://github.com/php-collective/wp-djot/compare/1.1.4...1.1.5
[1.1.4]: https://github.com/php-collective/wp-djot/compare/1.1.3...1.1.4
[1.1.3]: https://github.com/php-collective/wp-djot/compare/1.1.2...1.1.3
[1.1.2]: https://github.com/php-collective/wp-djot/compare/1.1.1...1.1.2
[1.1.1]: https://github.com/php-collective/wp-djot/compare/1.1.0...1.1.1
[1.1.0]: https://github.com/php-collective/wp-djot/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/php-collective/wp-djot/releases/tag/1.0.0
