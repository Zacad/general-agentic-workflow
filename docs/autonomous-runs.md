# Autonomous runs

Runs are optional records for coordinating a goal across work items. Ordinary
work does not require one. A run records a goal, criteria, item roots and
selected automated actions. It does not start work, authenticate participants
or enforce resource consumption.

Path and filesystem restrictions in instructions do not themselves confine arbitrary shell commands or child-agent processes.
The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.
If hard filesystem confinement is required, separately provide and verify host-enforced controls; the workflow kit does not provide them.

## Create and inspect

```sh
workflow run create --authorize-autonomous --goal "$goal" \
  --criterion "$criterion" --action scope-approve --action design-approve \
  --action decide --action accept-review --root "$root"
workflow run show "$run" --json
```

Repeat criteria, actions and roots as needed. `--expires-at` and `--max-roots`
are optional; `authority_usable` reports the run's effective state. An expiry
limits run-linked writes, not running processes. Roots count declared anchors,
not descendants. Version 1 run files retain their original format and limits;
version 2 permits null expiry and maximum roots. Older readers may reject v2.

## Run-linked operations

`workflow approve ID --run RUN`, `workflow decide ID TEXT --run RUN` and
`workflow design ID --file FILE --approve --run RUN` record automated
provenance, not human attestations. The design form cannot combine `--run` with
`--phase`, `--start`, `--by` or `--confirmation`.

`workflow close ID --reason TEXT --run RUN` closes a task or subtask using
`accept-review` and requires review status and current verifier proof. It
cannot combine with `--confirmation`, `--force` or `--direct`, and cannot close
an epic. These are conditions of those optional commands, not ordinary-task
approval requirements.

## Interruption and recovery

Record a pause and its reconciliation with:

```sh
workflow run report "$run" --status "$status" --reason "$reason" --recovery "$plan"
workflow run resume "$run" --recovery "$actual_reconciliation"
```

Valid pause statuses are `blocked`, `interrupted` and `limit-exceeded`. Resume
records a statement; it does not dispatch work or verify reconciliation. Before
repeating an interrupted operation, inspect the actual effects and any
in-flight children. Preserve partial evidence rather than assuming a command
failed or was cancelled. Expiry and revocation do not cancel in-flight work.
Individual cooperating writes use locks; cross-file transactions and automatic
restart are not provided.
