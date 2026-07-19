
---

# phpEvoDirLis v6 — Threat Model & Remediation Specification

Audited against `index.php` @ fdf3d57 (3853 lines). Class-body line numbers (1–1038) are identical in the code-only extract and the real file; template sinks cite real-file line numbers. This spec slots into the peer architecture's module layout (`EvdirPath`, `EvdirAuth`, `EvdirCsrf`, `EvdirUpload`, `EvdirArchive`, `EvdirThumbnail`, `EvdirView`/`Html`, `EvdirDispatcher`, `EvdirRequest`).

---

## 1. THREAT MODEL

### 1.1 Deployment reality (this shapes everything)

The product's whole value proposition is "drop one PHP file into a web-accessible directory and it lists/serves the files sitting next to it." Three consequences dominate the threat model:

- **The jail root is a live web root.** Every file the script can write, an attacker can then request directly over HTTP from the same directory — bypassing the script entirely. This is why an upload allowlist that permits `text/html` or any `.php` is not "a listing bug," it is remote code execution. The upload sink and the web-execution sink are the same directory.
- **The script sits *inside* the data it protects.** `index.php` itself, plus any `.htaccess`, config, or secrets the operator dropped alongside, are within the jail. Path traversal that reads or deletes "inside the jail" already reaches sensitive files (the script's own source with the plaintext password in it).
- **No framework, no platform.** There is no external auth layer, no WAF assumed, no DB. Every control must be self-contained in the one file.

### 1.2 Trust boundaries

```
                    ┌─────────────────────────── Trust Boundary A: HTTP request boundary
                    │   (all $_GET/$_POST/$_FILES/$_SERVER = attacker-controlled)
 Internet ─────────►│
                    │  EvdirRequest  ──►  Dispatcher
                    │        │              │
                    │        │     ┌────────┴─ Boundary B: authN/authZ gate (Auth+Csrf)
                    │        ▼     ▼
                    │   ┌──────────────── Boundary C: filesystem jail (EvdirPath)
                    │   │  realpath jail root = realpath(startDirectory)
                    │   │   Listing / FileOps / Upload / Archive / Thumbnail
                    │   └────────────────
                    │
                    └── Boundary D: response boundary (EvdirView/Html escaping + CSP headers)
```

- **Boundary A (request):** Everything from the client is hostile, including `Content-Type`, filename in the multipart body, zip entry names, `REQUEST_URI`, `PHP_SELF`, and `REMOTE_ADDR` (spoofable if any proxy honours `X-Forwarded-For` — but this code reads `REMOTE_ADDR` directly, which is fine; do not "improve" it to read XFF).
- **Boundary B (authZ):** Currently *only rendering* is gated; mutations are not. This is the single most severe design flaw.
- **Boundary C (filesystem jail):** Must be a positive containment check (realpath prefix), not string blacklisting.
- **Boundary D (response):** Output escaping + response headers (CSP) that assume names/paths are hostile.

### 1.3 Attacker profiles

| # | Profile | Starting capability | Goal |
|---|---------|---------------------|------|
| P1 | **Unauthenticated internet** | Can send any HTTP request | RCE, read/delete arbitrary files, list beyond jail, DoS |
| P2 | **Authenticated low-trust user** (knows the shared password, or after a future multi-user model) | Full listing + upload + delete | Escape jail, RCE via upload, pivot, tamper with others' files |
| P3 | **File-placer** (can drop a file into a listed dir by any means — a sibling app, FTP, a prior upload) | Controls a filename or file contents on disk | Stored XSS via filename, icon/preview abuse, poison the listing |
| P4 | **Network/off-path** | Can observe or replay (no TLS, or mixed content) | Session hijack, CSRF, credential capture |

Note P1 currently has P2's capabilities because of the auth bypass (V1). Treat P1 = full mutation power until V1 is fixed.

### 1.4 Assets at risk

- **A1 — Code execution on the host** (highest). Achievable via upload allowlist gap (V2) and zip-slip (V3).
- **A2 — The operator's files** (confidentiality + integrity): arbitrary read via traversal/preview (V4/V5), arbitrary delete via traversal (V6/V7).
- **A3 — The admin credential.** Plaintext in the file (V8); the file is inside the served jail, so any read-primitive discloses it.
- **A4 — Session integrity** (V9): weak cookies, no regeneration, no CSRF (V10) → account/action takeover.
- **A5 — Availability:** zip-bomb, GD decompression bomb, unbounded recursion (V11/V12).
- **A6 — Client integrity:** stored/reflected XSS (V13) → runs in the operator's authenticated session.

---

## 2. COMPLETE VULNERABILITY INVENTORY

Severity uses CVSS 3.1 vectors. "Line" = real `index.php` line.

---

### V1 — Authentication bypass on all mutating actions (CRITICAL)
- **CWE-862 Missing Authorization / CWE-306 Missing Authentication for Critical Function.**
- **Severity: Critical. CVSS 9.8** `AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H`. Network, no auth, no interaction, full CIA impact.
- **Lines:** dispatch block 986–1024 (`upload()` 995, `createDirectory()` 1004, `deleteFile()` 1010, `deleteDirectory()` 1016) — none guarded by a session check. `passwordProtect` (line 118) is consulted only in the template at 3571/1071 to decide whether to *render the listing*. `login()` (235) sets `$_SESSION['evdir_loggedin']` but nothing except the view reads it.
- **Exploitation (P1):** With `passwordProtect=true` and `enableUploads=true`, an unauthenticated attacker still `POST`s a file — the dispatcher calls `upload()` at line 995 before any auth check exists. Same for `?deleteFile=`, `?dir=…&delete=true`, and `POST directory=`. The login form is security theatre; it hides the table but not the actions.
- **Fix:** central `EvdirAuth::requireAuth()` gate in the dispatcher, executed for every mutating branch *before* any filesystem call. See §3.3.

---

### V2 — Upload allowlist permits web-executable / active content → RCE (CRITICAL)
- **CWE-434 Unrestricted Upload of File with Dangerous Type.**
- **Severity: Critical. CVSS 9.8** `AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H` (chained with V1; even with auth it's 8.8 for P2).
- **Lines:** allowlist 70–105 includes `text/plain` (92) and `text/html` (93); the only check is `mime_content_type($file['tmp_name'])` at 321. No extension check. `move_uploaded_file` at 325 writes into the web-served directory.
- **Exploitation:** `mime_content_type()` sniffs *content*, not name. Upload `shell.php` whose bytes begin with plain text (e.g. `GIF89a;<?php system($_GET['c']);?>` sniffs as text or image depending on payload; a file of pure ASCII PHP sniffs as `text/plain`, which is allowlisted). The file lands as `shell.php` next to `index.php`; request `GET /shell.php?c=id` → Apache/PHP-FPM executes it. Full RCE. `.phtml`, `.phar`, `.pht`, `.htaccess` are equally dangerous and equally unblocked.
- **Fix:** extension allowlist **AND** finfo MIME **AND** agreement between them, plus an absolute denylist of executable/interpretable extensions, plus a non-exec drop `.htaccess`. See §3.5.

---

### V3 — Zip-slip: `extractTo()` with no entry validation → arbitrary write → RCE (CRITICAL)
- **CWE-22 (path traversal in archive) / CWE-434.**
- **Severity: Critical. CVSS 9.8** (chained V1) / 8.8 authed.
- **Lines:** 327–332. `$zip->extractTo(realpath($this->__currentDirectory))` extracts every entry verbatim; a crafted entry name `../../../../var/www/html/shell.php` (or absolute `/var/www/html/x.php`) escapes the destination. Extraction also bypasses the upload MIME allowlist entirely — the zip can contain a `.php` even though the outer file is `application/zip` (which *is* allowlisted at 103).
- **Exploitation:** Build `evil.zip` containing entry `../../shell.php`. Upload it (passes MIME check, `application/zip`). `extractTo` writes `shell.php` two levels up. Request it → RCE. Also enables overwrite of `index.php` itself.
- **Fix:** per-entry validation, entry-by-entry extraction through `EvdirPath`, plus per-entry extension allowlist, plus zip-bomb caps. See §3.6.

---

### V4 — Path traversal via blacklist sanitisation (`str_replace('..','')`) (HIGH)
- **CWE-22 Improper Limitation of a Pathname to a Restricted Directory.**
- **Severity: High. CVSS 8.6** `AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:L/A:L` (read/list beyond jail; combined with delete it's higher).
- **Lines:** the "sanitise" idiom appears at 306, 356, 380, 429; `__scanDir` guard `strstr($dir,'../')` at 672.
- **Exploitation:** `str_replace('..','')` is non-recursive and runs once. Input `....//` → after removing the single `..` substrings it becomes `..//` → normalises to `../`. Also `..%2f` survives because decoding happens elsewhere, and `.../.../` variants. `strstr($dir,'../')` at 672 misses backslashes, encoded forms, and `....//`. Net: `?dir=....//....//....//etc` can walk above `startDirectory` and list arbitrary directories the PHP process can read.
- **Fix:** delete every blacklist; route all path input through `EvdirPath::resolve()` (realpath prefix containment). See §3.2.

---

### V5 — Arbitrary file read via `?preview=` (HIGH)
- **CWE-22 / CWE-73 External Control of File Name or Path.**
- **Severity: High. CVSS 7.5** `AV:N/AC:L/PR:N/UI:N/C:H/I:N/A:N` (unauth — preview is reachable before login since `run()` handles it before `__display`).
- **Lines:** `run()` dispatches `?preview=` to `__generatePreview($_GET['preview'])` at 225–226 with **no sanitisation at all**. `__generatePreview` (910) calls `__getFileType($filePath)` then `imagecreatefromjpeg/png/gif($file['path'])` on the attacker path, sets `Content-Type` from the sniffed mime (943), and streams the re-encoded image.
- **Exploitation:** `?preview=/etc/hosts` or `?preview=../../../../home/user/.ssh/id_rsa` — if the target is any image GD can decode, its pixels are returned. More usefully, because `__getFileType` runs first and there's no jail check, this is a full path oracle (existence/type disclosure) and an image-read primitive for any GD-decodable file on the host, pre-auth.
- **Fix:** dispatcher resolves the preview target through `EvdirPath::resolve()` (must be inside jail and a real image) before `EvdirThumbnail::stream()`. See §3.9.

---

### V6 — Arbitrary file deletion via `?deleteFile=` (HIGH)
- **CWE-22 / CWE-73.**
- **Severity: High. CVSS 8.1** `AV:N/AC:L/PR:N/UI:R/S:U/C:N/I:H/A:H` (destructive; UI:R only because it's a GET link, but it's directly requestable so effectively UI:N/9.1 for P1 given V1).
- **Lines:** `deleteFile()` 348–367. `$file=$_GET['deleteFile']` (353), blacklist-cleaned (356), then `$filePath = __DIR__ . $this->__currentDirectory . '/' . $file` (360) — note `$this->__currentDirectory` is still `.` at this point and `__DIR__` has no trailing slash, so the concatenation is already malformed, but the `..` blacklist is defeated identically to V4. `unlink()` at 363.
- **Exploitation:** `?deleteFile=....//....//index.php` deletes the script (DoS) or any file the process can unlink after walking out of the jail. No auth (V1), no CSRF (V10) — a hostile link/`<img>` in the operator's browser fires it too.
- **Fix:** POST + CSRF + `EvdirPath::resolve()` must return an in-jail file. See §3.2/§3.4.

---

### V7 — Arbitrary directory deletion + `RecursiveDirectoryIterator` on attacker path (HIGH)
- **CWE-22.**
- **Severity: High. CVSS 8.1** (recursive destruction).
- **Lines:** `deleteDirectory()` 372–401. `$dir=$_GET['dir']` (378), blacklist-clean (380), `$dirPath=__DIR__.'/'.$dir` for the existence check (384) **but** the iterator and final `rmdir` run against the *raw* `$dir` (388, 399), not `$dirPath`. So the traversal check and the deletion operate on different strings — trivially desynchronised.
- **Exploitation:** `?dir=....//....//somedir&delete=true` recursively deletes an out-of-jail tree. The mismatch between `$dirPath` (checked) and `$dir` (acted on) means even a partially-correct check is bypassable.
- **Fix:** single resolved absolute path from `EvdirPath::resolve()` used for both the check and every `unlink`/`rmdir`; refuse if it resolves to the jail root itself. POST + CSRF.

---

### V8 — Plaintext password, non-constant-time compare, stored inside the served jail (HIGH)
- **CWE-256 Plaintext Storage of a Password / CWE-208 Observable Timing Discrepancy / CWE-798.**
- **Severity: High. CVSS 7.4** (confidentiality of the credential; enables full compromise).
- **Lines:** `public $password = 'password'` (121); compare `if ($password === $this->password)` (239) — `===` on strings is not timing-safe and short-circuits on first differing byte.
- **Exploitation:** (a) The password lives in `index.php`, which sits in the web-served jail; any read primitive (V4/V5) or a server misconfig serving `.php` as text discloses it. (b) `===` timing can, in principle, be used to recover the password byte-by-byte over the network (low practicality over WAN, real on LAN). (c) `htmlspecialchars($_POST['password'])` at 237 mutates the password before comparison — a password containing `&<>"'` can never be entered correctly, and it means the *escaped* form is what's compared, an unintended weakening.
- **Fix:** store `password_hash()` output in config; `password_verify()` (constant-time by construction); never escape the password pre-compare; add throttling (V-brute). See §3.3.

---

### V9 — Weak session management (MEDIUM-HIGH)
- **CWE-1004 Sensitive Cookie Without HttpOnly / CWE-614 Without Secure / CWE-384 Session Fixation.**
- **Severity: Medium-High. CVSS 7.1**.
- **Lines:** bare `session_start()` at line 2 — no `session_set_cookie_params`, so no `HttpOnly`, no `SameSite`, no `Secure`. `login()` (240) sets `evdir_loggedin` without `session_regenerate_id()` → session fixation. No idle/absolute timeout.
- **Exploitation:** XSS (V13) can read the session cookie (no HttpOnly). Any cross-site form can ride the session (no SameSite → compounds V10). An attacker who fixes a victim's session ID before login keeps access after (no regeneration).
- **Fix:** hardened `EvdirAuth::boot()`. See §3.3.

---

### V10 — No CSRF protection; destructive actions are GET (HIGH)
- **CWE-352 Cross-Site Request Forgery.**
- **Severity: High. CVSS 8.0** `AV:N/AC:L/PR:N/UI:R/S:U/I:H/A:H`.
- **Lines:** delete links are GET anchors (template 3738 file, 3616/1132 dir); create/upload/login are POST forms with no token (3661/1146 create, 1165 upload, 1076 login). No token minted or validated anywhere.
- **Exploitation:** an authenticated operator who visits an attacker page containing `<img src="https://victim/dir/?deleteFile=important.txt">` deletes the file silently (GET, no token, and with V1 not even auth is needed). POST actions are equally forgeable via auto-submitting forms since there's no token and SameSite is unset (V9).
- **Fix:** all mutations become POST; per-session CSRF token minted, embedded as a hidden field, validated with `hash_equals` before any mutation. See §3.4.

---

### V13 — Stored & reflected XSS across many sinks (HIGH)
- **CWE-79 Improper Neutralization of Input During Web Page Generation.**
- **Severity: High. CVSS 7.6** (stored, runs in operator's authenticated session, enabling full action-takeover; some vectors self-XSS/reflected → lower, but filename-stored is the dangerous one).
- **Lines / sinks (all echo without escaping):**
  - `$data['currentPath']` and `$listing->pageTitle` in `<title>` — 1042.
  - `$listing->pageTitle` in `<h1>` — 3542.
  - `$successMsg` / `$errorMsg` — 3548 / 3552 (server-controlled today, but future-proof).
  - breadcrumb `$name` and `$url` — 3593/3589 (`$name`/`$url` derived from `$_GET['dir']` path segments; `$url` is placed in `href="?dir=…"`).
  - directory `$directory['name']` and `$directory['url']` — 3614/3612 (name comes from the filesystem = P3 stored XSS).
  - file `$file['name']`, `$file['extension']` (into a `class` attribute!), `$file['url']`, `$file['relativePath']` — 3720/3720/3719/3734.
  - filter echo `$listing->filterBy` into `value="…"` — 3702 (reflected from `$_GET['filter']`).
  - `$_SERVER['PHP_SELF']` into `action="…"` — 3697 (classic reflected XSS: `/index.php/"><script>…`).
- **Exploitation (P3 stored):** create/upload a file literally named `"><img src=x onerror=alert(document.cookie)>.txt` (filesystems allow it; upload preserves `$file['name']`). It renders unescaped at 3720 → script runs in every viewer's session, including the operator's authenticated one → chain to CSRF-free delete/upload. **Reflected:** `…/index.php/%22%3E%3Cscript%3E…%3C/script%3E?…` hits PHP_SELF at 3697.
- **Fix:** funnel every interpolation through `Html::esc`/`Html::attr`/`Html::url`; kill PHP_SELF entirely; `$file['extension']` must never enter a raw class attribute. See §3.7.

---

### V11 — Zip-bomb / decompression DoS (MEDIUM)
- **CWE-409 Improper Handling of Highly Compressed Data (Data Amplification).**
- **Severity: Medium. CVSS 6.5** (availability; needs upload enabled).
- **Lines:** 327–332 extract with no size or ratio cap; `deleteZipAfterUploading` optional. A 42 KB zip can expand to petabytes (classic nested bomb) filling the disk / exhausting inodes.
- **Fix:** total-uncompressed-size cap, per-entry ratio cap, entry-count cap in `EvdirArchive`. See §3.6.

---

### V12 — GD image-decompression bomb via upload & preview (MEDIUM)
- **CWE-400 Uncontrolled Resource Consumption.**
- **Severity: Medium. CVSS 6.5**.
- **Lines:** `imagecreatefromjpeg/png/gif` in `__generatePreview` (915–919); `ImageCreateTrueColor($thumbW,$thumbH)` (945). No dimension/pixel cap. A "decompression bomb" PNG (e.g. 64000×64000, few KB on disk) allocates ~12 GB in GD → OOM kill.
- **Exploitation:** upload/point preview at a bomb image → memory exhaustion, worker crash, DoS. Reachable pre-auth via V5.
- **Fix:** read `getimagesize()` first, reject if `width*height > MAX_PIXELS` (e.g. 40 MP), cap memory, before any `imagecreatefrom*`. See §3.9.

---

### V14 — Debug/info-disclosure leftovers & verbose errors (LOW-MEDIUM)
- **CWE-489 Active Debug Code / CWE-209 Information Exposure Through an Error Message / CWE-215.**
- **Severity: Low-Medium. CVSS 5.3**.
- **Lines:** `pr()` global debug printer (1028–1037) dumps arbitrary structures with `print_r`; `private $__debug=true` (177) unused but signals intent. `__ipWhitelistCheck` echoes the client IP into the 403 body (542) — reflected content + info leak. No global error-display policy; PHP notices/warnings (e.g. from `finfo`, `imagecreatefrom*` on a bad file) can leak absolute paths.
- **Fix:** delete `pr()` and `$__debug`; set `display_errors=0` + `log_errors=1` in `EvdirAuth::boot()`; the 403 must not echo the IP. See §3.10.

---

### V15 — Missing security response headers (MEDIUM)
- **CWE-693 Protection Mechanism Failure / CWE-1021 Improper Restriction of Rendered UI Layers.**
- **Severity: Medium. CVSS 6.1** (amplifies XSS/clickjacking).
- **Lines:** no header emission anywhere except `Content-Type` for preview (943) and the 403 (541). No CSP, no `X-Content-Type-Options`, no `X-Frame-Options`/frame-ancestors, no `Referrer-Policy`.
- **Fix:** full header set with a strict nonce-based CSP that works with the inlined CSS/JS and `data:` icons. See §3.8.

---

### V16 — User-served files execute in the jail's origin; no upload-dir hardening (MEDIUM, design)
- **CWE-829 Inclusion of Functionality from Untrusted Control Sphere.**
- **Severity: Medium (design); becomes Critical when combined with V2/V3.**
- **Detail:** even with a perfect upload allowlist, any file that *is* served from the jail (e.g. an uploaded `.html`, or an SVG opened directly) runs in the site's origin. The listing has no way to force downloads or sandbox served content.
- **Fix:** ship an `.htaccess` that disables PHP execution and forces `Content-Disposition: attachment` / `X-Content-Type-Options: nosniff` in the upload/jail dir for Apache; document the nginx equivalent. See §3.5.

---

### V17 — `mkdir` name filter is weak; predictable perms (LOW)
- **CWE-22 (minor) / CWE-276 Incorrect Default Permissions.**
- **Lines:** `createDirectory()` — `preg_replace('/[^\w-_]/','',…)` at 420 has a redundant/again-mis-ordered char class (`-_` inside `\w` already), `strtolower` at 433, then `mkdir($filePath,0755)` (439). The name is filtered but the *parent* (`$this->__currentDirectory`) is the same blacklist-only path (429). So directory creation can still be aimed out of jail via `?dir=`.
- **Fix:** parent through `EvdirPath::resolve`; validate the leaf name against `^[A-Za-z0-9._-]{1,255}$` and reject `.`/`..`.

---

### V18 — `login()` escapes the password, breaking valid passwords & compare semantics (LOW)
- Covered under V8 (line 237). Called out separately because it is an easy-to-miss correctness-security interaction: escaping input before a secret compare changes what "correct" means and can weaken entropy.

---

## 3. REMEDIATION SPEC (implementable designs)

### 3.1 Cross-cutting principle

Superglobals are read in exactly one place (`EvdirRequest`). Filesystem paths are produced in exactly one place (`EvdirPath::resolve`). Output reaches HTML in exactly one place (the template, via `Html::*`). Mutations pass exactly one gate (`Auth::requireAuth` + `Csrf::validate`). Each principle turns a class of bug into a single audited chokepoint.

---

### 3.2 Path jailing — `final class EvdirPath` (security keystone)

**Delete every `str_replace('..','')`, `ltrim('/')`, and `strstr(..,'../')` (lines 306, 356, 380, 429, 672, 681, 683, 357, 381, 307).** Blacklist sanitisation is provably incomplete: it cannot see encodings, cannot handle overlap (`....//` → `../`), and runs on strings that are then used inconsistently (V7). The only correct containment is *canonicalise then verify the canonical result is under the canonical root*.

**Construction:**
```
__construct(string $startDirectory):
    $root = realpath($startDirectory)         // resolves symlinks in the root path itself
    if $root === false or !is_dir($root): fail closed (die 500, generic)
    $this->root = $root                        // absolute, symlink-free
```

**resolve() — the canonical containment function:**
```
public function resolve(string $relative): ?string
    // 1. Reject NUL bytes outright (poison for filesystem calls)
    if str_contains($relative, "\0"): return null
    // 2. Treat input as jail-relative ALWAYS. Strip any leading slashes/drive.
    $relative = ltrim($relative, "/\\")
    // 3. Reject absolute-looking and scheme-looking input
    if preg_match('#^[a-zA-Z]:#', $relative) or str_contains($relative, '://'): return null
    // 4. Lexically join, then realpath the whole thing
    $candidate = $this->root . DIRECTORY_SEPARATOR . $relative
    $real = realpath($candidate)               // returns false if target doesn't exist
    // 5a. Target exists: verify containment on the CANONICAL path (symlinks resolved)
    if $real !== false:
        if $real === $this->root: return $real
        if str_starts_with($real, $this->root . DIRECTORY_SEPARATOR): return $real
        return null                            // escaped (incl. via symlink) -> reject
    // 5b. Target does NOT exist yet (create dir / upload target):
    //     realpath the PARENT, verify parent is in-jail, re-join the leaf.
    $parent = realpath(dirname($candidate))
    if $parent === false: return null
    if !($parent === $this->root or str_starts_with($parent, $this->root . DIRECTORY_SEPARATOR)):
        return null
    $leaf = basename($candidate)
    if $leaf === '' or $leaf === '.' or $leaf === '..': return null
    return $parent . DIRECTORY_SEPARATOR . $leaf
```

**Symlink policy (must be explicit):** because step 4 uses `realpath`, a symlink *inside* the jail that points *outside* resolves to its outside target and is **rejected** by the prefix check. This is the correct default (a listed dir that contains a symlink to `/etc` must not let you read `/etc`). Document it: symlinks that escape the jail are not followed; symlinks that stay in-jail work normally. Do **not** offer a "follow symlinks" option — it re-opens the escape.

**relative() for display/URLs:**
```
public function relative(string $absolute): string
    // absolute is assumed already resolved & in-jail
    if $absolute === $this->root: return ''
    return ltrim(substr($absolute, strlen($this->root)), DIRECTORY_SEPARATOR)
```
URLs are always built from this jail-relative string, never from raw request input, and are then `Html::url()`-encoded.

**Why the root is special-cased:** the listing's home is `startDirectory` (`.`), whose realpath *is* the root; `str_starts_with($root, $root.SEP)` is false for the root itself, so the `=== $this->root` branch is required or the home directory would be rejected.

Every former sink now calls `resolve()` and treats `null` as "403/refuse", never as "empty string" (which would silently act on the CWD).

---

### 3.3 Auth — `final class EvdirAuth`

**Session hardening — `EvdirAuth::boot()` (replaces bare `session_start()` at line 2):**
```
public static function boot(bool $isHttps): void
    ini_set('session.use_strict_mode', '1')          // reject attacker-supplied SIDs (anti-fixation)
    ini_set('session.use_only_cookies', '1')
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',            // or the script dir; '/' is fine for a per-host tool
        'httponly' => true,
        'samesite' => 'Strict',      // blocks cross-site cookie send -> CSRF depth
        'secure'   => $isHttps,      // true when REQUEST is https (server['HTTPS'] or XFP=https via trusted proxy; default off-proxy: server['HTTPS'])
    ])
    session_name('EVDIRSESS')
    session_start()
    // idle + absolute timeout
    $now = time()
    if isset($_SESSION['evdir_auth_at']):
        if $now - $_SESSION['evdir_last'] > IDLE_TIMEOUT (900)  : self::logout()
        elif $now - $_SESSION['evdir_auth_at'] > ABS_TIMEOUT (28800): self::logout()
    $_SESSION['evdir_last'] = $now
```

**Password storage.** Config holds a **hash**, not a plaintext:
```
// in src/00-header.php user config block:
passwordHash: '$2y$12$....'   // produced by password_hash('secret', PASSWORD_DEFAULT)
```
Ship a tiny generator note in README and optionally a `?__genhash` dev helper that is OFF unless a flag is set. A hand-edited config file holds the bcrypt/argon string as a literal; `password_verify` accepts it regardless of algorithm/cost, so operators can paste any `password_hash` output. If `passwordProtect=true` but `passwordHash` is empty/`'password'`-era plaintext, fail closed with a clear boot error ("set a password hash").

**attempt():**
```
public function attempt(#[\SensitiveParameter] ?string $password): bool
    if $password === null: return false
    $ok = password_verify($password, $this->config->passwordHash)   // constant-time
    if $ok:
        session_regenerate_id(true)          // kill fixation, new ID post-auth
        $_SESSION['evdir_auth']    = true
        $_SESSION['evdir_auth_at'] = time()
        // rotate CSRF secret on privilege change
    self::throttleRecord($ok)
    return $ok
```
Note: **do not** `htmlspecialchars` the password (removes line-237 bug). `#[\SensitiveParameter]` keeps it out of stack traces (8.2+, 8.4-legal).

**Brute-force throttling without a DB.** Two layers, both session/file based:
- **Per-session counter:** `$_SESSION['evdir_fail']`++ on failure; after N (e.g. 5) require an increasing delay (`sleep(min(2^fails, 30))`) and reject until a cooldown window passes. Reset on success.
- **Per-IP file counter** (defeats session-drop bypass): an append-only rate file in the system temp dir keyed by `hash('sha256', ip)`, storing `[count, windowStart]`; sliding window (e.g. 10 failures / 15 min → 429 + `Retry-After`). Use `flock` for concurrency. This is best-effort (P4 with many IPs defeats it), which the README must state.

**Central authorization gate — `requireAuth()`:**
```
public function requireAuth(): void
    if !$this->isRequired(): return           // passwordProtect=false -> open by config
    if !$this->isAuthenticated():
        http_response_code(403)
        // render login page (via View), then exit — never fall through to a mutation
        exit
```

---

### 3.4 Authorisation gate placement (so V1 cannot recur)

The dispatcher is the *only* entry to any action. Fixed order in `EvdirDispatcher::run()`:
```
1. Auth::boot(isHttps)
2. config = EvdirConfig::fromDefaults()
3. request = new EvdirRequest($_GET,$_POST,$_FILES,$_SERVER)
4. Auth::enforceIpWhitelist(request)          // die 403 (no IP echo) if blocked
5. action = classify(request)                 // match(true): 'login'|'upload'|'createDir'|'deleteFile'|'deleteDir'|'preview'|'filter'|'list'
6. if action is MUTATING (upload|createDir|deleteFile|deleteDir):
        Auth::requireAuth()                    // <-- V1 fix, BEFORE any FS call
        if !Csrf::validate(request->csrfToken()): reject 403   // <-- V10 fix
7. if action == 'preview': Auth::requireAuth() also (preview reads files -> gate it; V5)
8. execute action through jailed services
9. for POST/delete: PRG 303 redirect + one-shot session flash (kills GET re-submit & GET destructive links)
10. render listing (requireAuth gates rendering too when passwordProtect)
```
The invariant: **no mutating service method is ever reachable except through the dispatcher, and the dispatcher performs `requireAuth`+`Csrf::validate` before calling it.** Service classes (`FileOps`, `Upload`, `Archive`) assume they are only called post-gate but *still* validate paths through `EvdirPath` (defence in depth).

---

### 3.5 Upload pipeline — ordered validation chain (`EvdirUpload`)

Reject on the **first** failure. Order matters (cheap/decisive checks first):

```
For each normalized file entry:
 1. Uploads enabled? (config.enableUploads) else UploadResult::Disabled
 2. Upload error code == UPLOAD_ERR_OK? else Failed  (check $file['error'])
 3. is_uploaded_file($file['tmp_name']) === true? else Failed  (anti-spoof of tmp path)
 4. Size <= config.maxUploadBytes (and > 0)? else TooLarge / Empty
 5. Filename sanitisation & normalisation:
      a. name = basename(name)                       // strip any path
      b. name = normalizer_normalize(name, NFC) if intl present  // unicode homoglyph/compat
      c. reject if name contains "\0" or control chars (0x00-0x1F, 0x7F)
      d. trim TRAILING dots and spaces  (Windows/Apache "shell.php." / "shell.php ")
      e. collapse internal whitespace optionally; reject empty result
      f. name must match ^[A-Za-z0-9](?:[A-Za-z0-9._ -]{0,254})$  (leading dot -> reject hidden)
 6. Extension extraction on the SANITISED name:
      a. take EVERY extension segment (split on '.'), lowercased
      b. DENYLIST (absolute, wins over everything): php php3 php4 php5 php7 php8 phtml pht phar
         phps pgif shtml htaccess htpasswd cgi pl py rb sh bash asp aspx jsp jspx exe dll so
         — reject if ANY segment matches (double-extension defence: shell.php.jpg rejected)
      c. the FINAL extension must be in config.allowedUploadExtensions (allowlist)
 7. MIME agreement:
      a. detected = (new finfo(FILEINFO_MIME_TYPE))->file(tmp_name)   // content sniff
      b. detected must be in config.allowedUploadMimeTypes
      c. detected must be CONSISTENT with the final extension via a fixed
         extension<->mime map (jpg->image/jpeg, etc). Mismatch -> BlockedType.
         (closes "php bytes sniffed as text/plain but named .jpg" and vice versa)
      d. REMOVE text/plain and text/html from the default allowlist entirely.
 8. Destination via EvdirPath::resolve(relDir . '/' . name):
      - null -> Failed (out of jail)
      - exists && !overwriteOnUpload -> Exists
 9. move_uploaded_file(tmp_name, resolved)         // only sanctioned mover
10. If zip && enableUnzipping -> EvdirArchive::extract(...) (see 3.6), NOT here.
11. chmod resolved to 0644 (never executable bit)
Return UploadResult per file.
```

**Make the upload target non-executable (V16).** On first run (or shipped alongside), write an `.htaccess` into the jail/upload dir:
```
# Apache 2.4
php_flag engine off
<IfModule mod_php.c>php_admin_flag engine off</IfModule>
RemoveHandler .php .phtml .phar .phps .pht .cgi .pl .py
RemoveType .php .phtml .phar
SetHandler none
Header set X-Content-Type-Options "nosniff"
<FilesMatch "\.(?i:php|phtml|phar|pht|cgi|pl|py|sh|asp|aspx|jsp)$">Require all denied</FilesMatch>
```
For **nginx** (no `.htaccess`), the README must instruct the operator to add, in the location that serves this dir:
```
location ^~ /uploads/ {           # the served dir
    location ~* \.(php|phtml|phar|pht|cgi|pl|py)$ { return 403; }
    # and ensure this dir is NOT matched by the fastcgi php location above it
}
```
State plainly in README: **on nginx the `.htaccess` does nothing; the operator must configure this or uploads of any server-executable type are RCE.**

---

### 3.6 Zip-slip-safe extraction — `final class EvdirArchive`

Never call `extractTo()`. Iterate and validate every entry:
```
public function extract(string $zipPath, string $destRelDir, EvdirPath $jail): bool
    $zip = new ZipArchive
    if $zip->open($zipPath, ZipArchive::CHECKCONS) !== true: return false
    // --- zip-bomb caps (V11) ---
    if $zip->numFiles > MAX_ENTRIES (e.g. 2048): fail
    $totalUncompressed = 0
    for i in 0..numFiles-1:
        $st = $zip->statIndex(i)
        $name = $st['name']
        // 1. reject absolute, backslash, drive, NUL, empty
        if $name==='' or str_contains($name,"\0") or str_contains($name,'\\')
           or str_starts_with($name,'/') or preg_match('#^[A-Za-z]:#',$name): fail
        // 2. reject any traversal component
        foreach explode('/', $name) as $seg:
            if $seg === '..' : fail
        // 3. reject symlink entries (external attribute unix mode & S_IFLNK)
        if entryIsSymlink($st): fail
        // 4. per-entry uncompressed cap + ratio cap
        $totalUncompressed += $st['size']
        if $st['size'] > MAX_ENTRY_BYTES or $totalUncompressed > MAX_TOTAL_BYTES: fail
        if $st['comp_size'] > 0 and ($st['size'] / max($st['comp_size'],1)) > MAX_RATIO (e.g. 100): fail
        // 5. directory entries: create via jail-resolved path only
        if str_ends_with($name,'/'): mkdir(jail-resolved); continue
        // 6. per-entry EXTENSION allowlist (a zip cannot smuggle .php) — reuse Upload denylist+allowlist
        if !extensionAllowed(basename($name)): fail
        // 7. resolve target INSIDE jail; null -> fail
        $target = $jail->resolve($destRelDir . '/' . $name)
        if $target === null: fail
        // 8. stream entry contents to $target (getStream), size-limited copy
        copy_stream_capped($zip->getStream($name), $target, MAX_ENTRY_BYTES)
        chmod($target, 0644)
    $zip->close()
    return true
```
On **any** failure: abort the whole extraction, delete anything partially written (or extract to a temp staging dir first, validate all entries, then move — cleaner). Recommend the staging approach: extract-validate into a temp dir outside the web root, then move validated files into the jail atomically.

---

### 3.7 Output escaping — `Html` helpers + by-construction policy

```
final class Html {
  static function esc(string $s): string            // HTML text nodes
    return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5, 'UTF-8');
  static function attr(string $s): string            // quoted attribute values
    return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5, 'UTF-8');
  static function url(string $s): string             // a single path/query component
    return rawurlencode($s);                          // for building ?dir=<url(rel)>
  static function attrUrl(string $s): string          // a full URL placed in href/src
    // allow only http/https/relative; reject javascript:, data: (except our own icons), etc.
    if (preg_match('#^\s*(javascript|vbscript|data):#i', $s)) return '#';
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
```

**Context rules:**
- HTML text (names, messages, breadcrumb labels, title): `Html::esc`. Fixes 1042, 3542, 3548, 3552, 3593, 3614, 3720.
- Attribute values (`value=`, `class=`, `target=`): `Html::attr`. **`$file['extension']` must NOT be placed in a raw class** (3720) — either map extension→a *known* CSS class via `EvdirIconRegistry` (whitelist) or `Html::attr` it; prefer the registry so unknown/hostile extensions can't inject.
- URLs in `href`/`src` (`$directory['url']`, `$file['url']`, breadcrumb `$url`, preview src, delete target): build from `EvdirPath::relative()` → `Html::url()` per segment → then `Html::attr` the assembled string. Fixes 3612, 3719, 3589, 3734, 3738.
- **Kill `$_SERVER['PHP_SELF']` (3697).** Form `action` becomes `""` (self-post) or `Html::attr(strtok($_SERVER['REQUEST_URI'],'?'))` computed once in `EvdirRequest::selfUrl()`. Never echo PHP_SELF.
- JS context: there is no dynamic data in the new vanilla `app.js` — keep it that way (no server values interpolated into `<script>`). If ever needed, `json_encode(..., JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)`.

**By-construction guarantee:** the template receives a **DTO of already-typed values** and the *only* way to emit is via `Html::*` — reviewers grep the template for `<?=` and assert every one wraps a `Html::` call. Add a build-time smoke check: the build fails if `template/page.php` contains `<?=` or `echo` not immediately followed by `Html::`. That makes raw output a build error, not a code-review hope.

---

### 3.8 Response headers + CSP (works with inlined CSS/JS + data: icons)

Emit once, before any output, from the dispatcher/view boot:
```
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Referrer-Policy: no-referrer
Cross-Origin-Opener-Policy: same-origin
Cross-Origin-Resource-Policy: same-origin
Permissions-Policy: geolocation=(), microphone=(), camera=(), interest-cohort=()
Strict-Transport-Security: max-age=31536000; includeSubDomains   # only when HTTPS
Content-Security-Policy: <see below>
```

**CSP with inlined assets — use a per-response nonce, not hashes.** The page inlines `<style>` and `<script>` and uses `data:` URIs for icons. Hashes would force recomputation on every asset edit and break if any byte differs; a nonce is simpler and robust for a self-contained page. Mint `$nonce = base64(random_bytes(16))` per request, put `nonce="<?=$nonce?>"` on the single `<style>` and single `<script>` tags, and:
```
Content-Security-Policy:
  default-src 'none';
  base-uri 'none';
  form-action 'self';
  frame-ancestors 'none';
  img-src 'self' data:;          # 'self' for real thumbnails + data: for embedded SVG icons
  style-src 'nonce-<NONCE>';     # our inlined <style> only; NO 'unsafe-inline'
  script-src 'nonce-<NONCE>';    # our inlined <script> only
  font-src 'self' data:;
  connect-src 'none';
  object-src 'none'
```
Notes: `img-src 'self' data:` is required because icons are `data:image/svg+xml;base64,…` and thumbnails are same-origin `?preview=`. **Do not** add `'unsafe-inline'` — the nonce supersedes it (and if `'unsafe-inline'` and a nonce coexist, modern browsers ignore `'unsafe-inline'`, which is what we want, but omit it for clarity). Because SVG icons are delivered as `data:` in `img-src` (not inline in the DOM), they render as images and cannot execute script. `style-src` uses a nonce rather than `'unsafe-inline'` so a future stored-XSS can't inject a styled overlay. Verify with the smoke test that no external host appears and the page renders under this policy.

---

### 3.9 Thumbnail hardening — `final class EvdirThumbnail`

- **The path is pre-resolved by the dispatcher through `EvdirPath::resolve()`** and confirmed to be a real, in-jail file whose finfo MIME is an actual image type. `__generatePreview` no longer takes raw `$_GET['preview']`. (Fixes V5.)
- **Decompression-bomb guard (V12) before decode:**
```
[$w,$h,$type] = getimagesize($abs)   // header-only, cheap; false -> 404
if $w*$h > MAX_PIXELS (e.g. 40_000_000): 403 + exit   // reject bombs
if !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP]): 415 + exit
```
- Cap `memory_limit` locally for the decode, wrap `imagecreatefrom*` and check for `false`, `imagedestroy` always, `never` return (always `exit`).
- Emit a correct, fixed `Content-Type` matching the *re-encoded* output (we output PNG/JPEG we control), **not** the sniffed input mime (line 943's `Content-Type: $file['mime']` is attacker-influenced — set it from our encoder instead), plus `X-Content-Type-Options: nosniff` and `Content-Disposition: inline`.
- Normalize the function casing (`imagesx`/`imagesy`/`imagecreatetruecolor`) — cosmetic, do it.

---

### 3.10 Information disclosure

- **Delete `pr()` (1028–1037)** and the unused `$__debug` (177).
- **Global error policy in `boot()`:** `ini_set('display_errors','0'); ini_set('log_errors','1'); error_reporting(E_ALL);` — errors logged, never shown. This prevents `finfo`/GD warnings from leaking absolute filesystem paths.
- **IP whitelist 403 (542) must not echo the client IP** — generic `403 Forbidden` body. (Reflected content + recon leak removed.)
- Generic user-facing failure messages ("Upload failed") — never surface the reason a path check failed (don't distinguish "outside jail" from "not found") to avoid a path oracle.
- Ensure the script's own config (the password hash) is *never* listable/servable: keep `index.php` in `ignoredFileNames`-equivalent and rely on the `.htaccess`/nginx rule blocking `.php` serving as source; but the real defence is that the password is a *hash*, so disclosure is not immediately catastrophic (V8 downgraded).

---

## 4. SECURITY TEST PLAN (executable against `php -S`)

Setup: `php -S 127.0.0.1:8099 index.php` from a fixture dir; configure `passwordProtect=true`, hash of `test-pass`, `enableUploads=true`, `enableUnzipping=true`. Cookie jar `-c/-b jar.txt`. Each case asserts the *fix*, and (where possible) run it against the OLD file first to confirm the test actually catches the bug.

**T1 — Auth gate on mutation (V1).**
```
# no login cookie:
curl -si 'http://127.0.0.1:8099/?deleteFile=victim.txt'          # expect 403, file still present
curl -si -F 'upload[]=@shell.txt' 'http://127.0.0.1:8099/'       # expect 403/redirect-to-login, no file written
curl -si --data 'directory=x' 'http://127.0.0.1:8099/'           # expect 403, no dir created
# assert: ls fixture shows no changes
```

**T2 — CSRF required (V10).** Log in, grab token from the page, then:
```
curl -si -b jar.txt --data 'directory=nocsrf' URL                # missing token -> 403, no dir
curl -si -b jar.txt --data 'csrf=WRONG&directory=x' URL          # forged -> 403
curl -si -b jar.txt --data "csrf=$TOK&directory=ok" URL          # valid -> 303 redirect, dir created
# assert delete is POST-only:
curl -si -b jar.txt 'URL?deleteFile=ok'                          # GET -> 405/ignored, file present
```

**T3 — Upload RCE / allowlist (V2).**
```
printf '<?php echo "PWNED";' > shell.php
curl -si -b jar.txt -F "csrf=$TOK" -F 'upload[]=@shell.php'  URL # expect BlockedType; file NOT written
# double extension + content spoof:
printf 'GIF89a<?php echo 1;' > x.php.gif
curl ... -F 'upload[]=@x.php.gif' URL                            # rejected (denylist segment 'php')
# then prove no execution surface:
curl -si 'http://127.0.0.1:8099/shell.php'                        # 404 (never written) — and on Apache, .htaccess blocks
```

**T4 — Zip-slip (V3).**
```
python3 - <<'PY'  # build evil.zip with entry ../../pwn.php
import zipfile; z=zipfile.ZipFile('evil.zip','w'); z.writestr('../../pwn.php','<?php ?>'); z.close()
PY
curl -si -b jar.txt -F "csrf=$TOK" -F 'upload[]=@evil.zip' URL   # extraction rejected
test ! -f ../../pwn.php    # assert nothing escaped
```

**T5 — Zip-bomb (V11).** Upload a nested/high-ratio zip; assert extraction aborts with a size/ratio error and disk usage does not balloon (check `du` before/after < cap).

**T6 — Path traversal, all forms (V4/V6/V7).**
```
for p in '../../../../etc/passwd' '....//....//etc/passwd' '..%2f..%2fetc%2fpasswd' '/etc/passwd'; do
  curl -si -b jar.txt "URL?dir=$p"        # expect in-jail-empty or 403, NEVER /etc listing
done
curl -si -b jar.txt "URL?dir=....//....//&delete=true" -X POST -d "csrf=$TOK"  # nothing deleted outside jail
# assert 'root:' never appears in any listing body
```

**T7 — Preview arbitrary read + bomb (V5/V12).**
```
curl -si -b jar.txt 'URL?preview=/etc/hosts'                     # 403/404, no file bytes
curl -si -b jar.txt 'URL?preview=../../../../etc/passwd'         # 403/404
curl -si -b jar.txt 'URL?preview=bomb.png'  # a 64000x64000 png -> 403 (pixel cap), no OOM
```

**T8 — XSS sinks (V13).** Create files named `"><img src=x onerror=alert(1)>.txt` and `a"onmouseover="b`, set `?filter="><script>`, request `/index.php/"><script>alert(1)</script>`:
```
curl -s -b jar.txt URL | grep -F '<img src=x onerror'           # MUST be empty (escaped to &lt;img)
curl -s -b jar.txt 'URL?filter=%22%3E%3Cscript%3E' | grep -F '<script>'   # empty
curl -s 'http://127.0.0.1:8099/index.php/%22%3E%3Cscript%3Ealert(1)%3C/script%3E' | grep -F '<script>alert'  # empty (PHP_SELF gone)
```

**T9 — Session/cookie flags (V9).**
```
curl -si URL | grep -i 'set-cookie'   # assert HttpOnly; SameSite=Strict; (Secure if https)
# fixation: set a chosen SID pre-login, log in, assert Set-Cookie issues a NEW id
```

**T10 — Headers/CSP (V15) & offline (no CDN).**
```
curl -sI URL | grep -i 'content-security-policy'   # present, no 'unsafe-inline', has nonce-
curl -sI URL | grep -Ei 'x-content-type-options|x-frame-options|referrer-policy'
curl -s URL | grep -Ei 'maxcdn|googleapis|http[s]?://'   # MUST be empty (no external refs)
```

**T11 — Info disclosure (V14).**
```
curl -s URL | grep -i 'print_r\|<pre>'    # no debug dumps
curl -si 'URL?dir=/nonexistent'           # generic error, no absolute path in body
# whitelist 403 must not echo IP:
(enable ipWhitelist without your IP) curl -si URL | grep -F 'is not authorized'   # generic, no IP shown
```

**T12 — Brute-force throttle (V-brute).** 10 rapid bad logins from one IP → later attempts get 429/`Retry-After` and delay; correct password after cooldown still works.

**T13 — Build/lint gate.** `php -l index.php` clean; idempotency `php build.php && cp index.php /tmp/a && php build.php && diff /tmp/a index.php` empty.

---

## 5. RESIDUAL RISK (document in README)

1. **The jail root is a live web root — by design.** Even with a perfect allowlist, any file whose type the operator *does* allow (e.g. `.html`, `.svg`) is served from the site origin and can carry active content when opened directly (outside the listing's CSP). Operators who enable uploads of markup-capable types accept stored-XSS-on-direct-open risk. Recommend serving the jail with `Content-Disposition: attachment` for user uploads (the shipped `.htaccess` does this) and keeping the allowlist to inert types.
2. **nginx operators get no `.htaccess` protection.** The single most dangerous residual: if the operator enables uploads on nginx and does not add the `location` block from §3.5, an allowlist gap or misconfig is RCE. README must make this a bold prerequisite, not a footnote.
3. **Shared-secret auth, single role.** There is one password for all admin actions; no per-user identity, no audit trail. A leaked password = full control within the jail. Multi-user/RBAC is out of scope.
4. **Brute-force throttling is best-effort.** File/session-based counters (no DB) are defeated by a distributed attacker rotating IPs and dropping cookies. Strong password + `passwordProtect` + IP whitelist where feasible are the real controls. Document recommending a front-tier (fail2ban / WAF) for internet exposure.
5. **`REMOTE_ADDR` trust.** The IP whitelist trusts `REMOTE_ADDR`; behind a reverse proxy that is the proxy's IP. We deliberately do **not** read `X-Forwarded-For` (spoofable). Operators behind a proxy must whitelist correctly at the proxy, not here. Document.
6. **No TLS enforcement by the script.** The script sets `Secure`/HSTS only when it already sees HTTPS; it cannot force TLS. Over plain HTTP the session cookie and password POST are exposed to P4. README: run behind HTTPS only.
7. **GD/ZipArchive availability & version.** Preview and unzip depend on extensions the script can't vet for CVEs; a vulnerable libgd/libzip is an OS-patching responsibility. Document that disabling `showThumbnails`/`enableUnzipping` reduces attack surface if those libs can't be kept patched.
8. **DoS ceilings are heuristic.** Pixel/zip caps stop the obvious bombs but a determined attacker with valid auth can still consume disk via many legitimate uploads. Recommend OS-level quotas.
9. **Directory deletion is recursive and irreversible.** Even correctly jailed, an authenticated (or CSRF'd, pre-fix) operator can wipe a subtree. Post-fix it requires auth+CSRF+confirm, but there is no undo/trash. Document.

---

### Files referenced (absolute)
- `/home/admin/Lance Projects/Dev & Coding/GitHub/Salem874/phpEvoDirLis/index.php` — live sinks: session_start L2, define('DS') L193, plaintext password L121 / compare L239 / escape-before-compare L237, upload allowlist L70–105, MIME-only check L321, move L325, extractTo L327–332, deleteFile L348–367, deleteDirectory L372–401 (check/act desync L384 vs L388/399), createDirectory L408–440, blacklist sanitisation L306/356/380/429/672, preview dispatch L225–226 / `__generatePreview` L910–958 / `Content-Type` from sniffed mime L943, dispatch block L986–1024, `pr()` L1028–1037, PHP_SELF L3697, XSS sinks L1042/3542/3548/3552/3589/3593/3612/3614/3702/3719/3720/3734/3738, CDN L3534/L3843, viewport `user-scalable=no` L1043.
- Code-only extract: `/tmp/claude-1000/-home-admin-Lance-Projects-Dev---Coding-GitHub-Salem874-phpEvoDirLis/ce0d8aea-5091-405f-9bcf-5fb9442602ee/scratchpad/index.code-only.php`
- Local PHP: 8.4.23 CLI (confirmed) — every construct in this spec (`readonly`, enums, `never`, `#[\SensitiveParameter]`, `hash_equals`, `password_verify`, `str_starts_with`) is 8.4-legal.