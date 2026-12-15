# OAC Commerce 0.1.0

Phase 1 adds **Settings > OAC Commerce** for administrators. It stores a location ID and optional store ID, then lets an administrator explicitly test the saved location. Activation has no setup side effects. There are no frontend features, scheduled requests, REST routes or GHL writes.

## Requirements

The plugin declares WordPress 6.3 and PHP 7.4 as compatibility targets based on the theme header. Confirm actual staging versions and use a supported PHP release. The plugin uses WordPress core and PHP JSON. It has no package manager or theme dependencies.

## Local verification in Git Bash

Run from the repository when PHP CLI is available. Replace `php` with the quoted absolute path to php.exe if needed.

```bash
cd /d/oac-development/oac-commerce
for file in oac-commerce.php includes/*.php tests/*.php; do
  php -l "$file" || exit 1
done
php tests/foundation.php
```

The CLI suite uses namespaced WordPress doubles, a generated fake credential and an in-memory HTTP stub. It exits nonzero on failure. It needs no WordPress installation, network, real credential or additional packages. It cannot establish actual activation, WordPress nonce behavior or connectivity.

For a future disposable WordPress test, place the plugin directory under `wp-content/plugins/oac-commerce` in the isolated copy and activate from Plugins. With a non-staging host, verify administrators see only a blocked message and other roles cannot open the page. Verify the frontend is unchanged. Do not bypass the guard or point a local installation at the real staging hostname.

## Staging configuration after separate authorization

1. Confirm the actual staging runtime, backups and authorization before installing. Use the bootstrap and includes directory in the plugin folder. Keep tests and development files outside the web root.
2. Set `WP_ENVIRONMENT_TYPE` to `staging` through WordPress server configuration. The request, WordPress Address and Site Address must all use HTTPS on `staging.onlineastrologyclasses.com` with default port 443. Configure trusted proxy TLS detection correctly if applicable. The guard disables saving and testing on other sites.
3. Provide `OAC_GHL_TOKEN` to the PHP worker through the server secret manager or an untracked wp-config.php constant before WordPress loads. A defined constant takes precedence, even if invalid. Use a location-scoped private integration with `locations.readonly`. Keep the value out of Git, forms, shell history and diagnostics. Disable HTTP header capture or redact Authorization in external debug plugins, proxies and monitoring before testing. WordPress HTTP hooks can inspect outbound headers.
4. Activate OAC Commerce. In **Settings > OAC Commerce**, enter location ID `x31fkxV6KjWe48HYdq6S` and optional test store ID `lV7Zrt0I7DdKpdWx34R3` from START.md. Save identifiers. Only the two validated public IDs are stored in the non-autoloaded `oac_commerce_ids` option. Deactivation preserves them.
5. With separate authorization for network testing, select **Test saved location**. This issues one GET to `https://services.leadconnectorhq.com/locations/{locationId}` using the saved ID, TLS verification, no redirects, a 10-second timeout and a 256 KiB body limit. No automatic retries. Reloading a submitted form may repeat the request if the browser resubmits it.
6. Expect success only for HTTP 200 with a matching string `location.id`. Record the result without headers, bodies or secrets. Success verifies location access only. Store access and other API scopes remain untested.

The [versioned HighLevel location reference](https://marketplace.gohighlevel.com/docs/2021-07-28/ghl/locations/get-location) documents the requested `2021-07-28` version. The [default reference](https://marketplace.gohighlevel.com/docs/ghl/locations/get-location) displays `v3`. The client pins the requested version for this operation only.

## Acceptance checks for an authorized WordPress environment

- Verify administrator access, denial for a subscriber, and rejection of missing, altered and exchanged nonces for both forms.
- Confirm invalid or array-valued IDs leave saved values intact. Verify no HTTP call on page load, saving or missing credentials.
- Confirm mismatched hosts, a production environment and insecure requests prevent saving and testing.
- Use simulated failures to inspect handling of 401, 403, 404, 429, 5xx, timeout, redirect, malformed JSON and mismatched location. Confirm no secrets or raw payloads in page output or logs.
- Record real connection results separately in [the progress record](docs/STATUS.md). Stop for Phase 1 review.
