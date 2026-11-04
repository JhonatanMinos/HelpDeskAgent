# SOLID improvements across modules

Objective: improve separation and consistency incrementally without a speculative rewrite or behavior changes.
Scope: shared ticket request rules and shared task field validation/mapping; reassess other modules from evidence. Do not change authorization, public validation behavior, data or disabled Telegram integration. Preserve pre-existing workspace changes.
Delivery: ask-on-risk; initial forecast approximately 300 authored changed lines; feature branch refactor/ticket-follow-up; no publishing.

- [x] T1 — delegated direct: centralized ticket HTTP rules preserving create/update differences and independent service checks. Characterization baseline and candidate focused suites passed 17 tests/102 assertions; full PHP suite passed 229/1,160; scoped Pint passed. Commit and native assessment follow.
- [ ] T2 — delegated direct: extract shared task field validation/mapping without changing create/update validation semantics or tenant checks. Trigger: multi-file implementation and read-before-write. Verify task and Kanban suites and full PHP tests.
- [ ] T3 — reassess remaining modules and document evidence-based next steps; do not assert universal SOLID compliance or expand product behavior.

Known baseline: pre-existing modified app/Enums/HelpdeskModule.php has a syntax error affecting full PHP checks; preserve it and report observed failures. A possible incomplete Kanban destination-order bug changes request behavior and is outside this behavior-preserving refactor.
