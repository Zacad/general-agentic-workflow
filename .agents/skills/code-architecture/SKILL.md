---
name: code-architecture
description: Choose a software design and testing strategy from traced requirements, comparing feasible alternatives rather than defaulting to a pattern.
---

# Code architecture

Two routes: **route 1 — architecture design** for a new product before code
exists, and **route 2 — task solution design** for a bounded change to
existing code. Record an adequate Design before actual implementation of a
defined task. Use separate authors, review or approval when an applicable rule
or binding condition requires them; clear untracked work may proceed directly.

**Inputs:** traced requirements and scenarios, existing code and tests,
constraints, and the artifact path for the comparison.

## Procedure

1. Trace each requirement and quality driver to its source and current
   agreement. Distinguish sourced binding boundaries, an authorized delegated
   methods/effects envelope and non-gating soft estimates. Name the three most
   important characteristics and why.
2. **Route 1 — new product:** compare complete viable shapes — client, state,
   storage, API, identity, hosting, runtime, build, recovery — for the same
   flows. Include a smaller reversible baseline.
3. **Route 2 — existing code:** trace actual callers, data flow, error paths,
   dependencies and tests. Compare the smallest change, an observed seam, and
   an abstraction only where real consumers and changing rules earn it.
    Before comparing changes, check boundedness and consider splitting
    independently acceptable outcomes (decompose-work), not steps.
4. Compare approaches against the same requirements and characteristics.
   For each: best case, failure surfaces, cost, migration burden and
   reversibility.
5. For material behavior, compare at least two test strategies for the same
   normal, error and recovery scenarios: confidence, setup and maintenance
   cost, feedback speed, determinism and prerequisites.
6. Recommend one approach, state its limits, and name the signal that would
   reverse the choice.
7. **When separate design review and approval are required:** for an item use
   route 2; a design worker, not the orchestrator, authors and returns the
   artifact without self-approval. Follow root AGENTS' Design and the worker role.

## Output

A concise comparison artifact with a recommendation, approved before implementation
when the applicable root AGENTS branch requires it. Do not provision services, change
hosting or commit to paid resources from a draft.
