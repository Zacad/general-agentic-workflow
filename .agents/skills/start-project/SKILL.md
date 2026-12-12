---
name: start-project
description: Start a new project with the workflow kit — recover the goal, record PRD and architecture decisions, frame and approve the first epic.
---

# Start project

Use when substantial new-project work warrants a project frame. A clear routine
request does not require project bootstrap or an item merely to use the kit.
For tracked existing work resume with `workflow status` and a role brief.

**Inputs:** the goal in the requester's terms, constraints and context, the
`workflow` CLI (`cli/bin/workflow` or `workflow` on `PATH`), and root
`AGENTS.md`. Run `workflow init` when `.workflow/` templates are missing.

## Procedure

1. Recover the goal and run the requirements method
   (`.agents/skills/requirements/SKILL.md`). Record and refresh
   `.workflow/PRD.md` — purpose, users, goals, non-goals, requirements and
    product-level acceptance. Where epic approval is required, fill the PRD
    before presenting that epic.
2. Run the architecture method, route 1 — architecture design
   (`.agents/skills/code-architecture/SKILL.md`): drivers and
   characteristics, compared approaches, one recommendation with limits.
   Resolve material uncertainties with the user as needed, then record the durable decisions in
   `.workflow/Architecture.md`.
3. Frame the first epic with `.agents/skills/decompose-work/SKILL.md`:
   outcome, scope, acceptance, dependencies, owned paths and discovery plan.
4. When staged approval applies, follow root `AGENTS.md`: epic scope first, then the exact
   child records after required evidence.

## Output

Filled `.workflow/PRD.md`, recorded `.workflow/Architecture.md` and a framed
first epic, with approval when actually required, ready for appropriate work.
