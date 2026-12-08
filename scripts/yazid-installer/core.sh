#!/usr/bin/env bash
# YAZID Installer Core
# Small, dependency-light primitives for the independently maintained installer.
# This library is safe to source; it performs no installation by itself.

: "${YAZID_INSTALLER_STATE_DIR:=/var/lib/yazid-installer}"
: "${YAZID_INSTALLER_LOG:=/var/log/yazid-installer.log}"
: "${YAZID_INSTALLER_LOCK:=/run/lock/yazid-installer.lock}"

installer_die() {
    printf '[YAZID installer] ERROR: %s\n' "$*" >&2
    return 1
}

installer_init() {
    install -d -m 0700 "$YAZID_INSTALLER_STATE_DIR" || return 1
    install -d -m 0755 "$(dirname "$YAZID_INSTALLER_LOG")" || return 1
    touch "$YAZID_INSTALLER_LOG" || return 1
    chmod 0600 "$YAZID_INSTALLER_LOG" || return 1
    : "${YAZID_INSTALLER_STATE_FILE:=$YAZID_INSTALLER_STATE_DIR/progress.tsv}"
    touch "$YAZID_INSTALLER_STATE_FILE" || return 1
    chmod 0600 "$YAZID_INSTALLER_STATE_FILE" || return 1
}

installer_require_root() {
    [[ "${EUID:-$(id -u)}" -eq 0 ]] || installer_die "Run this installer as root."
}

installer_lock() {
    command -v flock >/dev/null 2>&1 || installer_die "The util-linux flock command is required."
    install -d -m 0755 "$(dirname "$YAZID_INSTALLER_LOCK")" || return 1
    exec 9>"$YAZID_INSTALLER_LOCK" || return 1
    flock -n 9 || installer_die "Another YAZID installation or update is already running."
}

_installer_valid_phase() {
    [[ "$1" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]] || installer_die "Invalid phase identifier: $1"
}

installer_phase_status() {
    local phase="$1"
    _installer_valid_phase "$phase" || return 2
    awk -F '\t' -v p="$phase" '$1 == p { status=$2 } END { if (status != "") print status }' "$YAZID_INSTALLER_STATE_FILE" 2>/dev/null
}

installer_phase_done() {
    [[ "$(installer_phase_status "$1")" == "done" ]]
}

# Atomic progress update: a power loss cannot leave a half-written state file.
installer_set_phase() {
    local phase="$1" status="$2" rc="${3:-0}" tmp
    _installer_valid_phase "$phase" || return 2
    [[ "$status" =~ ^(running|done|failed)$ ]] || installer_die "Invalid phase status: $status"
    [[ "$rc" =~ ^[0-9]+$ ]] || installer_die "Invalid exit code: $rc"
    installer_init || return 1
    tmp=$(mktemp "${YAZID_INSTALLER_STATE_FILE}.XXXXXX") || return 1
    awk -F '\t' -v p="$phase" '$1 != p { print }' "$YAZID_INSTALLER_STATE_FILE" >"$tmp" || { rm -f "$tmp"; return 1; }
    printf '%s\t%s\t%s\t%s\n' "$phase" "$status" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$rc" >>"$tmp" || { rm -f "$tmp"; return 1; }
    chmod 0600 "$tmp"
    mv -f "$tmp" "$YAZID_INSTALLER_STATE_FILE"
}

# Execute one named phase. Completed phases are skipped on resume; failed or
# interrupted phases are retried. Commands are passed as argv, never eval'd.
installer_run_phase() {
    local phase="$1" rc
    shift
    _installer_valid_phase "$phase" || return 2
    [[ "$#" -gt 0 ]] || installer_die "No command supplied for phase $phase"
    if installer_phase_done "$phase" && [[ "${YAZID_INSTALLER_FORCE:-0}" != "1" ]]; then
        printf '[YAZID installer] SKIP  %s (already complete)\n' "$phase"
        return 0
    fi
    installer_set_phase "$phase" running 0 || return 1
    printf '[YAZID installer] START %s\n' "$phase" | tee -a "$YAZID_INSTALLER_LOG"
    "$@" 2>&1 | tee -a "$YAZID_INSTALLER_LOG"
    rc=${PIPESTATUS[0]}
    if [[ "$rc" -eq 0 ]]; then
        installer_set_phase "$phase" done 0 || return 1
        printf '[YAZID installer] DONE  %s\n' "$phase" | tee -a "$YAZID_INSTALLER_LOG"
        return 0
    fi
    installer_set_phase "$phase" failed "$rc" || true
    printf '[YAZID installer] FAIL  %s (exit %s); rerun to resume safely\n' "$phase" "$rc" | tee -a "$YAZID_INSTALLER_LOG" >&2
    return "$rc"
}

installer_show_progress() {
    local phase status stamp rc
    [[ -f "$YAZID_INSTALLER_STATE_FILE" ]] || return 0
    printf '\nYAZID installation progress\n'
    while IFS=$'\t' read -r phase status stamp rc; do
        [[ -n "$phase" ]] || continue
        printf '  %-24s %-8s %s (exit %s)\n' "$phase" "$status" "$stamp" "$rc"
    done < "$YAZID_INSTALLER_STATE_FILE"
}
