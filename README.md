# General agentic workflow

A clear, low-risk request can be done directly: inspect the request, effects and
actual permissions, do the permitted work, check it and report results and limits.
Use staged approvals and independent roles when substantial work or an existing
gate requires them.

This Markdown-first kit coordinates LLM agents. Item records preserve
scope, decisions and evidence; a project-local CLI provides compact delegation
views, dependency/ownership checks and a generated board. Explorers investigate,
design workers author task solution designs, implementation workers deliver, and
independent verifiers check designs and frozen outcomes.

[AGENTS.md](AGENTS.md) is the operating contract. Roles load it explicitly;
skills supply methods rather than another protocol. See the
[command contract](.agents/skills/workflow-cli/SKILL.md) and
[installation guide](docs/install.md).

For browser-rendered verification, see [browser testing](docs/browser-testing.md).
A missing desktop browser tool does not grant permission for a local browser;
actual denials and unresolved authority remain blockers.

## Quickstart

Requires **PHP >=8.4.1, Composer 2 and iconv**. From `cli/`, run
`composer install --no-dev` for runtime use; mbstring is supplied by a polyfill.
For development prerequisites and the full install, see below.

An item, staged approvals, separate workers or acceptance are not automatic.
Respect binding gates and denials; ask before destructive actions or host OS
changes. See [AGENTS.md](AGENTS.md) for action and permission boundaries.

Run each complete example below from the bootstrapped source kit root as one
standalone command, not line-by-line or inside a shell conditional. They require
Bash, `mktemp`, `mkdir`, `sha256sum`, `cmp`, `date`, `uname`, PHP and the
bootstrapped source CLI. Each quoted here-document starts its own fail-fast Bash,
without changing the caller's options or directory.

The examples create random projects under `${TMPDIR:-/tmp/opencode}` and retain
them, including partial state on failure, for inspection. They write records,
boards and greeting files. For these synthetic no-gate situations, separate
approval, roles, review, force and independent proof are not required. Real
user, host, external and applicable run restrictions remain binding. If a
command fails, later lines in that block do not run; inspect partial effects
before retrying. This is not a rollback or filesystem confinement.

### Optional tracked routine work

For an eligible routine-origin task or subtask, `workflow new TITLE --routine`
creates a todo item and self-declared assessment, not approval or permission.
Specify `--owns` for targets and `--standalone-reason` for a standalone task.
Readiness or a worker brief is not dispatch authority. Dependencies, stale real
approvals, external gates and direct run-associated provenance still matter.
Reassess with `workflow set ID --reassess` only when needed after an authorized
change that remains routine.

The following is a **disposable fixture**, not proof of permission, independent
verification or acceptance. Before running it, set and export `CHECKER` as the
actual accountable checker identity, such as the person or agent/session doing
the checks. The CLI does not authenticate that declaration. Recording the Design
makes the assessment stale; this separately authorized synthetic change remains
routine, so reassessment is needed for this self-check route, not generally for
implementation.

<!-- protocol-example: routine -->
```sh
bash -euo pipefail <<'WORKFLOW_ROUTINE'
: "${CHECKER:?Export CHECKER as the actual checker identity}"
kit="$PWD"
export PATH="$kit/cli/bin:$PATH"
mkdir -p "${TMPDIR:-/tmp/opencode}"
demo="$(mktemp -d "${TMPDIR:-/tmp/opencode}/workflow-routine.XXXXXX")"
printf 'Routine fixture at %s\n' "$demo"
workflow --project "$demo" init --name "Routine fixture"
cd "$demo"
workflow new "Greeting note" --routine --owns greeting.txt \
  --outcome "A note contains hello and a newline." \
  --standalone-reason "Disposable fixture" --json
workflow design T-001 --text "Write exactly hello plus a newline to greeting.txt using printf, then compare the exact bytes with cmp and check the file hash before and after. A template adds needless complexity. The check covers only this file, not permission or independence; one note is the sole deliverable."
workflow set T-001 --reassess
printf 'hello\n' > greeting.txt
before_line="$(sha256sum greeting.txt)"
before="${before_line%% *}"
printf 'hello\n' | cmp - greeting.txt
checked_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
after_line="$(sha256sum greeting.txt)"
after="${after_line%% *}"
test "$before" = "$after"
environment="$(uname -srm)"
workflow close T-001 --self-check "Checker: $CHECKER. Checked at $checked_at UTC on $environment using Bash. Target greeting.txt: check-time SHA-256 $after. Checks: sha256sum greeting.txt before comparison returned $before; printf 'hello\\n' | cmp - greeting.txt returned success, exact bytes match; sha256sum greeting.txt after comparison returned $after; test \"\$before\" = \"\$after\" succeeded. These checks cover the greeting outcome; no acceptance criteria were specified. Exclusions: none. Relevant non-file state: none for this file-only fixture. Limits: this does not authenticate identity, permission, external state, independent verification or user acceptance. Freshness: hashes agree around the comparison; no target write follows before close, which checks the supplied snapshot." \
  --checked-sha256 "$after" --json
printf 'Routine retained at %s\n' "$demo"
WORKFLOW_ROUTINE
```

