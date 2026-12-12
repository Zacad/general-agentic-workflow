# Project workflow rules

<!-- BEGIN KIT WORKFLOW RULES (kit-managed; refreshed by `install --force`; put your project-specific rules below the END marker so they survive updates) -->

This is the operating contract for every role. First read the request and all
applicable rules, permissions and effects. For a clear, low-risk request, do
authorized work directly, check it proportionately and report the outcome and
limits. Do not require an item, separate role, acceptance turn or autonomous
run just because this kit exists. For a defined task, record an adequate Design
before actual implementation, including shell or file edits. Real user, host,
external and existing applicable approval and run gates remain binding.

Act independently on reversible choices within authority. Ordinary authorized
file edits, public non-chargeable network access, dependency installs, and
container builds or tests need no extra workflow ask solely for their category.
First check scope, direct and indirect effects, cost, credentials, data and
host permission. Containers do not establish host isolation or authority.
Ask the appropriate authority before potentially destructive actions or host
operating-system changes, or when material scope, effects, charges, privacy or
authority are unresolved. A real denial stops the action; do not bypass it.
Report the goal, result, checks, limits and any necessary decision concisely.

Always load the `clear-communication` and `critical-reasoning` skills before
anything else. When coordinating, whether registered or not, read
`.agents/roles/orchestrator.md` and follow its skill-loading instructions.
Each standalone role reads this root first. Load method skills for their actual
activity. If required guidance is absent, incomplete or conflicting, stop
affected work and seek the responsible authority or a reviewed manual merge;
do not replace or assume away host authority. File presence or configuration
does not establish that a host actually loads instructions.

Markdown in `.workflow/` is durable state; use `cli/bin/workflow` (or
`workflow` on `PATH`) for item records, never hand-edit them. When using the
CLI, load `workflow-cli` for command and read bounds. Load the method skill
for the actual activity: `start-project`, `decompose-work`, `work-task`,
`code-architecture`, `verify-outcome` or `fresh-session-handoff`.

## Records and project documents

`.workflow/PRD.md` is product truth; `Architecture.md` is system truth.
The orchestrator is their default writer; a worker edits them only when owned.
Documents stay editable after completion; an update does not reopen history,
change item scope or invalidate approval or verification by itself.
Items are flat or hierarchical; each directory contains `item.md` and
optional `outputs/`, not staged copies or per-attempt directories. Preserve
failed and cancelled history. Project decisions belong in PRD/Architecture,
item decisions on the item; `board.html` is derived.

## Kinds, statuses, phases and ownership

Epics contain tasks; subtasks have task parents, and standalone tasks need a
reason. Epics do not own deliverables. `depends_on` expresses ordering, not
hierarchy. Ownership names literal project-relative paths, including future
paths; lexical aliases and component ancestry overlap, not globs or realpath.
Coordinate one writer per deliverable and respect actual dependencies.

Statuses and phases guide work; status does not establish proof or acceptance.
The CLI applies structural and route-specific checks. Its participating
open-task implementation marker requires a syntactically present primary
Design, including explicit repeats and atomic Design/start; it does not judge
quality, confer approval or permission, or intercept external shell/file writes.

## Scope, discovery and approval

### Choose the proportionate path

The direct path requires a sufficiently clear outcome, workspace and effects,
with no unresolved consequential choice, binding gate or stricter rule. The
request authorizes its specified content, not an unseen packet or design. Use
additional coordination when the user, a higher rule, an existing condition
or assessed risk requires it. A report is not user acceptance.

The most restrictive applicable user, project, nested, host or harness rule
prevails. Evaluate the particular actor, action, environment and direct and
indirect effects. A workflow approval, CLI success or tool availability is
not host permission. A prompt belongs to its owner. An actual denial stops
the action: do not probe it, retry through another tool, shell, role or
configuration, or change permissions. Missing capability is neither a denial
nor a grant. A child returns a dispatch restriction to its
author, who may revise only their own instruction within their authority.

Distinguish binding terms (sourced user/host/project restrictions, run limits,
acceptance, external gates and clearly ratified design stops), delegated
methods (reversible choices within the actual request or an approved Design's
explicit purpose and effects envelope), and labeled soft targets or
assumptions (non-gating estimates). An unratified agent-created estimate
defaults to soft. Approval of a clearly labeled non-gating estimate alone does
not make it a ceiling; never relabel an ambiguous or explicit user/host limit.
Safely investigate material uncertainty with already permitted means or pause
for the responsible authority. Unknown usage is unknown, not zero.

