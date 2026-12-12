#!/usr/bin/env bash
# Static/distribution and isolated CLI fixtures; synthetic receipts are not
# independent agent verification and these checks do not test host policy.
set -euo pipefail
kit="$(cd "$(dirname "$0")/.." && pwd)"
base="${TMPDIR:-/tmp/opencode}"
mkdir -p "$base"
fixture="$(mktemp -d "$base/workflow-autonomous.XXXXXX")"
echo "Fixtures retained at $fixture"

check_filesystem_disclosure() {
  local file="$1"
  grep -Fxq 'Path and filesystem restrictions in instructions do not themselves confine arbitrary shell commands or child-agent processes.' "$file" || return 1
  grep -Fxq 'The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.' "$file" || return 1
  grep -Fxq 'Those restrictions and stricter host rules must still be obeyed.' "$file" || return 1
  grep -Fxq 'If hard filesystem confinement is required, separately provide and verify host-enforced controls; the workflow kit does not provide them.' "$file" || return 1
}

check_network_contract() {
  python3 - "$1" <<'PY'
import pathlib
import sys

root = pathlib.Path(sys.argv[1])
def text(path):
    return ' '.join((root / path).read_text().split())
def contains(path, *phrases):
    content = text(path)
    for phrase in phrases:
        assert phrase in content, f'{path}: missing {phrase!r}'

for path in ('AGENTS.md', 'docs/autonomous-runs.md'):
    contains(path, 'Do not invent expiry, root count, retry, action, time, cost or token limits',
             'non-gating', 'Existing run terms and ratified stops remain binding',
             'Omission does not authorize unlimited work',
             'Potentially chargeable actions, destructive actions')
    for mandate in ('action/time/cost/token limits', 'Agree finite per-operation retry budgets',
                    'requires expiry, retry budget and operational limits'):
        assert mandate not in text(path), f'{path}: mandatory limits restored: {mandate}'
contains('AGENTS.md', 'Use and enforce limits actually required or authorized',
         'verifiable host-enforced accounting across children and resumption; otherwise stop')
contains('docs/autonomous-runs.md', 'Use and enforce limits actually required or authorized',
         'does not count actions, money, tokens or subprocesses',
         'verify host enforcement across parent/child sessions and resumption; block if unavailable',
         'independently; add either when applicable',
         'New records use version 2 with both limit keys present',
         'not that unlimited work is authorized',
         '1 records retain their original scalar limits and are not migrated on read or status changes',
         'Older v1-only readers fail closed on v2',
         'Unknown versions and malformed records fail closed',
         'declared anchors, not descendants')

contains('AGENTS.md', 'actual human or external gates',
         'authority_usable',
         'usable, unexpired authorized run',
         'ordinary public, non-chargeable network access necessary for its goal',
         'fetching public dependencies or assets',
         'without additional user approval solely for network use',
         'Potentially chargeable actions, destructive actions, publication, deployment, private accounts',
         'if cost, privacy, effects, scope or authority is uncertain, stop and seek a decision',
         'stop on denied or unavailable permission', 'never bypass a denial',
         'independently verify the frozen integrated goal',
         'never call automated approval a human attestation')
contains('docs/autonomous-runs.md', 'Follow human or external review where actually required',
         'Three.js dependency or asset needed for the goal needs no extra network-only approval',
         'Potentially chargeable actions, destructive actions, publication, deployment, private accounts',
         'if cost, privacy, effects, scope or authority is uncertain, stop and seek a decision',
         'a host network prohibition still applies',
         'stop if permission is denied or unavailable',
         'not a CLI network enforcement mechanism',
         'Automated decisions are not human attestations',
         'Independently verify the **entire goal**')
contains('.agents/skills/install-workflow/SKILL.md',
         'neither grant host permissions nor enable autonomous mode',
         'Preserve stricter host rules')
for role in ('orchestrator', 'worker', 'verifier'):
    contains(f'.agents/roles/{role}.md', 'AGENTS.md')
PY
}