The close reports `completion_basis: self-check`, `self_checked: true`,
`verified: false` and `result: pass`. Its unparsed declaration records the
actual supplied checker, checks, hashes, outcome mapping, exclusions, non-file
state, limits and freshness. No independent verification or user acceptance
is claimed; the CLI checks the snapshot, not the truth of the narrative.
Output paths and timestamps vary.

The simple form supports exactly one owned file and no other artifact targets;
its text is a passing declaration stored verbatim, not a check executed or
authenticated by the CLI. Structured `--evidence-text` or `--evidence-file`
supports file, directory and absent snapshots and nonpassing attempts.
`workflow close --help` summarizes the options and fields; the
[structured evidence validator](cli/src/Domain/RoutineAssessment.php) defines
the complete v1 shape, and the [lifecycle test fixtures](cli/tests/Store/LifecycleWriteTest.php)
show file, directory and absent examples. Failed, blocked, unrun or incomplete evidence cannot
close the item. Non-file-only work with no snapshot target cannot close by this
route: keep it open for an applicable authorized route or separately reviewed
representation, not a dummy file. Record actual checker, time, environment,
methods, results, outcome coverage, relevant non-file state and limits. Snapshots
do not prove permission, external state, identity, independence or acceptance.
The self-check route cannot combine with cancellation, `--run`, `--force`,
`--direct` or `--confirmation`; `set status=done` is not a substitute. Locks
are not cross-file atomicity or protection from raw edits and old writers.

