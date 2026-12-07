# Getting Support & Community Resources

Welcome to the **Ammonly** community! To keep issue tracking fast, actionable, and signal-rich for everyone, please use
the channel below that matches your need.

---

## 1. Community Q&A, Self-Hosting & Customization Help

For installation questions, Docker/Nginx/TLS setup, cluster node pairing (`AMMONLY-JOIN-v1`), custom module design in
the `>= 10000` ID range, or AI Builder Playbook usage:

- **GitHub Discussions — Q&A**:
  [Ask a question in Q&A](https://github.com/Ammonly/ammonly-public/discussions/categories/q-a)
- **GitHub Discussions — Ideas & Verticals**:
  [Share feature ideas & industry scenarios](https://github.com/Ammonly/ammonly-public/discussions/categories/ideas)
- **GitHub Discussions — Show and Tell**:
  [Showcase custom modules, tiers & themes](https://github.com/Ammonly/ammonly-public/discussions/categories/show-and-tell)

### Quick Diagnostic Commands Before Asking
Run these commands on your server (and **redact all domains, IPs, passwords, and tokens** before sharing output):

```bash
php bin/install --status
php bin/yii cluster:status
php bin/yii system:update --check-schema
```

---

## 2. Documentation & AI Builder Playbooks

Before opening a thread, check the built-in guides included in every Ammonly distribution:

- **[`README.md`](README.md)** — Architecture overview, 4 built-in tiers + custom tiers, system requirements, and quick
  start.
- **[`DEPLOYMENT.md`](DEPLOYMENT.md)** — Single-server, `distributed-ssh`, and `standalone-node` topologies, TLS modes,
  CRON jobs, backups, and `Ed25519`-signed updates.
- **[`AGENTS.md`](AGENTS.md) & `.agents/skills/*/SKILL.md`** — 10 step-by-step playbooks for adding modules, UIType
  fields, CBAC profiles, cross-tier sync rules, DAG workflows, PDF/email templates, storefront layouts, and APIs.
- **Live Compiled OpenAPI 3.1 (`/api/v1/{tier}/openapi.json`)** — Dynamic per-tier and per-actor REST API contract
  compiled from active modules, fields, and `ApiMethodCatalog` across `/panel`, `/helpdesk`, `/crm`, and `/shop`.

---

## 3. Reporting Bugs & Basic Subscription Support (GitHub Issues)

Use **[GitHub Issues](https://github.com/Ammonly/ammonly-public/issues/new/choose)** strictly for:
- Reproducible software defects in the clean, unmodified core platform,
- Concrete documentation or OpenAPI specification inaccuracies,
- Scoped architectural design discussions and focused feature proposals.

Per [`licenses/TERMS.md`](licenses/TERMS.md), active commercial Production Use subscriptions include basic defect
verification and standard release/update guidance via GitHub Issues on a reasonable-efforts basis for the **clean,
unmodified official release**. Issues caused by custom source modifications, altered core schemas, or third-party
extensions belong in [GitHub Discussions](https://github.com/Ammonly/ammonly-public/discussions) or under a commercial
support agreement.

---

## 4. Security Vulnerabilities (Private Disclosure Only)

> [!IMPORTANT]
> **Never** report suspected security vulnerabilities in public Issues, Discussions, or Pull Requests.

- Submit a private report via **[GitHub Security Advisories](https://github.com/Ammonly/ammonly-public/security/advisories/new)**, or
- Email **`security@ammonly.com`** directly following [`SECURITY.md`](SECURITY.md).

---

## 5. Commercial Subscriptions, Dedicated SLA & Enterprise Consulting

For Production Use entity registration, commercial subscriptions (flat per-company-size pricing with unlimited users),
dedicated helpdesk SLA, custom vertical implementations, or managed cluster deployments, visit
**[https://ammonly.com](https://ammonly.com)**.
