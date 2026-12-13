# Historical v6.0 self-check guidance fixture

<!-- BEGIN KIT WORKFLOW RULES -->

## Design

Historical design context.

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

A current successful verifier receipt records proof for its frozen target.

<!-- END KIT WORKFLOW RULES -->
