#!/usr/bin/env bash
# Builds the monei.zip that stores install, from this checkout with production
# Composer dependencies already in vendor/. release.yml and the Code Quality
# workflow both call it, so CI checks exactly the archive a release uploads.
# Usage: scripts/build-release-zip.sh <output zip path>
set -euo pipefail

out=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
root=$(cd "$(dirname "$0")/.." && pwd)
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT

# Before the copy: an old archive inside the checkout must not ship in the new one.
rm -f "$out"
mkdir "$stage/monei"
cp -R "$root/." "$stage/monei/"
cd "$stage"

# ⚠️ Every pattern is anchored with the monei/ prefix. Paths inside the
# archive start there, so '/build/*' never matched anything — which is why
# the output.log exclusion had to be written as 'monei/output.log'.
# Anything missing here ships to merchants.
# DOCKER_ENV and docker_tag are written by php-actions/composer: the
# runner's environment, served publicly from every store's module folder.
zip -qr "$out" monei \
  -x '*.git*' \
  -x 'monei/build/*' \
  -x 'monei/output.log' \
  -x 'monei/docs/*' \
  -x 'monei/tests/*' \
  -x 'monei/node_modules/*' \
  -x 'monei/package.json' \
  -x 'monei/package-lock.json' \
  -x 'monei/eslint.config.js' \
  -x 'monei/.prettierrc' \
  -x 'monei/.prettierignore' \
  -x 'monei/.php-cs-fixer.php' \
  -x 'monei/.php_cs.cache' \
  -x 'monei/phpunit.xml' \
  -x 'monei/.env' \
  -x 'monei/.playwright-mcp/*' \
  -x 'monei/.claude/*' \
  -x 'monei/CLAUDE.md' \
  -x 'monei/.mcp.json' \
  -x 'monei/.yarnrc.yml' \
  -x 'monei/.yarn/*' \
  -x 'monei/Dockerfile-php-build' \
  -x 'monei/vendor/*/CLAUDE.md' \
  -x 'monei/vendor/*/*/tests/*' \
  -x 'monei/.nvmrc' \
  -x 'monei/DOCKER_ENV' \
  -x 'monei/docker_tag' \
  -x 'monei/scripts/*'
