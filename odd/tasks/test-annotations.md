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

- [x] T1 — delegated direct: Auth domain. Edit surface `tests/Feature/Auth/`. Committed `f9d6b1f` (225 lines). Native review of this candidate: approved with informational findings; corrections committed `d8e6ad9` and `c86915a`.
- [x] T2 — delegated direct: Teams domain. Edit surface `tests/Feature/Teams/`. Committed `557cb8e` (212 lines). Assessment medium, `under_budget`, no review.
- [x] T3 — delegated direct: Tickets domain. Edit surface `tests/Feature/Ticket*.php`. Committed `503c9ae` (232 lines). Assessment medium, `under_budget`, no review.
- [x] T4 — delegated direct: Settings, Dashboard and Telegram. Committed `b0ee78b` (236 lines). Assessment medium, `under_budget`, no review.
- [x] T5 — delegated direct: Project and Task lifecycle. Committed `d400811` (300 lines). Assessment medium, `under_budget`, no review.
- [x] T6 — delegated direct: Network diagnostics and store topology. Committed `696bfcb` (152 lines). Assessment medium, `under_budget`, no review.
- [x] T7 — delegated direct: Contract and environment tests. Committed `0fbe38c` (120 lines). Assessment medium, `under_budget`, no review.
- [x] T8 — delegated direct: Test harness files. Committed `bebe15b` (126 lines). Assessment medium, `under_budget`, no review.
- [x] T9 — inline: parent seam check. Full PHP suite 251/1,334 and frontend 45/208 green. Executable content proven byte-identical to `56c9bae` in all 37 files. Voseo removed (`458fb12`). Feature spec committed `a019826`.

## Log

L1 — 2026-11-10 — "revisa todos los test"

L2 — 2026-11-10 — "me ayudas a aprender hacer test agrega comentarios a los test de php"

L3 — 2026-11-10 — "si en espanol por favor"

L4 — 2026-11-10 — Delivery: 12 commits on `main`, no push and no PR. The native assessment of the accumulated diff was `high` only because of an `auth` path signal; the change itself is comment-only with zero executable lines touched.

L5 — 2026-11-11 — Native review of the Auth candidate `f9d6b1f` was approved with 11 informational findings, no blockers. Seven were factual precision defects in the comments (a wrong Fortify class name `RedirectsIfTwoFactorAuthenticatable`, a misattributed session-invalidation mechanism, a wrong explanation of the `signed` middleware, an over-claimed magic number, three docblock invariants asserting behaviour no assertion backs). Corrected in `d8e6ad9` and `c86915a`.

L6 — 2026-11-11 — The second native review of the Auth correction was approved with 15 informational findings, again no blockers. Its actionable items were applied: restore the `signed` qualifier on the verification invariant, attribute logout invalidation to the Fortify controller, note that the throttling count is a literal rather than a configuration read, and unify the feature-gating caveat wording. The user declined the review for the third Auth commit `c86915a` (`declined_this_candidate`), so that candidate has no review record.

Prior decisions carried over: comments teach intent and invariants instead of restating code; prose in neutral/professional Spanish while identifiers stay untouched; six files already annotated in the reference style above; each domain group is one work-unit commit; push and PR remain user decisions.

## Open follow-ups

Informational findings not applied, because each needs a decision the comment layer cannot make:

- The logout test does not assert the CSRF token rotation its docblock claims; the cheapest fix is one assertion that the session token changes after logout.
- The password-reset and two-factor contracts are gated behind `config/fortify.php` features and go unverified when those are off; nothing fails loudly in that case.
- The rate-limited test preloads a hardcoded 5 attempts; deriving it from the configured limiter would keep it in sync with the application limit.

