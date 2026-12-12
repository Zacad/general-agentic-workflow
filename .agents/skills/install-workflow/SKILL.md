---
name: install-workflow
description: Install or update the workflow kit in another project without overwriting its rules or records.
---

# Install the workflow

**Inputs:** kit root, target project, existing instructions/state and approval
for the proposed paths. Read root `AGENTS.md` and `docs/install.md` for the
canonical rules and exact scaffold/runtime contract.

## Procedure

1. Inspect target root/nested instructions, harness configuration, `.agents/`
   and `.workflow/`. Propose per-path add, manual merge, keep or hold actions.
2. Review collisions and external customizations before the scaffold copy.
    Add-only may leave mixed versions, not a migrated kit; partial updates do not
    establish CLI or installed-target coherence. Force refreshes kit files and
    the managed root block, not all host content. Never import source workflow
    history or follow held links/type conflicts. If held old root, roles or
    skills impose compatible stricter applicable instructions, following them
    can be safe without migration; a separately authorized reviewed
    target-specific merge or upgrade is another possible route. Check the actual
    binary and help: new guidance cannot add flags to an old CLI. Stop affected
    work if required guidance or a safe authorized combination is unresolved.
3. Keep host rules outside the root `AGENTS.md` managed markers. Inspect marker
   layout before force; missing, incomplete, conflicting or ambiguous markers
   require a reviewed manual merge, not replacement of host authority. Follow
   the "gaining the markers" steps in `docs/install.md`. Check every standalone
   role still explicitly loads root.
   Fresh installs and reviewed managed-block refreshes distribute the autonomous
   contract, including its bounded public network default; they neither grant
   host permissions nor enable autonomous mode. Preserve stricter host rules.
4. Bootstrap with `composer install --no-dev` in target `cli/`, then initialize
   missing records and validate. Use full installation only for development.
   Use `./cli/bin/workflow` or the absolute target path (optionally add `cli/bin`
   to `PATH`). Mutating commands refresh the board; `workflow board` forces a
   rewrite after manual edits.
5. OpenCode registration: for a clean project the installer creates
   `opencode.json` from `docs/opencode.example.json` itself; for an existing
   config it is never overwritten — the installer reports exactly which
   `workflow-*` agents are missing and you merge those `agents` entries,
   permissions and default/model choices additively. Expect
   `workflow-orchestrator` primary/default and explorer/worker/verifier
    subagents; keep `{file:...}` role references root-relative. `.agents/skills/`
    is a discovery source where supported, not proof of actual loading. The installer also queries the target-scoped V2
   `/api/agent` catalog when `opencode` is on `PATH` and reports registered
   agents (graceful skip otherwise); reload first
   (`opencode api post /api/location/reload`) if agents are missing. All
   registration checks are advisory. `workflow validate` proves records only;
   this is not a paid LLM proof.
6. Use the isolated smoke example in `docs/install.md`; retain/cancel its
   history. Distinguish static prompt checks from real harness/LLM startup.

## Output

Source/target, reviewed path actions, copied/held paths, manual-merge state,
bootstrap checks and limits, OpenCode registration state (created for clean
projects, per-agent merge guidance for existing configs) with the target-scoped
catalog result, plus the fixed AGENTS receipt.
