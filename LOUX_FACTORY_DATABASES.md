# LOUX isolated bot database provisioning

Each child bot receives its own MySQL database and dedicated MySQL account. The main application's MySQL credentials are never copied into child configurations.

## Fresh VPS setup

The main `install.sh` installs the helper automatically after creating `config.php` and initializing the parent database schema. For an existing installation or a manual repair, run this once as root:

```bash
bash /var/www/html/mirzaprobotconfig/panel/install_factory_db_helper.sh /var/www/html/mirzaprobotconfig
```

The installer requires Ubuntu/Debian's root-only `/etc/mysql/debian.cnf` client credentials, verifies socket access, installs a root-owned helper, and grants `www-data` permission to invoke only that helper with JSON on stdin. The system MySQL password is not placed in PHP, child configs, or Git.

Per child bot:
- Database: `yazid_bot_<telegram_bot_id>` (legacy schema identifier retained for in-place compatibility; public branding and service names are LOUX).
- MySQL account: `yzb_<telegram_bot_id>@localhost`
- Password: random 256-bit hex value stored only in that child's `config.php`
- Grants: limited to that child's database.

The helper requires a matching `provisioning` or `deleting` row in the main `yazid_bot_instances` table before creating or dropping resources. It rejects pre-existing database/user names and only rolls back resources created by the current invocation.

The child initializer creates current schema tables without running legacy table renames/migrations or setting a temporary webhook. Old factory entries using the former shared-DB layout are deliberately refused by automatic deletion.


## Standalone customer bot provisioning

The reseller factory function `ybf_create()` provisions a reseller bot from `vpnbot/Default`; it is not used for customer-owned standalone LOUX bots.

The standalone provisioner is `panel/factory_standalone_lib.php` and creates a separate runtime under `bots/y<telegram_bot_id>`, with its own `loux_bot_<telegram_bot_id>` database and restricted MySQL account. It uses `panel/factory_child_init.php` to initialize the current schema, copies only approved presentation settings (including `premium_emoji_map` and `panel_appearance`), and stores a child-specific webhook secret. New child bots are deliberately created with no webhook and `paused` status; the Factory must confirm a paid subscription before the lifecycle bridge registers the webhook. This prevents an unpaid bot from receiving updates during the interval between provisioning and billing checks. A retry after a completed provision reconciles the existing same-owner bot only when its decrypted token, standalone path, status, and runtime files match; cross-customer, wrong-token, reseller, and incomplete instances are rejected rather than adopted.

The private customer Factory bridge is `panel/factory_bridge.php`. It requires HTTPS and a 64-128 character hexadecimal HMAC secret. The helper installer can write it to `/etc/loux-factory-bridge.secret` with root:www-data ownership and 0640 permissions; the bridge reads this protected file or the `LOUX_FACTORY_BRIDGE_SECRET` PHP environment variable. Configure the exact same secret as `SUITE_BRIDGE_SHARED_SECRET` in the Python Factory service. Never put this secret in Git, a URL, or browser JavaScript. If the key is changed, update both services together.

The private bridge supports customer-scoped provisioning, lifecycle operations, Telegram-originated per-customer settings lookup/search and updates (`settings_get`, `text_catalog`, `text_edit`, `button_styles`, and `premium_emoji_map`), and encrypted per-bot backup/list/restore/delete actions. Settings updates are applied only to the owned standalone child database; they do not edit the Suite parent bot or any other customer's bot. Backups contain the standalone runtime plus a consistent MySQL dump, are authenticated with AES-256-GCM, and are stored outside the web root under `/var/lib/loux-factory/backups`. Restore verifies the stored SHA-256 and GCM tag, validates archive paths, snapshots the current database, stages the runtime, and attempts rollback if either half of the restore fails. Backups are limited to 20 per bot, with a 10-minute creation interval and a 64 MiB archive limit, serialized by a global Suite backup lock to bound PHP memory use; create/restore requires the bot to be paused. The encryption key is derived from the main Suite `$APIKEY`, so preserve that key when rotating the main Telegram bot token or older backups cannot be decrypted. Requests remain HTTPS-only, HMAC-authenticated, timestamp-checked and idempotent. Backups are not a substitute for off-site disaster recovery; copy the encrypted backup directory to a separate protected system.


## Plain SQL export for Factory backups

The authenticated bridge action `backup_sql_export` exports only the selected standalone bot's own MySQL database as a plain UTF-8 `.sql` file. It uses the restricted root helper's consistent `mysqldump --single-transaction` path, enforces the Telegram delivery size limit, returns a SHA-256 digest, and removes its temporary dump after transfer. It does not create an encrypted YBK archive or include runtime files. The Factory bot schedules one export per active bot at local server midnight and sends each SQL file to the configured backups report topic.
