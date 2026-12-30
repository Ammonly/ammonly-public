# Ammonly Multi-Tier Deployment & Cluster Operations Guide

This guide covers installation, topology modes, TLS certificate strategies, database isolation, Proxmox-style remote
node pairing, diagnostics, and cryptographically signed updates for the **Ammonly** platform (`panel`, `workspace`,
`cms`, plus custom tiers).

> [!WARNING]
> **Early Public Preview (`v0.1.1`) — Sandbox & Testing Environments Only (NOT for Production):**
> This public preview is published to gather community feedback and invite early **security and architectural review**
> of our deployment topologies, cluster pairing, and tier isolation. **Do not deploy it for live production workloads**
> — several UX surfaces are still under active development, and **live KSeF e-Invoicing communication is intentionally
> hard-blocked in code** (`KsefEnvironmentSafetyGuard` allows `mock`/`test`/`demo` sandboxes only; current FA(3) and
> CMS e-commerce tax mechanisms are strictly an early architectural draft/skeleton pending a dedicated KSeF compliance
> milestone).
>
> **Clean Install Cutover (`v0.1.0`) — No Upgrade from `0.0.x` (`<= v0.0.24`):**
> `v0.1.0` establishes a new 3-tier `t1_`/`t2_`/`t3_` schema and module-pack baseline. Automated in-place upgrades from
> `0.0.x` preview builds are intentionally unsupported and rejected by `ManifestValidator` and
> `PostUpdateFinalizerService` (`min_upgrade_version: "0.1.0"`). Provision `v0.1.0` as a fresh installation.

---

## 1. Deployment Topologies & Selective Tiers

Ammonly is deployed exclusively through a single unified console installer (`./install.sh` -> `php bin/install`).
Operators can install the full 3-tier suite or any selected subset (for example, `panel` + `workspace` without `cms`),
and expand the cluster with additional built-in or custom tiers at any time:

| Mode (`topology.mode`) | Architecture | Database Isolation |
| :--- | :--- | :--- |
| **`single-server`** | 1 server (`paths` / `subdomains`). | Shared MariaDB (`t1_..t3_`, per-tier `usr_*`). |
| **`distributed-ssh`** | SSH/SCP (`tier -> IP + domain`). | Dedicated MariaDB/host + local SAN leaf auto-pair. |
| **`standalone-node`** | 1 tier `.zip` install per host. | Dedicated MariaDB/host + `AMMONLY-JOIN-v1` pair. |

---

## 2. Production Installation (`./install.sh`)

### A. Interactive Console Wizard (Release `.zip` Package)
```bash
sudo unzip ammonly-v*.zip -d /opt
cd /opt/ammonly
sudo chmod +x install.sh
sudo ./install.sh
```
On a clean Ubuntu 24.04 / Debian 12+ host without PHP CLI, `./install.sh` automatically installs Docker Engine and
launches the 6-step Console Wizard (`topology`, `enabled_tiers`, `domains`, shared or per-node `SSH credentials`,
explicit `TLS mode`, and `Superuser` account with hidden `stty -echo` password entry or auto-generation).

### B. Unattended Declarative Blueprint & Dry-Run Preflight (`--config`)
Copy `config/install.example.json` to `install.config.json` (customize `topology`, `packages.languages`, and `nodes` for
`distributed-ssh`), place secrets in `.secrets.env` (`chmod 600`), validate non-destructively with `--dry-run`, and
execute:
```bash
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --dry-run
sudo ./install.sh --config=install.config.json --secrets=.secrets.env --non-interactive
# Optional explicit one-shot installer removal after verification (retains Updater & DeclarativeSchemaSynchronizer):
sudo php bin/post-install-cleanup.php
```

### C. Explicit Operator TLS Choices (`security.tls.mode`)
1. `letsencrypt` — Host or containerized (`certbot/certbot`) ACME HTTP-01 (`--standalone` or `--webroot`) + auto-renew.
2. `cluster-ca` — Local 4096-bit Ammonly Cluster Root CA (`cluster_ca.key` never leaves the orchestrator) + X.509 SAN
   leaf certificates with constant-time `SHA-256` & SPKI (`CURLOPT_PINNEDPUBLICKEY`) pinning.
3. `custom-pem` — Validated operator-supplied X.509 `fullchain.pem` and `privkey.pem` files.

---

## 3. Standalone Node Pairing, Diagnostics & Two-Way Unpairing

1. **Issue a single-use Join Token** on the remote tier server (`workspace`, `cms`, or custom tier):
   ```bash
   sudo ./install.sh --join-token --tier=workspace --url=https://workspace.company.local
   # or via Yii3 CLI (available even after bin/post-install-cleanup.php):
   php bin/yii cluster:join-token --tier=workspace --url=https://workspace.company.local
   ```
2. **Pair in Panel**: open **`/panel/server/instances`**, click **Pair Remote Tier**, paste `AMMONLY-JOIN-v1:...`,
   verify the `SHA256:...` fingerprint, and confirm (or run
   `AMMONLY_JOIN_TOKEN="AMMONLY-JOIN-v1:..." php bin/yii cluster:pair` on the Panel server).
3. **Inspect Live Cluster Health & TLS Expiry**:
   ```bash
   sudo ./install.sh --status
   php bin/yii cluster:status --json
   ```
4. **Two-Way Unpair**: unpairing a node in `/panel/server/instances` dispatches a signed
   `POST /api/v1/{tier}/cluster/unpair` revocation to the remote node before purging local peer keys.

---

## 4. Scheduled Tasks (CRON), Backups & Signed Updates

### A. Per-Tier CRON Execution
In **Docker** mode, each enabled tier runs in an isolated container (`ammonly_panel`, `ammonly_workspace`,
`ammonly_cms`) with its own `vol_<tier>_storage` volume and `usr_<tier>` database user, paired with a dedicated
`cron_<tier>` sidecar container executing `php bin/cron --tier=<tier>` every 60 seconds (no duplicate host `crontab`
entries are registered for Docker stacks).
In **native** mode (`"runtime": "native"`), run a single `php /opt/ammonly/bin/cron --all` entry (for all enabled tiers)
or `php /opt/ammonly/bin/cron --tier=<tier>` for each enabled tier.

### B. Backups, Declarative Schema Sync & Signed Updates
```bash
# Run an on-demand database backup (or schedule daily via cron, e.g. `0 2 * * *`):
php bin/backup-db

# Reconcile declarative SQL schema & module metadata without losing data:
php bin/yii system:update --check-schema
php bin/yii system:update --fix-schema
php bin/yii system:update --sync-metadata
php bin/clear-cache

# Apply an Ed25519-signed universal release archive sequentially version-by-version starting from 0.1.0+
# (0.0.x previews cannot be upgraded in place; install v0.1.0+ cleanly first):
sudo ./install.sh ammonly-v0.1.1.zip --secrets=.secrets.env --force
AMMONLY_DB_ADMIN_PASS="YourSchemaAdminPass!" php bin/yii system:update ammonly-v0.1.1.zip --force

# When a v{A} -> v{B} step ships a source-version transition hotfix attached to v{A}, apply it before v{B}:
php bin/yii system:update ammonly-hotfix-v{A}-<slug>.zip --force
```
`UpdateManagerService` verifies the Ed25519 package envelope signature (`keyring.json`) and SHA-256 manifest hashes,
creates a pre-update backup in `storage/backups/`, reconciles schema changes declaratively via
`DeclarativeSchemaSynchronizer`, purges any one-shot `extensions/release/transitions/*.php` hooks back to `0` files,
and triggers OPcache reset across active PHP-FPM pools.
