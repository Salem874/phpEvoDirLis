#!/usr/bin/env bash
# tests/ci.sh — the full local CI gate, one command, no Composer.
#
# Runs the same four steps, in the same order, as .github/workflows/ci.yml:
#   1. php build.php         — regenerate index.php from src/
#   2. php -l index.php      — the built file must lint clean
#   3. php tests/run.php     — the dependency-free unit-test harness
#   4. bash tests/smoke.sh   — the security smoke suite (docs/plans/02-security.md §4)
#
# Usage:
#   bash tests/ci.sh
#
# Exits non-zero on the first failing step (set -e), so a green run is a
# reliable "safe to open a PR" signal. See docs/plans/01-architecture.md §5C.
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${REPO_ROOT}"

echo "== 1/4: php build.php =="
php build.php

echo
echo "== 2/4: php -l index.php =="
php -l index.php

echo
echo "== 3/4: php tests/run.php =="
php tests/run.php

echo
echo "== 4/4: bash tests/smoke.sh =="
bash tests/smoke.sh

echo
echo "CI: ALL GREEN"
