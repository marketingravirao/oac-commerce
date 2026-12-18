# OAC Commerce development status

## India GST display | local, 18 December 2026

Customer course prices now state “+ 18% GST for students based in India”, using the owner-confirmed policy. Cart responses include separate India estimates for all selected and payable courses, with subtotal, GST and estimated total; base-price cart/session contracts are unchanged. Integer-paise calculations round per course. Master example: INR 15,499.00 + INR 2,789.82 = INR 18,288.82. Course enrolment panels and cart explain that international transaction/conversion fees may be charged by the provider or issuing bank. Cart copy distinguishes the India estimate from final location-dependent checkout taxes.

No GHL tax settings, payment logic, production data or deployments were changed. This does not establish that GHL currently exempts international billing locations. Before release, verify India and international checkout responses: existing payment confirmation and enrolment validation compare base line totals with the order total, so taxed orders may enter review. A payment-validation change requires actual applied-tax/order evidence; a country-conditional display estimate must not become the authoritative amount charged.

Local checks cover GST arithmetic, rounding, multi-course and unavailable totals, overflow, API cart summaries, real theme rendering, and cart widths 1280/390/320. See `tests/taxes.php` and `tests/taxes-ui.cjs`. Live checkout remains unverified.

## Embedded native GHL checkout · Local implementation

The staging-only `/checkout/` and `/order-confirmation/` pages are plugin-owned shortcodes using the existing theme page wrapper; missing pages are created additively and existing content is never overwritten. The cart routes to the local checkout page with a short-lived, single-use token and an opaque account-bound resume context; its URL validator allows only that context parameter and the token fragment. Refreshing `/checkout/` reissues a token through a same-origin, nonce-protected endpoint after revalidating the customer, cart, live catalogue and course eligibility; confirmed or unsafe payment states block reopening. A pending provider response is not a guarantee against duplicate payment. The authorized cart replaces the GHL cart storage before the iframe is revealed. A responsive loading state, origin-and-source-validated height/readiness messages, and a one-time external checkout fallback are included.

The confirmation page is navigation only, not payment proof. Its nonce-protected, customer-authenticated endpoint uses the existing GHL client to verify the contact, a unique recent order, exact course product/price lines, amounts/currency, succeeded transaction, zero refunds, staging test-mode fields and Razorpay test account. Ambiguous or inconsistent results fail closed. The WordPress cart removes only unchanged purchased items after server verification; changed or unrelated items remain. Course progress is read from existing eligibility checks. No enrolment writes, checkout bridge authentication changes, theme/cart/auth redesign, API credentials or GHL mutations were introduced. No pre-payment duplicate-payment prevention or identity binding is claimed.

**Design (2026-12-18):** The checkout and confirmation pages follow the cart design: cream page, large serif title, Cart / Payment / Confirmation progress, the signed-in account email, and matching loading, error, signed-out and order-status panels. The page colour and width are matched to `docs/ghl-checkout-design.css`, which must be pasted into the GHL checkout page for the frame to blend in. The frame now allows the browser payment feature, keeps its real width while loading, and errors offer a retry that uses the existing resume endpoint. Token, cart and payment verification logic is unchanged. `tests/checkout-ui.cjs` checks layout and states in Chrome using a stand-in for the GHL form, so the real form and Razorpay still need staging acceptance. The release script now includes the checkout assets and `class-enrolment-processor.php`, which it previously omitted.

### Required manual staging configuration

1. In the staging GHL native checkout settings, set the successful-payment post-checkout redirect to `https://staging.onlineastrologyclasses.com/order-confirmation/`. Do not add guessed order-ID placeholders. Confirm the redirect occurs after payment and remains compatible with the iframe; the WordPress page independently verifies payment.
2. The GHL checkout page already loads `assets/ghl-checkout-bridge.js` through an external script reference; no separate inline-code installation is required. Confirm that reference resolves to the current deployed script.
3. Keep the existing staging checkout URL configured in OAC Commerce. Confirm the plugin-created pages resolve at the exact root paths above and retain the standard theme header/footer.

