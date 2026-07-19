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
- Icons: **per-extension full-colour badges** (734 extensions), each with **light + dark variants** that swap by theme; base64-inlined via a generated `07-icons.css`. Superseded the original 30-monochrome-mask design at user request (#16). `docs/plans/03-design.md` §4 is context only for the icon *approach*; a11y rules there still apply.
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
| 2026-07-19 | Chunk 6 (#8 ✅) | ✅ | EvdirUpload (ordered validation, ext+MIME+denylist, double-ext/null-byte defence) + EvdirArchive (staged zip-slip-safe, bomb caps) + upload .htaccess asset. Independent RCE probe: all payload disguises blocked, zip-slip escapes nothing. 134 tests. Commit `1692f42`. |
| 2026-07-19 | Chunk 7a (#9) | ✅ | EvdirIconRegistry (357 ext → 30 category glyphs + a11y labels) + 30 base64 SVG masks (10.25 KB) + EvdirThumbnail (bomb-guarded). 159 tests. Commit `4f3140e`. **Being revised — user wants per-extension distinct icons; see Next up.** |
| 2026-07-19 | Repo hygiene | ✅ | Detached fork; `.claude/` MEMORY/CONTEXT/HANDOFF added; release GitHub Action (`.github/workflows/release.yml`) packaging index.php+README into a ZIP on merge to main. |
| 2026-07-19 | Icons rework (#16 ✅) | ✅ | Per-extension full-colour dual light/dark badges: 734 exts → 1,472 SVGs, ~838 KB base64 (generated 07-icons.css, gitignored). 167 tests. Commit `d09a3eb`. |
| 2026-07-19 | Chunk 7b (#9) | ✅ | 9 CSS partials (tokens/light-dark, container-query card reflow, dialog, states, print) + app.js (theme toggle, DnD upload, fetch progress, client filter, dialog delete-confirm) + `docs/plans/04-markup-contract.md`. Hand CSS ~22 KB, JS ~11 KB. 179 tests. Commit pending. |
| 2026-07-19 | Chunk 8 (#10) | ✅ | EvdirView + accessible `template/page.php` + EvdirDispatcher (gate order, PRG 303, nonce CSP, full headers). build/preview.php is now a complete runnable single-file (~1.48 MB). Independent smoke test: stored+reflected XSS escaped, CSP nonce no-unsafe-inline, HttpOnly/SameSite cookies, no CDN, no inline style, CSRF-gated mutations, POST-only deletes, traversal jailed. 188 tests. Commit pending. |
| 2026-07-19 | Chunk 9 (#11 cutover) | ✅ | `build.php` now writes the shipped root `index.php` (v6.0.0, stable version stamp — no per-commit churn). Legacy 3853-line file replaced by the 4617-line built single file (1.48 MB). Smoke test against the shipped file passes. 188 tests. Commit pending. |
| 2026-07-19 | Chunk 10 (#12 ✅) | ✅ | `tests/smoke.sh` (27 security assertions incl. CSRF success path, both traversal forms, auth-gate fixture) + `tests/ci.sh` + `.github/workflows/ci.yml` (8.4+8.5 matrix, build-integrity gate) + README rewrite. 188 tests. Commit pending. **Core modernisation complete.** |
| 2026-07-20 | Verification (#13 ✅) | ✅ | Sequential Fable 5 adversarial round (security red-team / correctness / a11y). Jail, auth gate, CSRF, session rotation, escaping, upload/zip all held. Findings fixed: SVG stored-XSS (#17), upload MIME allowlist (#18), 10 WCAG 2.2 AA items (#19). Contrast recomputed independently. 194 tests + smoke green. Commits `91d9761`, `918eeaf`. |

## Test/build status

`php tests/run.php` → 188 green. **Root `index.php` is the shipped single-file build (1.48 MB).** `php build.php` regenerates it. Remaining: smoke suite + CI + README (10), then verification pass.

## Next up

- **Chunk 9 (#11):** cutover — point `build.php` at the root `index.php` so the shipped single file replaces the legacy 3853-line script; confirm final size (~1.48 MB, mostly the 838 KB icon set).
- **Chunk 10 (#12):** smoke suite (security test plan §4) + CI wrapper + README rewrite + CI test workflow.
- Then: verification pass, then the dev-team feature-expansion loop (#15 loop).

Deferred: per-IP throttle (#14).

## Automation

- **CI status:** `.github/workflows/ci.yml` (8.4+8.5 matrix) is committed and valid, but GitHub returned `startup_failure` for both the push and pull_request runs on the feature branch — the standard cause is that Actions only registers/runs workflows once they're on the DEFAULT branch (`main`). Merging PR #20 lands the workflows on main and activates CI for subsequent pushes/PRs (and fires the release). Pre-merge, local verification stands in: 194 unit tests + 27 smoke assertions + the adversarial Fable 5 round (8.4 full; 8.5 static-scanned).
- `.github/workflows/release.yml` — on merge to `main` touching `index.php`/`README.md` (or manual dispatch), packages a `phpEvoDirLis-vX.zip` (index.php + README + SHA-256) and publishes a GitHub Release. Tag = `v${BASE_VERSION}.${run_number}`.
- CI test workflow to be added in Chunk 10.

## Feature-expansion loop (after core lands)

Once the modernisation is verified, run `dev-team-featurefind` to produce a scored feature-gap ledger, then drive expansion with `dev-team-autopilot` in a loop. Every gap / change / new feature gets its own GitHub issue (sync via `dev-team-sync-issues`).

## Maintaining `.claude/`

Keep these three current: **MEMORY.md** (durable decisions), **CONTEXT.md** (orientation/architecture), **HANDOFF.md** (live per-chunk status). Update HANDOFF after every chunk; add to MEMORY when a lasting decision is made.
