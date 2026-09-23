# AGENTS.md — phpEvoDirLis (for Codex and any other AI coding tool)

Before doing anything in this repo, read, in order:

1. `.claude/STANDING-RULES.md` — how we work. **These rules apply to you too**, not just Claude.
2. `.claude/HANDOFF.md` — where we are; start at **RESUME HERE**. Keep it updated as you go.
3. `.OpenAI/MEMORY.md` and `.OpenAI/CONTEXT.md` — Codex-side memory/context (mirrors `.claude/`).

If you are reviewing Claude's work: report every issue found; fixes are applied and re-reviewed until no issues remain (rule R10). If you are standing in for Claude because it is unavailable (rule R12): keep `.claude/HANDOFF.md` up to the minute so Claude can take back over, and note in it that you did the work.

Full check before any push:

```
php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh
```
