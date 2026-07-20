# Claude Context — phpEvoDirLis

Orientation for any Claude session picking up this repo. For live progress see [HANDOFF.md](HANDOFF.md); for durable decisions see [MEMORY.md](MEMORY.md).

## What this is

A PHP directory-listing / lightweight file-manager script: drop one file into a web-accessible directory and it renders a mobile-friendly, browsable listing of the files beside it, with optional upload, delete, new-folder, image thumbnails, zip extraction, password protection, and IP whitelisting. Originally the "Evoluted Directory Listing Script"; this repo is a standalone modernisation (detached from the upstream fork).

## Current effort

Full modernisation to PHP 8.5+ (8.4 floor), modern responsive front-end (no Bootstrap/jQuery/CDN), embedded base64 SVG icons, WCAG 2.2 AA accessibility, and a security overhaul (V1–V18). Tracked by epic #1.

## Architecture

- **Ships as one self-contained `index.php`** (PHP + CSS + JS + base64 SVG icons inlined). Development is in a modular `src/` tree; `build.php` concatenates it deterministically into the single file (cutover = Chunk 9). See [MEMORY.md](MEMORY.md).
- Flat `final class Evdir*` classes, no namespaces/Composer:
  - `EvdirConfig` (readonly settings), `EvdirRequest` (only superglobal reader), `EvdirPath` (realpath filesystem jail — security keystone), `EvdirAuth` + `EvdirCsrf` (auth/session/CSRF gate), `EvdirListing` + `EvdirFileOps` (listing + jailed delete/create), `EvdirUpload` + `EvdirArchive` (hardened upload + zip-slip-safe extraction), `EvdirThumbnail` (GD, bomb-guarded), `EvdirIconRegistry` (ext→category glyph + a11y label), `Html` (escaping funnel), plus `EvdirView`/`EvdirDispatcher` (view + routing — later chunks).
  - Enums: `SortField`, `SortOrder`, `UploadResult`.
- Assets under `src/assets/` (`css/` partials, `app.js`, `icons/*.svg`); template under `src/template/`.

## Layout

```
index.php            built single-file artifact (legacy until Chunk 9 cutover)
build.php            deterministic src/ -> index.php builder (writes build/preview.php pre-cutover)
src/                 modular source (classes, assets, template)
tests/               dependency-free harness (run.php) + test_*.php
docs/plans/          01-architecture / 02-security / 03-design (+ 04-markup-contract)
.claude/             MEMORY.md, CONTEXT.md, HANDOFF.md (this dir)
.github/workflows/   CI + release automation
```

## Build & test

```
php build.php        # assemble; runs php -l + icon integrity check; writes build/preview.php
php tests/run.php     # unit tests (TAP-ish), exit 1 on any failure
```
Everything runs under the local PHP 8.4.23 CLI (no Composer). Goal CI (Chunk 10):
`php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh`.

## Conventions

See [MEMORY.md](MEMORY.md) — model routing (Fable 5 planning / Sonnet-Haiku-Opus build), per-chunk issue+commit+handoff updates, issue-per-change, autonomous operation.
