# OAC Commerce development status

**15 December 2026 · Phase 1 local PHP checks passed · WordPress acceptance pending**

At discovery, read all 12 sections of `../../START.md` in the shared workspace. That brief sits outside both repositories. This review covered local files and Git metadata only. No code, deployment, remote API calls, payments, workflow changes or settings changes. No runtime tests performed.

## Workspace evidence at discovery

- The parent directory contains two independent repositories. Before this report, `oac-commerce` had only Git metadata, on `main` with no commits. This document lives in the plugin repository so it can travel with future work.
- `oac-theme` is on `main` at `a9c3ba1`, matching the local reference for `origin/main`. Git reported no theme changes. Inspection used per-command directory trust because the sandbox account differs from the owner. Git could not read the user's global ignore file. No global configuration changed.
- Theme 1.1.0 declares WordPress 6.3+ and PHP 7.4+. These are theme minimums. Confirm actual staging versions before setting plugin requirements. PHP 8.2 is historical.
- No WordPress installation, database configuration, plugin test suite, dependency manifests or test runner found in the workspace. PHP, Composer, PHPUnit, WP-CLI, Node and npm were unavailable on the current PATH. PHP is needed for lint and a WordPress test environment for activation. Composer and Node are optional unless selected for tooling.

## Architecture and integration boundaries

| Area | Local observation | Proposed handling |
| --- | --- | --- |
| Course content | Theme `inc/courses.php` registers `course`, the `courses` route, categories and ACF fields. Field reads return null without ACF. | Keep editorial content in WordPress. Avoid registering a competing post type or route. Use explicit optional post-to-course mappings and independent plugin views. |
| Prices and links | `single-course.php` prints a manual price and two enrolment links. `template-parts/sections/home/courses.php` also reads the link. The course importer initializes price and link to empty for new posts. Current database values are unknown. | Audit populated fields before switching entry points. A direct link could bypass verification. Use GHL prices for commerce and obtain approval for any future content or template integration. |
| Loading | Theme `functions.php` directly loads two importers. The contact template embeds a LeadConnector form. | Install commerce separately with namespaced classes, scoped assets and WordPress APIs. No theme, ACF, LeadConnector plugin or WooCommerce dependency. |
| Payment | `templates/template-thank-you.php` provides conditional confirmation text. | Keep native GHL checkout, Razorpay, orders, transactions, CRM and LMS. Never grant access based on a page visit or browser callback. |

WordPress will present the catalogue, hold the server-side cart, verify students and validate eligibility. Each course has quantity one. GHL payment product, price, LMS product and offer IDs have separate roles. Only explicitly mapped courses may be sold. No direct gateway calls, invoice workaround or per-course checkout forms.

## Prior evidence recorded in START.md

These are historical observations from the brief. No current API contract or remote environment was independently checked in this review.

| Previously observed | Still to prove |
| --- | --- |
| The test store listed four digital products. Product, price and LMS offer reads worked. Section 4 records the four ID mappings. | Current prices, active status, staging permissions, WordPress post mappings and a fifth course. Only the Master CRM course value is confirmed. Offer metadata did not establish expiry or payment mapping. |
| Checkout preview accepted replaced browser storage for Master, Predictive and both. The combined summary was ₹25,498. URL cleanup worked. | Published origin and storage key, stale cart recovery, final charged amount, order lines and identity binding. The storage format and internal summary calls are undocumented dependencies. |
| Location, contact lookup/detail, schema, associations, related records and LMS enrolment reads worked. CRM record creation, association, multiple-record retrieval and test cleanup were exercised. The money field accepted currency value `default`. | Recheck schema, permissions, endpoint versions and pagination. LMS enrolment reads lack active status and expiry. Reconcile differences with CRM records and manual changes. |
| Order list/detail, transaction reads and workflow listing worked. A triggerless test workflow added a tag. Native Master processing demonstrated payment, offer grant, tags, associated record, 180-day access, welcome email and login. | A reported successful payment lacks captured end-to-end multi-course evidence. Verify per-line amounts, successful transaction, grants, records, retries, refunds and expiry. Dynamic grants and workflow ownership remain open. |

## Configuration and safety decisions