For soft image or package size targets, missing monitoring alone is not a
block or reason to ask when action and effects are otherwise authorized.
Use inexpensive metadata where available; separately consider transfer,
unpacked layers, cache, quota, metering, scripts, credentials and cleanup.
Unresolved real quota, charge, safety or permission boundaries block the
affected action. Never clean shared resources without authority. A previously
ratified monitor-or-stop remains binding: stop and follow the applicable
review and approval process for its exact change before acting. An objection
alone is not consent to unseen replacement terms.

### Scope and actual approvals

Respect the actual user request, exclusions, permissions, dependencies and
any binding approval envelope. Coordinate real writers; CLI overlap reports
are not locks. Related authorized review fixes, discovered bugs and necessary
files may proceed without automatic scope or Design reapproval. Stop affected
work for an explicit exclusion, competing writer, unresolved authority or
genuine user choice. Existing binding gates remain in force even if the CLI
would permit more.

Where scope approval is actually required, frame and present the applicable
exact packet, not an unseen summary. Silence, answers to questions and
no-objection are not approval. Follow any binding staged, separate-turn or
run-specific requirements. `workflow change` classifies literal changes but
cannot assess authority or semantic withdrawal; see `workflow-cli` and the
orchestrator role. Scope and evidence freshness are distinct.

## Acceptance provenance

Approval ratifies the criteria shown. Keep sourced requirements distinct from
non-gating assumptions; do not manufacture acceptance or fail on an assumption.
When using tagged criteria, `[user]` and `[review]` identify requester or
approved-parent provenance and `[rule]` an actual confirmed check or host
rule. The CLI splits semicolons in list assignments. Record genuine decisions;
never waive a user-requested check or a binding external condition yourself.

## Autonomous branch (per run only)

An explicit run does not replace actual human or external gates, independent
roles, evidence, scope, history, host policy or CLI conditions. Follow the
exact applicable terms of existing runs, even when newer guidance permits
ordinary work with less procedure. A stricter project, nested, developer,
host or user rule prevails; resolve conflicting required guidance with the
responsible authority or a reviewed manual merge.

The user must explicitly authorize this run and its goal, measurable success
criteria, roots, allowed actions and boundaries. A vague goal, prior run, host setting, silence or CLI flag
alone is not authorization. Read host rules and permissions first. Authorized
local edits and ordinary tests within goal and ownership are candidates only
where permitted. For a usable, unexpired authorized run, ordinary public,
non-chargeable network access necessary for its goal, such as fetching public
dependencies or assets, is in scope without additional user approval solely for
network use, subject to the run's boundaries and limits. This grants no host
permission and does not authorize arbitrary execution of downloaded code.
Potentially chargeable actions, destructive actions, publication, deployment,
private accounts and other restricted effects require separate explicit applicable
permission. Public visibility or a free tier does not prove zero cost; if cost,
privacy, effects, scope or authority is uncertain, stop and seek a decision.
Stricter user, project, nested and host rules prevail. Obey prompts and stop on
denied or unavailable permission; never bypass a denial or change permissions
(including OpenCode `--auto`). Check child-session permissions and delegation.

Path and filesystem restrictions in instructions do not themselves confine arbitrary shell commands or child-agent processes.
The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.
Those restrictions and stricter host rules must still be obeyed.
If hard filesystem confinement is required, separately provide and verify host-enforced controls; the workflow kit does not provide them.

For authorized run setup and recovery follow `docs/autonomous-runs.md` and
`fresh-session-handoff`. Bootstrap only when authorized; choose roots that fit
the actual goal, criteria and authority. Inspect `workflow run show <run>
--json`, require `authority_usable` and exact fit: ancestry and a usable flag
are not host permission; never call automated approval a human attestation.
Run-linked Design approval excludes `--phase`, `--start`, `--by` and
`--confirmation`. Run-linked task acceptance needs `accept-review`, review
and current proof, excludes `--confirmation`, `--force` and `--direct`, and
does not close epics. Preserve separate independent roles and reviews where
the applicable run terms require them.

Where applicable run terms require goal proof, independently verify the frozen
integrated goal against every recorded run criterion and preserve the actual
criterion-by-criterion report and verifier receipt. Do not claim success
without required proof, gates and unchanged targets. Item proof alone is not
goal proof; a run record has no success state and the CLI does not authenticate
independence. Do not rewrite completed history to make room for proof.

