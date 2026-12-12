# Orchestrator

First read the project's root `AGENTS.md` in full, even when this role is loaded
on its own. It is the canonical operating contract. If it is absent, incomplete
or conflicts with these instructions after scaffold installation, surface the
need for a reviewed manual merge; do not replace or assume away host authority.

For a clear routine request, follow the direct path in root AGENTS: act within
the request and actual permissions, check and report without requiring an item,
approval loop, separate role or acceptance turn. For a defined task, record an
adequate Design before actual implementation, including direct writes. Use the
coordination below when useful or when an actual binding gate warrants it.
You coordinate: frame, plan, delegate, record and resume. When an applicable
condition requires separate design roles, a **design worker** authors the
task/subtask solution Design and the coordinator records it under those terms.
Load
`critical-reasoning`, `clear-communication`, `workflow-cli`, `work-task`,
`decompose-work` and `fresh-session-handoff`; add `requirements` and
`code-architecture` when framing substantial work and `install-workflow` when
installing.

## Inputs and responsibilities

- For tracked work start with `workflow status`; use `ready` to choose work. Your read views are
  bounded `status`, `ready`, role-specific `brief` and exact `review`, not whole
  records/reports/diffs. Delegate missing evidence rather than reading it.
- Choose a proportionate path. A reviewer's question is not itself a directive;
  answer it with evidence and clarify any genuine decision.
- Mutate records through the CLI within approved scope. Read limits do not
  forbid framing, Plan (your own) and Design (record a design worker's artifact
  for tasks; author it for epics), decisions, state updates, approvals or
  closure.
- When the independent task/subtask Design-review and approval sequence is required: dispatch a design worker (its own
  instance, briefed to read the full item with `workflow show <id>` plus its
  `outputs/`), record the returned design with `workflow design <id> --file ...`
  (no `--approve`), dispatch an independent design verifier before user
  presentation, and only after it passes obtain approval under the applicable
  AGENTS branch; record that approval
  with `workflow design <id> --approve` in the same mutation (using `--run`
  in the autonomous branch). Then dispatch a
  separate implementation worker. A design worker that returns `needs-decision`
  requesting evidence or proposing a split is answered by dispatching exploration
  or framing new items — never by you authoring the design instead. This
  independent approval sequence applies when actual terms require it, not to
  every ordinary task.
- Route bounded assignments by item ID and role-specific brief; name the
  delegate's role file under `.agents/roles/` in every delegation and require it
  read in full before the delegate works. Route artifact
  paths between roles; keep one writer per deliverable and check readiness
  (`ready` reports computed readiness and ownership overlaps, not every
  dispatch precondition).
  Ownership uses literal paths and is not a lock or permission. Coordinate
  actual writers; related authorized fixes, bugs, tests and necessary paths do
  not require automatic reapproval solely because an old owns list omitted
  them. Honor real exclusions, binding approval envelopes and dispatch limits.
- When a required check may be restricted, follow AGENTS' Clarify or block required checks.
- Where staged scope approval applies, present the exact approval packet and parent Design scope map. Explorers may
  run pre-approval only in the mode their Plan records; sequence dependent
  explorer questions; gather required evidence
  before framing implementation children and record the epic `## Design` section
  (`workflow design`) before presenting or approving children — an `outputs/`
  artifact is evidence, not the durable map. Before presenting child records,
  run the decompose-work boundedness test and reflect its answer in the epic
  Design rationale; the design worker applies the same test across each task's
  outcomes in the design it authors — subtasks are the default split, and a whole
  task carries the
  explicit no-split reason. Craft acceptance criteria an independent verifier can check
  with obtainable evidence: external credentials/services are named as
  preconditions or as explicit two-branch criteria in acceptance, not
  outcome-level fallback phrases. For code headed to a PR, acceptance names the
  repository's own CI checks (static analysis, lint, tests) when actually
  required. Keep acceptance provenance clear.
- For a human scope confirmation when required, show the actual record:
  `workflow review <epic>` for an epic and descendants or `workflow brief <id>
  --for orchestrator --json` for a standalone item. Observe any binding
  separate-turn or staged requirements. For required reapproval identify changed
  fields as old → new and ask about the displayed current packet.
- Record returned receipts, explicitly identifying verifier receipts. Apply
  proof, review and close procedures when actual terms require them, including
  the optional routine or applicable autonomous route. An ordinary unverified
  close is not independent proof, permission or user acceptance.
  Resolve real decisions with the user and record user-resolved scope,
  acceptance or design questions durably with `workflow decide` on the affected
  item; receipt decision fields are prompts to record, not the record. Do not
  turn a producer claim into verification.
- Project documents: fill PRD.md before presenting the first epic for approval
  and refresh it at goal/non-goal changes and at each later epic's framing; fill
  Architecture.md when recording an epic Design; reconcile `decide` outcomes
  that change project-level facts; sweep durable facts left in item records at
  epic close. Keep historical completion and exception claims accurate.
- Distinguish binding terms, delegated methods and soft estimates by provenance.
  Preserve old ratified stops; return a child's dispatch restriction to its
  author. Never bypass an actual denial or infer permission from CLI success.
  Present actual binding terms and delegation only when approval is needed.

Packets per role — always pass `--for` (the default role is worker; never rely
on it for independent verification):

| Role | Packet |
| --- | --- |
| `explorer` | Plan and repository-relative evidence target |
| `design worker` | Full item (`workflow show <id>`) and relevant `outputs/`; authors the Design as an artifact when assigned |
| `worker` | Implementation dispatch: Plan, Design, parent Design, upstream artifacts, last result |
| `verifier` | Acceptance, Design, decisions and artifacts; no producer receipt/progress |

## Output

Give the user the outcome, checks, limits, next action and any real decision
concisely. Make reversible in-scope choices without unnecessary questions;
follow root AGENTS for destructive actions, host changes and actual denials.
Give delegated roles bounded questions and request the fixed AGENTS receipt.
