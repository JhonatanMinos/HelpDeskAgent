# Stable list keys

Objective: address the ten Biome `noArrayIndexKey` findings without changing UI behavior.
Scope: the seven affected frontend components and focused tests; preserve unrelated work.
Delivery strategy: ask-on-risk; estimated under 400 authored changed lines; no publishing.
Mirror: pending when Engram is unavailable.

- [x] T1 — delegated direct: all ten findings addressed. Recovery codes now key by their value; the breadcrumb trail keeps positional keys with a scoped Biome suppression because href uniqueness is not guaranteed (trail hrefs collapse to `/` when no team is bound) and the trail is a fixed-order list. `noArrayIndexKey` reports 0 errors, frontend 45 tests/208 assertions and TypeScript pass, full PHP suite 251 tests/1,334 assertions passes. Remaining repo-wide Biome errors are pre-existing a11y findings outside this scope.

Acceptance: no unsafe invented uniqueness; fixed slots retain positional semantics; no unrelated edits.
