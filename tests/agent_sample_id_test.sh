#!/usr/bin/env bash
# Guard for P1-4 sample-id generation in the bundled agents.
#
# Daemon agents call run_once()/main() once per push cycle. The sample id MUST
# be generated inside that per-cycle function: a file-scope SAMPLE_ID is
# expanded once and reused for the daemon's lifetime, so every push after the
# first would be rejected as duplicate and NO metrics would ever be stored.
#
# This test sources each agent's new_sample_id() without running its main and
# asserts:
#   1. two calls produce different ids (per-sample freshness);
#   2. MONITORS_SAMPLE_ID pins the id (manual replay/retry);
#   3. the generated id matches the server-side format.
#
# Usage: bash tests/agent_sample_id_test.sh
set -euo pipefail

cd "$(dirname "$0")/.." || exit 1

AGENTS=(
    agents/monitoring-agent.sh
    agents/monitoring-agent-cpanel-mail.sh
    agents/agent-disk-health.sh
)
CYCLE_FN=(
    "run_once()"
    "main()"
    "main()"
)
SAMPLE_ID_PATTERN='^[A-Za-z0-9._:-]{8,64}$'
fail() { echo "FAIL $*" >&2; exit 1; }

for idx in "${!AGENTS[@]}"; do
    agent="${AGENTS[$idx]}"
    cycle_fn="${CYCLE_FN[$idx]}"
    # Each agent ends with `main "$@"` / `daemon_loop`, so never source the
    # whole file: evaluate only the new_sample_id() definition.
    func_src="$(awk '
        /^new_sample_id\(\) \{$/ { capture = 1 }
        capture { print }
        capture && /^\}$/ { exit }
    ' "${agent}")"
    [[ -n "${func_src}" ]] || fail "${agent}: new_sample_id() not found"

    # 1 + 3. Fresh id per call, valid format.
    # RANDOM is seeded to a fixed value on purpose: two calls must still
    # differ without relying on luck (guards the real daemon regression).
    out="$(
        unset MONITORS_SAMPLE_ID
        export RANDOM=4242
        eval "${func_src}"
        a="$(new_sample_id)"
        b="$(new_sample_id)"
        printf '%s\n%s\n' "${a}" "${b}"
    )"
    id_a="${out%%$'\n'*}"
    id_b="${out##*$'\n'}"
    [[ "${id_a}" != "${id_b}" ]] || fail "${agent}: two calls returned the same id (${id_a})"
    [[ "${id_a}" =~ ${SAMPLE_ID_PATTERN} ]] || fail "${agent}: id '${id_a}' does not match server format"
    [[ "${id_b}" =~ ${SAMPLE_ID_PATTERN} ]] || fail "${agent}: id '${id_b}' does not match server format"

    # 2. The documented override wins and is stable across calls.
    out="$(
        export MONITORS_SAMPLE_ID="replay-0001-abcdef"
        eval "${func_src}"
        a="$(new_sample_id)"
        b="$(new_sample_id)"
        printf '%s\n%s\n' "${a}" "${b}"
    )"
    [[ "${out%%$'\n'*}" == "replay-0001-abcdef" ]] || fail "${agent}: MONITORS_SAMPLE_ID override ignored"
    [[ "${out##*$'\n'}" == "replay-0001-abcdef" ]] || fail "${agent}: override is not stable across calls"

    # 4. The generator is called from inside the per-cycle function, never at
    #    file scope (the daemon bug this test exists for).
    func_body="$(awk -v fn="${cycle_fn}" '
        $0 == fn " {" { capture = 1 }
        capture { print }
        capture && /^\}$/ { exit }
    ' "${agent}")"
    [[ -n "${func_body}" ]] || fail "${agent}: ${cycle_fn} not found"
    grep -Eq '^[[:space:]]+local SAMPLE_ID$' <<<"${func_body}" \
        || fail "${agent}: SAMPLE_ID is not a local inside ${cycle_fn}"
    grep -Eq '^[[:space:]]+SAMPLE_ID="\$\(new_sample_id\)"' <<<"${func_body}" \
        || fail "${agent}: ${cycle_fn} does not call new_sample_id()"
    if grep -Eq '^SAMPLE_ID=' "${agent}"; then
        fail "${agent}: file-scope SAMPLE_ID assignment reintroduced"
    fi

    echo "PASS ${agent}"
done

echo "ALL PASS agent_sample_id"