check_filesystem_disclosure "$kit/AGENTS.md"
check_filesystem_disclosure "$kit/docs/autonomous-runs.md"
check_network_contract "$kit"
python3 - "$kit/README.md" <<'PY'
import pathlib, sys
text = ' '.join(pathlib.Path(sys.argv[1]).read_text().split())
assert 'For work requiring scoped gates, human-reviewed mode is the default.' in text
PY
grep -Fq 'private accounts remain gated' "$kit/README.md"
grep -Fq 'actual human or external gates' "$kit/AGENTS.md"
grep -Fq 'Autonomous branch (per run only)' "$kit/AGENTS.md"
grep -Fq 'every recorded run criterion' "$kit/AGENTS.md"
for flag in authorize-autonomous goal criterion action root expires-at max-roots; do
  "$kit/cli/bin/workflow" run --help | grep -Fq -- "--$flag"
  grep -Fq -- "--$flag" "$kit/docs/autonomous-runs.md"
done

echo 'Local guidance and CLI help checks passed'
"$kit/cli/bin/workflow" install "$fixture/clean" > /dev/null
cmp "$kit/AGENTS.md" "$fixture/clean/AGENTS.md"
cmp "$kit/docs/autonomous-runs.md" "$fixture/clean/docs/autonomous-runs.md"
cmp "$kit/.agents/skills/install-workflow/SKILL.md" "$fixture/clean/.agents/skills/install-workflow/SKILL.md"
check_network_contract "$fixture/clean"
check_filesystem_disclosure "$fixture/clean/AGENTS.md"
check_filesystem_disclosure "$fixture/clean/docs/autonomous-runs.md"
cmp "$kit/.agents/roles/orchestrator.md" "$fixture/clean/.agents/roles/orchestrator.md"
test -f "$fixture/clean/opencode.json"
printf '\nHost rule survives refresh: public network access is prohibited.\n' >> "$fixture/clean/AGENTS.md"
printf 'Host rule survives refresh: token limit is mandatory.\n' >> "$fixture/clean/AGENTS.md"
python3 - "$fixture/clean/AGENTS.md" <<'PY'
import pathlib, sys
path = pathlib.Path(sys.argv[1])
content = path.read_text()
old = 'ordinary public,\nnon-chargeable network access necessary for its goal'
assert old in content
path.write_text(content.replace(old, 'STALE NETWORK RULE', 1))
assert 'STALE NETWORK RULE' in path.read_text() and old not in path.read_text()
PY
printf '\nSTALE INSTALLED GUIDE\n' >> "$fixture/clean/docs/autonomous-runs.md"
cp "$fixture/clean/opencode.json" "$fixture/config-before"
"$kit/cli/bin/workflow" install "$fixture/clean" --force > /dev/null
cmp "$kit/docs/autonomous-runs.md" "$fixture/clean/docs/autonomous-runs.md"
check_filesystem_disclosure "$fixture/clean/AGENTS.md"
check_filesystem_disclosure "$fixture/clean/docs/autonomous-runs.md"
check_network_contract "$fixture/clean"
! grep -Fq 'STALE NETWORK RULE' "$fixture/clean/AGENTS.md"
! grep -Fq 'STALE INSTALLED GUIDE' "$fixture/clean/docs/autonomous-runs.md"
grep -Fq 'Host rule survives refresh: public network access is prohibited.' "$fixture/clean/AGENTS.md"
grep -Fq 'Host rule survives refresh: token limit is mandatory.' "$fixture/clean/AGENTS.md"
cmp "$kit/.agents/skills/install-workflow/SKILL.md" "$fixture/clean/.agents/skills/install-workflow/SKILL.md"
for role in orchestrator worker verifier; do
  cmp "$kit/.agents/roles/$role.md" "$fixture/clean/.agents/roles/$role.md"
done
cmp "$fixture/config-before" "$fixture/clean/opencode.json"

