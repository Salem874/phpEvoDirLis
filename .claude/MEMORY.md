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

**Full, current list: `.claude/STANDING-RULES.md` (R1–R12). That file wins if anything here disagrees.** Summary:

- Plain English, no jargon (R1). Update HANDOFF as you go (R2).
- Deep planning / analysis: sequential (not parallel) **Opus 5.5** agents — replaced Fable 5 on 2026-09-23 because Opus is now cheaper and at least as good. Implementation: **Sonnet/Haiku**; **Opus** for complex/security-critical work. GIRFT (R3).
- Cross-AI checking: build with Claude, review with Codex (and vice versa) — review/fix/re-review until clean (R4, R10).
- After each task: commit + push to the working branch (→ `alpha`), update GitHub issues individually, update `.claude/` and `.OpenAI/` memory/context, update HANDOFF (R5).
- One working branch, one PR into `alpha` later — no PR stacking (R11).
- If an AI tool is unavailable/out of credits, hand off to another and switch back ASAP, then do a full review (R12).
- Create GitHub issues for **all** changes / new features / additions. Feature expansion via the dev-team plugin (`dev-team-featurefind` → `dev-team-autopilot` loop), syncing the ledger to issues.
- Work autonomously; raise questions up-front; progress updates as a task table (R8, R9).

## Key references

- Plans: `docs/plans/01-architecture.md`, `02-security.md`, `03-design.md` (+ `04-markup-contract.md` once written by Chunk 7b).
- GitHub: epic **#1**; chunks **#2–#12** (chunk N = issue N+2); security tracker **#13**; per-IP throttle follow-up **#14**.
- Working branch: `claude/lucid-bohr-edi9u9` → targets `alpha` (not yet created — see HANDOFF open questions). `modernize-php85` merged to `main` via #20 (v6.0.1).
- No API: the app serves only HTML pages + form posts, so no OpenAPI/Swagger docs apply (STANDING-RULES R6).
