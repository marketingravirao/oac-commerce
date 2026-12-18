# OAC Commerce 1.0.1 (live)

`main` is the live build. It runs on the site it is installed on and accepts **live payments only**. The earlier staging build, which accepted only Razorpay test payments, is kept on the `oac-commerce-test-mode` branch.

## What 1.0.0 changes

| Area | Test-mode build (`oac-commerce-test-mode`) | Live build (`main`) |
| --- | --- | --- |
| Where it runs | Only `staging.onlineastrologyclasses.com`, environment `staging` | The host of the site's own WordPress Address and Site Address (both HTTPS, same host), environment `production` or `staging`. Optional `OAC_COMMERCE_HOST` pins the host. |
| Payments accepted | `liveMode` false and a `rzp_test_` Razorpay account | `liveMode` true on order and transaction, not `markAsTest`, Razorpay account not `rzp_test_`. Test payments go to review and never grant access. |
| Enrolment flags | `OAC_COMMERCE_ENROLMENT_ENABLED`, `OAC_COMMERCE_TEST_ENROLMENT_ENABLED`, `OAC_COMMERCE_ENROLMENT_START_AT` | `OAC_COMMERCE_ENROLMENT_ENABLED` and `OAC_COMMERCE_ENROLMENT_START_AT` |
| GST | Charge had to equal the course prices | Charge may be the course prices (no tax) or the prices plus at most 18% GST, with one paisa rounding allowance per course. GHL decides the tax by billing location. Anything else goes to review. |
| GHL bridge script | Staging address written into the file | Uses the address it is loaded from. The "Return to your cart" link now goes to `/cart/`. |

1.0.1 also asks GHL for live payments only (`paymentMode=live`) whenever it lists orders or transactions, so test orders on the same contact cannot block or confuse a live confirmation, and the GHL checkout snippet loads the bridge from the live site.

`Config::staging()` remains as an alias of `Config::active()` so the theme keeps working.

## Going live checklist

1. **wp-config.php on the live server** (before "That's all, stop editing"):
   ```php
   define( 'WP_ENVIRONMENT_TYPE', 'production' );
   define( 'OAC_GHL_TOKEN', '…live private integration token…' );
   define( 'OAC_COMMERCE_WEBHOOK_SECRET', '…new random secret, not the staging one…' );
   define( 'OAC_COMMERCE_ENROLMENT_ENABLED', true );
   define( 'OAC_COMMERCE_ENROLMENT_START_AT', '2026-12-20T00:00:00+05:30' ); // launch time; older orders are never imported
   // Optional: define( 'OAC_COMMERCE_HOST', 'onlineastrologyclasses.com' );
   ```
   WordPress Address and Site Address must both be `https://` on the same host.
2. **Server cron**: if WP-Cron is disabled, run `wp cron event run --due-now` every minute, as on staging.
3. **Install** `oac-commerce-1.0.1.zip` and `oac-theme-1.4.0.zip` (the theme with the GST price labels). Activate. `/checkout/` and `/order-confirmation/` are created if missing.
4. **OAC Commerce → Settings**: save the live location ID and the **live store ID**, set the **live checkout URL** (must be on `app.onlineastrologyclasses.com` or `store.onlineastrologyclasses.com`), then **Test saved location**.
5. **OAC Commerce → Courses**: **Refresh catalogue**, check all prices against GHL, confirm each course's LMS product/offer and CRM value, then enable the courses.
6. **GHL live checkout page**:
   - Load the bridge from the live site: `<script src="https://LIVE-SITE/wp-content/plugins/oac-commerce/assets/ghl-checkout-bridge.js"></script>` (replace the staging reference). The host must be exactly the WordPress Address host, with or without `www` as configured.
   - Paste `docs/ghl-checkout-snippet.html`, which holds the script line and the design. Its styles target `#section-pRuAypC9AkN`, the section of the original checkout page. If the live checkout is a different GHL page, replace that ID with the live section's ID, or the checkout loses its styling.
   - Set the post-payment redirect to `https://LIVE-SITE/order-confirmation/`.
   - Remove any old `?oac_test=cart` test script.
