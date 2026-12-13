---
name: workflow-cli
description: Use the project-local workflow CLI for compact reads, approvals, plans, decisions and receipts.
---

# Workflow CLI

**Inputs:** project root, `cli/bin/workflow` (or `workflow` on `PATH`) and the
intended read or write.

Commands find the nearest `.workflow/`; use `--project /absolute/path` to select
another root. For tracked work start with `status`. Clear routine requests need
not create an item.

For self-check eligibility, evidence and freshness, see root `AGENTS.md` and
the `close` contract below.
The Design hash covers every Design section. Ordinary verifier proof does not
check same-path artifact bytes; use a fresh check when they change.
The self-check route checks its supported snapshots at close.

## Read projections

| Command | Contract |
| --- | --- |
| `status [--all]` | Working set/counts; default text sections are capped. `--all` removes every section cap and adds done/cancelled groups in text and JSON. The `decisions` section lists items *pending* a decision (last receipt `needs-decision`), not recorded decisions. |
| `ready [--all]` | Todo projection checks waiting dependencies and malformed assessments; it reports ownership overlaps and relevant warnings. Default text shows 20. |
| `brief ID --for ROLE` | Role packet: `orchestrator`, `explorer`, `worker`, `verifier`; always specify the role. When the item has a parent whose Design section is empty, JSON adds `parent_design_present: false`. Compact `last_result` includes a truncated `decision` for non-verifier roles. A design worker can read the full item via `show`. |
| `review E-001` | Exact epic/descendant scope, owns, approval, Decisions and full Plan/Design for review; the epic packet adds a bounded PRD excerpt (Goals/Non-goals) labeled with document state. |
| `deps [ID] [--graph]` | Dependency/dependent relationships or Mermaid. |
| `validate` | Structure, approval, artifacts, layout and advisory process diagnostics (explorer receipts predating approval, approved children with an unrecorded parent Design, template PRD/Architecture with epics present, producer artifacts outside owns). |
| `show ID [--section Name]` | Raw human/debug record, not a coordinator read view; a design worker reads its own full item this way to author the Design. |

These commands accept `--json`. JSON preserves literal strings. Review/approve
text uses unambiguous literal values for lists, empty values, multiline strings
and Console-style tags; approval values/hash are captured in one locked mutation.
Default status/ready JSON is already uncapped for its included groups.

Briefs include scope, acceptance, Plan/Design, parent Design, decisions and
upstream artifacts. Explorer adds `.workflow/items/<ID>/outputs/`; worker and
other non-verifier roles may see a compact last receipt. Verifier text **and**
JSON exclude receipt, progress and unknown metadata. This is field-based blinding,
not removal of conclusions someone placed in approved narrative. Default role is
worker: plain `brief ID` is unsafe for independent verification.

## Mutations and derived output

Approvals and run-linked operations are optional record features. Automated
provenance does not authenticate human confirmation or independent roles.

| Command | Contract |
| --- | --- |
| `init [--name NAME]` | Add missing project templates/layout; prints the fill moments (PRD when framing the first epic, Architecture at epic design). |
| `run create --authorize-autonomous --goal G --criterion C --action A --root ID` | Create a run for existing root anchors; repeat criterion, action and root. Add `--expires-at UTC` and `--max-roots N` when needed: v2 permits each to be omitted independently, while v1 limits remain strict and old readers may reject v2. `run show ID --json` reports `authority_usable`. Actions: `scope-approve`, `design-approve`, `decide`, `accept-review`. |
| `run show ID [--json]` / `run report ID --status S --reason R --recovery P` / `run resume ID --recovery P` / `run revoke ID --reason R` | Inspect, record a blocked/interrupted/limit-exceeded pause, record reconciliation, or revoke. Resume does not execute work or validate reconciliation; expiry and revocation do not cancel in-flight work. |
| `new TITLE [--kind task] [--parent E-001]` | Draft item in phase `plan` by default; repeat `--owns PATH` / `--depends ID`; parentless tasks use `--standalone-reason TEXT`. `--routine` creates a self-declared routine-origin task/subtask in todo with an assessment, not an approval; omitted outcome derives from title and acceptance is not invented. Structural rules still apply. |
| `plan ID --file F` or `--text S` | Replace Plan; optional `--phase PHASE` and/or `--start`. |
| `design ID --file F` or `--text S` | Replace Design; same optional state flags; `--approve [--by B] [--confirmation Q]` also records design approval (at, by, design_hash, confirmation) of the just-written Design in the same atomic mutation — tasks/subtasks only, refused on done items. `validate` warns when a design approval record lacks a confirmation quote. |
| `set ID key=value ...` | status, phase, parent, title, outcome, priority, depends_on, owns, acceptance, scope_in, scope_out, standalone_reason. `--reassess` refreshes a routine assessment. `status=done` is not a completion shortcut. |
| `approve ID [--by NAME] [--confirmation TEXT] [--delta]` | Optionally record current scope approval; draft becomes todo; print scope and hash. `--confirmation` stores the actual confirming words. `--delta` records the entire current scope and is refused when the literal detector finds material changes. |
| `decide ID TEXT` / `log ID TEXT` | Append decision / progress note. Use `decide` whenever the user resolves a scope, acceptance or design question — the `## Decisions` section ships in every brief, including the verifier's, and in the epic review packet. After recording, reconcile PRD/Architecture if project-level facts changed. |
| `result ID --status STATUS --finding TEXT` | Receipt; optional `--role ROLE` (default worker), repeatable/comma-separated `--artifacts PATH`, `--decision TEXT`, `--next TEXT`. |
| `close ID [--status done\|cancelled] [--reason TEXT] [--confirmation TEXT] [--direct] [--force]` | Ordinary task/subtask close can be unverified (`verified:false`). Verifier proof, explicit force and eligible routine self-check are distinct outcomes. |
| `change ID` | Compare the current item with its last approved snapshot and report literal changes and a recommendation. A literal addition to either `scope.in` or `scope.out` is non-material; removal from either is material. Other material changes include outcome, title or parent changes, acceptance or dependency removal, and owned-path changes. Acceptance and dependency additions are non-material. Use the assessment below before acting on a recommendation. |
| `migrate [--dry-run] [--force]` | Migrate the flat to hierarchical item layout (both layouts are fully supported; conversion is optional, recommended for navigation with many items). `--dry-run` shows the migration plan without executing. Creates backup at `.workflow/items.backup/` before migration; roll back by restoring it (`rm -rf .workflow/items && mv .workflow/items.backup .workflow/items`). Migration preserves all item data, relationships and history, and skips malformed items gracefully. |
| `board` | Regenerate derived `.workflow/board.html`, not a read-only command. |
| `install DIR [--name NAME] [--force]` | Scaffold; clean projects get `opencode.json` created automatically, existing configs get per-agent merge guidance, and the target-scoped agent catalog is verified when the `opencode` CLI is on `PATH` (advisory). Preservation/manual-merge contract in `docs/install.md`. |

