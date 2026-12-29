#!/usr/bin/env bash
# Run every suite on both order storage engines, side by side.
# Usage: tests/run.sh /path/to/test-site [suite ...]
set -u
site="${1:?Give the path of the site made by tests/setup.sh}"
shift
here="$(cd "$(dirname "$0")" && pwd)"
suites=("$@")
[ ${#suites[@]} -eq 0 ] && suites=(payments refunds subscriptions billing admin)
logs="$(mktemp -d)"
failed=0

# Suites only touch orders they made, so all of them can run at once. Set
# BACHS_TEST_JOBS to run fewer at a time on a small machine.
jobs="${BACHS_TEST_JOBS:-10}"
runs=()
pids=()
for storage in hpos legacy; do
	for suite in "${suites[@]}"; do
		while [ "$(jobs -rp | wc -l)" -ge "$jobs" ]; do sleep 0.2; done
		BACHS_TEST_STORAGE="$storage" php -d memory_limit=1G "$(command -v wp)" --path="$site" --require="$here/storage.php" \
			eval-file "$here/$suite.php" >"$logs/$storage-$suite" 2>&1 &
		pids+=($!)
		runs+=("$storage-$suite")
	done
done
for i in "${!runs[@]}"; do
	wait "${pids[$i]}" || failed=1
	grep -v '^\(PHP \)\{0,1\}Deprecated' "$logs/${runs[$i]}" | grep -v '^$'
done

rm -rf "$logs"
exit $failed
