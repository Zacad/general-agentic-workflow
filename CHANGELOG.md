# Changelog

User-facing changes to the workflow kit. Versions match the CLI
(`workflow --version`).

## Unreleased

## 6.1.0

- Simplified the active workflow around a closed approval catalog and the
  Design-before-implementation gate. Ordinary research, downloads, edits and
  tests do not acquire extra approval steps from workflow-generated estimates.
- Scope and Design approval records remain optional capabilities; readiness no
  longer blocks epics solely for missing or stale approvals. A participating
  implementation-start marker still requires a recorded Design for tasks.
- Existing project records and custom instructions are not automatically
  migrated. Review mixed-version installations: older roles, skills and CLI
  clients can retain earlier guidance or behavior.

## 6.0.0

- **Design-first work.** Defined tasks require a recorded Design before
  implementation. Related authorized fixes, bugs and necessary files do not
  automatically require scope or Design reapproval.
- **Proportionate completion.** Ordinary task and subtask close can report
  unverified completion without claiming proof or acceptance. Optional
  self-check, explicit force and run-linked routes retain their own conditions.
- **Leaner guidance and examples.** The root contract, roles and skills are
  simplified around general authority and safely reachable task-specific
  guidance. Runnable examples record a Design before writing task deliverables.
- **Existing installations.** Review mixed-version clients and target-specific
  upgrade or merge effects. Older CLI versions may retain earlier gates, reject
  newer records or interpret historical verification metadata differently.
- Clarified the direct routine path and the implemented, self-attested tracked
  routine completion route. Self-check is not independent verification,
  permission or acceptance; supported snapshots do not cover non-file-only
  work without a target. Existing gates and host permissions remain applicable.
- Documentation and examples distinguish synthetic approvals from actual
  consent. Existing project migrations and integrations need their own review.

## 5.9.0

Delegates get one general rule for restricted checks, and workflow gates are
separated from host permissions.

- **Clarify or block required checks.** New subsection in the contract
  (Delegation and receipts). When a required check may fall under a restriction,
  identify the restriction, its source and owning authority, and the exact action,
  acting role and effects; ask the owning authority when any is unknown; otherwise
  report the check blocked or unrun and why. A different check never counts as a
  pass of the required check, and a restriction is never bypassed through another
  role or tool. The verifier and orchestrator roles point to it.
- **Gates are not permissions.** The Lanes section now says workflow gates (scope
  and design approval, review/close) are separate from host rules, harness
  permission prompts and workspace rules, that "no extra workflow ask" is not
  permission for a command or its effects, and that approval does not grant it.

## 5.8.1

Fewer approval gates; the workflow no longer asks on its own for stack or build steps.

- **No extra workflow approvals.** The workflow adds no approval gate beyond item
  scope and design approval. Containers, builds, tests, test-data migrations and
  dependency installs inside an approved item need no extra workflow ask. Host
  rules, harness permission prompts and the orchestrator's own judgment about risky
  or irreversible actions (commit, push, PR replies, deployment, production data)
  still apply and prevail.
- **Fix lane.** Removed the 3-file / 60-line ownership limit and the "stack or build
  step" carve-out from the spot-check; the risk triggers and escalation rules remain.

## 5.8.0

Lighter protocol for small, specified changes; human-reviewed mode stays the default.

- **Fix lane.** A change the user directs (or a named PR review comment or failing
  check that fully determines it), within 3 files and 60 lines and no risk trigger,
  is recorded as a fix on the open anchor item: no new item, no design cycle. The
  orchestrator reads the diff and runs a check; the user approves the diff before
  commit, and push keeps its own approval. Escalation to the standard lane and a
  cumulative cap keep the anchor's verifier proof honest.
- **Acceptance provenance.** Every acceptance criterion carries a source tag
  (`[user]`, `[review]`, `[rule]`). Orchestrator inference goes in the Plan as
  non-gating `Assumptions:`; verifiers report them but never fail on them. A
  `[rule]` criterion may be waived with a recorded decision. Small exact changes
  need one criterion.
- **Fewer asks.** `needs-decision` receipts that are behaviour-neutral are decided
  and reported rather than asked; at most two numbered questions per message.

## 5.7.1

