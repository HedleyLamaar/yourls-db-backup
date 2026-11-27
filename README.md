# YOURLS Database Backup

A pure-PHP database backup, atomic staging-table restore, oldest-first retention manager, and automatic cron backup plugin for self-hosted [YOURLS](https://yourls.org/) instances. Works out of the box on Docker, VPS, bare metal, and shared hosting with no `mysqldump` binary or `exec()` permissions required.

## Disclaimer ("As-Is" / No Liability)

**THIS SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED.**

Database backup and restore operations inherently carry the risk of data loss, database corruption, schema mismatches, or service interruption. By installing or using this plugin, you acknowledge and agree that:

* **You assume all risk** for backing up, migrating, or restoring your YOURLS database.
* **The author(s) and contributor(s) accept no responsibility or liability** for any data loss, corrupted tables, overwritten records, failed restores, security exposure of backup files, or downtime resulting from the use or misuse of this plugin.
* **Always verify your backups** and maintain independent off-site copies before performing any restore, upgrade, or server migration.

See [LICENSE](LICENSE) for full MIT license terms.

## Features

* **Pure-PHP PDO Engine:** Streams `SHOW CREATE TABLE` schemas and chunked `INSERT` batches through YOURLS's native `yourls_get_db()` PDO connection—compatible with Docker containers and shared hosting where CLI binaries are unavailable.
* **Safe Atomic Restores:** Every restore (from stored backups or uploaded `.sql` / `.sql.gz` files) requires typing `RESTORE`, automatically creates a `pre-restore-` safety snapshot first, loads the dump into temporary staging tables, and swaps live tables with a single atomic `RENAME TABLE` only after every statement succeeds.
* **Retention Pruning:** Set a maximum number of stored backups (`0` = unlimited). New backups write atomically via `.tmp` files and prune the oldest standard backups only after the new backup succeeds. `pre-restore-` safety snapshots are never auto-deleted.
* **Smart Storage & Webroot Safety:** Automatically uses `/var/backups/yourls` when mounted and writable; otherwise falls back to `user/backups` with auto-generated `.htaccess` and `index.php` guards plus 12-character random filename tokens. Path can also be locked via `define( 'HL_DBBACKUP_DIR', '/path/to/backups' );` in `user/config.php`.
* **Automatic Cron Backups:** Built-in dynamic Cron Schedule Builder with copy-to-clipboard commands supporting both a local CLI runner (`cron.php` for Docker/VPS) and a secret-token HTTP endpoint (`/db-backup-cron` verified with `hash_equals()`).
* **Live Environment Diagnostics:** Displays 🟢 / 🟡 / 🔴 status indicators for runtime environment (Docker vs. Standard Host), backup directory writability, webroot exposure, `zlib` gzip compression, automatic cron run status, and PHP memory/execution/upload limits.
* **Shared-Database Safe:** Defaults to backing up only tables matching `YOURLS_DB_PREFIX`, with an optional toggle to include all tables in `YOURLS_DB_NAME`.

## Requirements

* YOURLS 1.9+ (tested on YOURLS 1.10.6 / PHP 8.x)
* PHP `pdo_mysql` extension (required by YOURLS)
* PHP `zlib` extension (optional; enables `.sql.gz` compression automatically, falls back to plain `.sql`)

## Installation

1. Clone or download this repository into your YOURLS `user/plugins/` directory:
~~~bash
cd /path/to/yourls/user/plugins
git clone https://github.com/HedleyLamaar/yourls-db-backup.git
~~~
2. Log in to **YOURLS Admin → Manage Plugins** and click **Activate** next to **YOURLS Database Backup**.
3. Open **YOURLS Admin → Plugins → Database Backup** to review your **Environment Status** and create your first backup.

## Recommended: Store Backups Outside the Webroot

Database backups contain your entire YOURLS database (links, click logs, and plugin tokens/secrets in `yourls_options`). While `user/backups` includes `.htaccess` and `index.php`, **Nginx, Caddy, IIS, and some PHP-FPM / Docker setups ignore `.htaccess`**. Storing backups outside `/var/www/html` is strongly recommended.

### Docker Setup

1. Create a host backup directory next to your `docker-compose.yml` owned by the PHP worker user (`www-data`, UID `33:33`):
~~~bash
mkdir -p ./backups && sudo chown 33:33 ./backups && sudo chmod 750 ./backups
~~~
2. Mount it under `volumes:` for your YOURLS service in `docker-compose.yml`:
~~~yaml
volumes:
  - ./user:/var/www/html/user
  - ./backups:/var/backups/yourls
~~~
3. Recreate the container (`docker compose up -d --no-build`), then verify `/var/backups/yourls` is selected under **Backup Settings** (the plugin detects it automatically).

### VPS / Bare Metal Setup

~~~bash
sudo mkdir -p /var/backups/yourls
sudo chown www-data:www-data /var/backups/yourls
sudo chmod 750 /var/backups/yourls
~~~

Then set **Backup Directory** to `/var/backups/yourls` in **Backup Settings** (or define `HL_DBBACKUP_DIR` in `user/config.php`).

## Automatic Cron Backups

1. Open **YOURLS Admin → Plugins → Database Backup → Automatic Backups (Cron Job)**.
2. Check **Enable Cron Backups**, pick your desired frequency and time of day, and click **Save Cron Settings**.
3. Copy one of the generated commands into your host `crontab -e`, cPanel Cron Jobs, or external web-cron service:
   * **Docker Host Crontab (CLI):** `docker exec <container> php /var/www/html/user/plugins/yourls-db-backup/cron.php >/dev/null 2>&1`
   * **VPS / Shared Hosting (CLI):** `php /path/to/yourls/user/plugins/yourls-db-backup/cron.php >/dev/null 2>&1`
   * **HTTP Endpoint (`curl`):** Sends `X-YOURLS-Backup-Token` to `/db-backup-cron` (or `?token=...` for URL-only web cron services).

> **Cloudflare Note:** If your site is behind Cloudflare's Free plan with **Bot Fight Mode** enabled, HTTP cron requests may be challenged. Use the CLI runner (`cron.php`) instead.

## Notes & Limitations

* **Off-Site Copies:** Local backups protect against accidental edits or bad updates, not disk or server failure. Download backups or sync your backup directory off-site periodically.
* **Large Databases:** Pure-PHP backups and restores are subject to PHP's `memory_limit`, `max_execution_time`, and `upload_max_filesize`. For very large databases (hundreds of thousands of click log rows), use CLI `mysqldump`.

## License

MIT — see [LICENSE](LICENSE).
