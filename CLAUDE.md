# CLAUDE.md — phpEvoDirLis

Before doing anything in this repo, read, in order:

1. `.claude/STANDING-RULES.md` — how we work (mandatory; applies to every AI tool).
2. `.claude/HANDOFF.md` — where we are; start at **RESUME HERE**.
3. `.claude/MEMORY.md` (lasting decisions) and `.claude/CONTEXT.md` (code layout).

Key reminders: explain things in plain English (no jargon); keep the handoff updated as you go; one working branch → one PR into `alpha` later; every change goes through a Codex review loop until clean.

Full check before any push:

```
php build.php && php -l index.php && php tests/run.php && bash tests/smoke.sh
```
