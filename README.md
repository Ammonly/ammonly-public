# Ammonly — One System to Run Your Entire Company

**Replace scattered subscriptions, per-user seat fees, and disconnected tools with one unified business system hosted on
your own server.**

Ammonly brings **CRM & Sales**, **Customer Helpdesk**, **B2B/B2C Online Store**, and **Company Administration**
together in a single, cohesive platform. Start with all workspaces at once — or turn on only what your team needs
today — invite **unlimited employees and external clients** under predictable company-size pricing, and adapt the
system as your business grows.

> [!WARNING]
> **Early Public Preview (`v0.0.24`) — For Testing & Evaluation Only (Not for Live Business Use Yet):**
> We published Ammonly early so business owners, teams, and reviewers can explore the system and share feedback. **Do
> not run live company operations on `v0.0.24` yet** — everyday user workflows and visual details are still being
> refined, and live Polish National e-Invoice System (**KSeF**) submission is intentionally disabled in this preview
> until full statutory compliance is completed in a future milestone. Share ideas in
> **[GitHub Discussions](https://github.com/Ammonly/ammonly-public/discussions)**, report bugs in
> **[GitHub Issues](https://github.com/Ammonly/ammonly-public/issues)**, and report security findings privately to
> **`security@ammonly.com`** ([`SECURITY.md`](SECURITY.md)).

---

## What Business Problems Does Ammonly Solve?

### 1. Stop Paying Extra Every Time Your Team Grows
Most business software charges for every single user seat — penalizing you whenever you hire staff, bring in part-time
collaborators, or give clients portal access. Ammonly uses **flat pricing based solely on overall company size** (`$0`
for personal use, starting at `$19/mo` for micro-businesses), with **unlimited accounts** for employees, operators, and
customers on every plan.

### 2. End the Chaos of Disconnected Software
When sales track deals in one app, accounting issues invoices in another, support answers emails in a third, and your
online store runs on a fourth, teams waste hours copying data and fixing mistakes. In Ammonly, customer records, quotes,
orders, invoices, stock levels, projects, business email, calendars, support tickets, and online orders work natively
together from day one.

### 3. Collaborate Safely with External Clients and Buyers
Giving customers self-service access to support tickets or B2B ordering should never put internal company finances or
private sales notes at risk. Ammonly separates external portals (your **Customer Helpdesk** and **Online Store**) from
internal workspaces (**CRM** and **Management Panel**), ensuring every external client only sees information belonging
to their own organization.

### 4. Adapt Software to Your Process — Not the Other Way Around
Off-the-shelf tools often force your company into rigid templates, while custom software takes months to build. Ammonly
lets you add custom fields, tailor forms, design branded PDF quotes, contracts, and invoices, automate routine team
workflows, adjust terminology to your industry, and even launch new dedicated workspaces (such as a Supplier Portal,
Partner Hub, Warehouse workspace, or HR Portal) as your operations expand. Built-in playbooks ([`AGENTS.md`](AGENTS.md))
also let AI assistants configure modules and templates for you.

### 5. Keep Full Ownership and Control of Your Business Data
Your customer relationships, commercial offers, emails, and financial history stay on servers you choose and control.
There is no forced telemetry, no vendor lock-in, full access to the source code, and 100% ownership of every custom
workflow or extension created for your business.

---

## What Your Company Gets in One Place

You can run all four workspaces together or enable only the ones your company needs right now:

- **CRM & Team Operations** — Manage companies, contacts, leads, sales pipelines, multi-currency quotes, orders,
  invoices, product catalogs, warehouse stock, projects, Kanban boards, and work time — alongside built-in business
  email and phone/desktop calendar & contact sync.
- **Customer Helpdesk** — Offer clients a clean self-service support portal to submit requests and track progress,
  while your team manages response targets (SLAs), service contracts, and billable support time per client
  organization.
- **B2B & B2C Online Store** — Sell products and services online synchronized with live catalog, pricing, and
  inventory; support both retail buyers and B2B company accounts alongside built-in pages for your website and blog.
- **Management Panel** — Manage team roles and permissions, customize forms, fields, workflows, and PDF printouts
  without programming, connect external services only when you choose to, and run backups and updates from one control
  center.

Need more specialized portals later? As your company grows, your team or implementation partner can add dedicated
workspaces — for example for **suppliers**, **dealers and franchisees**, **warehouse or field crews**, or **employee
self-service** — on the exact same foundation.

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

The interactive setup wizard guides you step by step through choosing which workspaces to enable, setting your domain
and HTTPS certificate, and creating your administrator account.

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
- **[`EXTENDING.md`](EXTENDING.md)** — Building custom modules, extensions, and additional business workspaces.
- **[`AGENTS.md`](AGENTS.md)** — Built-in playbooks for customizing Ammonly with AI coding assistants.
- **[`SECURITY.md`](SECURITY.md)** — Security practices and private vulnerability reporting (`security@ammonly.com`).