**Remaining blockers:** The GHL redirect does not provide a verified order/transaction identifier to bind to the issued checkout session. Confirmation therefore requires exactly one matching order for the authenticated contact, time window and cart; multiple or mismatched orders require support review. A different email entered in GHL remains unverified against the WordPress account, and embedded checkout does not prevent duplicate payments. The enrolment worker remains default-disabled and must be separately enabled under existing staging/test gates for automatic access processing. Refund handling, automatic access revocation and live-mode processing are out of scope. The actual staging iframe redirect, GHL-hosted bridge update, post-payment behavior, and payment-to-contact correlation still require manual staging acceptance; no live payment or API mutation was performed.

**Changed files:** `includes/class-checkout.php`, `includes/class-ghl-api.php`, `includes/class-cart.php`, `oac-commerce.php`, `assets/cart.js`, `assets/ghl-checkout-bridge.js`, new `assets/checkout.js` and `assets/checkout.css`, `tests/checkout.php`, new `tests/checkout-refresh.cjs`, `tests/cart-checkout-url.cjs` and `tests/checkout-payment.php`, `tests/cart.php`, and this status record.

**Validation:** Checkout bridge/status, page-provisioning and refresh-resume tests passed (36 PHP checks plus focused JavaScript handoff and cart URL validation tests); PHP lint and JavaScript syntax checks passed for the checkout changes. Authoritative payment verification tests passed (32), including multi-course totals, pagination, duplicate/ambiguous orders, refunds, identity, test-mode mismatches, failures and timeouts; cart tests passed (106 foundation, 121 catalogue, 31 cart). No admin bundle build was required: checkout/cart scripts and styles are loaded as direct plugin assets. Browser/GHL staging acceptance remains outstanding.

## Phase 6 · Dynamic course enrolment · Local implementation

Implemented the verified staging webhook contract and asynchronous, persistent order-processing engine. Runtime enrolment is still **disabled by default**. When explicitly enabled it is staging-only and rejects payments unless the authoritative order, exact succeeded transaction, contact identity, zero refunds, INR amounts and test-mode indicators all agree. The order response location is validated by `altId` and `altType`; a present but conflicting `locationId` is rejected. Order validation failures use specific terminal quarantine codes. It resolves every order line through the existing product/price/offer mappings and validates the whole order before writes. Quantities other than one, allocation mismatches, unknown/ambiguous mappings, duplicate access and inconsistent payment modes are quarantined for review.

