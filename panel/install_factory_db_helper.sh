#!/bin/bash
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
  echo "Run this installer as root." >&2
  exit 1
fi

APP_ROOT="${1:-/var/www/html/mirzaprobotconfig}"
CONFIG_FILE="$APP_ROOT/config.php"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
HELPER_SOURCE="$SCRIPT_DIR/loux-db-helper.py"
SERVER_SOURCE="$SCRIPT_DIR/loux-factory-helper-server.py"
SERVICE_SOURCE="$SCRIPT_DIR/loux-factory-helper.service"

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

BRIDGE_SECRET="${LOUX_FACTORY_BRIDGE_SECRET:-${YAZID_FACTORY_BRIDGE_SECRET:-}}"
# Carry forward an already-provisioned bridge key without requiring the operator
# to re-enter it during an in-place upgrade.
if [[ ! -e /etc/loux-factory-bridge.secret && -r /etc/yazid-factory-bridge.secret ]]; then
  install -o root -g www-data -m 0640 /etc/yazid-factory-bridge.secret /etc/loux-factory-bridge.secret
fi
if [[ -z "$BRIDGE_SECRET" && -r /etc/loux-factory-bridge.secret ]]; then
  BRIDGE_SECRET="$(tr -d '\\r\\n' < /etc/loux-factory-bridge.secret)"
fi
if [[ -z "$BRIDGE_SECRET" && -t 0 ]]; then
  echo "Configure the private Factory bridge HMAC key (optional; leave blank to configure later)."
  read -r -s -p "Shared HMAC secret (64-128 hexadecimal characters): " BRIDGE_SECRET
  echo
fi
if [[ -n "$BRIDGE_SECRET" ]]; then
  [[ "$BRIDGE_SECRET" =~ ^[A-Fa-f0-9]{64,128}$ ]] || { echo "Invalid HMAC secret format." >&2; exit 1; }
  printf '%s\n' "$BRIDGE_SECRET" > /etc/loux-factory-bridge.secret
  chown root:www-data /etc/loux-factory-bridge.secret
  chmod 0640 /etc/loux-factory-bridge.secret
  unset BRIDGE_SECRET
  echo "LOUX_FACTORY_BRIDGE_SECRET_CONFIGURED"
else
  echo "Factory bridge remains disabled until its HMAC secret is configured."
fi

PARENT_DB="$(php -r 'require $argv[1]; echo $dbname;' "$CONFIG_FILE")"
[[ "$PARENT_DB" =~ ^[A-Za-z0-9_]{1,64}$ ]] || { echo "Could not safely detect the parent DB name." >&2; exit 1; }

mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket -Nse "SELECT 1" >/dev/null

# Provision the lifecycle table before the web factory is opened for the first time.
mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket "$PARENT_DB" <<'SQL'
CREATE TABLE IF NOT EXISTS loux_bot_instances (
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

-- Preserve existing Factory instances when upgrading from the previous schema.
SET @legacy_exists = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'yazid_bot_instances');
SET @copy_sql = IF(@legacy_exists > 0,
  'INSERT IGNORE INTO loux_bot_instances (id, bot_id, bot_username, admin_id, db_name, folder, token_cipher, webhook_secret, status, created_at) SELECT id, bot_id, bot_username, admin_id, db_name, folder, token_cipher, webhook_secret, status, created_at FROM yazid_bot_instances',
  'SELECT 1');
PREPARE loux_copy_stmt FROM @copy_sql;
EXECUTE loux_copy_stmt;
DEALLOCATE PREPARE loux_copy_stmt;
SQL

install -d -o www-data -g www-data -m 0700 /var/lib/loux-factory/backups
install -o root -g root -m 0750 "$HELPER_SOURCE" /usr/local/sbin/loux-db-helper
printf '{"parent_db":"%s"}\n' "$PARENT_DB" > /etc/loux-db-helper.json
chown root:root /etc/loux-db-helper.json
chmod 0600 /etc/loux-db-helper.json

# Install the root-owned local socket broker. Apache connects only as www-data;
# the broker verifies SO_PEERCRED and the existing helper validates every DB action.
install -d -o root -g root -m 0755 /usr/local/libexec
install -o root -g root -m 0750 "$SCRIPT_DIR/loux-factory-helper-server.py" /usr/local/libexec/loux-factory-helper-server.py
install -o root -g root -m 0644 "$SCRIPT_DIR/loux-factory-helper.service" /etc/systemd/system/loux-factory-helper.service
systemctl daemon-reload
systemctl enable --now loux-factory-helper.service

health="$(runuser -u www-data -- python3 -c 'import json,socket; s=socket.socket(socket.AF_UNIX,socket.SOCK_STREAM); s.settimeout(8); s.connect("/run/loux-factory-helper/helper.sock"); s.sendall(json.dumps({"action":"healthcheck"}).encode()+bytes([10])); r=json.loads(s.makefile("rb").readline()); s.close(); assert r.get("ok") and "LOUX_DB_HEALTH_OK" in r.get("stdout",""), r.get("stderr",""); print(r["stdout"])')"
[[ "$health" == *"LOUX_DB_HEALTH_OK"* ]] || { echo "Factory helper socket healthcheck failed." >&2; exit 1; }

# Retire the old sudo rule only after the new restricted socket passed its healthcheck.
rm -f /etc/sudoers.d/loux-db-helper
visudo -c

echo "LOUX_DB_HELPER_SOCKET_INSTALLED"
echo "Parent database: $PARENT_DB"