**Before foundation testing** confirm the staging WordPress and PHP versions, a disposable test environment, and the staging hostname guard for `staging.onlineastrologyclasses.com`. Use mocked responses locally. Verify the official location-read contract before implementation. The brief records `GET /locations/{locationId}` with version `2021-07-28`. Other endpoints have different versions. Keep the API host fixed, validate the returned location, restrict settings and tests to authorized administrators, check nonces and redact errors.

The brief provides location, test store, preview, association and product identifiers. Make identifiers configurable. Supply a least-privilege token through server environment or wp-config only for an authorized connection test. No matching environment variable was visible here. Staging secrets and scopes are unknown. Never request credentials in chat, put them in settings output or log them.

**Before checkout** confirm the published checkout URL, exact origin, store key, mapping values, verification method, mail delivery, retention and renewal policy. Define the expiry-day boundary in Asia/Kolkata for 180-day access. Require identity verification before disclosure, limit attempts, protect guest sessions against CSRF and stop on ambiguous contacts, incomplete reads or conflicting records. Reconfirm prices and eligibility before issue and redemption. Require confirmation for changed carts.

**Release risk** Browser storage can be changed, direct checkout can bypass WordPress and checkout email may differ. A short-lived single-use token and atomic student/course reservations reduce replay and races. They cannot guarantee duplicate-payment prevention. A supported GHL pre-payment enforcement mechanism remains unverified. If strict prevention is required, block release until demonstrated. Otherwise require explicit acceptance of residual risk.

## Proposed phases and acceptance gates

Phase 1 source is written. Each gate requires evidence before proceeding.

1. **Foundation** — Build only the standalone bootstrap, guarded settings and read-only location client after approval. Verify lint, activation, administrator permissions, nonce failures, missing token, redaction, malformed responses, timeouts and HTTP failures. Record mock and authorized connection results separately. Stop for review. No GHL writes or deployment.
2. **Catalogue** — Paginate products and prices, validate explicit mappings and bound cache lifetime. Test four seed courses, a simulated fifth, price changes and inactive or unmapped items.
3. **Cart** — Implement persistent guest sessions, CSRF protection and server totals in integer minor units. Test duplicates, invalid IDs, removal, empty carts, stale prices and responsive accessibility.
4. **Student verification** — Verify ownership, resolve contacts and inspect all associated records with LMS reconciliation. Block active paid duplicates. Route uncertain or expired cases to review. Test privacy, concurrency and failed reads.
5. **Checkout bridge** — Test hashed, expiring, atomically redeemed tokens, exact-origin CORS, URL cleanup, retry and safe failure without stale checkout. Cover fresh and prior carts, replay, storage failures, direct entry and changed email. Obtain approval before altering any GHL page.
6. **Payment and enrolment** — Require separate owner approval and independent proof of gateway test mode. The observed live-mode flag conflicted with the test key. Preserve the Master workflow. Agree on one owner for grants, records and email. Verify authoritative order and transaction data, per-line allocation, idempotent processing, failed payments, duplicate orders and partial refunds with redacted evidence.
7. **Release review** — Assess billing and GST, compatibility, accessibility, monitoring, rollback and unresolved bypass risk. Deployment requires separate authorization.

## Phase 1 implementation review | 15 December 2026

The owner approved foundation work only. Work stayed inside the independent commerce repository. No installation, deployment, remote GHL call, payment, theme edit, commit or push. No Phase 2 features. An unrelated untracked theme .gitignore appeared during development and was left untouched.

| File | Change |
| --- | --- |
| oac-commerce.php | New admin-only bootstrap and namespace. No activation writes or automatic HTTP requests. |
| includes/class-config.php | New HTTPS, host and staging checks. Validated location and optional store IDs in a non-autoloaded option. |
| includes/class-settings.php | New Settings page, manage_options, separate POST nonces, escaped fields and fixed notices. |
| includes/class-ghl-api.php | New read-only location client. Checks saved ID, credentials and response identity. Returns fixed codes and discards raw errors. |
| tests/foundation.php | New standalone CLI tests with WordPress and HTTP doubles. |
| README.md | New setup, Git Bash commands, security notes and manual test plan. |
| .gitignore | New exclusions for common local secrets, logs and archives. |
| docs/STATUS.md | Updated this existing local progress record. |

