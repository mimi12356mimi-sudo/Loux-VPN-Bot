#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
export YAZID_INSTALLER_STATE_DIR="$TMP/state"
export YAZID_INSTALLER_STATE_FILE="$TMP/state/progress.tsv"
export YAZID_INSTALLER_LOG="$TMP/installer.log"
export YAZID_INSTALLER_LOCK="$TMP/installer.lock"
# shellcheck source=../scripts/yazid-installer/core.sh
source "$ROOT/scripts/yazid-installer/core.sh"

installer_init
installer_set_phase preflight done 0
installer_phase_done preflight
[[ "$(installer_phase_status preflight)" == "done" ]]

# A completed phase must not execute again when resuming.
MARKER="$TMP/should-not-exist"
installer_run_phase preflight touch "$MARKER"
[[ ! -e "$MARKER" ]]

# A failed phase is persisted and can be retried on the next run.
if installer_run_phase database bash -c 'exit 23'; then
    echo "Expected the database phase to fail" >&2
    exit 1
fi
[[ "$(installer_phase_status database)" == "failed" ]]
installer_run_phase database bash -c 'printf ready > "$1"' _ "$MARKER"
[[ "$(installer_phase_status database)" == "done" ]]
[[ "$(cat "$MARKER")" == "ready" ]]

# Invalid phase names must be rejected.
if installer_set_phase '../unsafe' done 0; then
    echo "Unsafe phase name was accepted" >&2
    exit 1
fi

echo "YAZID installer core tests passed."