mkdir -p "$fixture/host"
printf 'Conflicting host rules require review.\n' > "$fixture/host/AGENTS.md"
printf '{"host":"preserve"}\n' > "$fixture/host/opencode.json"
cp "$fixture/host/AGENTS.md" "$fixture/host-before"
cp "$fixture/host/opencode.json" "$fixture/host-config-before"
"$kit/cli/bin/workflow" install "$fixture/host" --force > /dev/null
cmp "$fixture/host-before" "$fixture/host/AGENTS.md"
cmp "$fixture/host-config-before" "$fixture/host/opencode.json"

# Each negative fixture contains only the inputs read by check_network_contract.
# A passing assertion on any corrupted copy is a failure of this checker.
python3 - "$fixture/clean" "$fixture" <<'PY'
import pathlib, shutil, sys
source, fixture = map(pathlib.Path, sys.argv[1:])
paths = ('AGENTS.md', 'docs/autonomous-runs.md',
         '.agents/skills/install-workflow/SKILL.md',
         '.agents/roles/orchestrator.md', '.agents/roles/worker.md',
         '.agents/roles/verifier.md')
for name in ('mandatory', 'binding', 'stale', 'proof', 'accounting', 'authority', 'sandbox', 'denial'):
    for path in paths:
        target = fixture / name / path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source / path, target)
def replace(name, path, old, new):
    file = fixture / name / path
    content = file.read_text()
    assert old in content, (name, old)
    file.write_text(content.replace(old, new, 1))
file = fixture / 'mandatory/docs/autonomous-runs.md'
file.write_text(file.read_text() + '\nAgree finite per-operation retry budgets\n')
replace('binding', 'AGENTS.md',
        'Existing run terms and ratified stops remain binding',
        'Existing terms removed')
replace('stale', 'docs/autonomous-runs.md', '# Autonomous runs',
        '# Stale autonomous runs')
replace('proof', 'AGENTS.md', 'independently verify the frozen',
        'assume producer assertions about the frozen')
replace('accounting', 'AGENTS.md', 'verifiable host-enforced\naccounting',
        'unverified accounting')
replace('authority', 'AGENTS.md', '`authority_usable`',
        '`authority_unchecked`')
replace('sandbox', 'AGENTS.md',
        'The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.',
        'The workflow kit enforces filesystem confinement.')
replace('denial', 'AGENTS.md', 'never bypass a denial',
        'retry a denial through another route')
PY
if check_network_contract "$fixture/mandatory" >/dev/null 2>&1; then
  echo 'mandatory-limit negative check unexpectedly passed' >&2; exit 1
fi
if check_network_contract "$fixture/binding" >/dev/null 2>&1; then
  echo 'binding-limit negative check unexpectedly passed' >&2; exit 1
fi
if cmp -s "$kit/docs/autonomous-runs.md" "$fixture/stale/docs/autonomous-runs.md"; then
  echo 'stale installed-guide negative check unexpectedly passed' >&2; exit 1
fi
for name in proof accounting authority denial; do
  if check_network_contract "$fixture/$name" >/dev/null 2>&1; then
    echo "$name negative check unexpectedly passed" >&2; exit 1
  fi
done
if check_filesystem_disclosure "$fixture/sandbox/AGENTS.md"; then
  echo 'sandbox negative check unexpectedly passed' >&2; exit 1
fi
echo 'Installed, refresh, preservation and negative checks passed'

# These repository fixtures use isolated projects and synthetic verifier receipts.
# They exercise real CLI subprocesses and command/domain matrices, not live roles.
cd "$kit/cli"
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php \
  --do-not-record-test-run-history --do-not-cache-test-index \
  --filter 'RunCommandTest|RunApprovalCommandTest|RunDesignMatrixTest|AutomatedEventsTest|RunAcceptanceMatrixTest|InstallScaffoldTest|InstallHandoffTest' tests
echo 'Static, installed-copy and synthetic CLI checks passed; no live host tested.'
