---
name: browser-testing
description: Plan and conduct browser-rendered verification with authorized routes, independent visual inspection and honest evidence limits.
---

# Browser-rendered verification

Use `docs/browser-testing.md` alongside this operational aid.

## Procedure

1. Identify the frozen actual target, its identity and required rendered states,
   interactions and any continuous-playback criterion. Establish how target
   stability and currentness will be checked.
2. Identify the renderer and its process, profile, network and storage effects.
3. Use an available renderer suited to the evidence. Record the
   target and revision, renderer and mode, viewport, views, interactions,
   inspection method, relevant errors and limitations. Recheck the frozen
   target when relevant state changes.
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