7. **GHL payment webhook**: point it at `https://LIVE-SITE/wp-json/oac-commerce/v1/webhooks/payment` with the new `X-OAC-Webhook-Secret` header.
8. **Razorpay**: connect the live Razorpay keys inside GHL and make sure the store is not in test mode.
9. **First real order**: buy one course with a real card, then check Diagnostics: the order should be `completed`, with one LMS grant, the CRM record and the tags. If GHL reports the order differently (for example tax inside line prices), it goes to review instead of granting access. Then refund it in GHL. Refunds do not remove access automatically, so remove it by hand.

Known limits that still apply: duplicate payments cannot be prevented inside GHL checkout, a different email typed in GHL is not tied to the WordPress account, confirmation matches the single recent order for the contact, and refunds do not revoke access automatically.

---

# Earlier documentation (0.4.0)

Phase 2.2 redesigns a native WordPress React interface under **OAC Commerce**. Local review only. Staging remains on the owner-reported v0.2.0. No cart, checkout, payment, enrolment or GHL write functionality is introduced.

## Phase 2.2 interface

The redesigned pages use the existing WordPress admin shell and REST operations. The overview counts incomplete mappings (missing CRM enum or failed mapping validation) separately from disabled mappings. The activity panel uses only the most recent stored connection and refresh attempts. Additive response fields are incomplete on Overview and thumbnail for published linked courses with local HTTPS featured images. No option migration. The table falls back to a book icon.

| UI dependency | Version |
|---|---|
| Radix Dialog / Dropdown Menu | 1.1.15 / 2.1.16 |
| TanStack React Table | 8.21.3 |
| Tailwind CSS | 3.4.17 |
| Lucide React | 0.468.0 |
| Sonner | 1.7.4 |

src/ui.js contains the local shadcn/ui Sheet adaptation and shared controls. See LICENSE-shadcn.txt. The searchable published-course selector continues using WordPress ComboboxControl. TanStack handles pagination, sorting and column visibility. The scoped CSS tokens live in src/index.css. Tailwind uses tw- utilities scoped to #oac-admin with Preflight disabled. The webpack loaders adapt Radix JSX to wp-element and remove Sonner's global style injection. Recheck both when upgrading dependencies. Regenerate utilities with npm run build after adding classes. The [WordPress 7.2 core manifest](https://github.com/WordPress/wordpress-develop/blob/7.2/package.json) pins React and ReactDOM 18.3.1. Both are external dependencies in generated metadata.

After build, run npm test and php tests/rest.php. Local checks passed 32 browser assertions and 298 PHP assertions. JS 170392 bytes, CSS 6542 bytes, RTL CSS 6536 bytes, metadata 181 bytes. Use Git-tracked production assets for deployment after separate approval. Include LICENSE-shadcn.txt. Do not use an older dist folder. No server Node installation is required. Use the staging checklist below plus verify scoped portals, keyboard focus return, mobile menus, thumbnail fallback and style isolation against other plugins.

## Administration

- **Overview** shows the environment, plugin version, recorded verification, course counts, cache age and shortcuts. Opening a page reads local WordPress state only.
- **Courses** searches by name, key or post title, filters and sorts, and pages 20 rows at a time. Disabled mappings may have a price preview. Eligibility also requires a current validated catalogue. Refresh explicitly to load GHL data.
- **Settings** saves location and store IDs and tests the saved location on demand. Supply OAC_GHL_TOKEN only on the server. The browser receives a presence flag.
- **Diagnostics** shows versions, environment, configuration flags, last attempt and success times, cache state and fixed error messages. Earlier versions did not record connection timestamps. “No recorded test” is expected until this version records a test for this location/store.