- **Autonomous run limits.** The kit no longer requires a token limit. Limits
  required by the user, project or host remain binding, and required hard
  limits need verified host enforcement across children and resumption; the CLI
  does not count tokens. Expiry, retry, spending and separate permissions for
  potentially chargeable or destructive actions remain in force.

## 5.7.0

Opt-in autonomous runs record bounded authority while human-reviewed operation
remains the default.

- **Autonomous runs.** Explicit per-run authorization specifies goals, measurable
  criteria, roots, actions, boundaries and expiry, along with retry and operating
  limits. `workflow run` records authority and run-linked scope and design
  approvals, decisions and review acceptance with automated provenance. Separate
  design, outcome and integrated goal verification and review gates still apply.
- **Public network access.** For a usable, unexpired authorized run, ordinary
  public, non-chargeable network access necessary for its goal is in scope without
  another approval solely for network use, within the run's limits. This grants
  neither host permission nor permission to execute arbitrary downloaded code.
  Potentially chargeable or destructive effects, publication, deployment and
  private accounts still require separate applicable permission; stop when cost,
  privacy, effects, scope or authority is uncertain.
- **Browser testing.** A missing desktop capability is neither a ban nor
  permission. A local route requires separately established authority and
  availability; denials and ambiguous restriction scope block the affected
  action. Independent visual inspection remains required, including actually
  watching continuous playback when required. See [browser testing](docs/browser-testing.md).
- **Limits and recovery.** The CLI is not a filesystem sandbox or host permission
  enforcer, cannot authenticate independent roles or enforce cumulative budgets,
  and provides no daemon, automatic restart, exactly-once guarantee or cancellation
  of in-flight work on expiry or revocation. Recovery requires reconciliation and
  user-triggered resumption. See [autonomous runs](docs/autonomous-runs.md).
- **Installed projects.** Review target customizations before `workflow install
  <target> --force`: it refreshes ordinary `.agents/`, `docs/` and `cli/` files
  and only the properly marked root rules block, preserving host content outside
  it and the existing README. Add-only installs can retain stale guidance;
  missing, malformed or ambiguous markers and conflicting host rules require a
  reviewed manual merge, not an assumed safe overwrite. Installation neither
  enables autonomy nor grants permission. See [installation](docs/install.md).

## 5.6.0

Verified tasks are held in `review` and closed only on acceptance, so late
findings (CI, PR review) reopen the same item instead of spawning follow-ups.

- **`close` is gated for tasks and subtasks.** `workflow close ID` (done) is
  refused unless the item is in `review`; closing from `review` needs
  `--confirmation "..."` (the user's literal acceptance or the external gate that
  passed), recorded in Progress as `Accepted: ...`. `--direct --reason "..."`
  is the logged escape when no review applies. Epics and `--status cancelled`
  are exempt. The 5.5.0 verifier reminder now names the hold-then-confirm path.
- **Guidance.** `AGENTS.md` step 6, `work-task` step 5 and `orchestrator.md`
  state the review hold; review findings return the item to `in-progress`.
  Acceptance for PR-bound code names the repository's CI checks. Orchestrator
  output is terse by default, and re-approval asks show only changed fields.
- **Installed projects** refresh with `workflow install <target> --force`; scripts
  that closed tasks directly must add `--direct --reason` or hold in review.

## 5.5.0

A recorded verifier `done` now surfaces the review-vs-close decision at the
exact moment it is made. No automatic status transitions were added.

- **`result` prints a decision reminder after a verifier receipt.**
  `workflow result ID --role verifier --status done` now ends the text-mode
  success path with `Verifier proof recorded — it does not close the item:
  workflow close ID, or hold for review with workflow set ID status=review and
  workflow log ID "what is pending".` The reminder fires only for that role and
  status: worker, explorer and orchestrator receipts, verifier
  `blocked`/`needs-decision`/`failed` and all error paths stay silent, and
  `--json` stdout is unchanged (a new test pins the receipt object shape).
  `review` remains an opt-in status — statuses still guide work rather than
  form a state machine.
- **Guidance names the decision point.** `work-task` step 5 is now "Review or
  close": record the verifier receipt, then `workflow set <id> status=review`
  plus a `workflow log` note when further review is pending, or `workflow close`
  when ready; review feedback returns the item to `in-progress` for rework and
  re-verification, and the Output covers a `review` hold. `orchestrator.md` now
  states that a verifier `done` is proof, not closure. `AGENTS.md` is
  unchanged: its `review` vocabulary already carries the invariant.
