#!/usr/bin/env bash
# Run every Copydesk unit suite (PHP, plus the admin-script suites under
# Node when it's installed). Exit 1 if any fails.
cd "$(dirname "$0")/.." || exit 2
rc=0
for t in tests/unit/*_test.php; do
  php "$t" || rc=1
done
if command -v node >/dev/null 2>&1; then
  for t in tests/unit/*_test.js; do
    node "$t" || rc=1
  done
else
  echo "node not found: skipped tests/unit/*_test.js"
fi
exit $rc
