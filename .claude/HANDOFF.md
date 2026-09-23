# HANDOFF — phpEvoDirLis

Living document. Update it **as you go** (see `.claude/STANDING-RULES.md` R2) so anyone — any person or AI tool — can resume cold.

---

## ▶ RESUME HERE (fresh session, clean chat history)

**Last updated:** 2026-09-23 ~20:15 UTC, by Claude Code (cloud session on branch `claude/lucid-bohr-edi9u9`).

### 1. Read these first, in this order
1. `.claude/STANDING-RULES.md` — **how we work** (plain English, model routing, Codex review loop, no PR stacking, AI fallback, etc.). Mandatory.
2. This file — **where we are**.
3. `.claude/MEMORY.md` (lasting decisions) and `.claude/CONTEXT.md` (how the code is laid out).

### 2. Where we are right now (plain English)
- The big modernisation is **finished and released as v6.0.1**. It is merged into `main` (merge commit `4127ce0`, PR #20). Automatic checks pass on PHP 8.4 and 8.5.
- All 194 unit tests and 27 security checks pass.
- **Only one GitHub issue is still open: #14** (block repeated wrong-password attempts per visitor IP address, not just per browser session). Deferred, not started.
- **No pull requests are open.**
- The working branch `claude/lucid-bohr-edi9u9` is **identical to `main`** plus this session's documentation/rules commit. No code changes are in progress — nothing is half-done.
- The **feature-expansion loop** (find missing features → one issue each → build them) was planned as the next phase but **has not produced anything yet** — no feature list or issues exist for it.

### 3. What happened in the session that wrote this (2026-09-23)
- Standing rules were revised and written down in one place: `.claude/STANDING-RULES.md` (new).
- Root `CLAUDE.md` (for Claude Code) and `AGENTS.md` (for Codex and other tools) were added so every fresh session automatically loads the rules.
- `.OpenAI/` folder added with Codex memory/context, mirroring `.claude/`.
- Planning model changed from Fable 5 to **Opus 5.5** (sequential agents); building stays Sonnet/Haiku (Opus if complex).
- The user plans a **Codex review at 00:08** and may restart the session beforehand to update Claude Code. That review is run by the user outside this cloud container (Codex is not installed here).

### 4. What to do next (queue)
| # | Task | Status |
|---|------|--------|
| 1 | Get the user's answers to the open questions below | ⏳ waiting on user |
| 2 | Pick up the results of the user's 00:08 Codex review: fix every finding, re-review until clean (rule R10) | ⏳ after review runs |
| 3 | Thorough documentation pass (rule R6): README, `docs/plans/*`, `.claude/`, `.OpenAI/`. No API exists → no Swagger needed (see R6 note) | queued |
| 4 | Feature-expansion loop: `dev-team-featurefind` → feature list → one issue each → `dev-team-autopilot` | queued |
| 5 | Issue #14 — per-IP wrong-password throttle | queued (deferred) |
| 6 | When the user asks: one PR from the working branch into `alpha` (rule R11) | later |

### 5. Open questions for the user (asked 2026-09-23)
1. **There is no `alpha` branch yet** (only `main` exists). Should it be created from `main`, and should the working branch `claude/lucid-bohr-edi9u9` be the one that eventually goes into it?
2. **Device-wide AI-fallback rule:** this cloud container is thrown away after the session, so a rule saved to its home folder does not survive. It has been saved there anyway and into this repo, but to make it truly device-wide the user needs to paste it into `~/.claude/CLAUDE.md` (and `~/.codex/AGENTS.md`) on their own computer. The text to paste is rule R12 in `.claude/STANDING-RULES.md`.
3. **Codex / dev-team plugins are not installed in this cloud container**, so Codex reviews can't be started from here. Should reviews keep being run by the user on their machine, or should Codex be added to this cloud environment's setup?

### 6. Environment notes for a fresh session
- Cloud container: PHP CLI available; no `gh` CLI — use the GitHub tools instead. No Codex CLI, no dev-team plugins installed here.
- Repo: `Salem874/phpEvoDirLis`. Working branch: **`claude/lucid-bohr-edi9u9`** → will target **`alpha`**. (Old branch `modernize-php85` is fully merged and no longer used.)
- Check before every push: `php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh`

---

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

Produced by 3 sequential Fable 5 deep-planning agents (planning now uses Opus 5.5 — see STANDING-RULES R3).

## GitHub issues

- Epic: **#1**
- Chunks 0–10: **#2–#12** (chunk N = issue N+2)
- Security tracker (V1–V18 → chunk map): **#13**

Workflow: per chunk → implement → run tests → update the chunk issue → commit → update this HANDOFF. Close the chunk issue when its acceptance criteria pass.

## Environment

- (Historical, original local machine) PHP **8.4.23 CLI**, node 22 + npm, `gh` authed as `Salem874`. See "Environment notes" at the top for the current cloud session.
- Branch: was **`modernize-php85`** (merged into `main` via #20). Now **`claude/lucid-bohr-edi9u9`** → `alpha`.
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
| 2026-07-20 | Ship (#20 ✅) | ✅ | Merged to `main` as v6.0.1 (`4127ce0`); CI green on PHP 8.4 + 8.5. |
| 2026-09-23 | Rules & handoff | ✅ | Standing rules revised into `.claude/STANDING-RULES.md`; root `CLAUDE.md` + `AGENTS.md`; `.OpenAI/` Codex memory/context; handoff made restart-ready. Docs only — no code change. |

## Test/build status

**SHIPPED as v6.0.1.** `php tests/run.php` → 194 green; `bash tests/smoke.sh` → 27 assertions green. Root `index.php` is the built single-file (~1.48 MB); `php build.php` regenerates it (CI enforces `git diff --exit-code index.php`). CI green on **PHP 8.4 AND 8.5**.

## Next up

See the queue in **RESUME HERE** at the top.

## Automation

- **CI:** `.github/workflows/ci.yml` (PHP 8.4+8.5 matrix, build-integrity gate) is registered and **green on `main`**. (It `startup_failure`d while only on the feature branch — Actions registers workflows from the default branch; merging fixed it.)
- `.github/workflows/release.yml` — on merge to `main` touching `index.php`/`README.md` (or manual dispatch), packages a `phpEvoDirLis-vX.zip` (index.php + README + SHA-256) and publishes a GitHub Release. Tag = `v${BASE_VERSION}.${run_number}`.

## Feature-expansion loop (after core lands)

Once the modernisation is verified, run `dev-team-featurefind` to produce a scored feature-gap ledger, then drive expansion with `dev-team-autopilot` in a loop. Every gap / change / new feature gets its own GitHub issue (sync via `dev-team-sync-issues`).

## Maintaining `.claude/`

Keep these current: **STANDING-RULES.md** (how we work), **MEMORY.md** (durable decisions), **CONTEXT.md** (orientation/architecture), **HANDOFF.md** (live status — update as you go). Mirror MEMORY/CONTEXT into `.OpenAI/` for Codex after each task.
