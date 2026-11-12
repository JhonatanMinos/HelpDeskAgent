# Branches CRUD — full management of the branch module

Objective: give the branches module a complete, consistent CRUD so the five registered routes stop answering 500, and so a branch can be created, edited, listed, inspected and deleted with the same team-scoped guarantees the rest of the app has.

Scope: the branches module only. The inventory axis, the ticket module and the kanban board are untouched, except that a deleted branch must release the inventory references that point at it. Existing branches keep working exactly as they do.

Delivery: work-unit commits grouped by layer (backend, frontend, tests), on `main`. Forecast ~900 authored lines, above the ~400 slice, so the work is split into layered commits. No push and no PR: delivery stays a user decision.

## Specs

S1. `Route::resource('branches', StoreController::class)` currently registers seven routes — index, create, store, show, edit, update, destroy — but the controller only implements index and show. The other five answer 500 with a `BadMethodCallException`. Every one of the five must either work or not exist.

S2. The branches module supports the full CRUD: listing with search, a detail view, creating a branch, editing a branch, and deleting a branch. The module was read-only until now; the UI gains the forms to back those actions.

S3. A branch is created and edited with: `store_code` (unique per team, required), `name` (required), `company` (16 or 24), `base_ip` (required), `address`, `neighborhood`, `city`, `postal_code`, `state`, `latitude` and `longitude` (all optional). The geographic fields are nullable because the schema allows it.

S4. `store_code` is unique across the whole table, not only per team: the database declares it `unique()` and the validation must match it, otherwise a duplicate raises a query exception instead of a validation error.

S5. Creating or editing a branch is a team-scoped operation: the branch belongs to the team in the URL and the request never accepts a `team_id` from the client. A branch of another team answers 404, never 403.

S6. Deleting a branch is a SOFT delete. The model already declares `SoftDeletes` and the column exists, so a deleted branch disappears from the queries and the routes while its row, its devices and its history remain.

S7. Deleting a branch releases the inventory references that point at it in the same transaction: the employees and the computer assets that were at that branch keep existing, with their `store_id` set to null. This mirrors what deleting an employee does to their equipment, and it is what keeps the inventory from pointing at a branch that no longer appears anywhere.

S8. Deleting a branch requires the Owner role. A branch is the unit of physical operation of a team and carries its devices, its tickets and its people; removing one is not a member-level action. A member or an admin gets 403, and a cross-team branch gets 404.

S9. The branch form is a real UI: a create page, an edit page reusing the same fields, an "Editar" and an "Eliminar" action on the detail page, and a delete confirmation. The listing keeps its current behaviour and gains a "Registrar sucursal" action.

S10. The whole module keeps its existing behaviour: the detail page keeps its topology, its printers and its ping history; the ping and refresh-status actions are untouched; the dashboard counters keep counting the branches of the current team only.

## Tasks

- [ ] T1 — inline: feature document (this file) and the Engram mirror.
- [ ] T2 — delegated direct: backend. Form requests, service, controller methods for create/edit/destroy, and the route adjustments.
- [ ] T3 — delegated direct: frontend. The branch form pages, the listing action and the detail page actions.
- [ ] T4 — delegated direct: tests. Feature tests for the CRUD, the isolation matrix, the role gate and the delete semantics.
- [ ] T5 — inline: parent seam check. Full PHP suite, frontend suite, TypeScript, build, Pint, PHPStan, and the review of every worker diff against its declared surface.

## Log

L1 — 2026-11-12 — "la primera y segunda" — the two documented follow-ups: the branches module pointing at a deleted branch, and `branches.destroy` answering 500.

L2 — 2026-11-12 — Investigation widened the scope. `Route::resource('branches', ...)` registers seven routes and the controller implements two: FIVE routes answer 500, not just `destroy`. The user chose the full branches CRUD over the narrower fix, so S1-S10 replace the original two-item scope.

L3 — 2026-11-12 — The soft-delete follow-up is answered by implementing the delete itself (S6+S7) rather than by patching the dangling references: there was no way to delete a branch at all, so there was nothing to release. The delete releases the inventory references in the same transaction, which is the same shape `deleteEmployee` already has.

L4 — 2026-11-12 — The native review of the backend slice approved it with no blocking finding; the two CRITICAL findings it raised (no tests, no reachable routes) were refuted because the tests and the route registration live in the sibling commits of the same slice. One review finding was a real regression introduced by this change and was fixed: `base_ip` became user-writable and it is the source of the five device IPs that the ping and print diagnostics target, so it is now validated as an IPv4 address and rejected when it points at loopback, link-local or the unassigned range. Private ranges stay valid because that is where a branch lives. Committed `85145ab`.

## Open follow-ups

- The global uniqueness of `store_code` is a cross-tenant existence oracle: the validation error tells a member that a code exists even when it belongs to another team. The rule reproduces the schema, which declares the column `unique()` over the whole table, so changing it needs a migration and a decision about the physical code format.
- `branches.destroy` is a soft delete with no restore path in the UI. The row and its history survive, but nothing brings a branch back.
- The `stores` columns `address`, `neighborhood`, `city`, `postal_code` and `state` are NOT NULL without a default, so a form that omits them writes empty strings instead of null. The schema and the spec disagree on whether they are optional.
- `tsconfig.json` only includes `resources/js/**`, so `bun run types:check` never type-checks `tests/frontend/`. A type error in a frontend test stays invisible until that file is checked explicitly.
- `php artisan wayfinder:generate` without `--with-form` drops the `.form` route variants and leaves 18 TypeScript errors in files unrelated to the change. The repo's own `vite.config.ts` uses `formVariants: true`, so the correct regeneration is `--with-form`.

Prior decisions carried over from this repo: the team is part of the resource identity, so cross-team access answers 404 rather than 403; every mutation validates its cross-record references against the current team before writing; the frontend renders Inertia pages, never a separate REST API; destructive actions on shared resources are gated by role; explanatory comments in test files are neutral/professional Spanish while identifiers stay in English.