The original option names, mapping scopes and five-minute transient are retained. No activation migration seeds, resets or enables saved rows. Operation history is a non-autoloaded oac_status_ option scoped by a hash of the location and store. Each operation keeps its latest result, attempt timestamp and last success. The cache remains authoritative for current quotes.

## Directory structure

```text
oac-commerce/
  .htaccess, oac-commerce.php
  includes/
    class-admin.php, class-rest.php, class-operations.php
    class-config.php, class-ghl-api.php, class-mappings.php, class-catalogue.php
    class-settings.php, class-catalogue-admin.php  (PHP fallback)
  src/       index.js, courses.js, ui.js, runtime.js, index.css, utilities.css
  scripts/   check-assets.cjs, release.cjs, jsx.cjs, sonner.cjs
  tests/     foundation.php, catalogue.php, rest.php, browser.cjs, host.js
  docs/      STATUS.md, previews/
  package.json, package-lock.json
  build/     generated JS, CSS and dependency metadata
  dist/      generated release folder
```

## Build and local tests

Use Node 22 and npm 10. Verified here with Node 22.24.0, npm 10.9.9 and PHP 8.2.36 x64. WordPress 6.3 and PHP 7.4 remain the declared minimums. No npm or PHP packages are needed on the web server beyond WordPress and its normal runtime.

```bash
cd /d/oac-development/oac-commerce
npm ci --ignore-scripts
npm start                # development watch, stop before building for production
npm run build            # production assets and dependency checks
for file in oac-commerce.php includes/*.php tests/*.php build/index.asset.php; do
  php -l "$file" || exit 1
done
php -d error_reporting=-1 -d display_errors=1 tests/rest.php
npm test
npm run release          # production rebuild and local allowlisted dist/oac-commerce
```

The release command refuses to replace an existing release directory. Archive the previous local output before another packaging run. The lockfile is part of the source changes and should be committed with package.json when Git writes are approved. Git tracks production JS, CSS, RTL CSS and PHP metadata in build/. Generated utility CSS, maps, node_modules, .tools and dist are excluded.

The REST suite includes both older suites. Run it after building so the React menu path is exercised. It uses WordPress, database and HTTP doubles without real credentials. Browser tests use webpack and puppeteer-core supplied by the locked WordPress scripts toolchain. They launch installed Chrome, defaulting to C:/Program Files/Google/Chrome/Application/chrome.exe. Set OAC_CHROME to a local Chromium executable if needed. The isolated test host loads the baseline components and simulated REST responses. No WordPress installation or GHL data is used. Run OAC_SCREENSHOTS=1 npm test in Git Bash to regenerate [local fixture screenshots](docs/previews/).

## Package compatibility

| WordPress package | Pinned build or source dependency | wp-7.2 registry tag inspected |
| --- | --- | --- |
| @wordpress/element | 5.12.2 | 10.0.1 |
| @wordpress/components | 25.1.12 | 43.0.1 |
| @wordpress/api-fetch | 6.32.2 | 8.0.1 |
| @wordpress/icons | 9.26.3 | 19.0.1 |
| @wordpress/i18n | 4.35.2 | 7.0.1 |
| @wordpress/scripts | 30.18.0 (build only) | 37.0.1 |

Source packages follow the wp-6.3 registry tags. Core 7.2 is owner-reported. The newer package exports were inspected locally, including primitives 5.0.1. This is a package-level compatibility check. Both WordPress runtimes still need integration testing. DataViews has no wp-6.3 tag, so the course list uses a semantic table and native controls. React state is page-local and requires no shared data store.

[WordPress scripts](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-scripts/) and [dependency extraction](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-dependency-extraction-webpack-plugin/) generate index.asset.php. Classic JSX uses wp-element to avoid a newer JSX runtime requirement. The bundle imports wp-api-fetch, wp-components, wp-element, wp-i18n and the React and ReactDOM handles from core. Icon definitions are compiled into the bundle. React and ReactDOM are supplied by WordPress. Only the four registered admin screen hooks enqueue scripts and styles.

## Administration REST API

