#!/bin/bash

# Build distribution zip for WordPress.org plugin upload
# Usage: ./scripts/build.sh

set -e
set -o pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR="$(dirname "$SCRIPT_DIR")"
BUILD_DIR="$PLUGIN_DIR/build"
TMP_DIR=$(mktemp -d)

# Read version from plugin header
VERSION=$(grep -oP '^\s*\*\s*Version:\s*\K[0-9]+\.[0-9]+\.[0-9]+' "$PLUGIN_DIR/wp-djot.php")
if [ -z "$VERSION" ]; then
    echo "Error: Could not read version from wp-djot.php"
    rm -rf "$TMP_DIR"
    exit 1
fi

if [ ! -f "$PLUGIN_DIR/vendor/bin/rector" ]; then
    echo "Error: vendor/bin/rector is missing, run 'composer install' first. WordPress.org rejects the undowngraded syntax."
    rm -rf "$TMP_DIR"
    exit 1
fi

ZIP_NAME="wp-djot-${VERSION}.zip"
echo "Building wp-djot $VERSION..."

# Install production-only dependencies
echo "Installing production dependencies..."
# composer.lock is not tracked. Reuse a local one, else resolve like the deploy workflow does.
cp "$PLUGIN_DIR/composer.json" "$TMP_DIR/"
if [ -f "$PLUGIN_DIR/composer.lock" ]; then
    cp "$PLUGIN_DIR/composer.lock" "$TMP_DIR/"
fi
# With the same lock file both autoloaders would get the same class name, and Rector loads both.
php "$(command -v composer)" config --working-dir="$TMP_DIR" autoloader-suffix WpDjotBuild
php "$(command -v composer)" install --working-dir="$TMP_DIR" --no-dev --optimize-autoloader --no-interaction --no-scripts --quiet

# Downgrade PHP 8.2 syntax to PHP 8.1 for WordPress.org compatibility
echo "Downgrading PHP 8.2 syntax in vendor..."
cp "$PLUGIN_DIR/rector.php" "$PLUGIN_DIR/rector-bootstrap.php" "$TMP_DIR/"
cd "$TMP_DIR"
php -d auto_prepend_file=rector-bootstrap.php "$PLUGIN_DIR/vendor/bin/rector" process --no-diffs > "$TMP_DIR/rector.log" 2>&1 || {
    cat "$TMP_DIR/rector.log"
    echo "Error: Rector failed, no zip was built."
    rm -rf "$TMP_DIR"
    exit 1
}
rm -f "$TMP_DIR/rector.php" "$TMP_DIR/rector-bootstrap.php" "$TMP_DIR/rector.log"
cd "$PLUGIN_DIR"

rm -f "$TMP_DIR/composer.json" "$TMP_DIR/composer.lock"

# Copy plugin files: TRACKED files only (git archive), so local-only content
# (a wordpress/ test install, nested checkouts, node_modules, downloaded
# phars) can never leak into the zip. Then prune the tracked dev files the
# distribution must not carry.
echo "Copying plugin files..."
# Modified/staged tracked files are included via a temporary stash tree
# (matches the version read from the working tree above); untracked files
# stay out by design, with a note so a forgotten `git add` is visible.
TREE=$(git -C "$PLUGIN_DIR" stash create || true)
git -C "$PLUGIN_DIR" archive "${TREE:-HEAD}" | tar -x -C "$TMP_DIR"
UNTRACKED=$(git -C "$PLUGIN_DIR" ls-files --others --exclude-standard)
if [ -n "$UNTRACKED" ]; then
    echo "note: untracked files are NOT packaged:"
    echo "$UNTRACKED" | head -10
fi
rm -rf "$TMP_DIR/tests" "$TMP_DIR/docs" "$TMP_DIR/scripts" "$TMP_DIR/stubs" "$TMP_DIR/.github"
rm -f "$TMP_DIR/rector-bootstrap.php"
rm -f "$TMP_DIR/.gitattributes" "$TMP_DIR/.gitignore" "$TMP_DIR/.editorconfig" "$TMP_DIR/.distignore" \
    "$TMP_DIR/phpcs.xml" "$TMP_DIR/phpstan.neon" "$TMP_DIR/phpunit.xml.dist" \
    "$TMP_DIR/composer.lock" "$TMP_DIR/rector.php" "$TMP_DIR/package.json" "$TMP_DIR/package-lock.json" "$TMP_DIR/vitest.config.js" "$TMP_DIR/renovate.json" \
    "$TMP_DIR/CHANGELOG.md" "$TMP_DIR/CONTRIBUTING.md" "$TMP_DIR/README.md"

