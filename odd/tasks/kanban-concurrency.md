# Kanban concurrency protection

Objective: reject incomplete or stale board moves and refresh the client after conflicts, preserving tenant isolation.
Scope: board revision persistence, task lifecycle writers, move action/request, board snapshot and UI, focused regression and concurrency tests. No remote operations or real network. Existing uncommitted changes must remain intact.
Delivery: stacked-to-main, previously selected by user; branch refactor/solid-kanban, no publishing or PR. Forecast exceeds 400 authored lines because the revision must cover all board-mutating operations and tests; preserve clarity and do not artificially shrink.

- [x] T1 — delegated direct: project revision protocol and client conflict recovery implemented. SQLite commit-time reader contention reproduced RED; GREEN verifies rollback, clean PDO/Laravel transaction state and same-connection reuse. Independent verifier found no severe issue. Post-format focused PHP 42/315 and frontend 4 pass, full PHP 251/1,334, frontend 45/208 and TypeScript pass. SQLite DELETE mode was tested; WAL and other database engines remain unverified. Assignee changes through user deletion are outside revision coverage. Migration and coordinated rollout are required. Commit and native assessment follow.
