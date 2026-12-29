# Ammonly — One System to Run Your Entire Company

**Replace scattered subscriptions, per-user seat fees, and disconnected tools with one unified business system hosted on
your own server.**

Ammonly brings **Workspace** (CRM, sales, accounting, projects, support desk, calendar & webmail), **CMS & E-Commerce**
(public website, blog, forms, B2B/B2C online store & customer account), and **Management Panel** (company control
plane, permissions, workflows & updates) together in a single, cohesive 3-tier platform. Start with all tiers at once —
or turn on only what your team needs today — invite **unlimited employees and external clients** under predictable
company-size pricing, and adapt the system as your business grows.

> [!WARNING]
> **Early Public Preview (`v0.1.0`) — For Testing & Evaluation Only (Not for Live Business Use Yet):**
> We published Ammonly early so business owners, teams, and reviewers can explore the system and share feedback. **Do
> not run live company operations on `v0.1.0` yet** — everyday user workflows and visual details are still being
> refined, and live Polish National e-Invoice System (**KSeF**) submission is intentionally disabled in this preview
> until full statutory compliance is completed in a future milestone. Share ideas in
> **[GitHub Discussions](https://github.com/Ammonly/ammonly-public/discussions)**, report bugs in
> **[GitHub Issues](https://github.com/Ammonly/ammonly-public/issues)**, and report security findings privately to
> **`security@ammonly.com`** ([`SECURITY.md`](SECURITY.md)).
>
> **No Migration Path from `0.0.x` (`<= v0.0.24`) — Clean Fresh Installation Required:**
> Release `v0.1.0` consolidates Ammonly onto a unified 3-tier schema (`panel` `t1_`, `workspace` `t2_`, `cms` `t3_`),
> declarative `config/tiers.php` registry, and 3-level module packs. **In-place upgrades from `0.0.x` preview builds are
> not supported and are cryptographically blocked by the updater (`min_upgrade_version: "0.1.0"`).** Existing `0.0.x`
> test installations must install `v0.1.0` from scratch on a clean database and directory.

---

## What Business Problems Does Ammonly Solve?

### 1. Stop Paying Extra Every Time Your Team Grows
Most business software charges for every single user seat — penalizing you whenever you hire staff, bring in part-time
collaborators, or give clients account access. Ammonly uses **flat pricing based solely on overall company size** (`$0`
for personal use, starting at `$19/mo` for micro-businesses), with **unlimited accounts** for employees, operators, and
customers on every plan.

### 2. End the Chaos of Disconnected Software
When sales track deals in one app, accounting issues invoices in another, support answers emails in a third, and your
website and online store run on a fourth, teams waste hours copying data and fixing mistakes. In Ammonly, customer
records, quotes, orders, invoices, document line items, projects, business email, calendars, support tickets, CMS
pages, and online orders work natively together from day one.

### 3. Collaborate Safely with External Visitors and Buyers
Exposing public forms, knowledge articles, or B2B/B2C online ordering should never put internal company finances or
private sales notes at risk. Ammonly isolates your public-facing **CMS & E-Commerce** tier (`cms`) from your internal
**Workspace** (`workspace`) and **Management Panel** (`panel`), synchronizing only approved catalog items and orders
through audited control-plane workflows.

### 4. Adapt Software to Your Process — Not the Other Way Around
Off-the-shelf tools often force your company into rigid templates, while custom software takes months to build. Ammonly
lets you add custom fields, tailor forms, design branded PDF quotes, contracts, and invoices, automate routine team
workflows, adjust terminology to your industry, and even launch dedicated custom tiers (such as a Client Collaboration
Portal, Supplier Hub, Partner Portal, or Field Crew tier) as your operations expand. Built-in playbooks
([`AGENTS.md`](AGENTS.md)) also let AI assistants configure modules and templates for you.

### 5. Keep Full Ownership and Control of Your Business Data
Your customer relationships, commercial offers, emails, and financial history stay on servers you choose and control.
There is no forced telemetry, no vendor lock-in, full access to the source code, and 100% ownership of every custom
workflow or extension created for your business.

---

## What Your Company Gets in One Place

You can run all three built-in tiers together or enable only the ones your company needs right now:

- **Workspace (`/workspace`)** — Manage companies, contacts, leads, sales pipelines, multi-currency quotes, orders,
  invoices, document line items, product and service catalogs, projects, Kanban boards, support tickets, service
  contracts, SLAs, knowledge base, and work time — alongside built-in business webmail and CalDAV/CardDAV sync.
- **CMS & E-Commerce (`/cms`)** — Publish your company website, landing pages, blog, and lead forms, and sell products
  and services online synchronized with live catalog and pricing; support both retail buyers and B2B company accounts
  with self-service order, invoice, and return tracking.
- **Management Panel (`/panel`)** — Manage team roles and permissions, customize forms, fields, workflows, and PDF
  printouts without programming, connect external services only when you choose to, and run cluster pairing, backups,
  and signed updates from one control center.

Need specialized external portals later? As your company grows, your team or implementation partner can add dedicated
custom tiers — for example for **client collaboration**, **suppliers**, **dealers and franchisees**, or **employee
self-service** — on the exact same multi-tier foundation.

---

## How to Get Started

To try Ammonly, you only need either:
- a clean **Linux server / VPS** (**Ubuntu 24.04 LTS** or **Debian 12+**, recommended `2 vCPU`, `4 GB RAM`, and
  `10 GB SSD` free space — the installer sets up all required server components automatically), or
- a **Windows 10 / 11** computer (using WSL 2) for local evaluation.

### Option A: Install on a Linux Server or VPS
Download the latest `ammonly-v*.zip` release package from
**[GitHub Releases](https://github.com/Ammonly/ammonly-public/releases)**, unpack it, and start the guided installer:

```bash
sudo unzip ammonly-v*.zip -d /opt && cd /opt/ammonly
sudo chmod +x install.sh && sudo ./install.sh
```

The interactive setup wizard guides you step by step through choosing which tiers to enable, setting your domain and
HTTPS certificate, and creating your administrator account.

### Option B: Try Locally on Windows 10 / 11
Open **PowerShell as Administrator** to enable Ubuntu on Windows (restart if prompted), then unpack the release archive
and launch the guided installer:

```powershell
wsl --install -d Ubuntu-24.04
wsl -d Ubuntu-24.04 -- bash -lc "sudo unzip ammonly-v*.zip -d /opt && cd /opt/ammonly && sudo bash ./install.sh"
```

---

## Pricing & Licensing

Ammonly is published under the **[Business Source License 1.1 (`BUSL-1.1`)](LICENSE)** with transparent terms in
**[`licenses/TERMS.md`](licenses/TERMS.md)** and an automatic open-source transition to
**[`GNU GPL v3.0`](licenses/LICENSE-GPL)**:

- **Free (`$0`) Evaluation, Implementation & Personal Use**: Free for testing, development, staging, agency or
  freelancer implementation work for clients, and personal non-commercial use.
- **Predictable Commercial Plans (Unlimited Users on Every Tier)**:
  - **Micro** (`< 10` staff, `<= EUR 2M` turnover/balance): **`$19/mo`** or **`$190/yr`**
  - **Small** (`< 50` staff, `<= EUR 10M`): **`$69/mo`** or **`$690/yr`**
  - **Medium** (`< 250` staff, `<= EUR 50M` turnover / `EUR 43M` balance): **`$249/mo`** or **`$2,490/yr`**
  - **Large** (`>= 250` staff): **`$799/mo`** or **`$7,990/yr`**
  - Commercial subscriptions cover **unlimited employees, operators, and external customer accounts** across internal
    company instances and are available at **https://ammonly.com**.
- **Open-Source Guarantee**: Four years after each version is published, that version automatically transitions to the
  **GNU General Public License v3.0 or later**.

---

## Further Guides for IT Teams & Implementers

- **[`DEPLOYMENT.md`](DEPLOYMENT.md)** — Automated setups, multi-server deployments, backups, and system updates.
- **[`EXTENDING.md`](EXTENDING.md)** — Building custom modules, extensions, and additional business tiers.
- **[`AGENTS.md`](AGENTS.md)** — Built-in playbooks for customizing Ammonly with AI coding assistants.
- **[`SECURITY.md`](SECURITY.md)** — Security practices and private vulnerability reporting (`security@ammonly.com`).