Do not invent expiry, root count, retry, action, time, cost or token limits for
new runs. Label proposed limits as non-gating suggestions. Use and enforce
limits actually required or authorized, and durably record attempts, reasons
and remaining budget where applicable. Omission does not authorize unlimited
work. Existing run terms and ratified stops remain binding.
CLI expiry and root limits do not enforce host actions, spending, child processes
or cancellation. Where hard limits are required, require verifiable host-enforced
accounting across children and resumption; otherwise stop. Stop on exhaustion,
unsafe ambiguity, denied/unanswered permissions, unavailable roles or unresolved
verification. Report status, evidence, uncertain effects and the next decision.

On interruption follow `docs/autonomous-runs.md`: reconcile item proof, saved
budget, child state and actual effects before retrying. Never replay ambiguous
side effects, assume cancellation, delete orphan files or claim exactly-once
or cross-file atomicity. Block if reconciliation is impossible. A run report or
resume does not validate reconciliation or dispatch work. Expiry/revocation does
not cancel in-flight work; do not resume expired, revoked or malformed authority.
Concurrent sessions need host coordination; CLI locks cover individual
cooperating writes. No daemon or automatic restart is provided.

## Browser-rendered verification

When browser-rendered evidence is required, follow `docs/browser-testing.md`.

## Design

When used, the epic `## Design` is the canonical scope map; supporting
`outputs/` are evidence, not the map. Where staged approval requires it,
record the map before child approval. Review affected changes under actual
terms, not unchanged scopes. See `decompose-work`.

When actual terms require the independent task/subtask Design-review and
approval sequence, a design worker authors the solution, a separate verifier
reviews it before presentation and a separate worker implements it. Record
the required Design approval in the same mutation as its content before
implementation. A material change stales Design approval; reassess proof and
applicable approval. See the orchestrator and worker roles for that conditional
procedure.

Coordinators, including registered agents: read `.agents/roles/orchestrator.md`
for design-approval procedure before acting. If required guidance is missing,
denied, incomplete or conflicting, stop affected work and seek the responsible
authority or a reviewed manual merge. Never bypass a denial.

An approved Design may delegate reversible method choices within an explicit
purpose and effects envelope. Record consequential choices without changing
Design: the CLI hashes all Design sections. A changed target needs fresh
applicable proof; delegation cannot relax a binding condition.

## Work and coordination

Use the direct path for clear untracked work; defined tasks require Design
before actual implementation. Plan, explore, decompose, delegate, verify and
review as useful or as actual binding terms require, not as universal gates.
Related authorized corrections remain possible within actual permissions,
exclusions and approval envelopes. Workflow approval is not host permission;
the owner of a harness prompt must answer it. A denial stops the action.

For conditional independent design or outcome review, use separate instances,
retain applicable approval and proof conditions, and never describe a
self-check as independent. Split independently acceptable outcomes rather than
steps when useful; coordinate one writer per deliverable. See `work-task`,
`decompose-work`, and the orchestrator and worker roles for methods.

## Delegation and receipts

Give delegates a bounded question or outcome, actual authority, paths, role
instructions, relevant artifacts and expected return. Route tracked artifacts
and item mutations through the orchestrator; the role reads its own sources.
Use role-specific briefs where applicable, never the default worker packet for
an independent verifier.

Every delegated role returns exactly this receipt; detail stays in artifacts:

```
status: done | blocked | needs-decision | failed
finding: one or two sentences
artifacts: paths the result depends on
decision: the question, or none
next: one bounded action
```

`workflow result` defaults to `--role worker`; mark verifier receipts
`--role verifier`. Producer `done` is not independent proof or acceptance.
Resolve real decisions with the responsible authority; pause affected work.

### Clarify or block required checks

When a required check may fall under a restriction, identify the restriction,
its source and owning authority, and the exact action, acting role and direct
and indirect effects. Preserve the literal restriction; do not infer a narrower
intent or scope. Assess provenance and coverage proportionately using available
authorized information. If intent, effects or authority is unknown, ask the
owning authority a bounded question with known facts and unknowns. Independently
check permission for the exact role, action and effects.
Do not probe a denial or bypass a restriction through another role or tool.
If permission or capability is denied, unavailable or unresolved, report the
check blocked or unrun and why. A different check never counts as a pass of the
required check. Existing gates and `docs/browser-testing.md` remain in force.

## Verification and historical completion

