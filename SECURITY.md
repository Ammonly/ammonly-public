# Security Policy

At Ammonly, the security, integrity, and confidentiality of customer data and cloud infrastructure are paramount.
We appreciate the efforts of security researchers and our community in helping us keep Ammonly safe and resilient.
This document outlines our vulnerability disclosure policy and reporting procedures.

---

## Supported Versions & Preview Scope

The `0.0.x` series is an **early public preview** published specifically for **sandbox testing, architectural review,
and external security auditing** (**not yet intended for live production environments**). We actively invite security
researchers and engineers to inspect tier isolation (`p_`/`h_`/`c_`/`s_`), `PermissionGuard` CBAC/BOLA enforcement,
centralized DTO validation, `./install.sh` cluster pairing, and the `Ed25519`-signed updater.

| Version   | Supported          | Release Stage & Security Updates                         |
| :---      | :---               | :---                                                     |
| `0.0.x`   | :white_check_mark: | Early Testing Preview (active fixes & Ed25519 packages)  |
| `main`    | :white_check_mark: | Active preview development & security hardening          |

---

## Reporting a Vulnerability

> [!IMPORTANT]
> **DO NOT** create public GitHub issues, pull requests, or public discussions for suspected security vulnerabilities.
> Public disclosure exposes user instances to exploitation before a verified patch is available.

Please report all security vulnerabilities directly to our dedicated security team:

- **Security Email**: **`security@ammonly.com`**
- **Alternative**: GitHub Security Advisories / Private Vulnerability Reporting (where enabled).

### Information to Include in Your Report

To help us investigate, triage, and resolve your report as quickly as possible, please include:
1. **Target Component**: Affected module, API endpoint, controller, or CLI script (e.g. `/api/v1/users`).
2. **Vulnerability Type**: OWASP classification (e.g. SQL Injection, IDOR, SSRF, XSS, CSRF bypass).
3. **Severity & Impact**: Estimated severity (CVSS score or impact on confidentiality, integrity, availability).
4. **Steps to Reproduce**: Detailed, step-by-step instructions or cURL commands to reproduce the issue reliably.
5. **Proof of Concept (PoC)**: Minimal non-destructive code, exploit script, or request/response payloads.
6. **Remediation Suggestions**: Recommended code fix or architectural mitigation, if identified.

---

## Response Timeline & SLA Commitments

Our Incident Response and Security Operations Team adheres to the following response timeline:

- **Initial Acknowledgment**: Within **24 hours** of receipt of your report.
- **Triage & Validation**: Within **48 hours**, confirming vulnerability presence, scope, and severity rating.
- **Status Updates**: Progress updates provided at least every **72 hours** while remediation is underway.
- **Remediation & Patch**: Target release within **7 business days** for Critical/High severity vulnerabilities,
  and within **30 days** for Medium/Low issues.
- **Public Disclosure**: Coordinated disclosure after patches are deployed and applied across production environments.

---

## Responsible Disclosure & Researcher Safe Harbor

We consider security research conducted under this policy to be authorized and protected under Safe Harbor:

- **No Legal Action**: Ammonly will not initiate legal action against researchers who discover and report
  vulnerabilities in good faith, following this policy.
- **Privacy & Destruction**: Researchers must not access, modify, download, or exfiltrate customer or tenant data.
  Any data inadvertently accessed during research must be purged immediately upon report submission.
- **No Denial of Service**: Automated volumetric fuzzing, brute-forcing, physical attacks, and social engineering
  (phishing) against Ammonly staff, infrastructure, or third-party providers are strictly prohibited.
- **Coordinated Disclosure**: Please give our engineering team reasonable time to validate and release a fix before
  disclosing any details publicly.

---

## Security Architecture & Defenses

Ammonly employs defense-in-depth architectural practices:
- **AES-256-GCM AEAD Encryption**: Authenticated encryption for sensitive credentials and tokens (`app.key`).
- **Strict Content-Security-Policy**: Enterprise A+ CSP headers, preventing unauthorized script execution.
- **Universal CSRF Engine**: Mandatory CSRF tokens for all state-mutating requests across REST and HTMX interactions.
- **Ed25519 Signed Releases**: Detached archive envelopes and `manifest.json` SHA-256 digests verified against
  `config/updater/keyring.json` with atomic file and database rollback.
- **Automated Scanning**: Continuous code analysis via SonarQube, CodeQL, and weekly Dependabot dependency checks.

Thank you for helping us maintain the highest standards of security across the Ammonly ecosystem!
