---
name: deploy-and-cluster-setup
description: >-
  Install Ammonly via CLI blueprints, configure single or multi-node clusters, Docker/TLS, backups, and signed updates.
---

# Install, Deploy & Operate Ammonly (`deploy-and-cluster-setup`)

Use this playbook to automate fresh installations, multi-server tier topologies, Nginx/Docker hardening, database
backups, and cryptographically signed platform updates.

---

## 1. System Requirements & Pre-Flight Check

- **Runtime**: PHP `>= 8.6` (`pdo_mysql`, `zip`, `mbstring`, `intl`, `curl`, `json`, `openssl`, `fileinfo`, `gd`,
  `bcmath`) and MariaDB `10.11+` / `12.3 LTS` / MySQL `8.4+` (`utf8mb4_unicode_ci`).
- Verify host readiness before installing:
  ```bash
  php bin/install --check
  ```

---

## 2. Three Supported Deployment Topologies (`bin/install`)

1. **Single-Node Unified Path Routing** (e.g., `https://app.company.local/{panel,workspace,cms}`):
   All 3 built-in tiers run on one host sharing MariaDB (`t1_`, `t2_`, `t3_`) with isolated per-tier DB users
   (`usr_panel`, `usr_workspace`, `usr_cms` — provisioned automatically with least-privilege table grants!).
2. **Single-Node Subdomain Routing** (e.g., `panel.company.local`, `workspace.company.local`, `cms.company.local`).
3. **Multi-Node Distributed Cluster (`AMMONLY-JOIN-v1`)**:
   Dedicated servers per tier paired over mTLS / SPKI-pinned join tokens
   (`php bin/yii cluster:join-token --tier=workspace` on the remote standalone tier node, then
   `AMMONLY_JOIN_TOKEN="AMMONLY-JOIN-v1:..." php bin/yii cluster:pair` or `/panel/server/instances` on Panel).

### Unattended Blueprint Installation (`config/install.example.json`)
Copy `config/install.example.json` to an untracked `install.config.json`, place credentials in `0600` `.secrets.env`,
validate with `--dry-run`, and execute:
```bash
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --dry-run
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --non-interactive
# or interactive console wizard:
sudo ./install.sh
```
Run `php bin/post-install-cleanup.php` after verification if you want one-time installer setup files (`install.sh`
and `bin/install`) removed while retaining runtime Updater classes; afterwards use `php bin/yii cluster:status` and
`php bin/yii system:update <archive.zip> --force` for CLI administration.

---

## 3. Web Server, Cron & File Permissions

- **Document Root**: Point Nginx / Apache exclusively to `public/index.php` (never expose `config/`, `storage/`, `src/`,
  or `vendor/` over HTTP).
- **Least-Privilege Permissions**: Keep `config/settings/` (`0750`) and `config/settings/*.php` (`0640`) readable only
  by the PHP-FPM user; writable directories are strictly `storage/{cache,logs,uploads,temp,documents}` and `runtime/`.
- **Cron Scheduler**: In Docker mode, `cron_<tier>` sidecars run automatically for `ammonly_{panel,workspace,cms}`; in
  native mode, run per active tier every minute:
  ```cron
  * * * * * cd /var/www/ammonly && php bin/cron --tier=panel >/dev/null 2>&1
  * * * * * cd /var/www/ammonly && php bin/cron --tier=workspace >/dev/null 2>&1
  * * * * * cd /var/www/ammonly && php bin/cron --tier=cms >/dev/null 2>&1
  ```

---

## 4. Backups & Signed Platform Updates

```bash
# Create an encrypted/compressed database snapshot in storage/backups/:
php bin/backup-db

# Verify cluster and tier health (`php bin/yii cluster:status` remains available after `post-install-cleanup.php`
# removes `install.sh` and `bin/install`):
php bin/install --status
php bin/yii cluster:status

# Apply an official Ed25519-signed universal Ammonly release archive (auto-detected by ./install.sh or system:update,
# or upload the same ammonly-vX.Y.Z.zip via /panel/system/updates; upgrade sequentially from baseline >= 0.1.0 —
# 0.0.x previews require a clean fresh installation of 0.1.0):
sudo AMMONLY_DB_ADMIN_PASS="YourSchemaAdminPass!" ./install.sh ammonly-v0.1.0.zip --force
# or via `bin/yii` (also works after `post-install-cleanup.php` removes `install.sh` and `bin/install`):
php bin/yii system:update ammonly-v0.1.0.zip --force
php bin/yii system:update ammonly-v0.1.0.zip --profile=panel --force
```
During updates, `ZipSecurityGuard` and `FileOperationsService` automatically protect `config/settings/*.php`,
`config/updater/keyring.json`, `storage/*`, and permanent client extensions (`extensions/custom/*`,
`extensions/<slug>/*`), clean temporary pre-release workarounds in `extensions/release/*` once the upgrade succeeds,
preserve any locally modified core files untouched on disk (saving incoming reference files under
`storage/updates/incoming-reference/`), and leave all custom modules/fields (`origin IN ('custom', 'extension')`)
intact.
