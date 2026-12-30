#!/usr/bin/env bash
# Run every Copydesk unit suite (PHP, plus the admin-script suites under
# Node when it's installed), up to six at once. Exit 1 if any fails.
cd "$(dirname "$0")/.." || exit 2
rc=0
run_all() { xargs -P 6 -n 1 sh -c 'out=$("$0" "$1" 2>&1); rc=$?; printf "%s\n" "$out"; exit $rc' "$1" || rc=1; }
run_all php < <(ls tests/unit/*_test.php)
if command -v node >/dev/null 2>&1; then
  run_all node < <(ls tests/unit/*_test.js)
else
  echo "node not found: skipped tests/unit/*_test.js"
fi
exit $rc
