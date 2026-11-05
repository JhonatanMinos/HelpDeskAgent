# SOLID improvements across modules

Objective: improve separation and consistency incrementally without a speculative rewrite or behavior changes.
Scope: shared ticket request rules and shared task field validation/mapping; reassess other modules from evidence. Do not change authorization, public validation behavior, data or disabled Telegram integration. Preserve pre-existing workspace changes.
Delivery: ask-on-risk; initial forecast approximately 300 authored changed lines; feature branch refactor/ticket-follow-up; no publishing.

- [x] T1 — delegated direct: centralized ticket HTTP rules in `8508913`, preserving create/update differences and independent service checks. Characterization baseline and candidate focused suites passed 17 tests/102 assertions; full PHP suite passed 229/1,160; scoped Pint passed. Native assessment medium, under budget.
- [x] T2 — delegated direct: shared task field validation/mapping in `68187a5` without changing create/update validation semantics or tenant checks. Baseline and candidate focused suites passed 31 tests/209 assertions; full PHP suite passed 232/1,169; scoped Pint passed. Native assessment for T1–T2: medium, under budget, review not due.
- [ ] T3 — reassess remaining modules and document evidence-based next steps; do not assert universal SOLID compliance or expand product behavior. Telegram is incomplete and deliberately disabled; an incomplete destination-order validation in Kanban may need a separate behavior change.
- [x] T4 — delegated direct: separated dashboard query sections while preserving team isolation, ordering, counts and response shape. Baseline and candidate focused tests passed 7/83; full PHP suite passed 234/1,191; scoped Pint passed. Project field rule duplication is only two fields with a meaningful date-rule difference, so no helper without stronger justification. Commit and native assessment follow.

Known baseline: pre-existing modified app/Enums/HelpdeskModule.php was preserved; prior static analysis reported a syntax error, but the current PHP test suites passed. A possible incomplete Kanban destination-order bug changes request behavior and is outside this behavior-preserving refactor.
