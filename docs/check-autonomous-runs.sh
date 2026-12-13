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

contains('AGENTS.md', 'record an adequate Design before implementation',
         'Destructive operations affecting existing data or work',
         'Spending money or using paid services', 'Creating a local Git commit',
         'Publishing, pushing, deploying or otherwise changing an external system',
         'Ordinary public research and downloads',
         'without turning proposed estimates into approval gates')
contains('docs/autonomous-runs.md', 'Ordinary work does not require one',
         'does not start work', 'does not dispatch work',
         'not running processes', 'Older readers may reject v2')
for role in ('orchestrator', 'worker', 'verifier'):
    contains(f'.agents/roles/{role}.md', 'AGENTS.md')
PY
}

check_filesystem_disclosure "$kit/AGENTS.md"
check_filesystem_disclosure "$kit/docs/autonomous-runs.md"
check_network_contract "$kit"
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
old = 'Ordinary public research and downloads'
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
for name in ('catalog', 'design', 'stale', 'sandbox', 'recovery'):
    for path in paths:
        target = fixture / name / path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source / path, target)
def replace(name, path, old, new):
    file = fixture / name / path
    content = file.read_text()
    assert old in content, (name, old)
    file.write_text(content.replace(old, new, 1))
replace('catalog', 'AGENTS.md', 'Creating a local Git commit',
        'An unrelated operation')
replace('design', 'AGENTS.md', 'record an adequate Design before implementation',
        'implementation needs no Design')
replace('stale', 'docs/autonomous-runs.md', '# Autonomous runs',
        '# Stale autonomous runs')
replace('recovery', 'docs/autonomous-runs.md', 'it does not dispatch work',
        'it automatically dispatches work')
replace('sandbox', 'AGENTS.md',
        'The workflow kit and CLI do not enforce those restrictions and are not a filesystem sandbox.',
        'The workflow kit enforces filesystem confinement.')
PY
if cmp -s "$kit/docs/autonomous-runs.md" "$fixture/stale/docs/autonomous-runs.md"; then
  echo 'stale installed-guide negative check unexpectedly passed' >&2; exit 1
fi
for name in catalog design recovery; do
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