- **Installed projects** refresh `.agents/` and the kit rules with
  `workflow install <target> --force`.

## 5.4.1

Fixes `workflow migrate` for items that have subtasks, and makes the kit test
suite pass from a clean checkout on macOS.

- **`migrate` handles tasks with subtasks.** The flat-to-hierarchical migration
  moved subtasks before their parent task, so any task that had subtasks failed
  with "Cannot move item" (`Directory not empty`). Moves now run parent-first by
  destination depth, every successful move is journaled (including the epic
  merge phase) and undone in reverse order on failure, and a move onto an
  existing destination is refused instead of replacing it. If undoing a failed
  migration itself fails, both trees are kept and the recovery failure is
  reported. Item files and `outputs/` are preserved byte for byte; the
  `--dry-run` plan is unchanged.
- **Tests pass on macOS from a clean checkout.** The shared test root is now a
  canonical path, so macOS's `/var` and `/tmp` symlinks no longer trip the
  initializer's symlink check, and the initializer's safety tests assert the
  exact unsafe path component. The documentation test no longer reads gitignored
  `.workflow/` records; it checks tracked documents and a synthetic tracked
  fixture (`cli/tests/fixtures/architecture-source-references.md`) and still
  fails on a missing document or a broken link. No production behaviour other
  than `migrate` changed. Not covered: Linux/CI runs.
- **Known gap.** `migrate` does not rewrite `owns` and `artifacts` paths in item
  records that point at the old flat locations (`.workflow/items/<ID>/outputs/…`);
  `validate` reports them as missing artifacts until they are updated by hand.

## 5.4.0

The kit operating contract slimmed to cross-role invariants, with role
procedure moved to its canonical home.

- **Slimmed kit operating contract.** The marker-delimited block in `AGENTS.md`
  keeps only cross-role invariants (records, vocabulary, approval and design
  gates, the receipt contract, verification and follow-up policy) and moves
  role-specific procedure to its single canonical home: dispatch mechanics and
  the role→packet table to `.agents/roles/orchestrator.md`, decomposition and
  sizing detail to the `decompose-work` skill, lifecycle mechanics to
  `work-task`, and the migration how-to plus complete change-classification
  lists to the `workflow-cli` skill. `AGENTS.md` now also states the convention
  for harnesses without registered workflow agents: the coordinator reads
  `.agents/roles/orchestrator.md`, and that role file requires every delegation
  to name the delegate's role file and read it in full. Refresh existing
  installs with `workflow install <target> --force`.

## 5.3.0

Solution design moves from the orchestrator to a dedicated **design worker**,
and existing installs can now refresh the operating contract cleanly.

- **Design worker authors task solution designs.** The orchestrator plans,
  records and presents; a separate worker instance authors each task/subtask
  `## Design`, choosing the method skill by task type (default
  code-architecture route 2). The design worker reads the full item
  (`workflow show <id>`) plus its `outputs/`, not the gated worker brief.
- **Designs are verified before the user sees them.** An independent verifier
  checks the authored design; only then does the orchestrator present it for the
  user's approval. Implementation dispatch stays gated on that approval.
- **Separate, independent instances.** Design worker, design verifier and
  implementation worker are distinct runs; the instance that authored a design
  never implements it.
- **Design workers can escalate.** Insufficient evidence or an over-broad task
  returns `needs-decision` (requesting bounded exploration or proposing a split);
  only the orchestrator frames items or changes scope.
- **Marker-delimited `AGENTS.md`.** Root `AGENTS.md` now wraps the kit-owned
  rules in `<!-- BEGIN/END KIT WORKFLOW RULES -->` markers. `install --force`
  refreshes only that block and preserves project rules written outside it; a
  marker-free host file is never rewritten. Existing installs therefore pick up
  these rule changes without a hand merge, while keeping host authority.

## 5.2.1

- Hierarchical item layout fixes for `validate` and `migrate`.

## 5.2.0

- `review` status, material/non-material change classification, and flat-to-
  hierarchical structure migration.
