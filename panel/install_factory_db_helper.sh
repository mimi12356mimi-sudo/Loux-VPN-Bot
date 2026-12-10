#!/bin/bash
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
  echo "Run this installer as root." >&2
  exit 1
fi

APP_ROOT="${1:-/var/www/html/mirzaprobotconfig}"
CONFIG_FILE="$APP_ROOT/config.php"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
HELPER_SOURCE="$SCRIPT_DIR/yazid-db-helper.py"
SERVER_SOURCE="$SCRIPT_DIR/yazid-factory-helper-server.py"
SERVICE_SOURCE="$SCRIPT_DIR/yazid-factory-helper.service"

[[ -f "$CONFIG_FILE" ]] || { echo "Missing app config: $CONFIG_FILE" >&2; exit 1; }
[[ -f "$HELPER_SOURCE" ]] || { echo "Missing helper source: $HELPER_SOURCE" >&2; exit 1; }
[[ -f "$SERVER_SOURCE" ]] || { echo "Missing socket server source: $SERVER_SOURCE" >&2; exit 1; }
[[ -f "$SERVICE_SOURCE" ]] || { echo "Missing socket service unit: $SERVICE_SOURCE" >&2; exit 1; }
[[ -r /etc/mysql/debian.cnf ]] || { echo "Missing /etc/mysql/debian.cnf; install/configure MySQL system client credentials first." >&2; exit 1; }
command -v mysql >/dev/null
command -v mysqldump >/dev/null
command -v tar >/dev/null
command -v python3 >/dev/null
command -v php >/dev/null

BRIDGE_SECRET="${YAZID_FACTORY_BRIDGE_SECRET:-}"
if [[ -z "$BRIDGE_SECRET" && -t 0 ]]; then
  echo "Configure the private Factory bridge HMAC key (optional; leave blank to configure later)."
  read -r -s -p "Shared HMAC secret (64-128 hexadecimal characters): " BRIDGE_SECRET
  echo
fi
if [[ -n "$BRIDGE_SECRET" ]]; then
  [[ "$BRIDGE_SECRET" =~ ^[A-Fa-f0-9]{64,128}$ ]] || { echo "Invalid HMAC secret format." >&2; exit 1; }
  printf '%s\n' "$BRIDGE_SECRET" > /etc/yazid-factory-bridge.secret
  chown root:www-data /etc/yazid-factory-bridge.secret
  chmod 0640 /etc/yazid-factory-bridge.secret
  unset BRIDGE_SECRET
  echo "YAZID_FACTORY_BRIDGE_SECRET_CONFIGURED"
else
  echo "Factory bridge remains disabled until its HMAC secret is configured."
fi

PARENT_DB="$(php -r 'require $argv[1]; echo $dbname;' "$CONFIG_FILE")"
[[ "$PARENT_DB" =~ ^[A-Za-z0-9_]{1,64}$ ]] || { echo "Could not safely detect the parent DB name." >&2; exit 1; }

mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket -Nse "SELECT 1" >/dev/null

# Provision the lifecycle table before the web factory is opened for the first time.
mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket "$PARENT_DB" <<'SQL'
CREATE TABLE IF NOT EXISTS yazid_bot_instances (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bot_id BIGINT NOT NULL UNIQUE,
    bot_username VARCHAR(191) NOT NULL,
    admin_id BIGINT NOT NULL,
    db_name VARCHAR(64) NOT NULL UNIQUE,
    folder VARCHAR(191) NOT NULL,
    token_cipher MEDIUMTEXT NOT NULL,
    webhook_secret VARCHAR(128) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL

install -d -o www-data -g www-data -m 0700 /var/lib/yazid-factory/backups
install -o root -g root -m 0750 "$HELPER_SOURCE" /usr/local/sbin/yazid-db-helper
printf '{"parent_db":"%s"}\n' "$PARENT_DB" > /etc/yazid-db-helper.json
chown root:root /etc/yazid-db-helper.json
chmod 0600 /etc/yazid-db-helper.json

# Install the root-owned local socket broker. Apache connects only as www-data;
# the broker verifies SO_PEERCRED and the existing helper validates every DB action.
install -d -o root -g root -m 0755 /usr/local/libexec
install -o root -g root -m 0750 "$SCRIPT_DIR/yazid-factory-helper-server.py" /usr/local/libexec/yazid-factory-helper-server.py
install -o root -g root -m 0644 "$SCRIPT_DIR/yazid-factory-helper.service" /etc/systemd/system/yazid-factory-helper.service
systemctl daemon-reload
systemctl enable --now yazid-factory-helper.service

health="$(runuser -u www-data -- python3 -c 'import json,socket; s=socket.socket(socket.AF_UNIX,socket.SOCK_STREAM); s.settimeout(8); s.connect("/run/yazid-factory-helper/helper.sock"); s.sendall(json.dumps({"action":"healthcheck"}).encode()+bytes([10])); r=json.loads(s.makefile("rb").readline()); s.close(); assert r.get("ok") and "YAZID_DB_HEALTH_OK" in r.get("stdout",""), r.get("stderr",""); print(r["stdout"])')"
[[ "$health" == *"YAZID_DB_HEALTH_OK"* ]] || { echo "Factory helper socket healthcheck failed." >&2; exit 1; }

# Retire the old sudo rule only after the new restricted socket passed its healthcheck.
rm -f /etc/sudoers.d/yazid-db-helper
visudo -c

echo "YAZID_DB_HELPER_SOCKET_INSTALLED"
echo "Parent database: $PARENT_DB"
