#!/usr/bin/env bash
set -Eeuo pipefail

REPO_URL="https://github.com/mimi12356mimi-sudo/Loux-VPN-Bot.git"
SOURCE_BRANCH="rebrand/loux-complete"
SOURCE_REF="origin/${SOURCE_BRANCH}"
SOURCE_DIR="/opt/loux-vpn-bot"
SCRIPT_DIR="$(cd -- "$(dirname -- "$0")" && pwd)"
if git -C "$SCRIPT_DIR" rev-parse --show-toplevel >/dev/null 2>&1; then
  SOURCE_DIR="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel)"
fi

fail() {
  printf '[ERROR] %s\n' "$1" >&2
  exit 1
}

if [[ "${EUID}" -ne 0 ]]; then
  fail "Run as root: sudo bash $0"
fi

export DEBIAN_FRONTEND=noninteractive
if ! command -v git >/dev/null 2>&1; then
  apt-get update
  apt-get install -y git ca-certificates
fi

if [[ ! -d "$SOURCE_DIR/.git" ]]; then
  if [[ -e "$SOURCE_DIR" ]] && [[ -n "$(find "$SOURCE_DIR" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]]; then
    fail "$SOURCE_DIR exists but is not a Git checkout. Move it aside and retry."
  fi
  mkdir -p "$(dirname "$SOURCE_DIR")"
  rmdir "$SOURCE_DIR" 2>/dev/null || true
  git clone --branch "$SOURCE_BRANCH" --single-branch "$REPO_URL" "$SOURCE_DIR" \
    || fail "Could not clone the public LOUX repository over HTTPS. Check DNS/network access to github.com."
fi

git -C "$SOURCE_DIR" remote set-url origin "$REPO_URL"
git -C "$SOURCE_DIR" fetch --prune --tags origin "+refs/heads/$SOURCE_BRANCH:refs/remotes/$SOURCE_REF" \
  || fail "Could not fetch public LOUX branch $SOURCE_BRANCH over HTTPS."
git -C "$SOURCE_DIR" checkout -B "$SOURCE_BRANCH" "$SOURCE_REF"

INSTALLER="/root/loux-install.sh"
TEMP_FILE="${INSTALLER}.download"
git -C "$SOURCE_DIR" show "$SOURCE_REF:install.sh" > "$TEMP_FILE" \
  || fail "Could not read install.sh from $SOURCE_REF."
[[ -s "$TEMP_FILE" ]] || fail "The LOUX installer is empty."
head -n1 "$TEMP_FILE" | grep -q '^#!/bin/bash' || fail "The LOUX installer is not a valid Bash script."
grep -q 'process_arguments' "$TEMP_FILE" || fail "Installer validation failed."
bash -n "$TEMP_FILE" || fail "Installer syntax validation failed."
install -m 0700 "$TEMP_FILE" "$INSTALLER"
rm -f "$TEMP_FILE"

printf 'LOUX public source verified over HTTPS. Launching installer...\n'
exec bash "$INSTALLER" "$@"