All paths below follow /wp-json/oac-commerce/v1. WordPress cookie authentication, matching logged-in user, manage_options, an X-WP-Nonce header for wp_rest and the exact HTTPS staging guard are required in every permission callback. GET calls do not contact GHL. Writes accept JSON with the revision returned by a GET. Include no token, remote URL or raw HTTP data.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | /overview | Counts, status and revision |
| GET, PUT | /settings | Read or save ids with location_id and store_id |
| POST | /connection | Verify the saved GHL location |
| GET | /catalogue | Mapping rows with current quotes, eligibility and linked post labels |
| POST | /catalogue/refresh | Explicit synchronous read-only GHL refresh |
| GET, POST | /mappings | List or create a mapping |
| PUT, DELETE | /mappings/{key} | Replace or remove a stable mapping |
| GET | /posts?search=... | Up to 30 published course posts per search |
| GET | /diagnostics | Sanitized technical and operational state |

Submit mapping fields key, name, product, price, lms, offer, enum, post (string ID or empty string) and enabled (boolean) inside mapping. Send confirmed=true for enabled saves or removals. Administrators must verify CRM and LMS identifiers. Server validation remains authoritative. A stale revision, duplicate or concurrent operation produces HTTP 409. Reload before retrying a conflict. Invalid data returns 400, access errors 401/403, upstream limiting 429, storage errors 500 and other upstream failures 502. The client prevents duplicate in-flight submissions. MySQL/MariaDB GET_LOCK and RELEASE_LOCK serialize operations per options table. If the host refuses advisory locks, mutations fail closed. Check support on staging.

## Release and fallback

Only package the reviewed contents of dist/oac-commerce. These include the plugin bootstrap, nine PHP classes, .htaccess, build/index.js, build/index.css and build/index.asset.php. Never publish the repository root, .git, .tools, node_modules, src, scripts, tests, docs, package files or maps. Review the server .htaccess before merging the additional development path protections. Preserve unrelated server changes. Apache rules require server support. Keep development files outside the web root regardless.

Previous GET bookmarks under options-general.php?page=oac-commerce and options-general.php?page=oac-courses redirect to the new Settings and Courses screens. For a temporary PHP fallback set `define( 'OAC_COMMERCE_LEGACY_ADMIN', true );` in untracked wp-config.php before WordPress loads. The original pages then appear under Settings. Missing production assets also trigger fallback. Remove the constant after verifying the new build. The switch changes the UI and retains REST permissions and data. It does not restore an earlier plugin version.

## Manual Phase 2.2 staging verification after approval

1. Capture a backup and review the v0.2.0 settings, mapping count, statuses and existing server rules. Install only the reviewed release after explicit authorization. Keep the same server credential. Confirm admin navigation, old bookmarks and unchanged IDs/mappings. Test the fallback and return to React.
2. Verify Overview has no automatic GHL calls. Confirm plugin assets are absent from unrelated administration pages and the frontend. Check mobile layout, keyboard focus and dialog dismissal on actual WordPress 7.2. Test the minimum supported WordPress and PHP versions separately.
3. Confirm subscriber and anonymous denial. Test missing, expired and swapped nonces, mismatched cookies and unapproved environments. Inspect browser data and sanitized server, proxy and debug logs for credential exposure. Recheck protected paths and confirm no development files were shipped.
4. With authorized read access, test the saved connection and inspect timestamps. Refresh and compare all four prices to GHL. Check preview versus eligibility, expired quotes, recovery from failures and the five-minute boundary. Do not change upstream data.
5. Use approved test mappings to search published courses, add a fifth mapping, edit, confirm enabling, disable and confirm deletion. Test duplicate and immutable keys and a post that is no longer published. Validate stale saves in two tabs and database lock behavior. Complete pending Phase 2 checks below.

## Server configuration and GHL contract

