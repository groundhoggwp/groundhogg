# Add-on package signing

**Status: proposed, not built.**

Core installs and updates official add-ons with packages that the store at `my.groundhogg.io` hands out. Today the
only thing that says a package is genuine is that the store sent its URL. If the store is compromised, it can send
every site a malicious zip, and auto-updates install it with no one looking.

With signing, each release zip is signed with an ed25519 key that is kept off the store. Core ships the public key
and refuses any add-on package that doesn't carry a valid signature. A compromised store can still refuse to serve
updates. It can't make a site install code Groundhogg didn't sign.

## Threat model

- **Covered:** the store, its database, or its file storage is compromised and serves a different zip, a different
  package URL, or a different add-on in place of the requested one.
- **Covered:** the store serves an older signed release of an add-on in place of a newer one (downgrade to a version
  with a known hole) on the update path.
- **Not covered:** the signing key itself is stolen (see [Key rotation](#key-rotation)). Also not covered: core
  itself, which updates from wordpress.org and never from the store. That's why the trusted keys can live in core:
  a store compromise can't change them.
- **Not covered:** a fresh install (not an update) can still be given an older signed release. It's genuine code,
  just not the latest. The next update check fixes it.

## What is signed

Not the zip alone, but a short manifest that ties the zip to one add-on and one version:

```
groundhogg-package:1
slug:groundhogg-pro
version:3.6.2
sha384:<hex sha384 of the zip>
```

Lines are joined with `\n`, with no trailing newline. The signature is the ed25519 detached signature of those bytes,
base64-encoded.

The site builds this manifest itself, from the slug it expects (from `Extension_Upgrader::$file_map`), the version
the store advertised (`new_version`), and the hash of the file it downloaded. Nothing from the store is parsed into
the manifest. Signing only the hash, like wordpress.org does, would let a compromised store serve a genuine zip of
add-on A as an update to add-on B, or an old release in place of a new one.

## Where the signature comes from

A new field in the store's `get_version` response, both the single and the batch forms that
`get_package_info_from_store()` and `maybe_batch_get_package_info_from_store()` read:

```json
{ "new_version": "3.6.2", "package": "https://my.groundhogg.io/...", "signatures": [ "base64...", "base64..." ] }
```

A list, so a package can carry signatures from two keys while keys are rotated.

This is used in place of a detached `.sig` file because store package URLs are tokenized EDD download URLs, not
paths ending in `.zip`, so WordPress's "append `.sig`" convention has nothing to append to. A field also needs no
second request and fits the batch response. The signature's source doesn't need to be trusted: it's checked
against keys in core, so wherever it comes from, the store can't forge one.

The response object, with `signatures`, is what core already returns from `check_for_updates_w_update_uri()` and
`legacy_update_check()`. WordPress stores it as is in the `update_plugins` transient, so the signatures are there at
download time.

## Where the public key lives

In code, in a new `Groundhogg\Package_Signatures` class (`includes/extensions/package-signatures.php`):

```php
const TRUSTED_KEYS = [
	'<base64 ed25519 public key #1>', // current signing key
	'<base64 ed25519 public key #2>', // standby, private half in cold storage
];
```

Not in an option or anything the store can reach, and not added to WordPress's `wp_trusted_keys` filter. That filter
is global, so the key would be trusted for wordpress.org packages as well, and WordPress soft-fails on errors by
default.

## The verifying hook

`Package_Signatures` hooks `upgrader_pre_download` (`WP_Upgrader::download_package()`), which runs for every plugin
install and update, whether from wp-admin, auto-updates, WP-CLI, `Extension_Upgrader::remote_install()` (the
`groundhogg/install-extension` ability and `wp groundhogg-license install_activate`), or "Install Now" in the plugin
details modal.

```
upgrader_pre_download( $reply, $package, $upgrader, $hook_extra )
```

1. If `$reply` is already set, or `$package` isn't an `http(s)` URL (a zip the admin uploaded), return `$reply`
   untouched.
2. **Work out whether this is a Groundhogg add-on package**, and which one:
   - `$hook_extra['plugin']` is in `$file_map` (updates). Its signatures and `new_version` are on the
     `update_plugins` transient entry for that plugin.
   - `$package` is a URL core handed out earlier in the request. `remote_install()` and `plugins_api_filter()`
     record `download_link => [ item_id, version, signatures ]` in a static map before the install runs.
   - Otherwise, if the host is the store's host, refuse, because the store sent an add-on package core can't place.
     Anything else isn't ours: return `$reply`.

   Matching on the plugin file and on the URLs core handed out, not only on the host, matters. A compromised store
   could point `package` at another host.
3. Refuse non-`https` package URLs.
4. Download with `download_url( $package )`, the same call WordPress would make.
5. Refuse if `new_version` is lower than the installed version (updates only).
6. Build the manifest, then try each signature against each trusted key with
   `sodium_crypto_sign_verify_detached()`. Skip signatures and keys that don't decode to the right length.
7. If one verifies, return the temp file path, and WordPress carries on with that file. If not, delete the temp file
   and return a `WP_Error`.

Because the filter returns the downloaded file, WordPress doesn't download it a second time.

## On failure: refuse

Signature failures are hard failures: the package isn't installed and the add-on stays at its current version. A
warning that still installs protects no one, and auto-updates run with nobody there to read it.

- The `WP_Error` message: "The *Groundhogg Pro* package could not be verified as coming from Groundhogg, so it
  wasn't installed." with a link to a support doc. The upgrader skin shows it, and WordPress's auto-update failure
  email includes it.
- Error codes: `groundhogg_package_unsigned` (no signatures), `groundhogg_package_bad_signature` (none verified),
  `groundhogg_package_downgrade`, `groundhogg_package_unknown` (store host, unknown package),
  `groundhogg_package_insecure_url`. The error data carries the slug, version and hash, but never the package URL,
  because that holds the license key.
- **Escape hatch:** `define( 'GROUNDHOGG_ALLOW_UNSIGNED_PACKAGES', true );` in `wp-config.php` turns step 6 into a
  pass for packages with **no** signatures. It never passes a signature that fails. It's a constant, not an
  option or a filter the store could reach. It exists so a site isn't stuck if the store fails to sign a release.
  Support can point to it, and it should be removed afterwards.
- There's no "warn first" release. The store signs every product's current file **before** the core release that
  ships the check, so the check can be strict from its first release.

## Key rotation

- Two keypairs are generated at the start. Both public keys ship in core. The private half of #1 signs releases.
  The private half of #2 is kept offline and unused.
- **Planned rotation:** sign new releases with both keys for one core release cycle. Then remove #1 from
  `TRUSTED_KEYS`, sign only with #2, and add a new standby #3 in the same core release.
- **Key #1 stolen:** ship a core release (from wordpress.org, which the store doesn't control) that drops #1, and
  re-sign every product's current file with #2. Sites that haven't updated core yet still trust #1 until they do,
  so the release needs to go out quickly. The standby key is what makes this possible without a window where no
  key is trusted.
- Keys don't expire by date, unlike WordPress's `time() <` check. Rotation is done by core releases.

## Store side (EDD on my.groundhogg.io)

- **The private key is never on the store server**, or in its backups or CI secrets. Signing runs on the release
  machine, with the key in a password manager or hardware token, and is a step of the add-on release
  (`release-add-on`).
- **Sign the exact bytes the store will serve.** Releases are built from a git tag with `git archive`. The
  release step builds the zip locally from the tag, signs it, and uploads the zip and signature together. If the
  store keeps building zips itself, the release step must download the store's zip, check that it matches the
  local build of the tag, then sign that.
- A signing script (`bin/sign-package.php`, a few lines of `sodium_crypto_sign_detached()`) takes the zip, slug,
  version and key, and prints the base64 signature. It runs `Package_Signatures`'s own verifier on the result
  before printing it.
- Store the signatures as meta on the product's file for that version. When the version or the file changes, the
  meta is cleared, so a stale signature is never served with a new file.
- Add `signatures` to the `get_version` response (EDD Software Licensing's `edd_sl_license_response` filter, and
  the batch handler). For beta versions, send the signatures of the beta file when that's the package served.
- Nothing may change the zip after signing. No per-license watermarking or rewritten headers.
- An audit command lists every product whose current (and beta) file has no signature that verifies. It must come
  back empty before the core release that turns on the check, and after every release.

## PHP 7.4 and the environment

- Core requires WordPress 6.9, which bundles `sodium_compat`, so `sodium_crypto_sign_verify_detached()` always
  exists, natively (PHP 7.2+ bundles ext-sodium) or polyfilled.
- WordPress skips verifying on a slow polyfill, but that's because it hashes and verifies large files with sodium.
  Here the zip is hashed with `hash_file( 'sha384' )`, which is native, and sodium only verifies a ~150-byte
  manifest, which is quick even with the polyfill. So there's no speed test, and "unsupported" is never a reason
  to skip the check.
- Decode with `base64_decode( $s, true )` and check lengths against `SODIUM_CRYPTO_SIGN_BYTES` and
  `SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES` before calling sodium. It throws `SodiumException` on bad lengths, so the
  call is wrapped in `try`/`catch`.
- No PHP 8 syntax. `hash_file`, `hash_equals` and sodium functions are all available on 7.4.

## Testing

- PHPUnit with a test keypair generated in the test, injected through a test-only way to replace
  `TRUSTED_KEYS`, never a public filter. Cases: valid signature, signature from an unknown key, signature over
  another slug or version, tampered zip, no signatures, downgrade, unknown package from the store host, a package
  URL on another host for a known plugin file, an uploaded local zip (untouched), and a non-Groundhogg plugin
  (untouched).
- On the dev site: point the store response at a re-zipped add-on and check the update is refused with the error
  above, and that the add-on stays on its current version.
