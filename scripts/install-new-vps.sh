#!/usr/bin/env bash
set -Eeuo pipefail

REPO_SSH="git@github-suite:mimi12356mimi-sudo/YAZID-VPN-SUITE.git"
SOURCE_DIR="/opt/yazid-suite-source"
SCRIPT_DIR="$(cd -- "$(dirname -- "$0")" && pwd)"
if git -C "$SCRIPT_DIR" rev-parse --show-toplevel >/dev/null 2>&1; then
  SOURCE_DIR="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel)"
fi
export GIT_SSH_COMMAND="ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10"

fail() {
  printf '[ERROR] %s\n' "$1" >&2
  exit 1
}

if [[ "${EUID}" -ne 0 ]]; then
  fail "Run as root: sudo bash $0"
fi

if ! command -v git >/dev/null 2>&1 || ! command -v ssh >/dev/null 2>&1; then
  export DEBIAN_FRONTEND=noninteractive
  apt-get update
  apt-get install -y git openssh-client ca-certificates
fi

if [[ ! -d "$SOURCE_DIR/.git" ]]; then
  if [[ -e "$SOURCE_DIR" ]] && [[ -n "$(find "$SOURCE_DIR" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]]; then
    fail "$SOURCE_DIR exists but is not a Git checkout. Move it aside and retry."
  fi
  mkdir -p "$(dirname "$SOURCE_DIR")"
  rmdir "$SOURCE_DIR" 2>/dev/null || true
  git clone "$REPO_SSH" "$SOURCE_DIR" || fail "Private GitHub access failed. Check the YAZID SUITE read-only Deploy Key and github-suite SSH alias."
fi

git -C "$SOURCE_DIR" remote set-url origin "$REPO_SSH"
git -C "$SOURCE_DIR" ls-remote origin refs/heads/main >/dev/null 2>&1 || fail "GitHub denied access. Check the YAZID SUITE Deploy Key."
git -C "$SOURCE_DIR" fetch --prune --tags origin +refs/heads/main:refs/remotes/origin/main

INSTALLER="/root/yazid-install.sh"
TEMP_FILE="${INSTALLER}.download"
git -C "$SOURCE_DIR" show origin/main:install.sh > "$TEMP_FILE" || fail "Could not read install.sh from private origin/main."
[[ -s "$TEMP_FILE" ]] || fail "The private installer is empty."
head -n1 "$TEMP_FILE" | grep -q '^#!/bin/bash' || fail "The private installer is not a valid Bash script."
grep -q 'process_arguments' "$TEMP_FILE" || fail "Installer validation failed."
bash -n "$TEMP_FILE" || fail "Installer syntax validation failed."
install -m 0700 "$TEMP_FILE" "$INSTALLER"
rm -f "$TEMP_FILE"

printf 'YAZID SUITE private source verified. Launching installer...\n'
exec bash "$INSTALLER" "$@"
