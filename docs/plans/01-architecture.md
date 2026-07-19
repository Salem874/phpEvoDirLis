# phpEvoDirLis v6 — Target Architecture & Migration Plan

Prepared against index.php @ fdf3d57 (3853 lines). Line numbers below are for the current real file; PHP-class lines 1–1038 are identical in the code-only extract.

---

## 1. TARGET ARCHITECTURE

### 1.1 Decision: several small final classes, no namespace, one shared config object

Split the 980-line god class. Rationale: each conc responsibility (path jailing, auth, upload, listing) needs isolated, unit-testable logic; the current class mixes request parsing, filesystem I/O, HTML URL building, and GD all together, which is exactly why the confirmed defects cluster. But: **no PSR-4, no namespaces, no Composer** — the build inlines every class into one file, so a namespace buys nothing and complicates the concatenation. Use flat `final class` names with a `Evdir` prefix to avoid global collisions once inlined (the file may share a directory with a user's own PHP).

All classes are constructed with an immutable `EvdirConfig` object; none read globals except the two request-boundary classes (`EvdirRequest`, dispatcher). This is the single most important structural change: **superglobals are read in exactly one place.**

### 1.2 src/ module breakdown

```
src/
  00-header.php          Config block + bootstrap (see Build §2)
  Config.php             EvdirConfig
  Request.php            EvdirRequest
  Csrf.php               EvdirCsrf
  Auth.php               EvdirAuth
  Path.php               EvdirPath
  Enums.php              SortField, SortOrder, UploadResult
  Listing.php            EvdirListing
  Upload.php             EvdirUpload
  Archive.php            EvdirArchive
  Thumbnail.php          EvdirThumbnail
  IconRegistry.php       EvdirIconRegistry
  View.php               EvdirView + Html::esc helpers
  Dispatcher.php         EvdirDispatcher (the procedural block, classized)
  assets/
    app.css             hand-written modern CSS (replaces Bootstrap 3)
    app.js              vanilla JS (replaces jQuery add-file + preview)
    icons/*.svg         one SVG per file-type family (source of icon registry)
  template/
    page.php            the HTML view (was lines 1040-3853, de-Bootstrapped)
```

**Public surface, file by file:**

**`Enums.php`**
```php
enum SortField: string { case Name='name'; case Size='size'; case Modified='modified';
  public static function fromRequest(?string $v): self; }        // safe parse, defaults Name
enum SortOrder: string { case Asc='asc'; case Desc='desc';
  public function toggle(): self; public static function fromRequest(?string): self; }
enum UploadResult { case Ok; case Exists; case BlockedType; case TooLarge;
  case Empty; case Disabled; case Failed;
  public function message(): string; }        // kills the 1/2/3 magic-int pattern
```

**`Config.php` — `final class EvdirConfig`**
- All 40-odd former public properties, now `public readonly` typed, set via constructor property promotion.
- `public static function fromDefaults(): self` — returns the object built from the user-editable literal block (the only thing users edit; see §2).
- No behavior. Pure data. `readonly` so no code path can mutate config mid-request.

**`Request.php` — `final class EvdirRequest`**
- The *only* class that touches `$_GET/$_POST/$_FILES/$_SERVER` (besides session in Auth/Csrf).
- Constructed once by the dispatcher: `public function __construct(array $get, array $post, array $files, array $server)`.
- Typed accessors: `dir(): string`, `previewTarget(): ?string`, `deleteFileTarget(): ?string`, `wantsDelete(): bool`, `sortField(): SortField`, `sortOrder(): SortOrder`, `filter(): ?string`, `uploadedFiles(): array`, `directoryName(): ?string`, `password(): ?string`, `csrfToken(): ?string`, `selfUrl(): string`, `remoteAddr(): ?string`.
- `selfUrl()` returns a *fixed* action target (`''` / `strtok($_SERVER['REQUEST_URI'],'?')`), never `PHP_SELF` — kills the PHP_SELF XSS at line 3697.

**`Path.php` — `final class EvdirPath`** (the security keystone)
- Constructed with the resolved absolute jail root (realpath of `startDirectory`).
- `public function resolve(string $relative): ?string` — join, `realpath()`, then assert the result is `=== root` or `str_starts_with($real.DIRECTORY_SEPARATOR)`; return `null` on escape or nonexistence. Replaces every `str_replace('..','')` (lines 306, 356, 380, 429) and every raw `realpath` concat.
- `public function relative(string $absolute): string` — jail-root-relative path for URLs/display.
- `public function jailRoot(): string`.
- Uses `DIRECTORY_SEPARATOR` throughout; the `define('DS','/')` (line 193) is deleted.

**`Csrf.php` — `final class EvdirCsrf`**
- `token(): string` (mints + stores per-session, `random_bytes(32)`), `validate(?string): bool` (`hash_equals`), `field(): string` (hidden input HTML, pre-escaped).
- Every state-changing request (upload, create, delete) must carry a valid token or is rejected before any filesystem call.

**`Auth.php` — `final class EvdirAuth`**
- `isRequired(): bool`, `isAuthenticated(): bool`, `attempt(#[\SensitiveParameter] ?string $password): bool` (uses `hash_equals`, then `session_regenerate_id(true)`), `enforceIpWhitelist(EvdirRequest): void`.
- `requireAuth(): void` — the **central gate**. The dispatcher calls this before dispatching ANY mutating action. Fixes the critical auth-bypass (upload/delete/create currently ungated).
- Session hardening (`session_set_cookie_params` HttpOnly+SameSite=Strict+Secure-when-https, `session_start`) lives in one `boot()` static called from the header, replacing bare `session_start()` at line 2.

**`Listing.php` — `final class EvdirListing`**
- `__construct(EvdirConfig, EvdirPath, EvdirIconRegistry)`.
- `list(string $relDir, SortField, SortOrder, ?string $filter): ListingResult` — returns a small DTO/array with `currentPath, breadcrumb, directories[], files[]`. Absorbs `__loadDirectory/__cleanFileList/__scanDir/__getFileType/__setSorting/__getDirectoryTree/__formatSize` (lines 566-891, 966-977).
- `deleteFile`, `deleteDirectory`, `createDirectory` move to a sibling `EvdirFileOps` if Listing gets too big — split threshold ~250 lines. All go through `EvdirPath::resolve`.
- No URL-string building inside (that was `__getUrl`/`sortUrl` mixing concerns) — the View builds links from relative paths.

**`Upload.php` — `final class EvdirUpload`**
- `handle(EvdirRequest, string $relDir): array{UploadResult}` — normalizes `$_FILES` (was `__formatUploadArray`), and for each file returns an `UploadResult`.
- **Hardened allowlist:** validate by *extension allowlist AND* finfo MIME AND reject any php/phtml/phar/pht/htaccess regardless. Config gets `allowedUploadExtensions`. This closes the .php-via-text/plain RCE.
- `move_uploaded_file` target from `EvdirPath::resolve(dir)` only.
- Delegates zip to `EvdirArchive`.

**`Archive.php` — `final class EvdirArchive`**
- `extract(string $zipPath, string $destAbs, EvdirPath $jail): bool` — iterates entries, rejects absolute paths, `..`, and any entry whose resolved join escapes the jail (zip-slip fix), then extracts entry-by-entry (not `extractTo` wholesale). Also enforces the upload extension allowlist per entry so a zip can't smuggle a `.php`.

**`Thumbnail.php` — `final class EvdirThumbnail`**
- `stream(string $absPath): never` — GD resize + emit + `exit`. Absorbs `__generatePreview` (910-958). Adds webp/avif source support where GD present; `never` return type (it always exits).
- Path comes pre-resolved by dispatcher via `EvdirPath`; the current `?preview=` traversal is closed.

**`IconRegistry.php` — `final class EvdirIconRegistry`**
- `dataUri(string $extension): string` — maps extension → embedded base64 SVG data URI, with a generic fallback. Built at build-time from `assets/icons/*.svg` (see §2). Replaces the 77 CSS-class PNG rules (lines 3763-3841).
- Grouped families (image/video/audio/archive/code/doc/spreadsheet/presentation/font/generic…) so coverage expands without 200 individual files.

**`View.php` — `final class EvdirView` + `Html`**
- `Html::esc(string): string` (`htmlspecialchars`, ENT_QUOTES|ENT_SUBSTITUTE, UTF-8), `Html::attr()`, `Html::url()` — the escaping funnel. **Every** interpolation in the template goes through these; fixes all stored-XSS sinks (title, names, filter, messages, breadcrumb at 1042, 1057, 1063, 1067, 1101, 1127, 1246, 3717…).
- `render(ListingResult, flash, EvdirConfig, EvdirCsrf): string` — includes `template/page.php` in a scoped closure with only whitelisted locals.

**`Dispatcher.php` — `final class EvdirDispatcher`**
- Replaces the procedural block (lines 981-1037). `run(EvdirRequest): void`.
- `match(true)` action routing. Order: boot session → build config → IP whitelist → auth gate for mutations → CSRF validate for mutations → execute → PRG redirect (`303`) for POST/delete so refresh doesn't re-submit and messages come via one-shot session flash (kills GET-based destructive links; deletes become POST forms).
- Owns flash-message state (was `$successMsg/$errorMsg` globals).

---

## 2. BUILD SYSTEM (`build.php`)

Run: `php build.php` → writes repo-root `index.php`. Deterministic, idempotent, no network, no Composer.

**Assembly order (single output stream):**
1. `<?php` opener + file banner comment (version, "GENERATED — edit src/, run build.php", build date pinned from `git` commit not wall-clock so rebuilds of same source are byte-identical).
2. **User-editable config block** — verbatim copy of `src/00-header.php`, which contains *only* the literal `return new EvdirConfig( startDirectory: '.', pageTitle: '...', ... )` factory and nothing else. This is delimited by sentinel comments:
   ```php
   // ===== BEGIN USER CONFIG (safe to edit) =====
   ...
   // ===== END USER CONFIG =====
   ```
   The build copies it as-is. Users edit these lines in the shipped file; re-running build regenerates around them but the block content is sourced from src, so document that persistent edits go in `src/00-header.php` (or the build can, optionally, read an existing root index.php and preserve the block between sentinels — decision: **keep it simple, config source-of-truth is src/00-header.php**, README tells power users to edit src then rebuild, casual users edit the shipped block and simply don't rebuild).
3. Each `src/*.php` class concatenated in dependency order (Enums, Config, Html/View helpers, Path, Csrf, Auth, IconRegistry, Listing, Upload, Archive, Thumbnail, View, Request, Dispatcher). Build strips each file's leading `<?php` and any `declare(strict_types=1)` (hoisted once to the top).
4. Inlined assets, produced by helper functions in build.php:
   - CSS: read `assets/app.css`, minify-lightly (strip comments/collapse blank lines — deterministic), emit inside `<style>` in the template. No CDN link.
   - JS: read `assets/app.js`, emit inside `<script>`.
   - Icons: glob `assets/icons/*.svg`, base64-encode each, generate the `EvdirIconRegistry` extension→dataURI map as a PHP array literal written into `IconRegistry.php`'s inlined form (build injects the map so the SVG files are the source of truth).
5. Template `template/page.php` appended (contains the HTML with `<?php ... ?>` view logic).

**Determinism guarantees:** stable file ordering (explicit array in build.php, not `glob` order for classes; sorted glob for icons), no timestamps except the pinned git short-SHA, LF line endings enforced, final `php -l` self-check. Build fails loudly if any src file references a symbol not defined earlier in the concatenation order (simple regex smoke check optional).

**Idempotency:** `php build.php && cp index.php /tmp/a && php build.php && diff /tmp/a index.php` must be empty.

---

## 3. PHP 8.5 MIGRATION — every language-level change (with current line refs)

Target 8.5, floor 8.4. `declare(strict_types=1)` at top of the built file (currently absent).

1. **`define('DS','/')` inside constructor (line 193)** — remove entirely; use `DIRECTORY_SEPARATOR`. Defining a constant in a ctor is re-run/redeclare-unsafe and pointless.
2. **`run(): array` returns nothing on the `preview` branch (lines 201-230)** — `__generatePreview` exits, so the path type-errors under strict return typing. Restructure: dispatcher calls preview→`Thumbnail::stream(): never`; the listing path returns the DTO. No falling-through-to-null.
3. **`upload(): array` returns `false` (line 258)** — illegal. Return `array` always (empty or `[UploadResult::Disabled]`).
4. **`__processUpload(): int` returns `false`/`true`/`2`/`3` (lines 297-341)** — replace `int` with `UploadResult` enum. This is the "int-return-code pattern is bad" item.
5. **`__getFileType(...): array` returns `false` (lines 776-782)** — make return type `?array` (or a `FileEntry` readonly DTO); return `null` on missing.
6. **`deleteDirectory()` has no return type and a branch returns nothing (lines 372-401)** — add `: bool`, return `false` on all failure branches.
7. **`__scanDir(string $dir)` untyped return, returns `bool|array` (lines 669-699)** — type as `array` and return `[]` instead of `false`.
8. **Constructor property promotion** — Config and all classes take promoted `readonly` params. Eliminates the ~40 public-property declarations (lines 30-189).
9. **`readonly` + typed properties** — every property gets a declared type; config all `readonly`. `$__debug` (line 177, unused) deleted; `$__currentDirectory/$__fileList/$__directoryList` become locals/return values, not mutable state.
10. **Enums** — `SortField`, `SortOrder`, `UploadResult` (replaces `$sortableFields` array line 183, the `asc/desc` string checks lines 214/524/657, and upload int codes).
11. **`match` over if/elseif** — dispatcher block (lines 986-1024), `__setSorting` (640-661), `sortClass` (519-530), `__generatePreview` mime switch (914-955), the `run()` routing (218-229).
12. **First-class callables** — `array_map($this->__processUpload(...), $files)` replaces the closure at lines 263-265; usort comparators can stay closures or become `strnatcasecmp(...)`-based static methods.
13. **`#[\SensitiveParameter]`** — on `EvdirAuth::attempt(#[\SensitiveParameter] ?string $password)` and any config password handling, so passwords never appear in stack traces.
14. **`never` return type** — `Thumbnail::stream`, `__ipWhitelistCheck` die-path, `pr()`… actually `pr()` (lines 1028-1037) is **deleted** (debug helper in global scope).
15. **`hash_equals`** — replace `===` password compare (line 239) and add for CSRF; timing-safe.
16. **`str_starts_with/str_ends_with/str_contains`** — replace hand-rolled `__endsWith` (900-903), `strstr($dir,'../')` (672), `strpos(...)===false` filter (573), `substr($file,0,1)==='.'` (719,741).
17. **`mb_convert_encoding($file,'UTF-8','UTF-8')`** (lines 730, 760) — no-op/deprecated-smell; remove.
18. **8.4 deprecations this code trips:** implicit-nullable params — `__getFileType(?string $filePath, $relativePath = null)` (776) the untyped `$relativePath` with null default is fine, but any `Type $x = null` without `?` elsewhere must be made explicit `?Type`. Audit all signatures during rewrite (strict_types makes these surface).
19. **`imageSX/imageSY/ImageCreateTrueColor`** casing (924-945) — normalize to canonical `imagesx` etc. (cosmetic; PHP is case-insensitive on functions but keep clean).
20. **Superglobal reads** funnel into `EvdirRequest`; not a language requirement but required for the security posture.

---

## 4. BC POLICY (target 8.5, keep 8.4 green)

**Hard rule:** every language construct used must exist in **8.4**. 8.5-only features to consciously avoid, with the 8.4-safe substitute:

- **Pipe operator `|>` (8.5)** — do NOT use. Use nested calls or intermediate variables.
- **`#[\NoDiscard]` attribute (8.5)** — do NOT use to enforce use of return values; rely on tests instead.
- **`array_first()` / `array_last()` (8.5)** — avoid; use `$a[array_key_first($a)]` / `end()` (already used at 1095) or explicit indexing.
- **`get_error_handler()` / final property in interface / clone-with (8.5)** — none needed; avoid.
- **Closures in constant expressions (8.5)** — avoid; the config factory uses plain literals only.
- **Persistent `#[\Override]` etc.** — `#[\Override]` exists since 8.3, safe to use.
- **`json_validate`** (8.3) safe. **`readonly` classes** (8.2) safe. **enums** (8.1) safe. **first-class callable** (8.1) safe. **`never`** (8.1), **`#[\SensitiveParameter]`** (8.2) safe.

So everything in §3 is 8.4-legal. Verification: CI/local runs `php -l` and the test suite under the 8.4.23 binary; a doc note says "must also lint clean under 8.5" but since no 8.5 binary is local, **8.4 is the enforced gate** and we simply refrain from 8.5-only syntax. Add a top-of-file `PHP_VERSION_ID < 80400` guard that `die()`s with a clear message.

---

## 5. TESTING (no Composer, php 8.4 CLI)

**Two layers, both dependency-free:**

**A. Unit tests — a tiny hand-rolled harness.**
- `tests/run.php` — a ~60-line runner defining `assert_true/assert_eq/assert_null/test()` and printing TAP-ish output, exit code 1 on any failure. No PHPUnit.
- Tests target the **src/ classes directly** (require the individual src file, not the built monolith), since they're plain classes with injected config — no globals needed. This is why the superglobal-funnel refactor matters: `EvdirPath`, `EvdirUpload` (with a fake `$_FILES` array passed in), `EvdirCsrf`, `SortField::fromRequest`, `EvdirIconRegistry`, `Archive` zip-slip rejection, `Html::esc` are all pure and unit-testable.
- Security-focused cases are mandatory: path traversal (`../`, `....//`, absolute, symlink escape), zip-slip entries, php-via-text/plain upload rejection, CSRF reject on missing/forged token, auth gate blocks mutation when unauthenticated, XSS escaping of names/filter/title.
- Fixtures: tests create temp dirs under the scratchpad / `tests/tmp` and clean up.

**B. Smoke tests — PHP built-in server.**
- `tests/smoke.sh`: `php -S 127.0.0.1:8099 index.php` (against the **built** file) backgrounded, then `curl` assertions:
  - GET `/` → 200, contains listing table, no CDN URLs in body (`! grep maxcdn`, `! grep googleapis`).
  - POST upload without CSRF → rejected (not 200-success).
  - GET `?deleteFile=../../etc/passwd` style → no deletion, safe response.
  - `?preview=` traversal → not served.
  - Response headers include hardened session cookie flags.
  - `php -l index.php` passes.
- Runner also does the **idempotency diff** from §2.

**C. Build gate:** `php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh` is the full local CI, all under 8.4.23.

---

## 6. WORK BREAKDOWN (ordered; each chunk leaves repo working & committable)

> "Working" during migration: until the build cutover (Chunk 9), the existing root `index.php` stays functional and shipped; src/ + build accrue alongside. The cutover chunk swaps the shipped file.

**Chunk 0 — Repo scaffolding & build skeleton**
Scope: create `src/`, `tests/`, `assets/` dirs; write `build.php` that concatenates a trivial hello src into a scratch output (not yet overwriting root index.php); write `tests/run.php` harness + one dummy passing test; add `.gitattributes` LF. README note on architecture.
Deps: none. Complexity: sonnet-moderate.
Accept: `php build.php` produces deterministic output; `php tests/run.php` green; root index.php untouched.

**Chunk 1 — Enums + Config + Html/escaping helpers**
Scope: `Enums.php`, `Config.php` (readonly promotion, `fromDefaults`), `src/00-header.php` config block with sentinels, `View.php`'s `Html::esc/attr/url`.
Deps: 0. Complexity: sonnet-moderate.
Accept: unit tests for `SortField/SortOrder/UploadResult` parsing+toggle+messages and `Html::esc` (quotes, UTF-8, XSS payloads) all green.

**Chunk 2 — EvdirPath jailing (security keystone)**
Scope: `Path.php` with `resolve/relative/jailRoot`, symlink-aware, realpath-based.
Deps: 1. Complexity: opus-complex.
Accept: unit tests prove `../`, `....//`, absolute paths, and symlink escapes all return null; in-jail paths resolve correctly. This is the fix for the traversal defects.

**Chunk 3 — Session/Auth/CSRF**
Scope: `Auth.php` (`boot`, hardened cookies, `attempt` with hash_equals + regenerate, `requireAuth`, IP whitelist), `Csrf.php`.
Deps: 1. Complexity: opus-complex.
Accept: unit tests: wrong password rejected via hash_equals; CSRF validate rejects missing/forged, accepts minted; `requireAuth` throws/blocks when unauth. `#[\SensitiveParameter]` present.

**Chunk 4 — Request boundary**
Scope: `Request.php` — all superglobal parsing, typed accessors, safe `selfUrl()`.
Deps: 1,2. Complexity: sonnet-moderate.
Accept: constructing with fake `$_GET/$_POST/$_FILES/$_SERVER` arrays yields expected typed values; `selfUrl()` never returns PHP_SELF.

**Chunk 5 — Listing + FileOps**
Scope: `Listing.php` (scan/clean/sort/filter/breadcrumb/format-size → DTO), file/dir delete + create via EvdirPath.
Deps: 1,2. Complexity: opus-complex.
Accept: unit tests over a fixture tree: correct file/dir split, ignore rules, sort by each SortField × order, filter, size formatting; delete/create refuse out-of-jail targets.

**Chunk 6 — Upload + Archive**
Scope: `Upload.php` (normalize, extension+MIME allowlist, reject php/phtml/phar, size cap), `Archive.php` (zip-slip-safe per-entry extraction with allowlist).
Deps: 1,2,5. Complexity: opus-complex.
Accept: unit tests: `.php` disguised as text/plain rejected; oversize rejected; zip with `../` entry rejected; clean zip extracts inside jail only. Returns `UploadResult` enum values.

**Chunk 7 — Thumbnail + IconRegistry + assets**
Scope: `Thumbnail.php` (`never` stream, GD, jpeg/png/gif/webp), author `assets/icons/*.svg` (expanded modern coverage, grouped families), build injects base64 data-URI map into `IconRegistry.php`; hand-write `assets/app.css` (modern responsive, no Bootstrap) and `assets/app.js` (vanilla add-file + preview).
Deps: 0 (assets), 1,2 (thumbnail). Complexity: opus-complex (design surface).
Accept: `IconRegistry::dataUri('pdf')` returns valid `data:image/svg+xml;base64,…`; fallback for unknown ext; GD stream emits correct content-type; CSS/JS contain no external URLs.

**Chunk 8 — View template + Dispatcher**
Scope: `template/page.php` (de-Bootstrapped semantic accessible HTML, WCAG 2.2 AA: labels, focus, roles, contrast, keyboard, correct viewport meta replacing the `user-scalable=no` at line 1043), `Dispatcher.php` (`match`-routed, auth+CSRF gates, PRG 303, flash), delete actions become POST forms with CSRF.
Deps: 1-7. Complexity: opus-complex.
Accept: rendering with a fixture ListingResult produces escaped, valid HTML; all interpolations go through `Html::esc`; delete links are POST+CSRF; no inline destructive GET.

**Chunk 9 — Build integration + cutover**
Scope: finalize `build.php` to emit the full monolith (config block, all classes in dependency order, inlined CSS/JS/icons, template); overwrite root `index.php`; wire idempotency + `php -l` self-check.
Deps: 0-8. Complexity: sonnet-moderate.
Accept: built root `index.php` byte-identical on rebuild; `php -l` clean; served page renders; **no CDN strings** in output.

**Chunk 10 — Smoke suite + full CI script + docs**
Scope: `tests/smoke.sh` (built-in server curl assertions incl. all security cases), one-command CI wrapper, update README (new deploy story unchanged: still drop one file; add "build from src" section), remove legacy debug/`pr()`, final `PHP_VERSION_ID` guard.
Deps: 9. Complexity: sonnet-moderate.
Accept: `php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh` all green under 8.4.23; smoke proves auth gate, CSRF, traversal, zip-slip, XSS-escaping, offline (no CDN) live against the running server.

---

**Files referenced (absolute):**
- Source of truth: `/home/admin/Lance Projects/Dev & Coding/GitHub/Salem874/phpEvoDirLis/index.php`
- Extract read: `/tmp/claude-1000/-home-admin-Lance-Projects-Dev---Coding-GitHub-Salem874-phpEvoDirLis/ce0d8aea-5091-405f-9bcf-5fb9442602ee/scratchpad/index.code-only.php`
- Class body lines 1-1038 identical between the two; template lines 1040-3853 in the real file (CDN links at 3534/3843, PHP_SELF at 3697, preview/delete sinks at 3734/3738).