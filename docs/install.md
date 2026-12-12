# Install the workflow

Installation adds a scaffold; it is not a general-purpose host document merger.
Read the target's root/nested `AGENTS.md`, harness configuration, `.agents/`
and existing `.workflow/` first. Review proposed additions and collisions.
Fresh copying does not prove an integrated migration. An existing add-only
target can be mixed; review the target-specific result, all marker pairs,
customizations, nested rules, old CLI writers, target-only files and
configuration before and after a refresh. Preserve existing records, approvals
and binding stops; do not silently migrate or reinterpret them. Installer success,
validation and catalog availability do not prove permissions or role startup.

## Prerequisites

- Runtime: PHP **>=8.4.1**, Composer 2 and **iconv**. The locked dependencies
  provide an mbstring polyfill; native mbstring is not a runtime prerequisite.
- Development: full `composer install` additionally requires native **dom,
  filter, json, libxml, mbstring, phar, tokenizer and xmlwriter**.
  Composer's platform checks are authoritative.

## Copy and merge

From a bootstrapped kit:

```sh
/path/to/kit/cli/bin/workflow install /path/to/target
```

Default copying is add-only. Existing root `README.md` and `LICENSE` are
preserved **even with `--force`**, as are workflow documents, item history,
outputs, host configuration and gitignore files. Source project records are
never imported; a safe derived board may regenerate.

Root `AGENTS.md` is marker-delimited. The installer is designed to refresh only
the managed block under `--force` when the source and target markers are valid,
preserving host text outside it. Missing or ambiguous markers call for a reviewed
manual merge. Inspect all markers before using `--force`; do not rely on marker
parsing to detect every malformed layout or establish semantic compatibility.
A fresh valid source contract is copied whole, markers included. A successful
copy does not establish independent verification of marker handling or migration.

In mixed installations, a held older root or role may impose stricter applicable
instructions even when a newer CLI permits more. Following those instructions
where compatible is one possible route; a separately authorized, reviewed
target-specific merge or upgrade is another. Neither works automatically for
every target. Inspect the actual binary and its help: new guidance cannot add
flags to an old CLI. If required guidance is missing, conflicting or denied, or
no safe authorized combination is known, stop the affected work and seek the
responsible authority; do not silently force a refresh or bypass a denial.

`--force` deliberately refreshes ordinary kit-relative files under `.agents/`,
`docs/` and `cli/`. Review/back up external customizations first. It does not
merge content or delete target-only files. Source/destination symlinks and type
collisions are held or rejected, not followed during copying. Source-equal,
ancestor and descendant targets are rejected, including resolved aliases.

Put this project's own rules **outside** the kit markers — before the `BEGIN`
line or below the `END` line — so `install --force` keeps them while refreshing
the managed block. Keep host authority and stricter rules; where a project rule
narrows a kit rule, the project rule governs. A marker-free host `AGENTS.md`
(a hand-written contract) is never auto-merged: manually merge the canonical
workflow rules from the kit's `AGENTS.md` into it and review conflicts. Every
installed role explicitly loads that root file, even when used separately. If it
is absent, incomplete or conflicting, the role must surface the need for a
reviewed manual merge, not assume the host rules were replaced. Do not dispatch
workflow roles until this merge is reviewed. Existing installations with
conflicting host rules stay human-reviewed until the merge is authorized and
reviewed; installation does not grant permissions or enable autonomous runs.
See [autonomous runs](autonomous-runs.md).

Browser evidence uses the installed [browser testing procedure](browser-testing.md).
A fresh install includes the root rule, verifier entry point, guide and
[browser-testing skill](../.agents/skills/browser-testing/SKILL.md). The skill is
discoverable from `.agents/skills/` where the harness supports that source;
its actual advertisement and loading depend on the active configuration and
permissions. An add-only upgrade can add the skill while preserving old rules
or guidance; review root, verifier, guide and skill together, using a reviewed force refresh or
manual merge as appropriate. Existing `README.md` is preserved and is not the
operational entry point. Marker-free, malformed or conflicting host contracts
need a reviewed manual merge before dispatch; do not overwrite host authority.
Installation and agent catalog checks prove neither skill discovery or use,
browser availability nor permission for a particular role, command or side effects.

