# Ammonly – Commercial & Production Use Terms

These Terms (`licenses/TERMS.md`) form an integral part of the licensing conditions for **Ammonly** ("Licensed Work")
governed by the Business Source License 1.1 (`LICENSE`) prior to its Change Date.

## 1. Personal, Non-Production & Production Use
* **Free Personal Use:** Using the Licensed Work by natural persons exclusively for personal, household, hobby, or
  educational purposes unrelated to any business, commercial, or professional activity is completely free of charge
  without time or instance limits.
* **Free Non-Production Use:** Development, learning, evaluation, automated testing, staging or demo environments
  running on synthetic test data, and preparing custom deployments, plugins, or modifications by external software
  agencies or freelancers for third-party clients are free of charge for everyone.
* **Production Use:** Any deployment or execution of the Licensed Work (in original or modified form) by a business,
  organization, or institution that processes real-world business, financial, accounting, inventory, e-commerce,
  customer, or personal data, or supports ongoing internal or external operations of an entity (including closed LAN,
  intranet, or VPN deployments). The obligation to hold a valid Production license rests with the **end-entity** using
  the system in Production.

## 2. Entity Size Classification & Subscription Pricing
Production Use subscription pricing is a **flat entity-wide fee** determined solely by the size of the end-entity
(modeled on EU Commission Recommendation 2003/361/EC) — **never per user, per seat, or per account**:

| Tier | Headcount | Annual Turnover OR Balance Sheet | Monthly Fee (Net) | Annual Fee (Net) |
| :--- | :--- | :--- | :--- | :--- |
| **Personal** | Natural person | Personal, non-commercial use only | **Free ($0)** | **Free ($0)** |
| **Micro** | Less than 10 persons | Up to EUR 2,000,000 | **$19 / month** | **$190 / year** |
| **Small** | Less than 50 persons | Up to EUR 10,000,000 | **$69 / month** | **$690 / year** |
| **Medium** | Less than 250 persons | Up to EUR 50M turnover / EUR 43M balance | **$249 / month** | **$2,490 / year** |
| **Large** | 250 or more persons | Over EUR 50M turnover AND EUR 43M balance | **$799 / month** | **$7,990 / year** |

**Classification & Pricing Rules:**
1. **Flat Per-Company-Size Fee (Not Per User):** Subscription fees are charged strictly per legal entity according to
   its overall company size tier above — **not** per user, seat, operator, administrator, or customer account. Adding
   or removing user accounts inside the Licensed Work never increases or decreases the subscription price.
2. **Thresholds:** To qualify for a given tier, an entity must meet **both** the Headcount limit AND at least one of the
   financial limits (Annual Turnover or Balance Sheet total, converted at the current exchange rate). Exceeding either
   pushes the entity into the next tier.
3. **Headcount:** Measures the overall workforce size of the entity — full-time equivalents (FTE) of employees, working
   owners, and regular B2B contractors or freelancers performing ongoing work for the entity — solely to classify the
   entity's size tier, regardless of how many accounts exist in the software.
4. **Linked & Partner Entities:** If an entity is part of a corporate group, holding, or shares over 25% capital, voting
   rights, or common control with other entities, the Headcount and financial figures of all linked and partner entities
   must be aggregated.
5. **Non-Business Entities:** Public institutions, local governments, schools, universities, NGOs, and foundations are
   classified using the same Headcount limits and their total annual budget in place of Annual Turnover.
6. **Tier Changes:** Entities must verify their tier prior to starting Production Use and within 30 days after the close
   of each fiscal year (or upon exceeding a threshold), upgrading their subscription from the next billing cycle if
   applicable.

## 3. Registration, Advance Billing & Invoicing
* **Registration & 14-Day Payment Window:** The Licensed Work contains no mandatory DRM or telemetry. Regardless of
  whether payment prompts or notices appear in the user interface (or have been removed), any Micro, Small, Medium, or
  Large entity engaging in Production Use must register its deployment (or notify the Licensor via
  **https://ammonly.com** or an authorized partner) no later than on the first day of Production Use, and pay the
  applicable subscription fee within **14 calendar days** of commencing Production Use.
* **Advance Billing & Taxes:** Subscription fees are billed and payable **in advance** for each monthly or annual
  billing cycle (counted from the first day of Production Use) and are non-refundable once the billing period begins,
  except where mandatory law requires otherwise. All prices are listed in USD **net** (exclusive of applicable VAT, GST,
  or sales taxes). Legal details of the invoicing entity behind `ammonly.com` and payment methods are provided at
  https://ammonly.com.

## 4. Scope of Subscription & Full Freedom to Modify
* **Unlimited Users & Accounts:** Every tier (both free and paid) includes **unlimited** internal user accounts,
  operators, administrators, API tokens, and external customer or portal accounts across all deployed tiers, with zero
  per-user or per-seat surcharges.
* **Unlimited Instances & Third-Party Hosting / SaaS:** One active subscription covers **unlimited** Production (and
  backup/failover) instances of the Licensed Work for a single legal entity, whether self-hosted or hosted externally.
  Hosting providers, cloud operators, IT agencies, and SaaS providers may freely host, manage, or offer the Licensed
  Work as a hosted or SaaS service to third parties **without** requiring any separate partnership agreement with
  `ammonly.com` — provided that **each distinct end-entity** engaging in Production Use is registered at
  **https://ammonly.com** and covered by its own active Production subscription (paid according to that end-entity's
  size tier directly to `ammonly.com` or through an authorized partner).
