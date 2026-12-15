# OAC Commerce 0.2.0

The foundation provides **Settings > OAC Commerce** for administrators. It stores a location ID and optional store ID, then lets an administrator explicitly test the saved location. Activation has no setup side effects. There are no frontend features, scheduled requests, REST routes or GHL writes.

## Requirements

The plugin declares WordPress 6.3 and PHP 7.4 as compatibility targets based on the theme header. Confirm actual staging versions and use a supported PHP release. The plugin uses WordPress core and PHP JSON. It has no package manager or theme dependencies.

## Local verification in Git Bash

Run from the repository when PHP CLI is available. Replace `php` with the quoted absolute path to php.exe if needed.

```bash
cd /d/oac-development/oac-commerce
for file in oac-commerce.php includes/*.php tests/*.php; do
  php -l "$file" || exit 1
done
php -d error_reporting=-1 -d display_errors=1 tests/catalogue.php
```

The catalogue suite runs the foundation suite first. It uses namespaced WordPress doubles, a generated fake credential and an in-memory HTTP stub. It exits nonzero on failure. It needs no WordPress installation, network, real credential or additional packages. It cannot establish actual activation, WordPress nonce behavior or connectivity.

For a future disposable WordPress test, place the plugin directory under `wp-content/plugins/oac-commerce` in the isolated copy and activate from Plugins. With a non-staging host, verify administrators see only a blocked message and other roles cannot open the page. Verify the frontend is unchanged. Do not bypass the guard or point a local installation at the real staging hostname.

## Staging configuration after separate authorization

1. Confirm the actual staging runtime, backups and authorization before installing. Use the bootstrap and includes directory in the plugin folder. Keep tests and development files outside the web root.
2. Set `WP_ENVIRONMENT_TYPE` to `staging` through WordPress server configuration. The request, WordPress Address and Site Address must all use HTTPS on `staging.onlineastrologyclasses.com` with default port 443. Configure trusted proxy TLS detection correctly if applicable. The guard disables saving and testing on other sites.
3. Provide `OAC_GHL_TOKEN` to the PHP worker through the server secret manager or an untracked wp-config.php constant before WordPress loads. A defined constant takes precedence, even if invalid. Use a location-scoped private integration with `locations.readonly`, `products.readonly` and `products/prices.readonly`. Keep the value out of Git, forms, shell history and diagnostics. Disable HTTP header capture or redact Authorization in external debug plugins, proxies and monitoring before testing. WordPress HTTP hooks can inspect outbound headers.
4. Activate OAC Commerce. In **Settings > OAC Commerce**, enter location ID `x31fkxV6KjWe48HYdq6S` and test store ID `lV7Zrt0I7DdKpdWx34R3` from START.md. Save identifiers. The store ID is required for catalogue refresh. Only the two validated public IDs are stored in the non-autoloaded `oac_commerce_ids` option. Deactivation preserves them.
5. With separate authorization for network testing, select **Test saved location**. This issues one GET to `https://services.leadconnectorhq.com/locations/{locationId}` using the saved ID, TLS verification, no redirects, a 10-second timeout and a 256 KiB body limit. No automatic retries. Reloading a submitted form may repeat the request if the browser resubmits it.
6. Expect success only for HTTP 200 with a matching string `location.id`. Record the result without headers, bodies or secrets. Success verifies location access only. Store access and other API scopes remain untested.

The [versioned HighLevel location reference](https://marketplace.gohighlevel.com/docs/2021-07-28/ghl/locations/get-location) documents the requested `2021-07-28` version. The [default reference](https://marketplace.gohighlevel.com/docs/ghl/locations/get-location) displays `v3`. The client pins the requested version for this operation only.

## Acceptance checks for an authorized WordPress environment

- Verify administrator access, denial for a subscriber, and rejection of missing, altered and exchanged nonces for both forms.
- Confirm invalid or array-valued IDs leave saved values intact. Verify no HTTP call on page load, saving or missing credentials.
- Confirm mismatched hosts, a production environment and insecure requests prevent saving and testing.
- Use simulated failures to inspect handling of 401, 403, 404, 429, 5xx, timeout, redirect, malformed JSON and mismatched location. Confirm no secrets or raw payloads in page output or logs.
- Record real connection results separately in [the progress record](docs/STATUS.md). Stop for Phase 1 review.

## Dynamic catalogue

Open **Settings > OAC Courses** on authorized staging. Both location and store must be saved. The four START.md examples are defaults for the OAC location. They begin disabled. A disabled row can show a price preview and is excluded from the enabled catalogue.

1. Select **Refresh catalogue**. Confirm the UTC timestamp, correct store and current prices against HighLevel. A passive page view never calls HighLevel. When the five-minute snapshot expires, refresh again. An incomplete refresh invalidates the previous snapshot.
2. Expand **Edit mapping** or **Add a course**. Supply a unique permanent lowercase key starting with a letter, display name, 24-character lowercase hexadecimal payment product and price IDs, LMS product and offer UUIDs, and optionally a published WordPress course post ID. An existing key cannot be renamed. To remove a row, select Confirm removal and then Remove mapping.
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