- Queue state is stored in non-autoloaded WordPress options, keyed by location/order, guarded by database locks, and checkpointed per line and CRM step. Automatic retries are bounded with backoff; authorized administrators can retry failed jobs. Administrators can confirm immediate retry for `retry_wait` jobs or reprocessing for quarantined orders through the nonce-protected staging route; both use the same order lock, clear prior matching cron events, schedule one immediate event, preserve job IDs/attempts/checkpoints, record actor/time/action/prior status and error, and rerun authoritative validations including the configured order-date boundary. The next retry timestamp is included in Diagnostics. Notification timeouts go to manual review rather than risking duplicate delivery. Reconciliation has a persisted start boundary and watermark, pagination, a 24-hour overlap and safe status/error visibility. It does not import orders before the configured boundary.
- A contact retrieval response is classified as `contact_not_found` only when the contact endpoint returns HTTP 400 or 404 with the exact explicit message. That state enters `manual_review` without automatic retries. Generic HTTP 400/404 responses retain their transport error codes and retry behavior. The worker does not recreate contacts or search by email; existing records and completed checkpoints remain intact. Administrators can reprocess this specific manual-review state after the underlying contact issue is resolved.
- Course enrolment tags now default to `oac-enrolled-{stable-course-key}`; mutable titles are not used. Existing nonempty mapping tags remain custom overrides, including the verified legacy Master tag, while missing or empty saved values work without schema migration. The Courses editor shows the effective tag and treats the override as optional. Processing additively applies and verifies the shared student/customer tags and effective course tag. Diagnostics provides a nonce-protected, administrator-confirmed tag-only repair for completed orders: it uses the stored contact identity, order/line locks, durable per-line status and actor audit, adds only missing tags, and never repeats grants, records, associations or notifications. Interrupted writes are recovered by reading and verifying current tags.
- **WP-CLI background execution:** Root cause confirmed: shared `Config::staging()` required `is_ssl()` and `HTTP_HOST`, which are absent from the trusted CLI process. Hostinger's server cron runs `wp cron event run --due-now` every minute; traffic-triggered WP-Cron is disabled on staging. CLI is accepted only when `PHP_SAPI === 'cli'`, `WP_CLI === true`, WordPress environment is `staging`, and both configured home/site URLs pass the exact HTTPS staging-host checks. HTTP retains HTTPS, `HTTP_HOST`, URL, webhook authentication, REST permission and nonce checks. Processing flags, test-payment restrictions and the start boundary remain mandatory; processing API calls use this dedicated gate, not a general security bypass.
- **Queue recovery:** On normal plugin bootstrap (`init`, so existing installs do not need activation), enabled staging registers a one-minute recurring recovery event. Recovery pages all persistent job options with a stored cursor, schedules at most 10 eligible jobs per pass, and uses the existing per-order lock/idempotency and event checks. It repairs queued jobs, interrupted processing and retry-wait jobs while honoring `next_retry_at`; it does not schedule completed, quarantined, failed or manual-review jobs, nor import orders. Worker/recovery timestamps, configuration block reason, missing-event queued count and next scheduled events are available in Diagnostics. Manual history now renders as an em dash when absent.
- Grants use the verified native GHL course-enrolment endpoint. Course Enrolment records and associations use the existing custom-object integration. Contact type is updated separately with PUT `/contacts/{contactId}`, and required shared/course tags use additive POST `/contacts/{contactId}/tags`; independent checkpoints, fresh state verification and operation/status-specific sanitized errors support safe partial recovery without replacing unrelated tags. Expiry is calculated from configured offer duration using Asia/Kolkata dates, but is a CRM reference only—not authoritative LMS expiry. Native GHL receipts and membership messages remain unchanged. An optional internal notification workflow is separate from native welcome email delivery.
- Diagnostics and admin views expose order/transaction references, status, per-course checkpoints, attempts, sanitized errors, reconciliation state and safe retry controls. Diagnostic payload storage remains bounded and PII-minimized. The existing Master workflow, theme, cart, authentication and checkout bridge were not changed. No pre-payment duplicate prevention is claimed.
- **Required staging `wp-config.php` settings:** `OAC_COMMERCE_WEBHOOK_SECRET` (unique secret); optionally `OAC_COMMERCE_WEBHOOK_DIAGNOSTICS` for short-term capture; explicitly set `OAC_COMMERCE_ENROLMENT_ENABLED` and `OAC_COMMERCE_TEST_ENROLMENT_ENABLED` to `true`; set `OAC_COMMERCE_ENROLMENT_START_AT` to an ISO-8601 processing boundary. Payment test mode requires `order.liveMode=false`, `transaction.liveMode=false`, `transaction.paymentProviderType=custom-provider`, `transaction.customProvider.name=Razorpay` (case-insensitive), and `transaction.paymentProviderConnectedAccount` beginning `rzp_test_`. `markAsTest` is not used to establish test mode. Missing or conflicting mode/provider fields and non-test accounts get specific terminal quarantine errors. Do not enable this on production. `OAC_COMMERCE_INTERNAL_NOTIFICATION_WORKFLOW_ID` is optional and should only identify an approved shared internal notification workflow.
- **Remaining staging review blockers:** confirm actual authoritative order/contact/grant/CRM response envelopes and provider-account field names against the verified GHL tenant; confirm order-list pagination and transaction allocation behavior; configure and verify the optional internal notification workflow without duplicating native email; perform the documented WP-CLI acceptance test on the existing stranded test order after explicit staging approval. Local fixtures are not a substitute for staging verification. No live GHL mutation, workflow change, payment, deployment, commit or push was performed.
- **Changed files for this reliability fix:** `README.md`, `includes/class-config.php`, `includes/class-enrolment-processor.php`, `includes/class-ghl-api.php`, `includes/class-payment-webhook.php`, `src/index.js`, `tests/enrolment-engine.php`, `tests/foundation.php`, `tests/rest.php`, this status record and generated admin assets.
- **Latest contact-error fix files:** `includes/class-ghl-api.php`, `includes/class-enrolment-processor.php`, `tests/enrolment-engine.php` and this status record.
- **Validation:** 94 mocked enrolment-engine checks passed, including explicit contact-not-found HTTP 400/404, generic 400/404, manual-review retry prevention, checkpoint/payment-record preservation and authorized reprocessing after resolution. REST run passed 106 foundation, 119 catalogue and 112 REST/admin checks; PHP lint passed for the three changed PHP files; `git diff --check` passed. No frontend assets changed, so no asset build was needed. No contact recreation, email-based reassociation, live GHL mutation, commit, push or deployment was performed.
- **Latest course-tag automation files:** `includes/class-mappings.php`, `includes/class-catalogue-admin.php`, `includes/class-enrolment-processor.php`, `src/courses.js`, `src/index.js`, `tests/catalogue.php`, `tests/enrolment-engine.php`, `tests/rest.php`, generated `build/index.js` and `build/index.asset.php`, and this status record.
- **Latest validation:** 105 mocked enrolment-engine checks passed, including stable-key defaults, overrides, administrator-only completed-order tag repair, tag-only writes, existing-tag idempotency, concurrent lock refusal and timeout recovery. Catalogue tests passed (106 foundation and 121 catalogue checks); REST/admin tests passed (106 foundation, 121 catalogue and 118 REST/admin checks). PHP lint passed for changed PHP files; `git diff --check` passed; one admin asset build and asset check passed. No live GHL mutations, commit, push or deployment were performed.


