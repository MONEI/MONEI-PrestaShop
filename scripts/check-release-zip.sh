#!/usr/bin/env bash
# Checks a built monei.zip before it reaches stores: one monei/ root, the files
# PrestaShop needs, no development files, every PHP file parses on this PHP,
# and, with an expected version, monei.php declares that version.
# Usage: scripts/check-release-zip.sh <zip> [expected version]
set -euo pipefail

zip_path=$1
expected_version=${2:-}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
fail=0
problem() {
    echo "::error::$1"
    fail=1
}

unzip -q "$zip_path" -d "$work"

roots=$(ls -A "$work")
if [ "$roots" != "monei" ]; then
    problem "The archive root must be only monei/, found: $(echo "$roots" | tr '\n' ' ')"
fi
module="$work/monei"

for required in monei.php logo.png index.php vendor/autoload.php; do
    [ -e "$module/$required" ] || problem "Missing monei/$required"
done

# Development files that must never ship: some hold CI environment or secrets.
forbidden=$(cd "$module" && find . \
    \( -path './tests' -o -path './docs' -o -path './build' -o -path './scripts' \
    -o -path './node_modules' -o -path './.claude' -o -path './.github' \
    -o -path './.yarn' -o -path './.playwright-mcp' \
    -o -name '.git' -o -name 'CLAUDE.md' -o -name '.env' -o -name '.env.*' \
    -o -name 'DOCKER_ENV' -o -name 'docker_tag' -o -name 'output.log' \
    -o -name '.mcp.json' -o -name '.DS_Store' -o -name '.php_cs.cache' \
    -o -name '.php-cs-fixer.cache' -o -name 'phpunit.xml' \) -print)
if [ -n "$forbidden" ]; then
    problem "Development files in the archive: $(echo "$forbidden" | tr '\n' ' ')"
fi

php_version=$(php -r 'echo PHP_VERSION;')
# php -l exits non-zero for any file it cannot check, and xargs then fails. Its
# deprecation notices for vendor code exit 0, so they do not fail the gate.
if ! lint_output=$(find "$module" -name '*.php' -print0 | xargs -0 -n1 -P4 php -l 2>&1); then
    problem "PHP $php_version cannot check files in the archive:"
    echo "$lint_output" | grep -v -E '^No syntax errors detected|Deprecated:'
fi

if [ -n "$expected_version" ]; then
    declared=$(sed -n "s/.*\$this->version = '\([^']*\)'.*/\1/p" "$module/monei.php" | head -1)
    [ "$declared" = "$expected_version" ] \
        || problem "monei.php declares version '$declared', the release is '$expected_version'"
fi

if [ "$fail" -ne 0 ]; then
    exit 1
fi
echo "Release archive OK on PHP $php_version: $(find "$module" -name '*.php' | wc -l | tr -d ' ') PHP files parse, no development files."