## Bootstrap the target

```sh
cd /path/to/target/cli
composer install --no-dev
cd ..
./cli/bin/workflow init
./cli/bin/workflow validate
```

The installer already initializes missing records; `init` is safe to repeat.
Manual copies must exclude source `.workflow/`, `cli/vendor/`, `cli/tools/`
and caches; initialize with the target's templates instead.

Use `./cli/bin/workflow` from the target or the absolute
`/path/to/target/cli/bin/workflow`; optionally add `/path/to/target/cli/bin` to
`PATH`, then run `workflow --project /path/to/target validate`. Mutating commands
refresh the derived `.workflow/board.html`; run `workflow board` to force a
rewrite after a manual edit.

## Register OpenCode

The installer registers OpenCode agents for clean projects and verifies the
catalog when the `opencode` CLI is available. Registration checks are advisory:
they never fail the install.

- **Clean project (no `opencode.json`):** the installer copies
  [opencode.example.json](opencode.example.json) to the target root as
  `opencode.json` automatically. Keep it at the root because its `{file:...}`
  role paths resolve from the config file. It registers
  `workflow-orchestrator` as `primary` and `default_agent`, plus
  `workflow-explorer`, `workflow-worker` and `workflow-verifier` as `subagent`s.
  It omits `model`, so agents inherit the session model; add
  `"model": "provider/model"` only to pin one. `default_agent` chooses the
  starting primary; change it only when sessions should start elsewhere.
- **Existing configuration:** the host file is never overwritten. For a readable
  regular non-link JSON config, the installer reports missing `workflow-*` agent
  entries; unsafe or unreadable configurations need review. Manually merge only
  the applicable `agents` entries, permissions,
  `model`/`default_agent` choices and unrelated settings. Merge additively and
  review conflicts; do not overwrite host authority. Keep the host
  `default_agent` unless the user asks otherwise.
- **Skills:** `.agents/skills/` is a project-compatibility discovery source
  where supported; actual advertisement and loading depend on the host. Add
  configured sources only as appropriate for the active host.
- **Reload and verify:** restart OpenCode or run
  `opencode api post /api/location/reload`. The installer queries the
  target-scoped V2 `/api/agent` catalog when `opencode` is on `PATH` and prints
  which `workflow-*` agents are registered; it skips gracefully and prints the
  manual check when the CLI is absent:

  ```sh
  opencode api agent.list --param "location[directory]=/path/to/target"
  ```

  Confirm all four `workflow-*` IDs and modes, and that the reviewed
  `default_agent` is a visible primary agent. This proves registration only:
  `workflow validate` checks scaffold records and is not registration proof,
  and the catalog check is not a paid LLM proof. Restart after later prompt or
  config changes.

## Isolated smoke check

This is a **synthetic fixture**: all approvals, confirmations and role activity
are fictional data, not actual human consent or independent review. Real work
requires its genuine applicable approvals and role separation. Run this from
the bootstrapped kit root, not a user's project. It uses the
source binary deliberately, so no second dependency download is needed. It
checks scaffold/record commands, not the installed binary's runtime bootstrap
or a real harness session. The cancelled smoke item is retained, not deleted.

<!-- protocol-example: install-smoke -->
```sh
kit="$PWD"
export PATH="$kit/cli/bin:$PATH"
mkdir -p "${TMPDIR:-/tmp/opencode}"
smoke="$(mktemp -d "${TMPDIR:-/tmp/opencode}/workflow-install.XXXXXX")"
workflow install "$smoke" --name "Isolated smoke"
cd "$smoke"
workflow validate
workflow new "Check scaffold" --kind task \
  --standalone-reason "Isolated installation smoke, not project work" \
  --outcome "The isolated scaffold accepts a valid record."
workflow set T-001 'scope_in=CLI record smoke' 'scope_out=Real project work' \
  'acceptance=[user] The role brief loads and cancelled history remains'
workflow plan T-001 --text "Exercise record commands only; no exploration needed for this smoke."
workflow brief T-001 --for orchestrator --json
# Simulated fixture approvals, not human confirmation or independent design review:
workflow approve T-001 --by fixture-actor --confirmation "Synthetic scope approval"
workflow design T-001 --text "Read the brief and cancel this retained smoke record; no deliverable or open risks." --approve --by fixture-actor --confirmation "Synthetic design approval"
workflow brief T-001 --for worker
workflow close T-001 --status cancelled --reason "Isolated smoke completed; no project work requested"
workflow board
workflow validate
printf 'Smoke retained at %s\n' "$smoke"
```