## Email-only customer flow · 0.9.1 with theme 1.3.1

Email OTP remains the only customer sign-in method. Cart verification and the dedicated sign-in page use the same inline form. Adding a course keeps the visitor on the current page. My Account opens My Courses, with Orders and Profile in the same navigation. Local mobile and desktop checks used sample courses and mocked verification. This release makes no changes to the GHL checkout script.


## Customer workflow · 0.9.0 with theme 1.3.0

Visitors can add and remove courses without signing in. The cart uses the existing signed 24-hour browser cookie. On the first cart read after login, merge guest selections by course key into that browser's customer cart. Compare changed prices before accepting checkout. Require a student account and fresh enrolment checks at checkout and token redemption. Owned or unresolved items require explicit removal. WordPress profile edits affect the local display name only.

The orders page reads the verified customer's GHL orders using payments/orders.readonly. It checks contact and location on every row. Order status comes from the provider and does not confirm payment or grant access. My Courses lists confirmed enrolments for current storefront courses, with the classroom link for the full learning history.

Before staging acceptance, check email delivery and throttling, new and returning student access, guest cart transfer, sign-out, status changes, and a known order's date, amount and currency. Check the GHL code installed on the checkout page against assets/ghl-checkout-bridge.js. Updating WordPress does not install that external script. No production deployment or real payment was performed. Local PHP, account layout and cart browser fixtures do not exercise a running WordPress or GHL installation.


## 17 December 2026 · Course integration · Local only

Install the matching plugin and theme together on staging. In OAC Commerce → Courses, check existing post links and refresh the catalogue. Refresh also runs daily through WP-Cron. Only mapped products are synced. The four original payment IDs can reuse posts marked by the old importer. Duplicate markers, trashed pages and exact title lookalikes require explicit linking. Review and publish new drafts from the WordPress column. Enable purchasing only after confirming the CRM value, LMS mapping and current payment price. Empty mappings or unpublished pages produce no storefront cards. Existing local content, slugs and old ACF values remain stored. Disabled courses keep their pages with purchasing unavailable.

Local tests use fixtures for GHL, WordPress, verification and cart responses. Check optional image, description and comparison price fields against staging data. Confirm the cart route, cache exclusions and real account states on staging. No live deployment, payment or enrolment test performed.

## Earlier milestones

**15 December 2026 · Phase 3 local cart milestone complete · Awaiting review**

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

Phase 1 staging integration was subsequently demonstrated. Phase 2 is ready for local review. Each gate requires evidence before proceeding.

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
- [x] Owner verified the expected location using an authorized staging read.
- [ ] Inspect redaction in the actual logging environment.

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

### At the local Phase 1 gate

At that point, work stopped for review. WordPress activation, actual permissions, nonce and settings behavior, staging checks, live location read and third-party log redaction remain unverified. No deployment, GHL access, theme change, commit, push or Phase 2 work was performed.