# Clean vendor non-permitted files
echo "Cleaning vendor files..."
rm -f "$TMP_DIR/vendor/bin/djot"
rm -rf "$TMP_DIR/vendor/php-collective/djot/bin"
rm -rf "$TMP_DIR/vendor/php-collective/djot/fuzz"
rm -rf "$TMP_DIR/vendor/php-collective/djot/tests"
rm -rf "$TMP_DIR/vendor/php-collective/djot/docs"
rm -f "$TMP_DIR/vendor/php-collective/djot/phpcs.xml"
rm -f "$TMP_DIR/vendor/php-collective/djot/phpstan.neon"
rm -f "$TMP_DIR/vendor/php-collective/djot/composer.json"
rm -f "$TMP_DIR/vendor/php-collective/djot/CONTRIBUTING.md"
rm -f "$TMP_DIR/vendor/php-collective/djot/README.md"

# Clean torchlight/engine
rm -rf "$TMP_DIR/vendor/torchlight/engine/.github"
rm -rf "$TMP_DIR/vendor/torchlight/engine/tests"
rm -f "$TMP_DIR/vendor/torchlight/engine/phpunit.xml"
rm -f "$TMP_DIR/vendor/torchlight/engine/composer.json"
rm -f "$TMP_DIR/vendor/torchlight/engine/README.md"

# Clean phiki/phiki
rm -rf "$TMP_DIR/vendor/phiki/phiki/bin"
rm -f "$TMP_DIR/vendor/phiki/phiki/phpunit.xml"
rm -f "$TMP_DIR/vendor/phiki/phiki/phpstan.neon"
rm -f "$TMP_DIR/vendor/phiki/phiki/composer.json"
rm -f "$TMP_DIR/vendor/phiki/phiki/package.json"
rm -f "$TMP_DIR/vendor/phiki/phiki/package-lock.json"
rm -f "$TMP_DIR/vendor/phiki/phiki/CONTRIBUTING.md"
rm -f "$TMP_DIR/vendor/phiki/phiki/README.md"

# Clean all vendor test directories and non-essential files
find "$TMP_DIR/vendor" -type d -name "tests" -exec rm -rf {} + 2>/dev/null || true
find "$TMP_DIR/vendor" -type d -name ".github" -exec rm -rf {} + 2>/dev/null || true
find "$TMP_DIR/vendor" -type d -name ".art" -exec rm -rf {} + 2>/dev/null || true
find "$TMP_DIR/vendor" -type d -name "docs" -exec rm -rf {} + 2>/dev/null || true
find "$TMP_DIR/vendor" -type f -name "*.md" -delete 2>/dev/null || true
find "$TMP_DIR/vendor" -type f -name "phpunit.xml*" -delete 2>/dev/null || true
find "$TMP_DIR/vendor" -type f -name "phpstan.neon" -delete 2>/dev/null || true
find "$TMP_DIR/vendor" -type f -name "phpcs.xml" -delete 2>/dev/null || true
find "$TMP_DIR/vendor" -type f \( -name 'package.json' -o -name 'package-lock.json' -o -name 'renovate.json' -o -name '.gitignore' -o -name '.gitattributes' -o -name '.editorconfig' \) -delete 2>/dev/null || true
rm -rf "$TMP_DIR/vendor/php-collective/djot-grammars/tiptap/demo"
find "$TMP_DIR/vendor" -depth -type d -name "bin" ! -path "$TMP_DIR/vendor/bin" -exec rm -rf {} + 2>/dev/null || true
rm -rf "$TMP_DIR/vendor/bin"

# Build zip with the canonical top-level folder (the WordPress.org slug).
# A root-level zip extracts into a folder named after the ZIP FILE on manual
# admin uploads, creating a duplicate plugin next to the existing install
# instead of replacing it.
mkdir -p "$BUILD_DIR"
rm -f "$BUILD_DIR/$ZIP_NAME"
WRAP_DIR="$(mktemp -d)"
mv "$TMP_DIR" "$WRAP_DIR/djot-markup"
TMP_DIR="$WRAP_DIR/djot-markup"
cd "$WRAP_DIR"
zip -r "$BUILD_DIR/$ZIP_NAME" djot-markup -x '*.DS_Store' --quiet

# Cleanup
rm -rf "$WRAP_DIR"

echo ""
echo "Built: build/$ZIP_NAME ($(du -h "$BUILD_DIR/$ZIP_NAME" | cut -f1))"
echo "Files: $(zipinfo -1 "$BUILD_DIR/$ZIP_NAME" | wc -l)"
