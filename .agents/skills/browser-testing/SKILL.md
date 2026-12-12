---
name: browser-testing
description: Plan and conduct browser-rendered verification with authorized routes, independent visual inspection and honest evidence limits.
---

# Browser-rendered verification

Follow root `AGENTS.md` and `docs/browser-testing.md`; this skill is an
operational aid, not a replacement for their requirements or applicable host,
harness, user and nested rules.

## Procedure

1. Identify the frozen actual target, its identity and required rendered states,
   interactions and any continuous-playback criterion. Establish how target
   stability and currentness will be checked.
2. For each acting role and proposed route, assess authority and direct and
   indirect effects in the actual environment: process and profile/cache
   writes, local file access, server binding, network or remote disclosure,
   capture and storage as applicable. A missing tool or catalog is neither a
   denial nor permission. If a restriction or authority is unclear, follow the
   root's “Clarify or block required checks” procedure. Do not probe or bypass
   an actual denial or change permissions.
3. Use an available, permitted renderer suited to the evidence. Record the
   target and revision, renderer and mode, viewport, views, interactions,
   inspection method, relevant errors and limitations. Preserve evidence only
   where authorized. Recheck the frozen target when relevant state changes.
4. Arrange a separate verifier to independently inspect the browser-rendered
   output of the frozen actual target against each required visual criterion.
   The producer's screenshot, raw HTML, claims or automation alone are not
   independent visual review. When continuous playback is required, an
   independent reviewer must actually watch the moving target or a faithful
   frozen recording; stills, sampled frames, counters and unplayable recordings
   do not establish continuity.
5. Record what was actually observed, by whom and how. Report affected criteria
   blocked or unrun when permission, capability, independent inspection or
   required playback is unavailable; never claim an action that did not occur.

## Skill discovery is separate evidence

Where discovery and use are requirements, retain an authorized trace of the
advertised skill ID and description, actual loading and consequential use.
Distinguish organic selection from an explicit request and check which source
was loaded if definitions collide. File presence or a catalog is not proof of
selection or use. Loading this skill is not evidence that a browser rendered
the target or that a separate verifier inspected it.
