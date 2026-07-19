# phpEvoDirLis v6

[![CI](https://github.com/Salem874/phpEvoDirLis/actions/workflows/ci.yml/badge.svg)](https://github.com/Salem874/phpEvoDirLis/actions/workflows/ci.yml)

A one-file, drop-in directory listing script and light file manager for PHP. Copy `index.php` into a web-accessible directory and it renders that directory (and its sub-directories) as a responsive, accessible, light/dark-themed browsable listing — with optional uploads, drag-and-drop, zip extraction, image thumbnails, new-folder creation, file/folder deletion, and password + IP protection.

This is a from-scratch security-hardened rewrite of the classic **Evoluted Directory Listing Script** (see [Credit & lineage](#credit--lineage)). No Composer, no CDN, no database, no build step required to *use* it — the whole application, including every icon, is one self-contained PHP file.

## Features

- **Responsive, accessible UI.** Light/dark theming (follows the OS preference, with a manual toggle), keyboard-navigable, WCAG 2.2 AA-targeted markup (labelled controls, focus states, `aria-sort`, live regions for status/errors) — no Bootstrap, no jQuery.
- **Per-extension colour icons.** Hundreds of file types get a distinct, full-colour, dual-theme (light/dark) badge icon, generated at build time and embedded as inline `data:` SVGs — no icon font, no external image requests.
- **Uploads**, with drag-and-drop, multi-file support, and an extension + MIME allowlist restricted to inert file types (see [Security](#security)).
- **Zip extraction** for uploaded `.zip` files, with per-entry validation (no zip-slip, size/ratio/entry-count caps against zip bombs).
- **Image thumbnails** for JPEG/PNG/GIF/WebP, generated on the fly with GD, with a decompression-bomb guard.
- **New folders**, and **file/folder deletion** — both POST-only and CSRF-protected.
- **Password protection** (a `password_hash()` digest, never a plaintext password) and **IP allowlisting**.
- **Sort, filter, and breadcrumb navigation**, with hideable file types/names/extensions and dot-file/dot-directory filtering.
- **Fully self-contained response**: strict nonce-based Content-Security-Policy, hardened session cookies (`HttpOnly`, `SameSite=Strict`), and no inline `style=""` attributes anywhere in the markup.

## System requirements

- **PHP 8.4 or newer.** Built and tested locally on PHP 8.4; CI additionally runs the full test suite on PHP 8.5 on every push/PR (see [Building from source](#building-from-source-contributors)), so both the floor (8.4) and the target (8.5) are continuously verified. The built `index.php` refuses to run at all under an older PHP (`PHP_VERSION_ID < 80400`) rather than fail in some undefined way.
- **GD** — required for image thumbnails (`showThumbnails`).
- **ZipArchive** — optional, only needed if you want automatic `.zip` extraction on upload (`enableUnzipping`).
- **fileinfo** — required (used for MIME-sniffing uploads and listed files).
- **intl** — optional; used to Unicode-normalise (NFC) uploaded filenames. The script still works without it, just without that extra normalisation step.
- **No Composer, no CDN, no internet access at runtime.** Every asset (CSS, JS, and ~1,400 icon images) is embedded directly in `index.php`; nothing is fetched from anywhere else, at build time or at request time.

## Deploy

1. Download `index.php` from a [release](https://github.com/Salem874/phpEvoDirLis/releases) (or build it yourself — see below).
2. Drop it into the directory you want to list on your web server.
3. That's it — request the directory in a browser.

The script lists the directory it lives in (`startDirectory: '.'` by default) and everything under it. It does not need to be at your site's document root; put it in any sub-directory you want browsable.

## Configuration

Configuration is a single `EvdirConfig(...)` object literal, embedded near the top of `index.php` between two marker comments:

```php
// ===== BEGIN USER CONFIG (safe to edit) =====
return new EvdirConfig(
    startDirectory: '.',
    pageTitle: 'Evoluted Directory Listing Script',
    passwordProtect: false,
    passwordHash: '',
    // ...
);
// ===== END USER CONFIG =====
```

**Casual users:** open the built `index.php` in a text editor, change values inside that block, save. No rebuild needed — the values are read at request time.

**Contributors / anyone maintaining a fork:** the source of truth for that block is [`src/00-header.php`](src/00-header.php). Edit it there and run `php build.php` to regenerate `index.php` (this keeps the committed build reproducible from `src/` — see [Building from source](#building-from-source-contributors)).

The full option set — with defaults — lives in [`src/Config.php`](src/Config.php) (`EvdirConfig`'s constructor). The most commonly changed options:

| Option | Default | Purpose |
| --- | --- | --- |
| `startDirectory` | `'.'` | The directory this script is jailed to and lists, relative to the script itself. |
| `pageTitle` | `'Evoluted Directory Listing Script'` | Browser tab title and page heading. |
| `passwordProtect` | `false` | Require sign-in before the listing (and every action) is usable. |
| `passwordHash` | `''` | A `password_hash()` digest — see [Password protection](#password-protection). |
| `showSubDirectories` | `true` | List and allow browsing into sub-directories. |
| `showThumbnails` | `true` | Inline image thumbnails (requires GD). |
| `enableFilterForm` | `true` | Show the name-filter box above the listing. |
| `enableDirectoryCreation` | `true` | Allow creating new folders. |
| `enableDirectoryDeletion` | `true` | Allow deleting (empty or non-empty, recursively) folders. |
| `enableFileDeletion` | `true` | Allow deleting files. |
| `enableUploads` | `true` | Allow file uploads. |
| `enableMultiFileUploads` | `true` | Allow selecting/uploading more than one file at a time. |
| `overwriteOnUpload` | `false` | Whether re-uploading an existing filename replaces it. |
| `allowedUploadExtensions` | inert types only (images, pdf, txt/csv/md, zip/tar/gz, audio, video, office docs) | The upload extension allowlist. See [Security](#security) before widening this. |
| `allowedUploadMimeTypes` | matching MIME list | The upload MIME allowlist, checked against a content sniff (`finfo`), independently of the extension. |
| `maxUploadBytes` | `52428800` (50 MiB) | Hard per-file upload size cap. |
| `enableUnzipping` | `true` | Automatically extract uploaded `.zip` files (still subject to the allowlist and zip-slip protection, per entry). |
| `deleteZipAfterUploading` | `false` | Delete the `.zip` itself once it has been extracted. |
| `enableTheme` | `true` | Enable the light/dark theme toggle. |
| `enableIpWhitelist` | `false` | Restrict access to the IPs listed in `ipWhitelist`. |
| `ipWhitelist` | `['127.0.0.1']` | The allowed IP list, checked against `REMOTE_ADDR` only (see [Security](#security)). |
| `ignoredFileExtensions` | `['php', 'ini']` | File extensions never shown in the listing. |
| `ignoredFileNames` | `['.htaccess', '.DS_Store', 'Thumbs.db']` | Exact filenames never shown. |
| `ignoreDotFiles` / `ignoreDotDirectories` | `true` / `true` | Hide dot-prefixed files/directories. |

## Password protection

`passwordProtect` gates the entire listing and every mutating action (upload, create folder, delete) behind a sign-in form. The config stores a **`password_hash()` digest**, never a plaintext password — this is deliberate: the config lives inside `index.php`, which sits in the same web-accessible directory it serves, so a plaintext secret there would be one misconfiguration away from disclosure.

Generate a hash:

```sh
php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
```

Paste the output into `passwordHash`, and set `passwordProtect: true`:

```php
passwordProtect: true,
passwordHash: '$2y$12$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ01',
```

If `passwordProtect` is `true` but `passwordHash` is empty, the script fails closed (locks everyone out) rather than silently allowing access. Password verification uses `password_verify()` (constant-time) and the session ID is regenerated on every successful sign-in. Repeated failed attempts from the same session are throttled with an increasing delay.

## Security

**This script lists and can modify a directory that is itself web-accessible.** That single fact drives every hardening decision below, and every residual risk an operator needs to know about.

### Prerequisite: nginx operators must add an exec-block location

**If you run this behind nginx and enable uploads, you must add the block below, or an upload-allowlist gap becomes remote code execution.** The `.htaccess` shipped for the upload directory (`src/assets/htaccess-upload.txt`) only protects Apache; nginx ignores `.htaccess` entirely.

Add this to the nginx `server` block, scoped to the directory this script lists (adjust the path):

```nginx
location ^~ /path/to/listed-directory/ {
    location ~* \.(php|php[2-8]|phtml|pht|phar|phps|cgi|pl|py|rb|sh|bash|asp|aspx|jsp)$ {
        return 403;
    }
    # Make sure this directory is NOT also matched by a broader
    # `location ~ \.php$ { fastcgi_pass ...; }` block higher up that
    # would hand matching requests to PHP-FPM before this block applies.
}
```

Without this, a bug in the upload allowlist, a misconfiguration, or a future extension you add to `allowedUploadExtensions` without thinking it through could let an uploaded file execute as PHP.

### What's already hardened

- **Uploads** go through an ordered validation chain: extension denylist (blocks `.php`, `.phtml`, `.phar`, `.cgi`, `.sh`, `.htaccess`, and dozens more, including double-extensions like `shell.php.jpg`) **and** an extension allowlist **and** a content-sniffed MIME check that must agree with the extension — `text/plain` and `text/html` are deliberately excluded from the MIME allowlist, closing the classic "PHP source sniffed as text/plain" bypass.
- **Zip extraction** never calls `extractTo()`; every entry is validated individually (no absolute paths, no `..` traversal, no symlinks, per-entry and total size/ratio caps) before being written, and is subject to the same extension allowlist as a direct upload — a zip cannot smuggle in a `.php`.
- **Every path** (browsing, delete, create, preview) is resolved through a `realpath()`-based jail that only ever returns a path proven to be inside the listed directory (or `null`, which is treated as "refuse"), replacing the classic incomplete blacklist (`str_replace('..', '')`) patterns.
- **Every mutating action** (upload, create folder, delete file/folder) is POST-only, requires a valid per-session CSRF token, and — when `passwordProtect` is on — requires an authenticated session, checked *before* any filesystem call.
- **Output** is escaped through one funnel (`Html::esc`/`attr`/`url`), so filenames, breadcrumbs, and messages can never inject markup even when their content is attacker-controlled (e.g. a maliciously named file).
- **Response headers** include a strict, nonce-based Content-Security-Policy (no `'unsafe-inline'`), `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, and hardened session cookies (`HttpOnly`, `SameSite=Strict`, `Secure` when served over HTTPS).
- **No debug output.** There is no `print_r`/`var_dump` left in the shipped code, and PHP errors are logged, never displayed, so a stack trace can never leak a filesystem path to a visitor.

### Residual risk (read this)

Hardening reduces risk; it does not eliminate what the product fundamentally is. Understand these before exposing it to the internet:

1. **The listed directory is a live web root.** Even with a correct upload allowlist, any file type you *do* allow (e.g. `.html`, `.svg`) still executes/renders in your site's origin if requested directly (outside this script's own CSP). Keep the upload allowlist to inert types (images, documents, archives, media) and don't add markup-capable extensions unless you understand the trade-off.
2. **nginx needs the exec-block location above.** This is the single most dangerous gap if missed — see the prerequisite section.
3. **Run behind HTTPS.** The script sets the `Secure` cookie flag and HSTS only when it can already see the request arrived over HTTPS; it cannot force TLS itself. Over plain HTTP, the session cookie and login POST are exposed to network observers.
4. **Shared-secret, single-role authentication.** There is one password for all actions, no per-user identity, no audit trail. A leaked password is full control of the listed directory. This is not a multi-user access-control system.
5. **Brute-force throttling is best-effort.** The built-in throttle is per-session (an increasing delay after repeated failures); it has no persistent, cross-session, or cross-IP memory, so a distributed attacker or one who drops cookies between attempts can work around it. For internet-facing deployments, put a real rate limiter (fail2ban, a WAF, your reverse proxy) in front of it, and use a strong password.
6. **IP allowlisting trusts `REMOTE_ADDR` only.** The script deliberately never reads `X-Forwarded-For` or similar (those headers are trivially spoofable unless a trusted proxy is guaranteed to set them). If you're behind a reverse proxy, enforce the allowlist at the proxy, not here.
7. **GD/ZipArchive vulnerabilities are outside this script's control.** Thumbnail generation and zip extraction rely on your PHP build's libgd/libzip; keeping those patched is an OS-level responsibility. If you can't keep them current, consider disabling `showThumbnails`/`enableUnzipping` to reduce the attack surface.
8. **Directory deletion is recursive and has no undo.** Even fully jailed and gated, a delete of a non-empty folder removes everything under it permanently.

### Why `index.php` is ~1.4 MB

The file embeds roughly 1,400 full-colour, dual-theme (light + dark) SVG file-type icons as base64 `data:` URIs, plus all of the CSS and JS — nothing is loaded externally. This keeps the "drop in one file" promise, at the cost of file size. Configure your web server to gzip `text/html` responses (most do this by default) and the wire size drops substantially; this doesn't need any special-casing on your part.

## Building from source (contributors)

```text
src/
  00-header.php     the user-editable config block (source of truth — see Configuration)
  Config.php        EvdirConfig
  Path.php          the filesystem jail (EvdirPath)
  Auth.php          session hardening, authentication, throttling
  Csrf.php          CSRF token minting/validation
  Request.php       the only class that reads $_GET/$_POST/$_FILES/$_SERVER
  Listing.php       directory scanning, sorting, filtering
  FileOps.php       delete file/folder, create folder
  Upload.php        the hardened upload pipeline
  Archive.php       zip-slip-safe extraction
  Thumbnail.php     GD-based thumbnail streaming
  IconRegistry.php  extension -> icon slug/category mapping
  View.php          the Html escaping funnel + EvdirView
  Dispatcher.php    the front controller (routing, auth/CSRF gates, headers)
  assets/           app.js, hand-written CSS partials, icon generation inputs
  template/         page.php, the single HTML template
tests/
  run.php           dependency-free unit-test harness (no PHPUnit)
  test_*.php        unit tests, one file per src/ class
  smoke.sh          the security smoke suite (live php -S server + curl)
  ci.sh             one-command local CI wrapper
```

Build and test locally (PHP 8.4+, no Composer):

```sh
php build.php          # regenerate index.php from src/ (deterministic, idempotent)
php -l index.php        # the built file must lint clean
php tests/run.php       # unit tests
bash tests/smoke.sh     # security smoke suite (starts a real php -S server)
```

Or just run all four:

```sh
bash tests/ci.sh
```

`.github/workflows/ci.yml` runs the same four steps on every push and pull request against `main` and `modernize-php85`, on both PHP 8.4 and 8.5 — this is how the project gets PHP 8.5 verification even though development happens on an 8.4 CLI. CI also asserts that the committed `index.php` is exactly what `php build.php` produces from the current `src/` tree, so the shipped file can never silently drift from its source.

## Credit & lineage

phpEvoDirLis v6 is a from-scratch, security-hardened, and accessibility-focused rewrite: the request/response pipeline, filesystem jail, authentication, CSRF protection, upload/zip validation, and front-end are all new. It continues the lineage of the **Evoluted Directory Listing Script**, a small PHP directory-listing tool originally written by [Evoluted](https://www.evoluted.net/) and previously maintained here through v5 (PHP 7.1+, Bootstrap-based UI). If you need the legacy version, see the repository history prior to the v6 modernisation.
