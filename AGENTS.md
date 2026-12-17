# Project workflow rules

<!-- BEGIN KIT WORKFLOW RULES (kit-managed; refreshed by `install --force`; put your project-specific rules below the END marker so they survive updates) -->

## Work

For a defined task, record an adequate Design before implementation, including
file and shell writes. A separate Design approval is not normally required.
Clear routine work need not create an item. Choose methods proportionate to the
outcome, check the result, and report meaningful limits.

The CLI checks that an open task or subtask has a syntactically present Design
when its implementation is marked as started. This check does not assess Design
quality or intercept writes outside the CLI.

## Approval catalog

Obtain an explicit user request or approval before:

1. Destructive operations affecting existing data or work.
2. Spending money or using paid services.
3. Creating a local Git commit.
4. Publishing, pushing, deploying or otherwise changing an external system.
5. Commit and push code.

Ordinary public research and downloads, local edits, dependency installs,
builds, tests and containers do not require approval merely because of their
category. Choose practical methods and working limits without turning proposed
estimates into approval gates. Actual user instructions and harness permissions
operate independently of this catalog.

For example, an anonymous, non-chargeable metadata read within a research task
does not need a new approval because an agent proposed two requests, a 4 MiB
response target or a ten-minute working estimate. Report what the read shows
without treating it as proof of the whole data-delivery system.

## Skills and roles

Load `clear-communication` and `critical-reasoning` first. Use the method skill
that fits the work: `start-project`, `decompose-work`, `work-task`,
`code-architecture`, `verify-outcome`, `fresh-session-handoff`,
`install-workflow`, or `workflow-cli`. Coordinators read
`.agents/roles/orchestrator.md`; standalone roles read this file.

For independent review, use a separate instance and report what was actually
checked. A self-check is not independent verification. Browser-rendered
verification is described in `docs/browser-testing.md`.

## Records

`.workflow/PRD.md` contains product truth and `.workflow/Architecture.md`
system truth. Update them when project-level facts change. Use `cli/bin/workflow`
for item records; Markdown under `.workflow/` is durable state.

Epics contain tasks; subtasks have task parents, and standalone tasks have a
reason. Ownership lists project-relative paths; coordinate one writer per
deliverable. `depends_on` expresses ordering, not hierarchy.

Preserve completed, cancelled and failed history. Material new work on a
completed item belongs in an explicit follow-up, not a rewrite of the old
record. Proof concerns its frozen target; changed artifacts need a fresh check.
`board.html` is derived.

For a tracked item, record its Design with `workflow design ID --text TEXT`
or `--file PATH`. Scope and Design approvals, independent review and
confirmation are available when requested, not universal steps. Use
`workflow status`, `ready` and role-specific briefs to navigate work.

The optional routine self-check is self-attested, not independent verification
or user acceptance. Record the actual checker and check time; frozen
paths and fingerprints, relevant non-file state and exclusions; each required
check, its command or inspection method, environment, actual result and
outcome/acceptance mapping; meaningful limits and the freshness reference.
Compare current target, evidence and requirements to the snapshot before
completion; changed bytes or relevant state require a fresh check. Failed,
missing, stale, blocked, unrun or incomplete evidence cannot support completion.
Preserve earlier evidence as history.

`workflow new TITLE --routine` creates a self-declared assessment. Reassess
with `workflow set ID --reassess` when a change leaves work routine. The
self-check route applies to eligible open routine tasks or subtasks outside
review with current assessments, completed dependencies and no stale recorded
approvals. Ordinary closure remains available without those route-specific checks.

For exactly one owned file and no other artifact targets, use `workflow close ID
--self-check TEXT --checked-sha256 HASH` with its actual check-time SHA-256.
The text is stored verbatim and is not executed or parsed. Structured evidence
uses `workflow close ID --self-check LABEL --evidence-text JSON` or
`workflow close ID --self-check LABEL --evidence-file PATH`. It requires
outcome and acceptance coverage and a nonempty snapshot of file, directory or
absent paths within owned/artifact targets. Failed, blocked, unrun or incomplete
attempts remain open. The CLI checks snapshots but does not authenticate the
checker, checks or external state. Non-file-only work cannot complete by this
route. See `workflow-cli` and `workflow close --help` for route-specific
conditions; an older binary may lack structured evidence options.

Self-check cannot combine with cancellation, `--run`, `--force`, `--direct`
or `--confirmation`. Direct run-associated approval or events prevent this
route. Ordinary closure can be unverified; do not describe it as independent
proof or user acceptance.

## Delegation

Give each delegate a bounded outcome, relevant paths and artifacts, and the
expected result. Return this receipt:

```
status: done | blocked | needs-decision | failed
finding: one or two sentences
artifacts: paths the result depends on
decision: the question, or none
next: one bounded action
```

`workflow result` defaults to `--role worker`; mark verifier receipts
`--role verifier`. Producer completion is not independent verification.

## Autonomous runs

Runs are optional records for coordinating an explicitly requested goal; see
`docs/autonomous-runs.md` for commands, supported provenance and recovery.
Run records do not sandbox processes, enforce spending, cancel in-flight work
or authenticate independent reviewers.

Path and filesystem restrictions in instructions do not themselves confine arbitrary shell commands or child-agent processes.
The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.
If hard filesystem confinement is required, separately provide and verify host-enforced controls; the workflow kit does not provide them.

<!-- END KIT WORKFLOW RULES -->

## Project-specific rules (host-owned; preserved across `install --force`)

Add this project's own conventions below. The kit never rewrites this section —
only the block above between the BEGIN/END markers is managed.