## Refresh

Review `CHANGELOG.md` in the source kit for version changes; it is not copied
to the target. For add-only versus reviewed `install --force` behavior and
preserved host data, see **Copy and merge** above and the upgrade checklist
below. Rerun `composer install --no-dev` if dependencies changed, then
`validate`. No automatic merger, deletion engine or source-history migration
is provided.

### Upgrade a customized existing project

1. Inventory the actual target before choosing a method: root and nested
   instructions, harness configuration, customized kit-relative files and
   target-only files, records and outputs, approvals and decisions, run terms
   and external limits. Identify active or in-flight writers and jobs, including
   agents, other workspaces and binaries reached via `PATH` or absolute paths.
   Arrange a permitted backup and inspect the proposed target-specific changes.
   Stop if authority, writer coordination, path safety or a complete, compatible
   host contract is unresolved.
2. Review every marker-like comment and all host content both inside and outside
   the intended root replacement region. Even an apparently valid pair can
   surround host content or hide malformed marker-like comments: the parser
   has bounded detection and can miss them. Missing or ambiguous markers, or
   conflicting rules, require a reviewed manual merge. A marker is not consent.
3. Add-only copying can add new files alongside stale CLI and rules; it does not
   upgrade existing files. A separately authorized, reviewed `--force` refresh
   replaces colliding ordinary files under `.agents/`, `docs/` and `cli/`,
   including customized nested `AGENTS.md` files when they collide with copied
   paths. Target-only files remain but may be stale. Review the installed root,
   roles, skills and guide together. Host rules outside the root managed block
   and host configuration remain authoritative; review and add missing agent
   registrations manually. Catalog results are advisory, not proof of permission
   or independent roles.
4. Installation may create missing templates, configuration and directories,
   change a copied binary's executable mode and regenerate the derived board.
   A failure can leave earlier writes in place. Inspect and reconcile actual
   state before retrying; no transaction or rollback is promised.
5. Before creating **any v2 item or v2 run**, coordinate and upgrade every
   project workflow writer and relevant reader. The installer cannot enforce
   this: an old writer can skip v2 items, and old run readers reject v2.
   Never bypass those failures or let an old writer overwrite v2 data. Review
   unknown external clients and any earlier prototype v2 items separately;
   some prototype projections can be rejected by the current reader and must
   not be silently repaired.
6. Current CLI reads legacy flat and nested items and preserves their format on
   ordinary authorized writes; no item conversion is necessary. It reads strict
   v1 runs without converting them and retains recorded expiry, root maximum,
   actions, roots and other authority. New v2 runs represent optional expiry and
   maximum as explicit nulls when omitted: this is **not** permission for
   unlimited work. External budgets, ratified stops and hard-accounting
   requirements remain binding. Downgrading with v2 records needs separate
   authorized planning for all such records; this procedure does not authorize
   deletion, conversion or a downgrade tool.

### One-time: gaining the markers (upgrading a pre-5.3 install)

An `AGENTS.md` installed before 5.3.0 has no kit markers, so the first
`install --force` will not auto-refresh it — it reports the manual-merge
guidance and leaves the file untouched. This is deliberate: your host rules may
live anywhere in that file and the kit must not guess. Do this once to move onto
clean updates:

1. Read the current source kit `AGENTS.md` and `CHANGELOG.md` and note what changed.
2. Either merge the managed rules into your file and wrap them in the
   `<!-- BEGIN KIT WORKFLOW RULES ... -->` / `<!-- END KIT WORKFLOW RULES -->`
   markers (keeping your own rules outside them), **or** if your root file held
   only kit content, replace it wholesale with the kit's marked `AGENTS.md`.
3. Before any later refresh, review the target and proposed changes again; a
   marker alone does not establish a safe merge or coherent installed kit.

After that, keep new project-specific rules strictly outside the markers so
they survive each refresh.
