<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'doc.busl' =>
        'Business Source License 1.1' . "\n"
        . '' . "\n"
        . 'Licensor: ammonly.com' . "\n"
        . 'Licensed Work: Ammonly' . "\n"
        . 'Additional Use Grant: Production use is permitted free of charge for natural persons (personal, '
        . 'non-commercial use), and requires an active commercial subscription priced strictly per entity size '
        . '(never per user or per seat) for Micro, Small, Medium, and Large entities, in accordance with the '
        . 'definitions and terms in licenses/TERMS.md.' . "\n"
        . 'Change Date: Fourth anniversary of first publication of the specific version' . "\n"
        . 'Change License: GNU General Public License v3.0 or later (see licenses/LICENSE-GPL)' . "\n"
        . '' . "\n"
        . '-- Terms --' . "\n"
        . '' . "\n"
        . 'The Licensor hereby grants you the right to copy, modify, create derivative works, redistribute, and'
        . ' make non-production use of the Licensed Work. The Licensor may make an Additional Use Grant, above,'
        . ' permitting limited production use.' . "\n"
        . '' . "\n"
        . 'Effective on the Change Date, or the fourth anniversary of the first publicly available distribution'
        . ' of a specific version of the Licensed Work under this License, whichever comes first, the Licensor '
        . 'hereby grants you rights under the terms of the Change License, and the rights granted in the '
        . 'paragraph above terminate.' . "\n"
        . '' . "\n"
        . 'If your use of the Licensed Work does not comply with the requirements currently in effect as '
        . 'described in this License, you must purchase a commercial license from the Licensor, its affiliated '
        . 'entities, or authorized resellers, or you must refrain from using the Licensed Work.' . "\n"
        . '' . "\n"
        . 'All copies of the original and modified Licensed Work, and derivative works of the Licensed Work, '
        . 'are subject to this License. This License applies separately to each version of the Licensed Work '
        . 'and the Change Date may vary for each version of the Licensed Work released by the Licensor.' . "\n"
        . '' . "\n"
        . 'You must conspicuously display this License on each original or modified copy of the Licensed Work. '
        . 'If you receive the Licensed Work in original or modified form from a third party, the terms and '
        . 'conditions set forth in this License apply to your use of that work.' . "\n"
        . '' . "\n"
        . 'Any use of the Licensed Work in violation of this License will automatically terminate your rights '
        . 'under this License for the current and all other versions of the Licensed Work.' . "\n"
        . '' . "\n"
        . 'This License does not grant you any right in any trademark or logo of Licensor or its affiliates '
        . '(provided that you may use a trademark or logo of Licensor as expressly required by this License).' . "\n"
        . '' . "\n"
        . 'TO THE EXTENT PERMITTED BY APPLICABLE LAW, THE LICENSED WORK IS PROVIDED ON AN "AS IS" BASIS. '
        . 'LICENSOR HEREBY DISCLAIMS ALL WARRANTIES AND CONDITIONS, EXPRESS OR IMPLIED, INCLUDING (WITHOUT '
        . 'LIMITATION) WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE, NON-INFRINGEMENT, AND '
        . 'TITLE.' . "\n"
        . '' . "\n"
        . 'MariaDB hereby grants you permission to use this License\'s text to license your works, and to refer '
        . 'to it using the trademark "Business Source License", as long as you comply with the covenants '
        . 'MariaDB has made in a letter to the Open Source Initiative (available at mariadb.com).',
    'doc.gpl_summary' =>
        '## Informational Summary of the Change License (GNU GPL v3.0)' . "\n"
        . '* **Automatic 4-Year Open-Source Transition:** On the fourth anniversary of the first publication of'
        . ' a specific Ammonly release (`Change Date`), that release automatically transitions from `BUSL-1.1` '
        . 'to the **GNU General Public License v3.0 or later (`GPL-3.0-or-later`)**.' . "\n"
        . '* **Four Core Freedoms After Change Date:** Once a version reaches its Change Date, any user or '
        . 'entity may run it for any purpose (including commercial Production Use at $0), study and modify its '
        . 'source code, and redistribute original or modified copies under GNU GPL v3.0.' . "\n"
        . '* **Copyleft Reciprocity:** Distributing copies or modified derivatives under GNU GPL v3.0 requires '
        . 'preserving copyright notices, stating modifications, and providing corresponding source code under '
        . 'the same `GPL-3.0` license.' . "\n"
        . '* **Patent & Anti-Tivoization Protections:** GNU GPL v3.0 includes an express patent license from '
        . 'contributors and protects users\' rights to install modified software on consumer hardware.',
    'doc.terms' =>
        '# Ammonly – Commercial & Production Use Terms' . "\n"
        . '' . "\n"
        . 'These Terms (`licenses/TERMS.md`) form an integral part of the licensing conditions for **Ammonly** '
        . '("Licensed Work") governed by the Business Source License 1.1 (`LICENSE`) prior to its Change Date.' . "\n"
        . '' . "\n"
        . '## 1. Personal, Non-Production & Production Use' . "\n"
        . '* **Free Personal Use:** Using the Licensed Work by natural persons exclusively for personal, '
        . 'household, hobby, or educational purposes unrelated to any business, commercial, or professional '
        . 'activity is completely free of charge without time or instance limits.' . "\n"
        . '* **Free Non-Production Use:** Development, learning, evaluation, automated testing, staging or demo'
        . ' environments running on synthetic test data, and preparing custom deployments, plugins, or '
        . 'modifications by external software agencies or freelancers for third-party clients are free of '
        . 'charge for everyone.' . "\n"
        . '* **Production Use:** Any deployment or execution of the Licensed Work (in original or modified '
        . 'form) by a business, organization, or institution that processes real-world business, financial, '
        . 'accounting, inventory, e-commerce, customer, or personal data, or supports ongoing internal or '
        . 'external operations of an entity (including closed LAN, intranet, or VPN deployments). The '
        . 'obligation to hold a valid Production license rests with the **end-entity** using the system in '
        . 'Production.' . "\n"
        . '' . "\n"
        . '## 2. Entity Size Classification & Subscription Pricing' . "\n"
        . 'Production Use subscription pricing is a **flat entity-wide fee** determined solely by the size of '
        . 'the end-entity (modeled on EU Commission Recommendation 2003/361/EC) — **never per user, per seat, '
        . 'or per account**:' . "\n"
        . '' . "\n"
        . '| Tier | Headcount | Annual Turnover OR Balance Sheet | Monthly Fee (Net) | Annual Fee (Net) |' . "\n"
        . '| :--- | :--- | :--- | :--- | :--- |' . "\n"
        . '| **Personal** | Natural person | Personal, non-commercial use only | **Free ($0)** | **Free ($0)** '
        . '|' . "\n"
        . '| **Micro** | Less than 10 persons | Up to EUR 2,000,000 | **$19 / month** | **$190 / year** |' . "\n"
        . '| **Small** | Less than 50 persons | Up to EUR 10,000,000 | **$69 / month** | **$690 / year** |' . "\n"
        . '| **Medium** | Less than 250 persons | Up to EUR 50M turnover / EUR 43M balance | **$249 / month** |'
        . ' **$2,490 / year** |' . "\n"
        . '| **Large** | 250 or more persons | Over EUR 50M turnover AND EUR 43M balance | **$799 / month** | '
        . '**$7,990 / year** |' . "\n"
        . '' . "\n"
        . '**Classification & Pricing Rules:**' . "\n"
        . '1. **Flat Per-Company-Size Fee (Not Per User):** Subscription fees are charged strictly per legal '
        . 'entity according to its overall company size tier above — **not** per user, seat, operator, '
        . 'administrator, or customer account. Adding or removing user accounts inside the Licensed Work never '
        . 'increases or decreases the subscription price.' . "\n"
        . '2. **Thresholds:** To qualify for a given tier, an entity must meet **both** the Headcount limit AND'
        . ' at least one of the financial limits (Annual Turnover or Balance Sheet total, converted at the '
        . 'current exchange rate). Exceeding either pushes the entity into the next tier.' . "\n"
        . '3. **Headcount:** Measures the overall workforce size of the entity — full-time equivalents (FTE) of'
        . ' employees, working owners, and regular B2B contractors or freelancers performing ongoing work for '
        . 'the entity — solely to classify the entity\'s size tier, regardless of how many accounts exist in the'
        . ' software.' . "\n"
        . '4. **Linked & Partner Entities:** If an entity is part of a corporate group, holding, or shares over'
        . ' 25% capital, voting rights, or common control with other entities, the Headcount and financial '
        . 'figures of all linked and partner entities must be aggregated.' . "\n"
        . '5. **Non-Business Entities:** Public institutions, local governments, schools, universities, NGOs, '
        . 'and foundations are classified using the same Headcount limits and their total annual budget in '
        . 'place of Annual Turnover.' . "\n"
        . '6. **Tier Changes:** Entities must verify their tier prior to starting Production Use and within 30 '
        . 'days after the close of each fiscal year (or upon exceeding a threshold), upgrading their '
        . 'subscription from the next billing cycle if applicable.' . "\n"
        . '' . "\n"
        . '## 3. Registration, Advance Billing & Invoicing' . "\n"
        . '* **Registration & 14-Day Payment Window:** The Licensed Work contains no mandatory DRM or '
        . 'telemetry. Regardless of whether payment prompts or notices appear in the user interface (or have '
        . 'been removed), any Micro, Small, Medium, or Large entity engaging in Production Use must register '
        . 'its deployment (or notify the Licensor via **https://ammonly.com** or an authorized partner) no '
        . 'later than on the first day of Production Use, and pay the applicable subscription fee within **14 '
        . 'calendar days** of commencing Production Use.' . "\n"
        . '* **Advance Billing & Taxes:** Subscription fees are billed and payable **in advance** for each '
        . 'monthly or annual billing cycle (counted from the first day of Production Use) and are '
        . 'non-refundable once the billing period begins, except where mandatory law requires otherwise. All '
        . 'prices are listed in USD **net** (exclusive of applicable VAT, GST, or sales taxes). Legal details '
        . 'of the invoicing entity behind `ammonly.com` and payment methods are provided at '
        . 'https://ammonly.com.' . "\n"
        . '' . "\n"
        . '## 4. Scope of Subscription & Full Freedom to Modify' . "\n"
        . '* **Unlimited Users & Accounts:** Every tier (both free and paid) includes **unlimited** internal '
        . 'user accounts, operators, administrators, API tokens, and external customer or portal accounts '
        . 'across all deployed tiers, with zero per-user or per-seat surcharges.' . "\n"
        . '* **Unlimited Instances & Third-Party Hosting / SaaS:** One active subscription covers **unlimited**'
        . ' Production (and backup/failover) instances of the Licensed Work for a single legal entity, whether '
        . 'self-hosted or hosted externally. Hosting providers, cloud operators, IT agencies, and SaaS '
        . 'providers may freely host, manage, or offer the Licensed Work as a hosted or SaaS service to third '
        . 'parties **without** requiring any separate partnership agreement with `ammonly.com` — provided that '
        . '**each distinct end-entity** engaging in Production Use is registered at **https://ammonly.com** and'
        . ' covered by its own active Production subscription (paid according to that end-entity\'s size tier '
        . 'directly to `ammonly.com` or through an authorized partner).' . "\n"
        . '* **Unrestricted Code Modification:** Users (both free and paid) may freely modify any part of the '
        . 'source code, including removing UI footers, statistics, notices, or rebuilding core modules.' . "\n"
        . '* **Ownership of Modifications:** You (or your software agency) retain 100% copyright to your custom'
        . ' code, plugins, and modifications, with no obligation to publish or share them prior to the Change '
        . 'Date.' . "\n"
        . '* **Required Files:** Your sole obligation when copying, modifying, or deploying the software is to '
        . 'keep `LICENSE` in the root directory along with the `licenses/` directory (`licenses/TERMS.md` and '
        . '`licenses/LICENSE-GPL`) intact.' . "\n"
        . '' . "\n"
        . '## 5. Updates, Basic Support (GitHub Issues) & Optional Commercial SLA' . "\n"
        . '* **Standard Update Packages (Public Repository):** Throughout an active Production Use '
        . 'subscription, the Licensor provides access to standard update packages, bug fixes, and security '
        . 'patches published via the official public repository.' . "\n"
        . '* **Basic Support via GitHub Issues:** An active Production Use subscription includes basic '
        . 'technical support delivered exclusively through **GitHub Issues** in the official public repository '
        . '— covering verification of reproducible software defects and standard release/update questions on a '
        . 'reasonable-efforts basis (without guaranteed response or resolution times).' . "\n"
        . '* **Clean, Unmodified Core Scope:** Basic Support and standard update compatibility apply **strictly'
        . ' to the clean, unmodified official version** of the Licensed Work. If the Licensee (or a third '
        . 'party) modifies source code, alters database schemas, or installs custom extensions, the Licensor '
        . 'has no obligation under Basic Support to diagnose, debug, or repair defects, regressions, conflicts,'
        . ' or outages resulting from such modifications.' . "\n"
        . '* **Optional Paid Support, Custom Code Assistance & SLA:** Dedicated helpdesk channels, guaranteed '
        . 'service-level agreements (**SLA**), custom implementations, server/hosting administration, and '
        . 'technical support or repair for user-modified deployments are not included in the standard '
        . 'subscription and may be purchased separately under an individual agreement via '
        . '**https://ammonly.com** (or an authorized partner).' . "\n"
        . '' . "\n"
        . '## 6. Grace Period, Unlicensed Use & Subscription Expiry' . "\n"
        . '* In case of a delayed renewal payment, a **14-day grace period** applies before Production Use '
        . 'rights are suspended.' . "\n"
        . '* Upon cancellation or expiry of a subscription without renewal, the right to Production Use '
        . 'terminates until the subscription is renewed or the specific version reaches its Change Date (4 '
        . 'years from publication, transitioning to GNU GPL v3.0). The user retains full ownership of their '
        . 'database contents and the right to export all data.' . "\n"
        . '* **Unlicensed Use & License Reinstatement:** Commencing or continuing Production Use without timely'
        . ' registration and payment (or under an under-reported entity tier) automatically terminates license '
        . 'rights under `LICENSE`. Amicable reinstatement of Production Use rights requires full retroactive '
        . 'payment of all unpaid subscription fees calculated from the first day of actual Production Use plus '
        . 'statutory late-payment interest for commercial transactions, without prejudice to further statutory '
        . 'copyright infringement remedies.' . "\n"
        . '' . "\n"
        . '## 7. Trademarks, Warranties, Liability & Governing Law' . "\n"
        . '* **Trademark:** Neither `LICENSE` nor `licenses/TERMS.md` grants rights to use the **Ammonly** '
        . 'name, brand, or logos to endorse or market modified forks or third-party services as official '
        . 'Ammonly products.' . "\n"
        . '* **Exclusion of Statutory Warranty & Custom Modifications:** The Licensed Work is provided strictly'
        . ' "AS IS" without any express or implied warranties. In business-to-business (B2B) relations, all '
        . 'statutory warranty for physical and legal defects (pursuant to Article 558 Section 1 of the Polish '
        . 'Civil Code) is excluded in full. The Licensor bears no responsibility for defects, downtime, data '
        . 'loss, or security issues resulting from source code modifications, third-party plugins, or custom '
        . 'deployments performed by the Licensee or third parties.' . "\n"
        . '* **Limitation of Liability:** To the maximum extent permitted by law, the total aggregate liability'
        . ' of the Licensor (`ammonly.com`) arising out of or related to commercial Production Use shall not '
        . 'exceed the total subscription fees paid by the Licensee during the twelve (12) months preceding the '
        . 'claim (or $0 for free tiers).' . "\n"
        . '* **Governing Law:** These Terms are governed by the laws of Poland. Any disputes shall be resolved '
        . 'by the court having jurisdiction over the registered seat of the owner of `ammonly.com`.',
    'ui.binding_badge' => 'Official & Binding',
    'ui.copied_toast' => 'License text copied to clipboard.',
    'ui.copyright_holder_label' => 'Copyright Holder',
    'ui.copy_active_btn' => 'Copy active text',
    'ui.copy_failed_toast' => 'Failed to copy license text to clipboard.',
    'ui.footer_summary' => 'Official software licensing documentation for Ammonly Platform',
    'ui.gpl_fsf_notice_body' =>
        'The Free Software Foundation (FSF) does not approve translations of the GNU General Public License '
        . 'v3.0 as legally binding. Below is an unofficial informational summary of how the Change License '
        . 'operates, followed by the verbatim official English GNU GPL v3.0 text (licenses/LICENSE-GPL).',
    'ui.gpl_fsf_notice_title' => 'Official FSF Rule on GNU GPL v3.0 Translations',
    'ui.gpl_verbatim_heading' => 'Official Verbatim GNU General Public License v3.0 (English — Binding)',
    'ui.license_type_label' => 'License Model',
    'ui.official_alert_body' =>
        'You are viewing the canonical, legally binding English license documents distributed with this '
        . 'version of Ammonly (LICENSE, licenses/TERMS.md, licenses/LICENSE-GPL).',
    'ui.official_alert_title' => 'Official Legally Binding License (English — EN)',
    'ui.official_en_switch' => 'Official License (EN)',
    'ui.page_title' => 'License',
    'ui.software_label' => 'Software',
    'ui.source_files_label' => 'Repository License Files',
    'ui.switch_to_official_cta' => 'View official English version (EN)',
    'ui.system_license_heading' => 'System License',
    'ui.tab_busl' => '1. Primary License (BUSL-1.1)',
    'ui.tab_gpl' => '3. Change License (GNU GPL v3.0)',
    'ui.tab_terms' => '2. Commercial & Production Terms',
    'ui.unofficial_alert_body' =>
        'This Polish translation is provided strictly as a non-binding informational convenience inside the '
        . 'application. The sole official and legally binding license of Ammonly is the original English '
        . 'version (LICENSE, licenses/TERMS.md, licenses/LICENSE-GPL). In case of any discrepancy or legal '
        . 'interpretation, the English version prevails exclusively.',
    'ui.unofficial_alert_title' => 'Unofficial Informational Translation — Official License Is in English (EN)',
    'ui.unofficial_badge' => 'Unofficial',
    'ui.unofficial_pl_switch' => 'Polish Translation (Unofficial)',
];
