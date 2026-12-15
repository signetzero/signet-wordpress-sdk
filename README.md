# Signet WordPress SDK

One PHP file that adds [Signet](https://signetzero.com/) licensing to a WordPress plugin or theme: license activation, entitlement checks, a settings page and one-click updates for licensed sites.

**SDK version 1.3.19** (`SDK_VERSION` in the file). MIT License, see [LICENSE](LICENSE).

The full guide is at [signetzero.com/docs/sdks/wordpress-sdk](https://signetzero.com/docs/sdks/wordpress-sdk/), and [Add license checks to a WordPress plugin](https://signetzero.com/docs/sdks/add-license-checks-wordpress-plugin/) walks through a whole plugin.

## Get the File for Your Product

Download it from the Signet console under **Products > your product > Integration**. The download gives the class and the text domain your product's own names, so two plugins using Signet never clash on one site.

The file in this repository is the canonical copy, with the placeholder class `Signet_Client` and the text domain `signet-sdk`. The console serves the same code with only those two names changed.

## Quick Start

```php
require_once __DIR__ . '/class-signet-client.php';

$signet = new Signet_Client( array(
    'product'     => 'my-plugin',                              // Signet product slug
    'server'      => 'https://api.example.com/t/your-account', // Server URL from Settings
    'public_key'  => '<hex from the Integration page>',
    'plugin_file' => __FILE__,                                 // enables updates
    'version'     => '1.0.0',
    'name'        => 'My Plugin',
) );

if ( $signet->has( 'pro' ) ) {
    // premium code
}
```

Boot it once and early, on `plugins_loaded` or in your main class constructor. It needs PHP 7.4 or newer.

## Configuration

| Key | Required | Default | Notes |
|---|---|---|---|
| `product` | yes | none | Must match the Signet product slug exactly. |
| `server` | yes | none | Your account's Server URL. A site owner may override it from `wp-config.php`, because every answer still has to verify against your key. |
| `public_key` | yes | none | **Compile it in.** See the rules below. |
| `plugin_file` | no | none | `__FILE__` of the main plugin file. Without it there are no updates and no provenance. |
| `version` | no | none | Your current version, used to decide whether an update is available. |
| `name` | no | `product` | Display name on the settings page. |
| `channel` | no | `stable` | Release channel to follow. |
| `settings_page` | no | `true` | `false` if you build your own license screen. |

## What You Get

```php
$signet->is_active();          // licensed, not expired, valid for this site
$signet->has( 'pro' );         // entitlement check
$signet->license();            // the verified payload, or null
$signet->activate( $key );     // returns true or WP_Error
$signet->deactivate();         // frees the seat
$signet->revalidate();         // manual refresh; returns whether the server answered
$signet->masked_key();         // ABCDE••••••••••••••VWXYZ, safe to show
$signet->provenance();         // ['build'=>…, 'issued'=>…, 'ref'=>…] or []
```

Updates show under **Dashboard > Updates** on licensed sites only, through the normal WordPress flow. You write no extra code for them.

## Four Rules

1. **Use the file as downloaded.** There is nothing in it to edit, and an edited copy stops receiving fixes.
2. **Compile `public_key` into the plugin.** Never let `wp-config.php` override it, because whoever supplies the key supplies the signatures it checks.
3. **No master key, no "unlocked" filter, no `wp-config.php` bypass.** Anyone can set those for themselves.
4. **Leave `signet-provenance.php` out of your build.** Signet writes that file into each copy it serves to name the license that downloaded it, so a copy in your build would make every download claim the same origin.

## Offline First

The license is a signed payload that the site verifies on every use, with no network call. A background re-check runs every 3 to 7 days, spread out so sites don't all call at once.

- **Network error, 5xx or an unexplained 404:** nothing changes, and the SDK tries again sooner. An outage or a server move can't unlicense a paying customer.
- **`revoked`, `refunded`, or a 404 that says `Unknown license key for this product` or `Instance not activated`:** the license is dropped, and the plugin falls back to its unlicensed behavior.
- **Expiry:** updates stop, and after the grace period `has()` returns false for every entitlement. The site keeps working and loses no data, so build an unlicensed path you'd be happy for a lapsed customer to land on.

A 200 answer without a license in it is refused rather than stored, because a captive portal answers with HTML and status 200. A re-check only replaces a stored license with something that verifies as one.

## Before the First Update Check

Create the product and a plan in the console, then publish a release under **Releases**. Until a release exists, update checks get a 404 "No releases", which the SDK reports like a license problem. [Ship an update](https://signetzero.com/docs/releases/ship-an-update/) shows the steps.

## Tests

```
WP_PLUGGABLE=/path/to/wordpress/wp-includes/pluggable.php php tests/sdk-smoke.php
```

It stubs WordPress and runs the paths that fail silently: the update filter that decides whether the auto-update toggle appears, and the settings page. It exits non-zero on any failure.

`WP_PLUGGABLE` points at any WordPress copy, so the test can check that the SDK calls no pluggable function before WordPress loads it.

## Finding Old Copies

Search for the class declaration rather than `SDK_VERSION`, because copies older than 1.2.0 don't have the constant.

```bash
grep -rl "class Signet_Client" --include=class-signet-client.php . | while read f; do
  v=$(grep -o "SDK_VERSION = '[0-9.]*'" "$f" | grep -o "[0-9.]*")
  echo "${v:-older-than-1.0.1}  $f"
done
```

## Security

Please report a weakness privately to security@signetzero.com, as [SECURITY.md](SECURITY.md) explains.

## Changelog

| Version | Change |
|---|---|
| 1.3.19 | The license checksum moved to its own small option, `signet_<product>_mac` (autoloaded), so reading a license never rewrites the license row: in 1.3.17 and 1.3.18 a page view that verified a row could overwrite an activation, a re-check or a deactivation that landed during its signature check. Activation and re-checks remember the license they just verified, so the server's fresh signature at each re-check no longer costs a page view one full check. Only a row for this product and this site gets a checksum. A key whose license dropped still asks for the package, so the update screen shows the server's reason (expired, refunded) instead of a bare "Download failed." `version` is optional: a client built without it (an uninstall routine) deactivates without a warning. Plugins that clean up on uninstall should delete `signet_<product>_mac` too; `deactivate()` does |
| 1.3.18 | The built-in license page shows the key masked and never in full (left empty, the Activate box means the stored key), and has a Refresh button that asks the server at once and says whether it answered. `revalidate()` now returns true only for a certain answer (a license this site verified, or revoked, refunded or gone); a 429, a 200 that isn't JSON or an "ok" this site can't verify return false and retry in 6 hours. A damaged option row (a serialized object, a non-string key or license) reads as no license instead of a PHP 8 TypeError. A forced "Check again" asks the server once per request instead of twice. On multisite, a network whose main site is unlicensed is offered updates when another site in it (the first 100 are searched) holds an active license, preferring one that still gets updates and skipping archived, spam and deleted sites; the check and the download use that site's key and seat. The cached update answer is network wide (a site transient), so activating on a subsite clears what the main site cached, and deactivating clears it too |
| 1.3.17 | Faster license checks on hosts without the sodium PHP extension. A license that passed the full signature check is stored with a keyed checksum (field `mac` in the same `signet_<product>` option, an HMAC keyed by `AUTH_KEY` and `SECURE_AUTH_SALT` from wp-config.php), so later page loads compare a checksum in well under 1 ms instead of verifying the signature in pure PHP, which took 40 to 250 ms. A new or renewed license, changed salts or an edited row are verified in full once. Sites without both salts set keep verifying in full on every request. Nothing to change in the plugin |
| 1.3.16 | Sites that give each language its own domain (WPML, Polylang) keep their license on every domain. The license is bound to the home address saved in Settings > General, not the address a page is served from, so a translated domain no longer reads as unlicensed and a background check that runs there no longer removes the license for the whole site; activations made before 1.3.16 keep working |
| 1.3.15 | Comments only: the header example uses a placeholder server, and references to internal files and commands are gone. No product needs a new release for it |
| 1.3.14 | The settings page shows "updates until" and "updates ended" for licenses whose date ends updates and not the plugin (plan option "After expiry"). Older copies show such a license as lifetime; both keep working |
| 1.3.13 | The file states its license (MIT, Signet). A comment only: no product needs a new release for it |
| 1.3.12 | Activating a license and each re-check clear the cached update answer under the key the update check actually uses (one per installed version, since 1.3.5). They cleared an unversioned key nothing reads, so a site activated or renewed after an update check could wait up to 6 hours to be offered an update; "Check again" always worked. Found by a plugin maintainer |
| 1.3.11 | The package download hooks `upgrader_pre_download` last (`PHP_INT_MAX - 100`) instead of at 10. A plugin whose filter returns `false` whatever it is given used to discard the download, so core fetched the package again without the key and the update failed with "Download failed. Not Found". Seen on a customer site |
| 1.3.10 | The settings page status reads "Active: Pro plan, expires ..." with a colon instead of an em dash. Strings only: translations of the two status lines need updating |
| 1.3.9 | The update check sends the license key in an `X-License-Key` header instead of the URL, which proxies and CDNs log. `?force-check=1` skips the cached answer only for a user who can update plugins. An activation error whose `detail` is not text (a 422 lists its problems) reads "Activation failed" instead of handing an array to the caller. Needs a Signet server that reads the header on `/v1/update`. Found by a security audit |
| 1.3.8 | A refused update download reads like WordPress's own failure, with the server's reason ("Download failed. License expired. Renew to receive updates."); 1.3.7 showed only "Forbidden". A relative redirect is resolved instead of failing. Found by an end to end run in WordPress 7.1.4 (update screen, WP-CLI, auto-update, revoked and expired keys, a mixed-SDK site) |
| 1.3.7 | The license key is no longer in the update's package URL, which WordPress prints as "Downloading update from ...". The SDK fetches the package itself and sends the key in an `X-License-Key` header, to the license server only (never to a storage host it redirects to). Needs a Signet server that reads the header |
| 1.3.6 | A 404 removes the license only when the server says why (`Unknown license key for this product` or `Instance not activated`); any other 404, such as a proxy or wrong URL, keeps the license and retries in 6 hours |
| 1.3.5 | Update checks and downloads name the site, so a release shows how many installs downloaded it and run it; the first check after an update reports the new version at once (the answer is cached per version) |
| 1.3.4 | After an update, the same update is no longer offered again (the version on disk is compared, not the one loaded before the update) |
| 1.3.3 | Activation is bound to this product and this site: a license for plugin A no longer activates plugin B |
| 1.3.2 | `random_int()` instead of `wp_rand()`: pluggable functions don't exist when a plugin file loads, and the call was a white screen on every site |
| 1.3.1 | A license is verified before it is stored, in both writers (`activate()` and `revalidate()`). Before, anything able to answer a request could replace a working license |
| 1.3.0 | Per-product class name and text domain, both set on download; `no_update` so the auto-update toggle appears; settings page translated and collects the purchase email |
| 1.2.0 | `provenance()` and `masked_key()`; provenance shown on the settings page |
| 1.1.0 | `activate()` refuses a 200 with no payload; `revalidate()` will not overwrite a license with a non-license |
| 1.0.1 | `verify_signed()` hex guard and `catch ( Throwable )`: a mangled license row was fatal on hosts using the sodium polyfill |

## Other languages

Signet has SDKs for ten languages, all built on the same client spec: see
[Signet SDKs](https://signetzero.com/docs/sdks/).
