#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
while IFS= read -r -d '' file; do php -l "$file"; done < <(find . -type f -name '*.php' -print0)
for file in assets/*.js extension/*.js shared/*.js tests/*.js tests/*.cjs; do node --check "$file"; echo "PASS syntax $file"; done
for test in core.php repair-prices.php setup-key.php stability.php deployment.php review-hotfix.php price-test-hotfix.php price-test-bridge.php queue-recovery.php source-fields.php; do echo "=== tests/$test ==="; php "tests/$test"; done
for file in tests/*.js; do echo "=== $file ==="; node "$file"; done
if [[ "${HA_RUN_BROWSER:-0}" == 1 ]]; then python tests/browser-fixture.py; fi
