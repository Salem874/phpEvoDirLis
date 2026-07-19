# HANDOFF — phpEvoDirLis modernisation

Living document. Update it at the end of every chunk of work so anyone can resume cold.

## Mission

Modernise the single-file PHP directory-listing script:

1. Target **PHP 8.5+**, keep **PHP 8.4** compatibility (8.4 active support ends 31 Dec 2026). Drop all PHP 7.x accommodation.
2. Rework the front-end to modern, responsive web standards — **no Bootstrap 3, no jQuery, no CDN** (offline-capable single file).
3. Replace the 77 base64 **PNG** icons with embedded **base64 SVG** icons; expand coverage to modern file types.
4. **WCAG 2.2 AA** accessibility.
5. **Security** overhaul (V1–V18 in `docs/plans/02-security.md`).

The single-file drop-in (`index.php` at repo root) is the product's value proposition and is preserved. Development happens in a modular `src/` tree; `build.php` inlines it into the shipped `index.php`. Both are committed.

## Key decisions (do not relitigate)

- Repo was **detached from the fork network** (was a fork of `GldRush98/Evoluted-Directory-Listing-Script`).
- Several small `final class` files prefixed `Evdir`, **no namespaces / no Composer** — the build inlines everything.
- Superglobals read in exactly one place (`EvdirRequest`); paths produced in one place (`EvdirPath::resolve`); output escaped in one place (`Html::*`); mutations pass one gate (`Auth::requireAuth` + `Csrf::validate`).
- Icons: **30 monochrome category glyphs** themed via CSS `mask-image` + per-category colour tokens (so base64 SVGs can still theme). See `docs/plans/03-design.md` §4.
- CSP: **per-request nonce**, no `'unsafe-inline'`; `img-src 'self' data:` for icons/thumbnails.

## Planning artifacts

- `docs/plans/01-architecture.md` — target architecture, build system, PHP 8.5 migration, **11-chunk work breakdown**, testing.
- `docs/plans/02-security.md` — threat model + V1–V18 + remediation spec + executable security test plan.
- `docs/plans/03-design.md` — UI/responsive/a11y/icon spec.

Produced by 3 sequential Fable 5 deep-planning agents.

## GitHub issues

- Epic: **#1**
- Chunks 0–10: **#2–#12** (chunk N = issue N+2)
- Security tracker (V1–V18 → chunk map): **#13**

Workflow: per chunk → implement → run tests → update the chunk issue → commit → update this HANDOFF. Close the chunk issue when its acceptance criteria pass.

## Environment

- Local PHP: **8.4.23 CLI** (no 8.5 binary, no Composer locally). node 22 + npm available (for SVGO on icons). `gh` authed as `Salem874`.
- Branch: **`modernize-php85`** (off `main`).
- Baseline fixture + captured pre-work behaviour (incl. live XSS PoC) in the session scratchpad.

## Full CI command (goal)

```
php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh
```

## Status log

| Date | Chunk / Issue | State | Notes |
|------|---------------|-------|-------|
| 2026-07-19 | Planning | ✅ | Fork detached; branch + labels + issues #1–#13 created; 3 Fable 5 plans saved to `docs/plans/`. |
| 2026-07-19 | Chunk 0+1 (#2 ✅, #3) | ✅ | Scaffold, deterministic `build.php`→`build/preview.php`, `tests/run.php` harness; Enums, EvdirConfig, Html helpers. 21 tests. Commit `34b0329`. #3 stays open until EvdirView completes View.php. |
| 2026-07-19 | Chunk 2 (#4 ✅) | ✅ | EvdirPath realpath jail; adversarial probe confirms containment. 45 tests. Commit `407aae0`. |
| 2026-07-19 | Chunk 3 (#5 ✅) | ✅ | EvdirAuth (password_verify, regenerate, hardened cookies, session throttle, requireAuth/IP predicates) + EvdirCsrf (hash_equals). Per-IP file throttle deferred → #14. 61 tests. Commit pending. |
| 2026-07-19 | Chunk 4 (#6 ✅) | ✅ | EvdirRequest single superglobal reader; selfUrl never reads PHP_SELF. 72 tests. Commit `e47eb66`. |
| 2026-07-19 | Chunk 5 (#7 ✅) | ✅ | EvdirListing (DTO) + EvdirFileOps (jailed delete/create). Adversarial delete probe: root protected, all escapes refused. 99 tests. Commit pending. |
| 2026-07-19 | Chunk 6 (#8 ✅) | ✅ | EvdirUpload (ordered validation, ext+MIME+denylist, double-ext/null-byte defence) + EvdirArchive (staged zip-slip-safe, bomb caps) + upload .htaccess asset. Independent RCE probe: all payload disguises blocked, zip-slip escapes nothing. 134 tests. Commit pending. |

## Test/build status

`php tests/run.php` → 134 green. Build includes Enums, Config, View, Path, Csrf, Auth, Request, Listing, FileOps, Upload, Archive. Remaining src: IconRegistry, Thumbnail, Dispatcher + template/assets.

## Next up

Chunk 7 (#9) — thumbnails, SVG icon system (30 category glyphs, base64), modern CSS + vanilla JS.

## Feature-expansion loop (after core lands)

Once the modernisation is verified, run `dev-team-featurefind` to produce a scored feature-gap ledger, then drive expansion with `dev-team-autopilot` in a loop. Every gap / change / new feature gets its own GitHub issue (sync via `dev-team-sync-issues`).
