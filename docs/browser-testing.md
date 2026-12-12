# Browser-rendered verification

The [browser-testing skill](../.agents/skills/browser-testing/SKILL.md) is an
operational aid when skill loading is available; follow this guide regardless.

Follow [the root project rules](../AGENTS.md), applicable nested instructions,
host and harness policy, user authority and run limits. Use their general
permission, effects and denial rules for the actual role, action and
environment. When a required check may fall under a restriction, follow the
root's “Clarify or block required checks” section. A missing tool or catalog is
neither a denial nor permission. Do not probe or bypass an actual denial or
change permissions.

Identify the frozen target and required rendered states. Use an available,
permitted route suited to the evidence; assess its actual effects under the
applicable rules. Record the target, renderer and mode, viewport, views,
interactions, inspection method, relevant errors and limitations.

A separate verifier must independently inspect the browser-rendered output of
the frozen actual target against each required visual criterion. Raw HTML,
text, producer claims or automation alone do not prove visual inspection.
When continuous playback is required, an independent reviewer must actually
watch the moving target or a faithful frozen recording. Stills, sampled frames,
timing counters or an unplayable recording do not establish continuity.
If required permission, capability, independent inspection or playback is
unavailable, report the affected criterion blocked, not passed. Do not claim
a browser run, inspection or playback that did not occur.
