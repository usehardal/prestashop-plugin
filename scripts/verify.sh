#!/usr/bin/env bash
# Lint every PHP file, run the PHP and JS unit tests, and build the module zip.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

status=0

while IFS= read -r file; do
  php -l "$file" || status=1
done < <(find . -name '*.php' -not -path './dist/*')

cases="$(mktemp)"
trap 'rm -f "$cases"' EXIT
php tests/run.php "$cases" || status=1
node tests/js/rendered.cjs "$cases" || status=1
node tests/js/events.test.js || status=1
node tests/js/branch-name.test.mjs || status=1
bash scripts/build-zip.sh || status=1

exit "$status"