* **Unrestricted Code Modification:** Users (both free and paid) may freely modify any part of the source code,
  including removing UI footers, statistics, notices, or rebuilding core modules.
* **Ownership of Modifications:** You (or your software agency) retain 100% copyright to your custom code, plugins, and
  modifications, with no obligation to publish or share them prior to the Change Date.
* **Required Files:** Your sole obligation when copying, modifying, or deploying the software is to keep `LICENSE` in
  the root directory along with the `licenses/` directory (`licenses/TERMS.md` and `licenses/LICENSE-GPL`) intact.

## 5. Updates, Basic Support (GitHub Issues) & Optional Commercial SLA
* **Standard Update Packages (Public Repository):** Throughout an active Production Use subscription, the Licensor
  provides access to standard update packages, bug fixes, and security patches published via the official public
  repository.
* **Basic Support via GitHub Issues:** An active Production Use subscription includes basic technical support delivered
  exclusively through **GitHub Issues** in the official public repository — covering verification of reproducible
  software defects and standard release/update questions on a reasonable-efforts basis (without guaranteed response or
  resolution times).
* **Clean, Unmodified Core Scope:** Basic Support and standard update compatibility apply **strictly to the clean,
  unmodified official version** of the Licensed Work. If the Licensee (or a third party) modifies source code, alters
  database schemas, or installs custom extensions, the Licensor has no obligation under Basic Support to diagnose,
  debug, or repair defects, regressions, conflicts, or outages resulting from such modifications.
* **Optional Paid Support, Custom Code Assistance & SLA:** Dedicated helpdesk channels, guaranteed service-level
  agreements (**SLA**), custom implementations, server/hosting administration, and technical support or repair for
  user-modified deployments are not included in the standard subscription and may be purchased separately under an
  individual agreement via **https://ammonly.com** (or an authorized partner).

## 6. Grace Period, Unlicensed Use & Subscription Expiry
* In case of a delayed renewal payment, a **14-day grace period** applies before Production Use rights are suspended.
* Upon cancellation or expiry of a subscription without renewal, the right to Production Use terminates until the
  subscription is renewed or the specific version reaches its Change Date (4 years from publication, transitioning to
  GNU GPL v3.0). The user retains full ownership of their database contents and the right to export all data.
* **Unlicensed Use & License Reinstatement:** Commencing or continuing Production Use without timely registration and
  payment (or under an under-reported entity tier) automatically terminates license rights under `LICENSE`. Amicable
  reinstatement of Production Use rights requires full retroactive payment of all unpaid subscription fees calculated
  from the first day of actual Production Use plus statutory late-payment interest for commercial transactions, without
  prejudice to further statutory copyright infringement remedies.

## 7. Trademarks, Warranties, Liability & Governing Law
* **Trademark:** Neither `LICENSE` nor `licenses/TERMS.md` grants rights to use the **Ammonly** name, brand, or logos to
  endorse or market modified forks or third-party services as official Ammonly products.
* **Exclusion of Statutory Warranty & Custom Modifications:** The Licensed Work is provided strictly "AS IS" without any
  express or implied warranties. In business-to-business (B2B) relations, all statutory warranty for physical and legal
  defects (pursuant to Article 558 Section 1 of the Polish Civil Code) is excluded in full. The Licensor bears no
  responsibility for defects, downtime, data loss, or security issues resulting from source code modifications,
  third-party plugins, or custom deployments performed by the Licensee or third parties.
* **Limitation of Liability:** To the maximum extent permitted by law, the total aggregate liability of the Licensor
  (`ammonly.com`) arising out of or related to commercial Production Use shall not exceed the total subscription fees
  paid by the Licensee during the twelve (12) months preceding the claim (or $0 for free tiers).
* **Governing Law:** These Terms are governed by the laws of Poland. Any disputes shall be resolved by the court having
  jurisdiction over the registered seat of the owner of `ammonly.com`.
