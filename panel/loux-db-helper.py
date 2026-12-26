#!/usr/bin/python3
import sys
import json
import re
import os
import subprocess

MYSQL = "/usr/bin/mysql"
MYSQLDUMP = "/usr/bin/mysqldump"
BACKUP_DIR = "/var/lib/loux-factory/backups"
AUTH = "/etc/mysql/debian.cnf"
CONFIG = "/etc/loux-db-helper.json"
Q = chr(96)

def fail(message):
    print("ERROR: " + message, file=sys.stderr)
    sys.exit(1)

def run_sql(sql):
    result = subprocess.run(
        [MYSQL, "--defaults-file=" + AUTH, "--protocol=socket", "--batch", "--skip-column-names"],
        input=sql, text=True, capture_output=True, timeout=30
    )
    if result.returncode != 0:
        raise RuntimeError("MySQL operation failed")
    return result.stdout.strip()

if os.geteuid() != 0 or len(sys.argv) != 1:
    fail("Unauthorized execution")

try:
    raw = sys.stdin.read(4096)
    request = json.loads(raw)
    if not isinstance(request, dict):
        fail("Invalid request")

    with open(CONFIG, "r", encoding="utf-8") as handle:
        cfg = json.load(handle)
    parent_db = str(cfg.get("parent_db", ""))
    if not re.fullmatch(r"[A-Za-z0-9_]{1,64}", parent_db):
        fail("Invalid parent database configuration")

    action = request.get("action")
    web_uid = 33
    web_gid = 33
    if action == "healthcheck":
        if set(request) != {"action"}:
            fail("Invalid healthcheck fields")
        if run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + parent_db + "'") != "1":
            fail("Parent database is missing")
        if run_sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='" + parent_db + "' AND TABLE_NAME='yazid_bot_instances'") != "1":
            fail("Factory lifecycle table is missing")
        print("LOUX_DB_HEALTH_OK")
        sys.exit(0)

    bot_id = str(request.get("bot_id", ""))
    if not re.fullmatch(r"[1-9][0-9]{4,14}", bot_id):
        fail("Invalid bot ID")

    db = "yazid_bot_" + bot_id
    legacy_db = "loux_bot_" + bot_id
    # Prefer the exact migrated registry name; older customer schemas keep their
    # original database name until a separately verified migration is performed.
    registered_db = run_sql(
        "SELECT db_name FROM " + Q + parent_db + Q + ".yazid_bot_instances "
        "WHERE bot_id=" + bot_id + " LIMIT 1"
    )
    if re.fullmatch(r"[A-Za-z0-9_]{1,64}", registered_db):
        db = registered_db
    else:
        new_exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + db + "'")
        legacy_exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + legacy_db + "'")
        if new_exists != "1" and legacy_exists == "1":
            db = legacy_db
    user = "yzb_" + bot_id
    account = "'" + user + "'@'localhost'"

    if action == "delete_orphan":
        if set(request) != {"action", "bot_id", "admin_id"}:
            fail("Invalid orphan delete fields")
        admin_id = str(request.get("admin_id", ""))
        if not re.fullmatch(r"[1-9][0-9]{4,19}", admin_id):
            fail("Invalid owner ID")
        exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + db + "'")
        admins = run_sql("SELECT COUNT(*) FROM " + Q + db + Q + ".admin WHERE id_admin=" + admin_id + " AND rule='administrator'")
        if exists != "1" or admins != "1":
            fail("Orphan bot ownership verification failed")
        run_sql("DROP DATABASE " + Q + db + Q)
        run_sql("DROP USER IF EXISTS " + account)
        print("LOUX_DB_DELETE_ORPHAN_OK")
        sys.exit(0)

    if action == "backup_dump_orphan":
        if set(request) != {"action", "bot_id", "admin_id", "backup_id"}:
            fail("Invalid orphan backup fields")
        admin_id = str(request.get("admin_id", ""))
        backup_id = str(request.get("backup_id", ""))
        if not re.fullmatch(r"[1-9][0-9]{4,19}", admin_id):
            fail("Invalid owner ID")
        if not re.fullmatch(r"[a-f0-9]{32}", backup_id):
            fail("Invalid backup ID")
        exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + db + "'")
        admins = run_sql("SELECT COUNT(*) FROM " + Q + db + Q + ".admin WHERE id_admin=" + admin_id + " AND rule='administrator'")
        if exists != "1" or admins != "1":
            fail("Orphan bot ownership verification failed")
        os.makedirs(BACKUP_DIR, mode=0o700, exist_ok=True)
        if os.path.islink(BACKUP_DIR) or not os.path.isdir(BACKUP_DIR):
            fail("Backup storage is not a safe directory")
        if not os.path.isfile(MYSQLDUMP):
            fail("mysqldump is not installed")
        target = os.path.join(BACKUP_DIR, "dump-" + bot_id + "-" + backup_id + ".sql")
        if os.path.lexists(target):
            fail("Backup dump already exists")
        with open(target, "xb") as output:
            result = subprocess.run(
                [MYSQLDUMP, "--defaults-file=" + AUTH, "--protocol=socket",
                 "--single-transaction", "--quick", "--routines", "--triggers",
                 "--set-gtid-purged=OFF", "--hex-blob", "--default-character-set=utf8mb4", db],
                stdout=output, stderr=subprocess.PIPE, timeout=600
            )
            if result.returncode != 0:
                output.close()
                try: os.unlink(target)
                except OSError: pass
                raise RuntimeError("Database export failed")
        if os.path.getsize(target) > 64 * 1024 * 1024:
            os.unlink(target)
            fail("Database export exceeds the 64 MiB backup limit")
        os.chown(target, web_uid, web_gid)
        os.chmod(target, 0o600)
        print("LOUX_DB_BACKUP_DUMP_OK")
        sys.exit(0)

    if action == "backup_reset":
        if set(request) != {"action", "bot_id", "admin_id"}:
            fail("Invalid reset fields")
        admin_id = str(request.get("admin_id", ""))
        if not re.fullmatch(r"[1-9][0-9]{4,19}", admin_id):
            fail("Invalid reset owner")
        row = run_sql(
            "SELECT CONCAT(db_name, '|', status) FROM " + Q + parent_db + Q + ".yazid_bot_instances "
            "WHERE bot_id=" + bot_id + " AND admin_id=" + admin_id + " LIMIT 1"
        )
        if row != db + "|paused":
            fail("Reset requires the exact paused owner registry row")
        exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + db + "'")
        if exists != "1":
            fail("Customer database is missing")
        # Ownership is established by the exact paused central registry row above.
        # The child admin table may be absent or replaced after a backup import.
        # Requiring it here prevents recovery when that table is missing.
        # Drop only this customer's schema. The per-bot MySQL account and its
        # grants are deliberately retained, as are all other customer schemas.
        run_sql("DROP DATABASE " + Q + db + Q)
        run_sql("CREATE DATABASE " + Q + db + Q + " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        print("LOUX_DB_RESET_OK")
        sys.exit(0)

    if action in ("backup_dump", "backup_restore"):
        if set(request) != {"action", "bot_id", "admin_id", "backup_id"}:
            fail("Invalid backup fields")
        admin_id = str(request.get("admin_id", ""))
        backup_id = str(request.get("backup_id", ""))
        if not re.fullmatch(r"[1-9][0-9]{4,19}", admin_id):
            fail("Invalid owner ID")
        if not re.fullmatch(r"[a-f0-9]{32}", backup_id):
            fail("Invalid backup ID")
        row = run_sql(
            "SELECT CONCAT(db_name, '|', status) FROM " + Q + parent_db + Q + ".yazid_bot_instances "
            "WHERE bot_id=" + bot_id + " AND admin_id=" + admin_id + " LIMIT 1"
        )
        if row not in (db + "|active", db + "|paused"):
            fail("Bot ownership or state check failed")
        os.makedirs(BACKUP_DIR, mode=0o700, exist_ok=True)
        if os.path.islink(BACKUP_DIR) or not os.path.isdir(BACKUP_DIR):
            fail("Backup storage is not a safe directory")
        if action == "backup_dump":
            if not os.path.isfile(MYSQLDUMP):
                fail("mysqldump is not installed")
            target = os.path.join(BACKUP_DIR, "dump-" + bot_id + "-" + backup_id + ".sql")
            if os.path.lexists(target):
                fail("Backup dump already exists")
            with open(target, "xb") as output:
                result = subprocess.run(
                    [MYSQLDUMP, "--defaults-file=" + AUTH, "--protocol=socket",
                     "--single-transaction", "--quick", "--routines", "--triggers",
                     "--set-gtid-purged=OFF", "--hex-blob", "--default-character-set=utf8mb4", db],
                    stdout=output, stderr=subprocess.PIPE, timeout=600
                )
                if result.returncode != 0:
                    output.close()
                    try: os.unlink(target)
                    except OSError: pass
                    raise RuntimeError("Database export failed")
            if os.path.getsize(target) > 64 * 1024 * 1024:
                os.unlink(target)
                fail("Database export exceeds the 64 MiB backup limit")
            os.chown(target, web_uid, web_gid)
            os.chmod(target, 0o600)
            print("LOUX_DB_BACKUP_DUMP_OK")
            sys.exit(0)
        else:
            source = os.path.join(BACKUP_DIR, "restore-" + bot_id + "-" + backup_id + ".sql")
            if os.path.islink(source) or not os.path.isfile(source):
                fail("Restore SQL file is missing or unsafe")
            if os.path.getsize(source) > 64 * 1024 * 1024:
                fail("Restore SQL file is too large")
            database_exists = run_sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name='" + db + "'")
            if database_exists == "0":
                run_sql("CREATE DATABASE " + Q + db + Q + " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            elif database_exists != "1":
                fail("Customer database state is invalid")
            restore_command = [MYSQL, "--defaults-file=" + AUTH, "--protocol=socket", db]
            # MySQL 8.4 rejects legacy non-unique referenced keys by default.
            # Suite's historical payment schema contains such a foreign key;
            # allow it only for this isolated restore session, preserving the FK.
            server_version = run_sql("SELECT VERSION()")
            version_match = re.match(r"^(\d+)\.(\d+)", server_version)
            if (version_match and version_match.group(1) == "8"
                    and int(version_match.group(2)) >= 4
                    and "mariadb" not in server_version.lower()):
                restore_command.insert(2, "--init-command=SET SESSION restrict_fk_on_non_standard_key=OFF")
            with open(source, "rb") as sql_input:
                result = subprocess.run(
                    restore_command,
                    stdin=sql_input, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=900
                )
            if result.returncode != 0:
                detail = result.stderr.decode("utf-8", "replace").strip()
                detail = re.sub(r"\s+", " ", detail)[-500:]
                raise RuntimeError("Database restore failed: " + (detail or "MySQL returned a non-zero exit code"))
            os.unlink(source)
            print("LOUX_DB_BACKUP_RESTORE_OK")
            sys.exit(0)

    # A matching lifecycle row is mandatory for BOTH provisioning and deletion.
    registered = run_sql(
        "SELECT status FROM " + Q + parent_db + Q + ".yazid_bot_instances "
        "WHERE bot_id=" + bot_id + " AND db_name='" + db + "' LIMIT 1"
    )
    if action == "create" and registered != "provisioning":
        fail("Provisioning state required")
    if action == "delete" and registered != "deleting":
        fail("Deleting state required")
    if action == "rollback" and registered != "provisioning":
        fail("Provisioning rollback state required")

    if action == "create":
        if set(request) != {"action", "bot_id", "password"}:
            fail("Invalid create fields")
        password = request["password"]
        if not isinstance(password, str) or not re.fullmatch(r"[a-fA-F0-9]{64}", password):
            fail("Invalid password")

        if run_sql("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='" + db + "'") != "0":
            fail("Database already exists")
        if run_sql("SELECT COUNT(*) FROM mysql.user WHERE user='" + user + "' AND host='localhost'") != "0":
            fail("Database user already exists")

        db_created = False
        user_created = False
        try:
            run_sql("CREATE DATABASE " + Q + db + Q + " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            db_created = True
            run_sql("CREATE USER " + account + " IDENTIFIED BY '" + password + "'")
            user_created = True
            run_sql("GRANT ALL PRIVILEGES ON " + Q + db + Q + ".* TO " + account)
        except Exception:
            if user_created:
                try: run_sql("DROP USER " + account)
                except Exception: pass
            if db_created:
                try: run_sql("DROP DATABASE " + Q + db + Q)
                except Exception: pass
            raise
        print("LOUX_DB_CREATE_OK")

    elif action in ("delete", "rollback"):
        if set(request) != {"action", "bot_id"}:
            fail("Invalid delete fields")
        run_sql("DROP DATABASE IF EXISTS " + Q + db + Q)
        run_sql("DROP USER IF EXISTS " + account)
        print("LOUX_DB_DELETE_OK")
    else:
        fail("Unsupported action")
except Exception as error:
    # Preserve a bounded diagnostic for the trusted PHP bridge/server log.
    fail(str(error)[:700] or "Database helper operation failed")