For structured evidence, provide one JSON object with `version: 1`, `checker`,
`checked_at`, `environment`, `result`, `checks`, `snapshots`, `exclusions`,
`non_file_state` and `limits`. Each check records `id`, `required`, `method`,
`result`, `observed` and `covers`. Passing checks must cover `outcome` and
each numbered acceptance criterion (`acceptance:1`, etc.). Each file snapshot
has `type`, `path` and a lowercase `sha256`; an absent snapshot has `type` and
`path`; a directory snapshot has `type`, `path` and `members`. Directory
members use paths relative to that directory, sorted uniquely by path, with
`type` and a `sha256` for files. Snapshot paths must be literal project-relative
paths within owned or artifact targets, and all targets must be covered.
Exclusions have `path` and `reason`; limits have `description` and a boolean
`material`. `non_file_state` is `"none"` or a list of observations with `name`,
`method`, `value` and `current`. A claimed pass with missing coverage, no
snapshot, a material limit or unequal observed/current non-file values remains
incomplete. These are caller assertions, not authenticated observations; consult
the linked validator for exact validation and the
[store's snapshot checks](cli/src/Store/ItemStore.php) for coverage and freshness.

### Ordinary unverified close

This separate fixture uses an ordinary close, not the self-check route. Its
local `cmp` is not a verifier receipt or acceptance; the close reports
`verified: false`. Neither CLI success nor its ability to permit a direct file
write before Design establishes permission or compliance with the Design rule.

<!-- protocol-example: ordinary -->
```sh
bash -euo pipefail <<'WORKFLOW_ORDINARY'
kit="$PWD"
export PATH="$kit/cli/bin:$PATH"
mkdir -p "${TMPDIR:-/tmp/opencode}"
demo="$(mktemp -d "${TMPDIR:-/tmp/opencode}/workflow-ordinary.XXXXXX")"
printf 'Ordinary fixture at %s\n' "$demo"
workflow --project "$demo" init --name "Ordinary fixture"
cd "$demo"
workflow new "Greeting note" --owns greeting.txt \
  --outcome "A note contains hello and a newline." \
  --standalone-reason "Disposable fixture" --json
workflow design T-001 --text "Write exactly hello plus a newline to greeting.txt using printf, then compare the exact bytes with cmp. A template adds needless complexity. The check covers only this file, not permission or independent verification; one note is the sole deliverable."
printf 'hello\n' > greeting.txt
printf 'hello\n' | cmp - greeting.txt
workflow close T-001 --json
printf 'Ordinary retained at %s\n' "$demo"
WORKFLOW_ORDINARY
```

### Staged work when gates apply

The following executable walkthrough is a **synthetic fixture** run from the kit
root. All approvals, confirmations, design review and verifier receipts are
fictional data in one process, not real human approval or independent roles.
For real gated work, obtain actual applicable confirmations and separate role
instances before recording their real receipts. The example retains its history.

<!-- protocol-example: quickstart -->
```sh
bash -euo pipefail <<'WORKFLOW_STAGED'
kit="$PWD"
export PATH="$kit/cli/bin:$PATH"
mkdir -p "${TMPDIR:-/tmp/opencode}"
demo="$(mktemp -d "${TMPDIR:-/tmp/opencode}/workflow-demo.XXXXXX")"
printf 'Demo fixture at %s\n' "$demo"
workflow --project "$demo" init --name "Greeting demo"
cd "$demo"

# Record product truth before framing the first epic:
cat > .workflow/PRD.md <<'EOF'
# Greeting demo — product requirements

Purpose: demo the record flow with one fixed greeting note.
Goal: the note contains exactly hello and a newline.
Non-goals: application code, templating.
EOF

workflow new "Greeting example" --kind epic \
  --outcome "One greeting note is delivered and independently checked."
workflow set E-001 'scope_in=One greeting note' 'scope_out=Application code' \
  'acceptance=[user] The note contains exactly hello and a newline'
workflow plan E-001 --text "Check the requested literal greeting; no exploration needed for this fixed example."
workflow review E-001
# Simulated fixture confirmation, not actual consent:
workflow approve E-001 --by fixture-actor --confirmation "Synthetic epic approval"

workflow new "Write greeting" --kind task --parent E-001 \
  --outcome "A greeting note contains exactly hello and a newline." \
  --owns .workflow/items/T-001/outputs/greeting.txt
workflow set T-001 'scope_in=The greeting note' 'scope_out=Other files' \
  'acceptance=[user] The note contains exactly hello and a newline'
workflow plan T-001 --text "Use the fixed greeting requirement; no exploration needed; stop when exact bytes pass."
# Record system truth when recording the epic Design:
cat > .workflow/Architecture.md <<'EOF'
# Greeting demo — architecture

The CLI owns the records; the owned output note is the sole deliverable.
EOF
workflow design E-001 --text "Scope map: T-001 owns .workflow/items/T-001/outputs/greeting.txt, covers the sole criterion, has no dependencies; integrate by checking exact bytes. One task, no subtasks: the note is the sole independently acceptable outcome, so the task records an explicit no-split reason. No open risks."
workflow review E-001
# Simulated child scope approval:
workflow approve T-001 --by fixture-actor --confirmation "Synthetic child approval"
# A DESIGN WORKER (its own instance) reads the full item and authors the task
# solution design; the orchestrator does not write it and cannot approve it:
workflow show T-001
mkdir -p .workflow/items/T-001/outputs
cat > .workflow/items/T-001/outputs/design.md <<'EOF'
Follow parent Design. Driver: produce exactly the requested bytes with a simple,
repeatable check. Option 1: write the literal with printf and compare with cmp;
this is direct but must specify the newline. Option 2: use a template; it allows
reuse but adds unnecessary machinery and another source of byte differences.
Choose option 1, write hello plus newline at the owned path and check with cmp.
Limit: the check proves only these file bytes, not permission or role identity.
No subtasks: the single greeting note is the only independently acceptable
deliverable; writing and checking it are steps, not separate outcomes.
No open risks for this synthetic fixture.
EOF
# The orchestrator records that authored design (no approval yet):
workflow design T-001 --file .workflow/items/T-001/outputs/design.md --phase design
# An independent DESIGN VERIFIER checks it before the user sees it:
workflow brief T-001 --for verifier
# After the design verification passes, the orchestrator presents the design and
# the user approves it; the approval is recorded in the same mutation:
workflow design T-001 --file .workflow/items/T-001/outputs/design.md --approve --by fixture-actor \
  --confirmation "Synthetic design approval"
workflow ready

# A SEPARATE IMPLEMENTATION WORKER reads its brief and writes the note:
workflow brief T-001 --for worker
workflow set T-001 status=in-progress phase=implement
mkdir -p .workflow/items/T-001/outputs
printf 'hello\n' > .workflow/items/T-001/outputs/greeting.txt
# Coordinator records the worker's returned receipt:
workflow result T-001 --status done --finding "Greeting note written." \
  --artifacts .workflow/items/T-001/outputs/greeting.txt --next "Independent verification"

# Coordinator dispatches verification; a separate verifier reads and checks:
workflow set T-001 phase=verify
workflow brief T-001 --for verifier
printf 'hello\n' | cmp - .workflow/items/T-001/outputs/greeting.txt
# Coordinator records the actual verifier receipt, then closes:
workflow result T-001 --role verifier --status done --finding "cmp confirmed exact greeting bytes." \
  --artifacts .workflow/items/T-001/outputs/greeting.txt --next "hold for review"
# Verified is not accepted: hold the task in review, close only on acceptance:
workflow set T-001 status=review
workflow log T-001 "Pending: user acceptance of the greeting note"
printf 'Synthetic review snapshot begins\n'
workflow brief T-001 --for orchestrator --json
printf 'Synthetic review snapshot ends\n'
workflow close T-001 --confirmation "Synthetic fixture acceptance"

# Coordinator dispatches an epic integration verifier for child completion/note:
workflow set E-001 status=in-progress phase=verify
workflow brief E-001 --for verifier
workflow status --all
printf 'hello\n' | cmp - .workflow/items/T-001/outputs/greeting.txt
# Coordinator records that verifier's receipt and closes the epic:
workflow result E-001 --role verifier --status done --finding "Child completion and integrated greeting checked." \
  --artifacts .workflow/items/T-001/outputs/greeting.txt --next close
workflow close E-001
workflow validate
printf 'Demo retained at %s\n' "$demo"
WORKFLOW_STAGED
```

Commands find the nearest `.workflow/`; `--project /absolute/path` selects a
different root. This kit's own records already exist: do not run the example
against them. The CLI does not authenticate role independence or human consent.

For a clean target, the installer can copy the example OpenCode configuration.
Existing configuration is preserved; review it and merge missing entries when
needed. Catalog checks are advisory, not proof of agent startup or permission.
See the [installation guide](docs/install.md).

Both add-only installation and `--force` retain an existing target README's
bytes, so existing installations do not acquire this fix automatically. Check
the actual binary help and target root and nested rules: an older binary may
lack `--routine`, `--reassess`, self-check flags or ordinary-close behavior,
reject v2 records or enforce stricter gates. Do not assume all old clients
behave alike, change old writers or bypass a denial. Coordinate compatible
writers and use a separately authorized, reviewed target-specific upgrade or
merge, or stop; see the [installation guide](docs/install.md).

For work requiring scoped gates, human-reviewed mode is the default. An explicitly authorized per-run goal may use the
[autonomous run protocol](docs/autonomous-runs.md), subject to host permissions
and independent verification; installation alone never enables it. A usable,
unexpired run includes ordinary public, non-chargeable network access necessary
for its goal without extra network-only approval, within its boundaries and
limits. Potential charges, destructive actions, publication, deployment and
private accounts remain gated; stricter host and project rules still apply.
New runs do not require invented limits: include and enforce limits actually
authorized or required. An omitted limit does not authorize unlimited work.
Existing run terms remain binding.

## Records and limits

`.workflow/PRD.md` holds requirements, `Architecture.md` holds design, and each
`items/<ID>/item.md` holds YAML state and narrative. Optional `outputs/` holds
real evidence/deliverables; `board.html` is derived. No database or per-attempt
project copies are needed.

`workflow show ID --human` opts into the human-first view. V2 human-first items
coexist with legacy reads; coordinate upgrades of old writers rather than
rewriting history. New v2 runs allow expiry and maximum roots to be omitted
independently; v1 limits remain strict and old readers may reject v2 runs.
Compatibility with unknown external readers is not guaranteed.

Approval tracks scope only. Verification is separately invalidated by tracked
target changes. Completed records stay historical. Material changes, new producer
work, unsuccessful verification or other new work require an explicit new follow-up
item, not edits to completed history; honor any applicable scope approval and
other user, host, external and run restrictions. Ordinary verifier proof does not detect same-path artifact
content changes: freeze the target and obtain fresh applicable verification.
For routine self-check closure, the CLI compares supported check-time file,
directory or absent snapshots with current state at close; this does not
authenticate the check or guarantee future freshness. Installation is scaffold copying and manual merging, not a
managed updater. See [historical design notes](docs/design-notes.md) for context.

## Development

Run full `composer install` in `cli/`, then `composer test`. Development needs
native **dom, filter, json, libxml, mbstring, phar, tokenizer and xmlwriter**
extensions in addition to runtime requirements. Composer's platform checks are
authoritative. Tests use isolated temporary projects; they do not prove real LLM
startup or role independence.
