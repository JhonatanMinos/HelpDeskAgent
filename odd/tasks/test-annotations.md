# Test annotations — teaching comments for the whole PHP suite

Objective: annotate every remaining PHP test file in `tests/` with explanatory comments that teach the intent and the invariant behind each test, so a learner can read the suite and understand *what contract* each test protects and *why* it is shaped that way.
Scope: comment-only changes inside `tests/`. No production code, no assertions, no renames, no new tests.
Delivery: work-unit commits grouped by domain, one commit per domain group, on `main`. Forecast ~1.300 authored lines (31 files × ~40 comment lines), above the ~400 slice, so the work is split into domain-sized commits. No push and no PR: delivery stays a user decision.

## Specs

S1. Every annotated file opens with a file-level docblock (`/** ... */`) placed after the `<?php` line and the `use` block. It states: what contract the file protects, what a reader should take away from it, and the two to four invariants the file pins. Neutral/professional Spanish prose.

S2. Every test case (a `test_*` method or a `test(...)` closure) gets a comment immediately above it, two to five lines long, explaining what contract that test protects and why its assertions are shaped that way. The comment is never a restatement of the code.

S3. Non-obvious mechanics get an inline comment explaining the technique and why it proves the claim: data providers and datasets, state snapshots and hashes, mock expectations, migration up/down, helper factories, deferred props, revision counters.

S4. Comments explain intent, invariants and failure modes. They never narrate the API, never restate a line of code, and never use the "this does X" filler form.

S5. Language: the explanatory prose is neutral/professional Spanish. Identifiers, method names, test names, string literals, error messages and `@return`/`@param` annotations stay exactly as they are, in their original language. No emoji, no voseo, no regional slang inside artifacts.

S6. Comments only. Not one executable line may change: no behavior change, no refactor, no new or removed assertion, no reordering, no renaming, no whitespace-only churn.

S7. A comment that repeats what the test name already says adds nothing. Prefer explaining the invariant, the trap it guards, or the failure mode it prevents. A trivial smoke test gets one short comment, not padding.

S8. Every annotated file keeps passing. The focused test run for that file must stay green, and the full suite must stay green at the end.

## Reference style

These six files are already annotated in this style and are the pattern to follow. Read the one closest to your domain before editing:

- `tests/Feature/DashboardOverviewTest.php`
- `tests/Feature/TenantIsolationTest.php`
- `tests/Feature/KanbanConcurrencyTest.php`
- `tests/Feature/ProjectActionsTest.php`
- `tests/Feature/KanbanRoutesTest.php`
- `tests/Feature/NetworkDiagnosticOrchestrationTest.php`

## Tasks

- [ ] T1 — delegated direct: Auth domain. Edit surface `tests/Feature/Auth/`.
- [ ] T2 — delegated direct: Teams domain. Edit surface `tests/Feature/Teams/`.
- [ ] T3 — delegated direct: Tickets domain. Edit surface `tests/Feature/Ticket*.php`.
- [ ] T4 — delegated direct: Settings, Dashboard and Telegram. Edit surface `tests/Feature/Settings/`, `tests/Feature/DashboardTest.php`, `tests/Feature/TelegramDisabledTest.php`.
- [ ] T5 — delegated direct: Project and Task lifecycle. Edit surface `tests/Feature/ProjectStatusTest.php`, `tests/Feature/TaskActionsTest.php`, `tests/Feature/RefreshStoreStatusUniquenessTest.php`.
- [ ] T6 — delegated direct: Network diagnostics and store topology. Edit surface `tests/Feature/NetworkDiagnosticConfigurationTest.php`, `tests/Feature/StoreDeviceTopologyTest.php`.
- [ ] T7 — delegated direct: Contract and environment tests. Edit surface `tests/Feature/ControllerStubContractTest.php`, `tests/Feature/ModelRelationContractTest.php`, `tests/Feature/TestEnvironmentTest.php`.
- [ ] T8 — delegated direct: Test harness files. Edit surface `tests/Pest.php`, `tests/TestCase.php`, `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php`.
- [ ] T9 — inline: parent seam check. Full PHP suite once, per-worker diff review against its declared surface, then one commit per domain group.

## Log

L1 — 2026-11-10 — "revisa todos los test"

L2 — 2026-11-10 — "me ayudas a aprender hacer test agrega comentarios a los test de php"

L3 — 2026-11-10 — "si en espanol por favor"

Prior decisions carried over: comments teach intent and invariants instead of restating code; prose in neutral/professional Spanish while identifiers stay untouched; six files already annotated in the reference style above; each domain group is one work-unit commit; push and PR remain user decisions.
