# Codex Memory — phpEvoDirLis

Durable decisions, mirrored from `.claude/MEMORY.md` (canonical — it wins if they disagree). Update both after each task (rule R5).

## Product decisions (do not relitigate)

- Ships as **one self-contained `index.php`** (no CDN, no external files). Repo also keeps `src/`, `build.php`, `tests/`.
- **PHP 8.5 target, 8.4 floor.** No PHP 7.x support; no 8.5-only syntax.
- **No Bootstrap, jQuery or CDN.** Hand-written CSS + vanilla JS.
- Icons: per-extension full-colour badges (734 extensions), light + dark variants, embedded as base64 SVG.
- Security invariants: see `.OpenAI/CONTEXT.md`.
- Repo detached from the original fork; standalone.
- No API (HTML pages + form posts only), so no OpenAPI/Swagger docs apply for now.

## How we work (summary — full list in `.claude/STANDING-RULES.md`)

- Plain English, no jargon.
- Claude plans (sequential Opus 5.5 agents) and builds (Sonnet/Haiku; Opus if complex); **Codex reviews** — review → fix → re-review until no issues. Vice versa if Codex built it.
- One working branch (`claude/lucid-bohr-edi9u9`) → one PR into `alpha` later. No PR stacking.
- GitHub issue for every change; update issues individually per task.
- If one AI tool is unavailable/out of credits, another takes over using `.claude/HANDOFF.md`; switch back ASAP and do a full review.
- Keep `.claude/HANDOFF.md` up to the minute.

## Key references

- GitHub: `Salem874/phpEvoDirLis`. Epic #1 (done), chunks #2–#12 (done), security tracker #13 (done), **#14 open** (per-IP password throttle), ship PR #20 (merged).
