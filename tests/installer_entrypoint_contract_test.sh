#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
bash -n "$ROOT/install.sh"
grep -q '^ensure_installer_core()' "$ROOT/install.sh"
grep -q '^run_locked_installer()' "$ROOT/install.sh"
grep -q 'installer_phase_done "\$1"' "$ROOT/install.sh"
grep -q 'installer_set_phase "\$1" done 0' "$ROOT/install.sh"
grep -q 'run_locked_installer install_bot' "$ROOT/install.sh"
grep -q 'run_locked_installer update_bot' "$ROOT/install.sh"
grep -q 'scripts/yazid-installer/core.sh' "$ROOT/install.sh"
grep -q 'Prefer the core bundled with the installed YAZID source' "$ROOT/install.sh"
bash -n "$ROOT/scripts/yazid-installer/core.sh"
echo "Installer core entrypoint integration checks passed."

# The production installer must have one final dispatcher. A duplicated tail
# would redefine functions after the first dispatch and can bypass the lock.
[[ "$(grep -Fxc 'process_arguments "$@"' "$ROOT/install.sh")" -eq 1 ]]
[[ "$(grep -c '^run_locked_installer()' "$ROOT/install.sh")" -eq 1 ]]
grep -q 'installer_lock || return 1' "$ROOT/install.sh"
! grep -q 'zz-mirza-recovery.cnf\|disabled-by-mirza\|\.mirza\.bak' "$ROOT/install.sh"

# Fresh installs select the exact branch whose build marker they validate.
[[ "$(tr -d '[:space:]' < "$ROOT/YAZID_BUILD_CHANNEL")" == "main" ]]
grep -q 'source_marker" != "main"' "$ROOT/install.sh"

# Noninteractive package repair and Composer must never stop for terminal input.
grep -q '99yazid-noninteractive' "$ROOT/install.sh"
grep -q -- '--force-confdef' "$ROOT/install.sh"
grep -q -- '--force-confold' "$ROOT/install.sh"
grep -q -- '--no-interaction' "$ROOT/install.sh"