1. Set `WP_ENVIRONMENT_TYPE` to `staging` through WordPress server configuration. The request, WordPress Address and Site Address must all use HTTPS on `staging.onlineastrologyclasses.com` with default port 443. Configure trusted proxy TLS detection correctly if applicable. The guard disables saving and testing on other sites.
2. Provide `OAC_GHL_TOKEN` to the PHP worker through the server secret manager or an untracked wp-config.php constant before WordPress loads. A defined constant takes precedence, even if invalid. Use a location-scoped private integration with `locations.readonly`, `products.readonly` and `products/prices.readonly`. Keep the value out of Git, forms, shell history and diagnostics. Disable HTTP header capture or redact Authorization in external debug plugins, proxies and monitoring before testing. WordPress HTTP hooks can inspect outbound headers.
3. Activate OAC Commerce. In **OAC Commerce > Settings**, enter location ID `x31fkxV6KjWe48HYdq6S` and test store ID `lV7Zrt0I7DdKpdWx34R3` from START.md. Save identifiers. The store ID is required for catalogue refresh. Only the two validated public IDs are stored in the non-autoloaded `oac_commerce_ids` option. Deactivation preserves them.
4. With separate authorization for network testing, select **Test saved location**. This issues one GET to `https://services.leadconnectorhq.com/locations/{locationId}` using the saved ID, TLS verification, no redirects, a 10-second timeout and a 256 KiB body limit. No automatic retries. Reloading a submitted form may repeat the request if the browser resubmits it.
5. Expect success only for HTTP 200 with a matching string `location.id`. Record the result without headers, bodies or secrets. Success verifies location access only. The owner separately verified v0.2.0 store and price retrieval.