### Decisions and configuration

- WordPress 6.3 and PHP 7.4 are provisional compatibility floors taken from the theme metadata. Verify actual staging versions. No dependency on the theme or external plugins.
- Require WP_ENVIRONMENT_TYPE=staging, HTTPS and the exact staging host for the request and both configured WordPress URLs. Outside staging the admin page explains the block. Only authorized administrators can save IDs or test the saved location.
- Supply OAC_GHL_TOKEN via the PHP worker environment or an untracked wp-config.php constant. Use locations.readonly. Credentials are never a plugin setting. Review third-party HTTP logging before a real test. See [setup and test instructions](../README.md).
- The [dated HighLevel reference](https://marketplace.gohighlevel.com/docs/2021-07-28/ghl/locations/get-location) confirms the selected version. The [default reference](https://marketplace.gohighlevel.com/docs/ghl/locations/get-location) displays v3. Use 2021-07-28 only for GET /locations/{locationId}. Require HTTP 200 and exact location.id. No redirects, TLS verification enabled, 10-second timeout, 256 KiB response cap.

### Checks and acceptance

Nine PowerShell source checks passed. These covered direct-access guards in four runtime files, three bootstrap include paths, a single safe GET call site, fixed endpoint and version, absence of common write/route/logging calls, nonce call sites, separation of credential handling from the view, common embedded bearer-token patterns and PHP file whitespace/BOM checks. These were text inspections only.

- [x] Foundation files and configuration instructions prepared.
- [x] Read-only request path and security controls reviewed in source.
- [x] No theme edits or external operations against GHL.
- [x] Run PHP lint and the CLI mock suite covering access, nonces, validation, missing credentials, redaction, HTTP failures and location matching.
- [ ] Verify activation and real WordPress behavior, including capabilities, nonces, staging restrictions and settings persistence.
- [ ] Verify the expected location using an authorized staging read and inspect redaction in the actual logging environment.

## Phase 1 local runtime review | 15 December 2026

The workstation owner installed PHP through WinGet and reports that WP_ENVIRONMENT_TYPE and wp_get_environment_type() both return staging. No staging access or independent WordPress verification was performed. The execution shell had an older PATH. The installed WinGet directory was added to the test process PATH only. No downloads, installations or persistent environment changes.

| Check | Observed result |
| --- | --- |
| php --version | PHP 8.2.36 CLI, NTS, Visual C++ 2019 x64 |
| Recursive php -l before and after corrections | All five PHP files passed both times, covering the bootstrap, three includes and tests/foundation.php |
| Initial CLI suite | Failed at passive GET because the submit_button double produced no output |
| Corrected CLI suite | php -d error_reporting=-1 -d display_errors=1 tests/foundation.php exited 0 with 90 checks passed and no diagnostics |
| HTTP exclusion | PHP built-in server bound only to 127.0.0.1 with tests as document root. GET, POST and HEAD to /foundation.php each returned HTTP 403 with an empty body. Server stopped after testing. |

Only tests/foundation.php and this status record changed in this review. The mock now renders an escaped submit label. Separate assertions verify both actions are visible and GET causes no save or HTTP request. Additional cases reject unsafe site URLs. Non-CLI requests now receive an explicit 403 before test setup. Continue excluding tests from deployment packages.

### Compatibility and security review

PHP 8.2.36 was the only runtime exercised. The declared PHP 7.4 floor was reviewed in source only. No incompatible syntax identified for that floor. No plugin runtime source changes were required. Mock checks exercised administrator capability and action-specific nonce handling, HTTPS and staging restrictions, ID validation, invalid credentials, fixed destination and request headers, TLS and redirect options, timeouts, HTTP and malformed response failures, location matching and redacted error output. WordPress and HTTP functions were simulated. No real credentials or external requests were used.

### Next action

Stop at the Phase 1 review gate. WordPress activation, actual permissions, nonce and settings behavior, staging checks, live location read and third-party log redaction remain unverified. No deployment, GHL access, theme change, commit, push or Phase 2 work was performed.
