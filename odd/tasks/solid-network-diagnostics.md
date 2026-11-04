# SOLID network diagnostics

Objective: separate network probing from diagnostic orchestration while preserving observable behavior.
Scope: diagnostic service, a focused probe contract and process adapter, and diagnostic tests. Preserve user edits and existing constructor compatibility. No real network or remote operations.
Delivery: ask-on-risk; forecast 250–350 authored changed lines; local work-unit commit only.

- [x] T1 — delegated direct: isolated ping execution behind a focused port while preserving the public API in `f46aa8d`. Focused tests: 29 passed, 197 assertions; full PHP suite: 227 passed, 1,144 assertions; scoped Pint and PHPStan passed. Global PHPStan failed on two syntax errors in the pre-existing modified HelpdeskModule.php. Initial RED unintentionally invoked the existing ping executable; subsequent runs used fakes or mocks. Print-chain socket behavior was not directly tested. Native assessment: medium, under budget, review not due.