## Phase 1 staging evidence supplied by the owner

The owner reports that v0.1.0 was deployed and activated on staging after 5 files passed lint and 90 mock checks passed. PHP 8.2.36 is installed via WinGet. Both WordPress environment checks returned staging. The administrator settings page worked, both IDs persisted and the missing credential error appeared. The owner configured OAC_GHL_TOKEN in staging wp-config.php and received "Connection verified. The returned location matches the saved ID."

The owner reported HTTP 403 for .git/HEAD, .git/config, README.md, docs/STATUS.md and tests/foundation.php. The staging plugin .htaccess was copied read-only to a new local file. Its SHA-256 matched the remote checksum 8d7d2d4e8edee8037b554c811acb47226e56b8c8ea952752ee22ba95af47d860. No unrelated server files were synchronized or changed.

**Still outstanding on WordPress:** actual capability enforcement, nonce rejection and server log review. The successful administrator session and local simulations do not establish those controls.

## Phase 2 review | 15 December 2026

**v0.2.0 is local only.** No Phase 2 staging tests, deployment, live GHL requests, GHL changes, payments, theme changes, commits, pushes or Phase 3 work. No new dependencies.

### Files and decisions

- Added .htaccess, includes/class-mappings.php, includes/class-catalogue.php, includes/class-catalogue-admin.php and tests/catalogue.php.
- Updated oac-commerce.php, includes/class-config.php, includes/class-settings.php, includes/class-ghl-api.php, tests/foundation.php, README.md and docs/STATUS.md.
- Settings > OAC Courses manages one row at a time. Stable keys, public display names, optional published course posts, payment product/price IDs, LMS product/offer IDs, CRM values and enablement live in a non-autoloaded WordPress option scoped to the location/store pair. No post type registration. Only the four seed mappings come from START.md. No price snapshots are used as defaults.
- All seeds start disabled. Only the Master CRM enum is prefilled. Admins confirm the supplied values before enabling. LMS and CRM business validity still requires manual verification. A disabled row may show a quote preview but cannot enter the available catalogue.
- WordPress transient oac_catalogue_v2 stores the mapping fingerprint, time and currency/amount_minor quotes for up to 300 seconds. Saving changes invalidates it. Reading an expired snapshot requires explicit refresh. No automatic network calls, stale fallback or partial results on API failure.
- GHL supplies authoritative prices and availability. Only eligible digital one-time INR items are admitted. Amounts use integer paise. Missing, invalid, unsupported, inactive, deleted and unmapped entries are excluded. The optional course post is checked on cached reads too.
- Every administrator action checks manage_options and the staging guard. Mapping and refresh nonces include the current configuration revision. GET requests to GHL use a fixed host, TLS, no redirects, a 10-second timeout and a 2 MiB catalogue page cap. The client limits returned fields and emits fixed errors.

### Contracts reviewed before implementation

| GET path | Version | Required scope |
| --- | --- | --- |
| /locations/{locationId} | 2021-07-28 | locations.readonly |
| /products/ | v3 | products.readonly |
| /products/{productId}/price | v3 | products/prices.readonly |

