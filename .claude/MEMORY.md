# Claude Memory — phpEvoDirLis

Durable, repo-local facts and decisions. Keep entries short; append as decisions are made. (This complements, and is the committed source of truth for, the assistant's cross-session memory.)

## Decisions

- **Single-file deployment is non-negotiable.** The shipped artifact is one self-contained `index.php` (all PHP, CSS, JS, and base64 SVG icons inlined; no CDN/external deps). This is the product's core value proposition.
- **Modular source + build.** Development happens in a modular `src/` tree; `build.php` deterministically concatenates it into the single `index.php` at the Chunk 9 cutover. **User confirmed (2026-07-19) the repo keeps BOTH `src/` (+ `build.php`, `tests/`) and the built `index.php`** — not a single-file-only repo. Never propose collapsing everything hand-written into one file or dropping `src/`/tests.
- **PHP target: 8.5+, floor 8.4.** All language constructs must be 8.4-legal (8.4 active support ends 31 Dec 2026; 8.5 runs to 31 Dec 2027). No PHP 7.x accommodation. Avoid 8.5-only syntax (pipe `|>`, `#[\NoDiscard]`, `array_first/last`, closures in const exprs).
- **No Bootstrap, no jQuery, no CDN.** Hand-written modern responsive CSS (light+dark via `light-dark()` + persisted toggle) and vanilla JS only. Icons are base64 SVG CSS masks (theme-aware).
- **Security architecture invariants:** superglobals read only in `EvdirRequest`; all filesystem paths produced only via `EvdirPath::resolve` (realpath jail — never blacklist sanitisation); output escaped only via `Html::*`; every mutation passes `EvdirAuth::requireAuth` + `EvdirCsrf::validate`. CSP is per-request nonce, no `'unsafe-inline'`.
- **Fork detached.** Repo was un-forked from `GldRush98/Evoluted-Directory-Listing-Script` (2026-07-19); now standalone (`fork:false`).

## Workflow conventions (as directed by the user)

- Deep planning / analysis / orchestration: sequential (not parallel) **Fable 5** agents, fallback **Opus**; retry Fable 5 each new round.
- Implementation: **Sonnet/Haiku** as appropriate; **Opus** for genuinely complex/security-critical work. Optimise credit/token use but get it right first time.
- After each chunk of work: update GitHub issues individually, commit, and update `.claude/HANDOFF.md`.
- Create GitHub issues for **all** changes / new features / additions. Feature expansion via the dev-team plugin (`dev-team-featurefind` → `dev-team-autopilot` loop), syncing the ledger to issues.
- Work autonomously; only pause for genuine confirmation/clarification.

## Key references

- Plans: `docs/plans/01-architecture.md`, `02-security.md`, `03-design.md` (+ `04-markup-contract.md` once written by Chunk 7b).
- GitHub: epic **#1**; chunks **#2–#12** (chunk N = issue N+2); security tracker **#13**; per-IP throttle follow-up **#14**.
- Branch: `modernize-php85`.
