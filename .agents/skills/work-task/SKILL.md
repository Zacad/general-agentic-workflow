---
name: work-task
description: Organize work proportionately, including direct routine work and gated task lifecycles when needed.
---

# Work task

Use to organize work on ONE task. Root `AGENTS.md` is the authority for
approvals, records and receipts; this skill sequences the lifecycle, it does
not restate those rules.

**Inputs:** the task item ID, the role brief (`workflow brief <id> --for <role>`;
a design worker reads the full item via `workflow show <id>`), and root
`AGENTS.md`.

## Procedure

0. **Path check:** clear routine requests may proceed directly with
   proportionate checks and no mandatory item or approval loop. Respect genuine
   gates and actual permissions. Eligible routine-origin tracked work can use
   the bounded self-check route in root AGENTS and workflow-cli; it is not
   independent proof or acceptance. Do not use force as a routine shortcut.
   Otherwise use the stages below where warranted or binding.
1. Load the bounded brief for the role at hand (`--for orchestrator` while
   coordinating, `worker` or `verifier` when dispatching). A design worker
   instead reads the full item with `workflow show <id>` plus its `outputs/`.
   Scope framing and staged approval stay with root `AGENTS.md`.
 2. **Design:** record an adequate Design before actual implementation of every
    defined task, including direct file or shell writes. A participating CLI
    implementation marker checks syntactic presence, not quality or permission,
    and cannot intercept external writes. Clear untracked work need not create a
    task. **When separate solution design is required:** a design worker, not the
   orchestrator, authors an artifact using the suitable design method. Follow
   root AGENTS' Design sequence for independent review, approval and dispatch;
   return insufficient evidence or an over-broad task for a decision.
3. **Implement:** `phase=implement`; when separate roles are required, dispatch an
    implementation worker — a different instance from the design worker.
    Coordinate writers and honor actual scope, exclusions and permissions.
    Related authorized fixes, discovered bugs and necessary paths do not demand
    automatic reapproval. Return the receipt contract (status, finding,
    artifacts, decision, next).
4. **When independent verification is required:** freeze named paths, `phase=verify`, and dispatch an
   independent verifier with `workflow brief <id> --for verifier` — it
   derives expectations from acceptance and design before producer claims.
5. **When review and independent proof apply:** record the verifier receipt,
   hold for review and close only under the applicable root Work sequence and
   autonomous branch. Review feedback returns the item for rework and
   re-verification on the same item.

## Escalation

Return `needs-decision` when a scope or design question needs the user;
`blocked` when an external dependency stops progress; `failed` for an
unusable result. The orchestrator resolves the decision and pauses only
affected work.

## Output

An honestly checked result, with required approvals, independent proof and
review where applicable, or an escalated receipt naming the decision or blocker.
For routine self-check evidence and forms follow root AGENTS and `workflow-cli`.
