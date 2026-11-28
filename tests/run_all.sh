#!/usr/bin/env bash
# Standalone test runner. No Composer, no PHPUnit, no framework.
#
# Runs every tests/*_test.php as its own PHP process and classifies the result:
#   PASS  -> exit 0 and no SKIP line in the output
#   SKIP  -> exit 0 but the output contains a line starting with "SKIP"
#   FAIL  -> non-zero exit code (or timeout)
#
# Skips are always reported, never hidden. Exits 1 when at least one test fails.

set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

shopt -s nullglob
tests=(tests/*_test.php)

if ((${#tests[@]} == 0)); then
    echo "No tests matched tests/*_test.php" >&2
    exit 1
fi

pass=0
fail=0
skip=0
failed_tests=()
skipped_tests=()

for test in "${tests[@]}"; do
    echo "=============================================================="
    echo "RUN  ${test}"
    echo "=============================================================="

    if command -v timeout >/dev/null 2>&1; then
        output=$(timeout 300 php "$test" 2>&1)
        status=$?
    else
        output=$(php "$test" 2>&1)
        status=$?
    fi

    if [[ -n "$output" ]]; then
        printf '%s\n' "$output"
    fi

    if [[ $status -eq 124 ]]; then
        fail=$((fail + 1))
        failed_tests+=("${test} (timed out)")
        echo "FAIL ${test} (timed out after 300s)"
    elif [[ $status -ne 0 ]]; then
        fail=$((fail + 1))
        failed_tests+=("${test} (exit ${status})")
        echo "FAIL ${test} (exit ${status})"
    elif grep -qi '^skip' <<<"$output"; then
        skip=$((skip + 1))
        skipped_tests+=("$test")
        echo "SKIP ${test}"
    else
        pass=$((pass + 1))
        echo "PASS ${test}"
    fi
done

echo "=============================================================="
echo "SUMMARY: ${pass} passed, ${fail} failed, ${skip} skipped"
echo "=============================================================="

if ((${#skipped_tests[@]} > 0)); then
    echo "Skipped:"
    for test in "${skipped_tests[@]}"; do
        echo "  SKIP ${test}"
    done
fi

if ((${#failed_tests[@]} > 0)); then
    echo "Failed:"
    for test in "${failed_tests[@]}"; do
        echo "  FAIL ${test}"
    done
    exit 1
fi

exit 0
