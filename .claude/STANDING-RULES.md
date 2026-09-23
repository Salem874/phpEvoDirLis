# Standing Rules & Standing Tasks — phpEvoDirLis

**This is the single source of truth for how work is done on this repo.** It applies to every AI/LLM tool that works here (Claude Code, Codex, or any other). `CLAUDE.md` and `AGENTS.md` at the repo root point here so any fresh session loads it automatically.

Last revised: 2026-09-23 (user instruction, this session).

---

## R1. Plain-English language

When feeding back or explaining anything, **do not use technical jargon**. Explain in easy-to-understand, plain English — even technically proficient readers can find jargon confusing. If a technical term is unavoidable, explain it in a few words the first time it appears.

## R2. Keep the handoff document up to date — as you go

Update `.claude/HANDOFF.md` **as you progress, not just at the end**, so work can be picked up at any time if the session is interrupted (session restart, tool update, running out of credits, switching AI tool). The handoff must always say: what is done, what is in progress (and exactly how far it got), what is next, and any decisions waiting on the user.

## R3. Processing & analysis (model routing)

- Think hard about the work required ("ultrathink"), and use workflows to help plan and do the work.
- **Deep analysis and deep planning:** use **sequential (one-after-another, not parallel) Opus agents** — currently **Opus 5.5**. Reason: at the time of writing, the latest Opus is cheaper than, and at least as effective as, the latest Fable. *(This replaces the earlier "Fable 5 for planning" rule.)* When workflows are used for planning, run the planning steps one after another.
- **Implementation:** use **Sonnet or Haiku**, whichever fits best. If the implementation is complex (or security-critical), use **Opus**.
- Philosophy: use tokens/usage credits efficiently, but still produce top-quality, correct code — **GIRFT (Get It Right First Time)**.

## R4. Use plugins to help

Use the **dev-team plugins** (e.g. `dev-team-featurefind`, `dev-team-autopilot`, `dev-team-sync-issues`) for any of this work, and for suggesting fixes, tweaks, enhancements and new features. Also use them to bring in **a different AI system to check the work**: plan and build with Claude Code, then check/review with Codex (and vice versa). Aim: GIRFT.

## R5. Steps after each task

After each piece of work is completed:

1. **Commit and push** to the working branch — the one that will eventually be merged into **`alpha`** (currently `claude/lucid-bohr-edi9u9`; see HANDOFF for the live branch name).
2. **Update the relevant GitHub issue(s)** — individually, per task.
3. **Update Claude memory/context** in `.claude/` (`MEMORY.md`, `CONTEXT.md`).
4. **Update OpenAI/Codex memory/context** in `.OpenAI/` (`MEMORY.md`, `CONTEXT.md`).
5. **Update the handoff** (`.claude/HANDOFF.md`) so we can pick up where we left off.

## R6. Thorough documentation updates

When asked (and as part of finishing any sizeable piece of work), do a thorough documentation update:

- All `.md` documentation files (README, `docs/`, etc.).
- In-app help, guides and on-screen explanatory text (if/when the app has any — it currently has none beyond labels and messages).
- Claude memory, context and all other Claude info in `.claude/`, plus the Codex equivalents in `.OpenAI/`.
- **If the project offers an API**, update the OpenAPI/Swagger documentation. **If it has web-based parts and no Swagger UI**, add Swagger UI so the API docs can be browsed — prepared so it works on ordinary **shared hosting** (no Docker, no build step needed on the server).
  - *Current position (2026-09-23):* phpEvoDirLis has **no API** — it only serves HTML pages and form posts. So there is nothing for OpenAPI/Swagger to describe yet. If an API is ever added (e.g. a JSON listing endpoint), this rule kicks in.

## R7. Efficient / smart processing

Feel free to reorder the tasks above and bundle some together, to get through them efficiently.

## R8. Autonomy

Work through everything autonomously. Only stop when an **explicit decision/approval from the user** is needed — and then say clearly, in simple words, what is needed and why. **Raise questions up-front, not as they come up.** After getting an answer, carry on autonomously with **all** queued tasks.

## R9. Progress updates

Give frequent updates on the task queue as a **table** listing each queued task and its status.

## R10. Code review loop (cross-AI)

All code goes through review **using Codex**: a review finds issues → the issues are fixed automatically → Codex reviews again → repeat **until no issues are found**. (If Codex wrote the code, Claude reviews it the same way.)

## R11. No PR stacking

Do **not** create multiple pull requests (avoids PRs clashing with each other when merged). Commit everything to the single working branch that will target **`alpha`**; one PR will be created later, when the user asks.

## R12. AI/LLM fallback (tool-agnostic)

If an AI service (Claude Code, Codex, or any other) or its agents becomes unavailable or runs out of tokens/usage credits, **hand off to another suitable AI tool** — if that can be done without losing context or progress. Switch back to the main AI tool as soon as it is available again, and check frequently. When back on the main tool, do a **full review** of the work done in the meantime (the cross-AI reviews in R10 should catch differences in approach, but a full review is still required).

Because of this, keeping the handoff document up to the minute (R2) is crucial — it is what makes the handoff between tools possible.

*(This rule also lives device-wide in `~/.claude/CLAUDE.md` and `~/.codex/AGENTS.md` where those can be written — see HANDOFF for caveats.)*

---

## Earlier standing rules still in force (kept, not changed)

- **Create a GitHub issue for every change, gap, new feature or addition.** Keep the feature ledger in sync with issues (`dev-team-sync-issues`).
- **Feature-expansion loop:** `dev-team-featurefind` → scored feature-gap ledger → one issue per feature → `dev-team-autopilot`, in a loop.
- **Close an issue only when its acceptance criteria pass.**
- **Product invariants** (see `MEMORY.md`): ships as one self-contained `index.php`; keep `src/` + `build.php` + `tests/` as well; PHP 8.4 floor / 8.5 target (no 8.5-only syntax); no Bootstrap/jQuery/CDN; security gates (single superglobal reader, path jail, escaping funnel, auth + CSRF on every change, nonce-based CSP).
- **Before every push:** `php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh` must pass (CI also enforces that the committed `index.php` matches a fresh build).