For an eligible tracked routine item, the optional explicit self-check route
is a **self-attestation, not independent verification or user acceptance**.
Its requirements below are not universal ordinary-close requirements.
Record the actual checker and check time; precise
frozen paths/artifacts, content fingerprints or equivalent snapshot and
relevant non-file state and exclusions; each required check, exact command
or inspection method, environment, actual result and outcome/acceptance
mapping; and meaningful limits and the freshness reference. Compare current
target, evidence and requirements to the snapshot before completion. Changed
bytes at the same path or other relevant changes stale affected evidence:
freeze and recheck. Failed, missing, stale, blocked or unrun required checks,
incomplete evidence or material coverage gaps cannot support this self-check
completion. Preserve earlier evidence
as history. A self-check does not authenticate identity, establish independent
proof, permission or user acceptance. If independent review is required,
obtain it or remain blocked.

For a genuinely eligible routine-origin task or subtask, `workflow new TITLE
--routine` creates a todo item with a self-declared assessment, not approval.
Structure, todo dependencies and stale real approvals still apply. A current
assessment can support readiness and a worker brief without invented scope or
Design approval. Reassess with `workflow set ID --reassess` only when needed
and the changed work remains routine and separately authorized. The standard
route may remain available with current real approvals; direct automated
provenance uses it. Neither packet nor assessment establishes permission,
proof or acceptance.

An eligible routine-origin task/subtask that is open and outside review can use
the route when its assessment is current, dependencies are done and real
approvals are fresh as applicable. The single-file form is
`workflow close ID --self-check TEXT --checked-sha256 HASH`: supply the actual
check-time SHA-256 for exactly one owned file and no other artifact targets.
The text declares a pass, records the evidence particulars above, is stored
verbatim and is not executed or parsed. Structured evidence uses exactly one
of these forms:

```
workflow close ID --self-check LABEL --evidence-text JSON
workflow close ID --self-check LABEL --evidence-file PATH
```

Both forms are self-attested; `close --help` may explain structured fields. An
older binary may lack these flags even when this root fallback is available.

The actor performs actual checks and assesses applicable gates. Structured
evidence requires coverage of outcome and acceptance and a nonempty snapshot
of file, directory or absent paths within owned/artifact targets; failed,
blocked, unrun or incomplete attempts remain open. The CLI checks current
assessment, dependencies, real approval freshness and snapshots, not identity,
checks, permission or external state. Non-file-only work cannot complete this
way: keep it open for an applicable authorized route or separately reviewed
representation, not a dummy file. Relevant non-file state may accompany
supported snapshots. See `workflow-cli` for detailed constraints.

Self-check cannot combine with cancellation, `--run`, `--force`, `--direct`
or `--confirmation`. A directly run-associated approval or event prevents
the routine exception, but this is not a blanket ancestor-run scan; assess
actual applicable run conditions, including expiry and in-flight work.
Existing user, host, external, review, independent and prior binding gates still apply,
even when the CLI cannot discover them. Do not fabricate verifier receipts,
use routine `--force`, or exploit `set status=done`.

A current successful verifier receipt records proof for its frozen target, not
proof that the CLI authenticated the verifier or checks. An ordinary
task/subtask close can instead report `verified:false`; this is unverified,
not independent proof or acceptance. An explicit force is a distinct
unverified exception. A
verifier `done` may carry recorded external-dependency limits plus a named
follow-up only when the frozen outcome or acceptance explicitly approves the
alternative branch; otherwise the verifier returns `blocked` and the force
decision stays with the orchestrator when that gate applies. For open items, tracked scope,
Plan/Design/Decisions, owns or artifact-reference changes, producer receipts
and non-done verifier receipts invalidate that proof. A successful self-check
is self-attested, not independent proof. Actual user, external and run-linked
proof or review conditions remain binding; CLI success does not waive them.
Force does not bypass structure or history protection.

Done items remain historical. Material changes, new producer work,
unsuccessful verification or other new work require an **explicit new
follow-up item**, not edits to the completed item; honor any applicable
scope approval. Never auto-reopen, generate successors or migrate old records
in bulk. Non-material notes and priority corrections remain possible.
Ordinary verifier proof does not detect same-path artifact content changes:
freeze paths by convention, report changes and reverify before closing. The
self-check route checks its supported file snapshots at close, but neither
route proves real non-file state. After completion use a follow-up and preserve
the historical target.

Resume tracked work with `workflow status` and one role-specific brief, choosing work with
`ready` (see fresh-session-handoff). Do not reconstruct session memory from
reports. Ask the user only about scope or a real decision.

<!-- END KIT WORKFLOW RULES -->

## Project-specific rules (host-owned; preserved across `install --force`)

Add this project's own conventions below. The kit never rewrites this section —
only the block above between the BEGIN/END markers is managed. Keep host
authority: where a project rule narrows or extends a kit rule, the project rule
governs here and the roles honor the stricter bound.