`change` compares literal entries, not the meaning of a scope change. When
there is no comparable snapshot it cannot reconstruct unknown history. Missing
snapshots do not themselves block `approve --delta`.

With matching usable run authority, `approve ID --run RUN [--delta]`,
`decide ID TEXT --run RUN`, `design ID --file F --approve --run RUN`, and
`close ID --reason TEXT --run RUN` record automated provenance. Run-linked
design approval excludes `--phase`, `--start`, `--by`, `--confirmation`;
run-linked close requires review and current proof and excludes `--confirmation`,
`--force`, `--direct`. It does not close epics.

A normal new item starts in `plan`; approving a draft moves it to `todo`. A defined
task requires an adequate recorded Design before actual implementation, including
direct writes. Participating open task/subtask implementation markers check
syntactic primary Design presence, including repeats and atomic Design/start;
they do not check quality, approve work, grant permission or intercept shell
writes. Plan/design
require exactly one content source. Without flags they change only content,
never rewind state. `--phase` explicitly selects any valid phase but
does not imply status; only `--start` requests in-progress. Content and requested
state changes validate before one atomic mutation, then refresh the board.
Use `set` for other state corrections. Example:

```sh
workflow design T-001 --file /path/to/design.md --phase implement --start
```

List assignments appear once per `set` call: separate scope/acceptance entries
with `;`, owns/dependencies with `,`. Duplicate list keys are rejected. Ownership
comparison is lexical on literal project-relative paths, including missing paths;
it does not expand globs or resolve links.

For an eligible routine-origin task/subtask outside review, `close ID
--self-check TEXT --checked-sha256 HASH` accepts exactly one owned file and no
other artifact targets. The text declares a pass and is stored verbatim, not
executed or parsed: record the actual checker, time, environment, methods,
results, outcome/acceptance coverage, non-file state and meaningful limits.
Alternatively use `--self-check LABEL` with exactly one of `--evidence-text
JSON` or `--evidence-file PATH` for structured v1 evidence; see `close --help`
for fields. Passing structured evidence requires covered owned/artifact targets
and outcome/acceptance, no failed required check or material limit, and current
file, directory or absent snapshots. Failed, blocked, unrun or incomplete
attempts are recorded without closing. The CLI checks snapshots at close but
does not authenticate actual checks, identity, permission or external state.
Non-file-only work cannot complete by this route: keep it open for an
applicable authorized route or separately reviewed representation, not a dummy
file.

Self-check requires a current assessment, completed dependencies and no stale
real approvals; it cannot combine with cancellation, `--run`, `--force`,
`--direct` or `--confirmation`. Direct run-associated approval or event
requires the standard route; supported ordinary writes cannot erase direct
approval provenance. This is not a blanket ancestor-run scan. The CLI's
`completion_basis: self-check`, `self_checked: true`, `verified: false`
reports a self-attestation, not independent proof or acceptance.

Receipt statuses are `done`, `blocked`, `needs-decision`, `failed`. When
independent verification is actually required, a verifier success must use
`--role verifier --status done`; record it and `close` in two calls. Changed
targets require fresh applicable evidence independently of scope approval.
Done-history refusals require an explicitly created/reviewed follow-up; see
AGENTS for the freeze convention and deliberate exception policy.

Item writes use a project lock and atomic replacement. Do not hand-edit item
records in normal operation; use `###` inside narrative sections. Run `validate`
after structural changes/merges. Exit codes: `0` success, `1` validation failure,
`2` invalid input. Warnings are not new phase/approval gates.
