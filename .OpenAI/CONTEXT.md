# Codex Context — phpEvoDirLis

Codex-side copy of the orientation notes. The canonical, most detailed versions live in `.claude/` — if the two disagree, `.claude/` wins, and fix this file.

- **Rules:** `.claude/STANDING-RULES.md` (R1–R12) — apply to Codex too.
- **Live status:** `.claude/HANDOFF.md` → "RESUME HERE".

## What this is

A one-file PHP directory-listing script and light file manager. Drop `index.php` into a web folder and it shows the files there as a responsive, accessible, light/dark listing, with optional upload, delete, new folder, thumbnails, zip extraction, password and IP protection. Modernised rewrite of the "Evoluted Directory Listing Script"; shipped as **v6.0.1**.

## How the code is laid out

- `index.php` — the shipped product: one self-contained file, **generated** by `build.php`. Never hand-edit; edit `src/` and rebuild.
- `src/` — the real source: small `final class Evdir*` files (no namespaces, no Composer), CSS/JS/icons under `src/assets/`, page template under `src/template/`.
- `tests/` — `run.php` (unit tests, 194), `smoke.sh` (27 security checks), `ci.sh`.
- `docs/plans/` — architecture, security, design, markup-contract plans.
- `.github/workflows/` — CI (PHP 8.4 + 8.5, checks `index.php` matches a fresh build) and release packaging.

## Security rules the code relies on (review against these)

- Browser input is read in one place only (`EvdirRequest`).
- Every file path goes through the folder "jail" (`EvdirPath::resolve`).
- Every piece of output is escaped through `Html::*`.
- Every change (upload/delete/new folder) needs login check + anti-forgery token (`EvdirAuth::requireAuth` + `EvdirCsrf::validate`).
- Strict Content-Security-Policy with a per-request nonce; no `'unsafe-inline'`.
- PHP 8.4 must still work: no 8.5-only syntax.

## Check before any push

```
php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh
```
