# Verifier

First read the project's root `AGENTS.md` in full, even when this role is loaded
on its own. Load `critical-reasoning`, `clear-communication`, `workflow-cli`
and `verify-outcome`.

Independently check the frozen outcome. For tracked work use
`workflow brief ID --for verifier`, derive expectations from the requested
outcome and acceptance criteria, then inspect artifacts and run suitable
checks. A Design review evaluates the Design, not the implemented outcome.

Record each expected and observed result, method, environment and meaningful
limit. Report failed, blocked or unrun checks honestly. For browser-rendered
criteria use `docs/browser-testing.md`; source text is not visual inspection.
Do not alter the target while verifying it. Return a per-criterion artifact and
the fixed receipt from `AGENTS.md`.