The [versioned HighLevel location reference](https://marketplace.gohighlevel.com/docs/2021-07-28/ghl/locations/get-location) documents the requested `2021-07-28` version. The [default reference](https://marketplace.gohighlevel.com/docs/ghl/locations/get-location) displays `v3`. The client pins the requested version for this operation only.

### Staging enrolment background processing and live-migration gate

The confirmed root cause was the shared `Config::staging()` check requiring `is_ssl()` and `HTTP_HOST`, which are not set for the server's WP-CLI process. The staging host disables traffic-triggered WP-Cron. Its existing server-level cron must run `wp cron event run --due-now` every minute; the plugin does not change Hostinger cron configuration. Enrolment processing can run under CLI only when `PHP_SAPI === 'cli'`, `WP_CLI === true`, WordPress environment type is `staging`, and both configured home and site URLs match the exact approved HTTPS staging host. HTTP requests keep the existing HTTPS, host, webhook-secret, REST permission and nonce checks. Enrolment/test flags and the ISO start boundary remain mandatory.

On plugin bootstrap, enabled staging installs schedule queue recovery, including existing installations that are not reactivated. Recovery walks persisted job options with a stored cursor, schedules at most ten recoverable jobs per pass, restores missing worker events and interrupted jobs, and honors retry timestamps. Completed, failed, quarantined and manual-review orders are not auto-run; recovery does not import historical orders or bypass authoritative payment checks. Diagnostics expose CLI configuration eligibility, a sanitized block reason, worker/recovery timestamps, stranded queued count and next scheduled events.

**Acceptance test for the existing stranded order:** after an approved staging deployment and configuration review, verify that the order was created after `OAC_COMMERCE_ENROLMENT_START_AT` and is a known test payment; confirm the staging flags and exact URLs; invoke the host's existing `wp cron event run --due-now`, allow the initial 60-second recovery schedule and next cron tick, and inspect Diagnostics. Confirm worker/recovery timestamps advanced, the order left `queued`, attempts/checkpoints are retained, and only one LMS grant and associated record exist. Run the command again and confirm no duplicate fulfilment. This test was not run during local implementation.

This is not a production-readiness decision or live-migration approval. Production release still requires separately approved live payment/provider validation and a production architecture/security review. Staging test-enrolment restrictions remain in effect.

## Acceptance checks for an authorized WordPress environment

- Verify administrator access, denial for a subscriber, and rejection of missing, altered and exchanged nonces for both forms.
- Confirm invalid or array-valued IDs leave saved values intact. Verify no HTTP call on page load, saving or missing credentials.
- Confirm mismatched hosts, a production environment and insecure requests prevent saving and testing.
- Use simulated failures to inspect handling of 401, 403, 404, 429, 5xx, timeout, redirect, malformed JSON and mismatched location. Confirm no secrets or raw payloads in page output or logs.
- Record real connection results separately in [the progress record](docs/STATUS.md). Stop for Phase 1 review.

## Dynamic catalogue

Open **OAC Commerce > Courses** on authorized staging. Both location and store must be saved. The four START.md examples are defaults for the OAC location. They begin disabled. A disabled row can show a price preview and is excluded from the enabled catalogue.

1. Select **Refresh catalogue**. Confirm the UTC timestamp, correct store and current prices against HighLevel. A passive page view never calls HighLevel. When the five-minute snapshot expires, refresh again. An incomplete refresh invalidates the previous snapshot.
2. Choose **Edit** or **Add course**. Supply a unique permanent lowercase key starting with a letter, display name, 24-character lowercase hexadecimal payment product and price IDs, LMS product and offer UUIDs, and optionally select a published WordPress course by title and ID. An existing key cannot be renamed. To remove a row, select Remove and confirm in the dialog.
3. Leave the CRM value empty and the course disabled until the CRM schema and LMS associations have been independently checked. Only master_of_astrology was verified in the brief. Enabling is an administrator attestation. The plugin does not read CRM or LMS data. A course key, payment product, payment price, nonempty CRM value or linked post cannot be reused.
4. Save and refresh. Confirm only eligible enabled rows show Available. No plugin or theme edits are needed to add courses. Changes to mappings or identifiers invalidate the transient.

### API and storage

The WordPress HTTP client uses [List Products](https://marketplace.gohighlevel.com/docs/ghl/products/list-invoices) and [List Prices for a Product](https://marketplace.gohighlevel.com/docs/ghl/products/list-prices-for-product). Both use Version v3, locationId, limit 50 and zero-based offset. Product requests also include storeId and includedInStore=true. The price endpoint runs independently of hasPrices. Pages have a 2 MiB response cap and a 10-second timeout each. Product totals support a single total object in an array or a numeric count. Price totals are numeric. Advance by actual page length until all IDs are collected. Reject inconsistent totals, duplicate IDs or empty intermediate pages.

Mapping options use a location/store hash and are not autoloaded. The oac_catalogue_v2 transient holds a mapping fingerprint, UTC timestamp and quotes only. No API bodies or credentials are persisted by the plugin. Prices are positive INR amounts in integer paise. Unsupported currencies, sub-paise precision, invalid availability and unmapped IDs yield no quote. Store availability must be explicitly true, the product type must be DIGITAL or digital, and the price must be one_time without variant options. Optional status and inventory fields are checked when present. Price identity comes from the dedicated product route plus any returned product reference. Confirm these assumptions against the actual store before enabling anything.

### Manual Phase 2 verification after deployment approval

- Preserve server changes, particularly .htaccess. Compare the deployed and local copies before any future release. Do not ship tests, Git metadata, development documentation or secrets.
- Confirm the saved location test still succeeds. Inspect the two list responses securely for field names, totals, digital type, store filters, availability, INR units and mapping matches. Avoid recording secrets or full responses.
- Compare the four previews to current GHL values. Add a fifth mapping using an existing approved test product if available. Verify edit, disable, remove, cache expiry and refresh. Keep unverified CRM mappings disabled. Do not change upstream data for these checks.
- Confirm a subscriber cannot open the page or invoke either action. Verify missing, altered and exchanged nonces fail without data changes or outbound requests. Review sanitized server, plugin and proxy logs for credential exposure.
- Confirm .git/HEAD, .git/config, README.md, docs/STATUS.md and test files remain inaccessible. Record the actual results separately from local simulations.