[Product list](https://marketplace.gohighlevel.com/docs/ghl/products/list-invoices) and [price list](https://marketplace.gohighlevel.com/docs/ghl/products/list-prices-for-product) document offset pagination. The client starts at zero with limit 50, increments by actual rows and validates counts. Products support total[0].total or a numeric total and prices use a numeric total. Store filters are applied to products. hasPrices=false never suppresses a price lookup for eligible mapped items. Unexpected totals, duplicate IDs and incomplete pages abort refresh. These contracts were checked against documentation and fixtures only for Phase 2.

### Final local results

| Check | Result |
| --- | --- |
| PHP 8.2.36 NTS x64 with all errors enabled | 9/9 PHP files passed lint |
| Foundation suite | 91 checks passed including registration of the additional settings page |
| Catalogue suite | 113 checks passed, excluding foundation counts |
| Loopback HTTP | Both CLI test files returned empty HTTP 403 for GET, POST and HEAD. Server stopped. |
| Credential handling | Fake credential absent from rendered errors, client result, transient and isolated local PHP error log. Real server logs remain unchecked. |

The mock suite configured a fifth course through the form without editing source, previewed four disabled seeds, enabled five with test-only CRM values, and checked edit/removal, optional WP post validity, duplicates, nonces and permissions. It simulated three pages each for products and prices, changed amounts, stale snapshots, missing or inactive records, invalid currency and precision, HTTP 401/403/404/429/500, network errors, malformed and inconsistent pages. Mock behavior is not live evidence.

The final local rerun passed **204 automated checks** (91 foundation and 113 catalogue), plus the separate syntax and loopback checks. The expanded cases establish a valid five-course cache before each of twelve simulated refresh failures and confirm that no stale prices remain. Invalid or missing individual products and prices exclude only the affected course while four valid courses stay available. A refresh nonce cannot authorize confirmed mapping removal in the mock admin handler.

**Primary local acceptance criterion met.** The fifth course was added, disabled, enabled and removed using simulated administrator form submissions without editing plugin source. A real WordPress session is still required for staging acceptance.

### Open verification and next action

- [ ] After separate approval, follow [manual staging instructions](../README.md#manual-phase-2-verification-after-deployment-approval). Recheck the location connection, product and price scopes, actual pagination, store filters, digital type, availableInStore, availability flags and amount units. Strict validation can exclude courses if the real payload differs.
- [ ] Compare previews with current GHL prices. Confirm remaining CRM enum and LMS associations before enabling. Verify a fifth mapping, changes, expiry, cache refresh and unavailable rows on staging. Refresh is synchronous and scales with the number of mapped products and pages.
- [ ] Verify real WordPress permissions and nonce rejection, HTTP restrictions and server log redaction. Keep the existing payment and checkout risks open.

## Owner-reported Phase 2 staging results

The owner reports WordPress 7.2, plugin v0.2.0 deployed and active, the OAC Courses page operational, successful GHL catalogue retrieval, all four price matches, four initially disabled mappings and confirmation of the Master identifiers and CRM enum. The owner reported 191/191 checks for the deployed baseline. The subsequent local Phase 2 record above covers 204 checks. These are separate runs.

Pending Phase 2 acceptance includes a real fifth course, mapping changes, cache expiration and refresh, multi-page behavior, unavailable records, remaining CRM values, actual WordPress capability and nonce rejection, HTTP protection for newer files and server log redaction. No new staging tests were performed.

## Phase 2.1 review | 15 December 2026

**Local v0.3.0 only.** No staging or production deployment, live GHL activity, payments, workflows, theme, cart, checkout, Phase 3, commit or push. Global Node 22.24.0, npm 10.9.9 and PHP 8.2.36 were used. No portable Node runtime was installed. npm generated package-lock.json for a future authorized commit.

### Implementation

- New includes/class-admin.php registers Overview, Courses, Settings and Diagnostics. Old GET bookmarks redirect. The PHP fallback remains available using OAC_COMMERCE_LEGACY_ADMIN or automatically when compiled assets are absent.
- New includes/class-rest.php and class-operations.php expose 12 operations under oac-commerce/v1 with a matching logged-in cookie, manage_options, REST nonce, permission callbacks and the HTTPS staging guard. JSON bodies are allowlisted. Fixed errors, status flags and timestamps replace raw provider details. Per-site advisory locks and revision checks protect writes. Existing option keys, disabled statuses, mapping validation and integer paise quotes are retained.
- New src/index.js, src/courses.js and src/index.css provide native controls, accessible dialogs, published course selection, explicit confirmations, search, filters, sorting, 20-row pagination, expiry and loading/error states. Existing classes support fallback, availability and reporting. The npm manifest, lockfile, build checks, release script and development protections are local.
- See [README](../README.md) for the complete tree, dependency versions, compatibility table, route inventory, security model, data storage and manual procedures. Source packages match the wp-6.3 tags. Inspected wp-7.2 package exports. DataViews lacks a wp-6.3 tag. No shared state library or duplicate React runtime was needed. WordPress 6.3 and PHP 7.4 minimums remain unchanged.

### Local verification

| Check | Actual result |
| --- | --- |
| npm install --ignore-scripts and npm ls --depth=0 | Six direct WordPress packages resolved and lockfile generated |
| npm run build | Passed. Minified JS about 13.5 KiB. Generated metadata contains wp-api-fetch, wp-components, wp-element, wp-i18n and wp-primitives. No bundled React or ReactDOM runtime detected. |
| PHP syntax | 14 files passed, including three CLI suites and generated metadata |
| php tests/rest.php | 91 foundation + 113 catalogue + 94 REST/admin assertions = 298 passed with doubles |
| npm test | 27 assertions passed in installed headless Chrome with local WordPress components and mocked REST. Includes 105 fixture rows, loading, success, failures, modal keyboard selection, double-click suppression, narrow layout, search, filtering, paging and cache expiry. |
| Local packaging | 14 allowlisted runtime files in ignored dist/oac-commerce. No development sources, tests, dependencies, credentials or maps included. |

Earlier browser fixture failures were corrected before the full passing run. The editor height was adjusted after visual inspection. Previews are local simulations, not staging evidence. [Overview](previews/overview.png) · [Courses](previews/courses.png) · [Editor](previews/editor.png) · [Settings](previews/settings.png) · [Diagnostics](previews/diagnostics.png).

### Remaining work after explicit staging approval

- [ ] Follow [manual Phase 2.1 checks](../README.md#manual-phase-22-staging-verification-after-approval). Confirm actual WordPress 7.2 integration, old URLs, fallback, unchanged saved mappings, page-specific assets and all four screens. Verify the 6.3 and PHP 7.4 minimums in a separate compatible environment.
- [ ] Check actual cookies, roles, REST nonces, logging, database advisory lock support and simultaneous updates. No real WordPress, MySQL or upstream requests were involved in local tests.
- [ ] Complete pending Phase 2 items. Refresh remains synchronous. Large catalogues may hit hosting timeouts. Search returns up to 30 published posts per query. Before the first recorded test, v0.3.0 has no historical connection timestamp from v0.2.0.

Stop at the Phase 2.1 review gate. No deployment or Phase 3 work is authorized.

## Phase 2.2 local review | v0.4.0

Redesigned all four pages with scoped design tokens, a local shadcn/ui Sheet adaptation, Radix Dialog 1.1.15 and Dropdown Menu 2.1.16, Tailwind 3.4.17 without Preflight, Lucide React 0.468.0, TanStack React Table 8.21.3 and Sonner 1.7.4. Retained WordPress element, api-fetch and the searchable post selector. Existing REST paths and fields remain. The overview gains an incomplete count and course rows gain optional same-host HTTPS thumbnails. No data migration, backend pricing, locking, authorization or fallback changes.

- Checked WordPress 7.2 core package manifest and matched React/ReactDOM 18.3.1 locally. The production bundle references core handles, with no bundled React runtime detected. No access to actual staging or other WordPress installation.
- npm run build passed. Git tracks build/index.js (170392 bytes), index.css (6542), index-rtl.css (6536) and index.asset.php (181). Production selector scope and dependency checks passed. Old dist output is not the current release.
- PHP 8.2.36 passed 14 syntax checks and all 298 simulated assertions (91 foundation, 113 catalogue, 94 REST/admin). Headless Chrome passed 32 browser assertions with local WordPress component packages and mocked REST, including sorting, mobile actions, scoped portals and notifications, keyboard selection, confirmation, search, pagination and failure states.
- Fixture captures: [Overview](previews/overview.png), [Courses](previews/courses.png), [Sheet](previews/editor.png), [Settings](previews/settings.png), [Diagnostics](previews/diagnostics.png), [Mobile](previews/mobile.png).
- Outstanding: real WordPress shell and other-plugin isolation, keyboard and screen-reader review, real permissions, locks and logs, previous Phase 2 acceptance tasks. Recheck loaders after package upgrades. See [staging checklist](../README.md#manual-phase-22-staging-verification-after-approval).

Stopped at the local visual and technical review gate. No deployment, Git commit, push or Phase 3 work.

## Phase 3 | Local v0.5.0

Implemented [oac_cart], persistent session isolation, CSRF protection, one item per course, server-side INR totals and changed-price confirmation. All 23 cart checks passed. A mocked mobile browser smoke test had already passed before the stop request. Further browser testing and release verification are deferred to consolidated staging acceptance. No deployment. Awaiting the next phase.

## Phase 4 | v0.6.0 local student verification
Cart-bound email codes (10 minutes, five attempts, 60-second resend interval, hourly limits), 15-minute verified sessions and five-minute student/course holds. CRM association and LMS pagination fail closed. Paid active access includes the expiry date in Asia/Kolkata pending owner confirmation. Expired or uncertain access requires review. Mixed carts retain blocked items for explicit removal.
18 targeted mock checks passed after distinguishing duplicate records from repeated pages in the fixture. Syntax checks passed. Browser, full regression, actual email delivery, GHL response shapes and real concurrent sessions remain unverified. The theme directory was absent, so styles inherit from the site and cart. No handoff, payments, enrolment or deployment.

### Persistent catalogue synchronization — local
Manual refresh and daily WP-Cron now publish validated, non-autoloaded snapshots. Failures retain the last successful prices. Admin shows last success, attempt and status. Run Refresh Catalogue after upgrade to seed the snapshot. New payment IDs need a sync. Mapping eligibility applies immediately.
Linked course pages and cart reads use local prices. Cart confirmation, session, verification and reservation deadlines remain independent of sync. Live price and availability checks are deferred to checkout handoff.
14 mocked sync, recovery and price-change checks passed. No live or staging verification or deployment.

## Phase 5 | v0.7.0 local GHL checkout bridge
Implemented a short-lived opaque checkout token, server-held cart/price snapshot and one-time redemption under the staging guard. Checkout issuance rechecks eligibility and live GHL product/price/availability data; redemption repeats that authority check and exact approved-origin CORS validation. The native cart payload format replaces the GHL test-store cart with all selected courses; the separate [GHL bridge script](../assets/ghl-checkout-bridge.js) clears the fragment and reloads. Existing WordPress cart and Razorpay UI are unchanged.
91 cart/catalogue checks, 18 student checks and 7 checkout bridge security checks passed, plus PHP and JavaScript syntax checks. These are mock fixtures only.
PRODUCTION BLOCKER: native GHL checkout and direct native-cart entry cannot be proven to bind the verified email or exclude manually bypassing OAC. GHL has no verified pre-payment server hook for this bridge. This implementation does not claim duplicate-payment prevention and must not release until payment-boundary enforcement is independently verified.

### Phase 5 published-domain configuration
Added strict HTTPS checkout URL support for both `app.onlineastrologyclasses.com` (preview) and `store.onlineastrologyclasses.com` (published store). Backend, PHP fallback and React Settings validate the hostname; redemption CORS derives exactly from the saved URL. Staging and token replay controls are unchanged.

## Phase 5.1 | streamlined passwordless purchase flow
Guest course selection is preserved while a polished OTP sign-in gate controls cart/checkout details. Verified identity now triggers one automatic GHL eligibility resolution, with cart-change and session-revision reuse to avoid duplicate calls; change-email clears the identity and cached eligibility. Owned active courses are excluded from the payable total and clearly identified. The final action performs validation, reservation and token issuance without manual eligibility/reservation/check-out buttons.
Updated the GHL bridge to optionally prefill the verified email client-side; this is convenience only and not identity enforcement. Native Razorpay and GHL checkout remain unchanged.
21 student, 23 cart, 104 foundation and 32 browser checks plus PHP/JS syntax and production build passed with mocks only. No live GHL, mail, staging or payment verification was performed.

## Phase 5.1 review gate | account-first authentication
Added a restricted `oac_customer` WordPress role, 30-day remembered authentication, secure logout, OTP account endpoints and GHL contact resolution. Existing accounts in privileged roles are denied. Cart course additions now require native WordPress authentication; cart OTP has been removed. The theme header, login modal, account routes and course purchase actions are integrated directly, with private/cache-safe account rendering and no WooCommerce.
One focused account security batch and PHP syntax validation are required before review. Live email delivery, GHL linking, real WordPress sessions, mail and payment behavior remain unverified. Duplicate-payment prevention remains unresolved at the GHL payment boundary.

### Account-first checkout binding
Fixed checkout token issuance for native WordPress customers: it now binds the short-lived token to the authenticated account email instead of requiring the legacy cart OTP session. Existing replay, live-price and staging checks remain unchanged.
