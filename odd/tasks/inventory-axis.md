# Inventory axis — equipment, employees and email accounts

Objective: add a third business axis to the app so a team can inventory the computing equipment it hands out, the employees who receive it, and the corporate email accounts assigned to them. The axis ships as a complete CRUD with a dashboard, fully scoped to the current team, without touching the ticket contract.

Scope: three new models with `team_id`, their migrations, factories, enums, form requests, a service, a controller, routes under the existing `current_team` prefix, Inertia pages, and tests. The ticket module is explicitly OUT of scope for this delivery: linking a ticket to an asset or an employee is a follow-up.

Delivery: work-unit commits grouped by layer (data, backend, frontend, tests), on `main`. Forecast ~900 authored lines, above the ~400 slice, so the work is split into layered commits. No push and no PR: delivery stays a user decision.

## Specs

S1. `employees` registers a person in the inventory, independent of whether that person has an app account. Fields: `team_id`, `name`, `job_title` (nullable), `store_id` (nullable), `email` (nullable), `user_id` (nullable, links to an app account), `notes` (nullable). The `user_id` link is optional and unique: an employee may be linked to an app account, and two employees may not claim the same account.

S2. `computer_assets` registers a piece of computing equipment. Fields: `team_id`, `store_id` (nullable), `assigned_employee_id` (nullable), `type` (enum `laptop`, `desktop`, `server`, `monitor`, `printer`, `other`), `brand` (nullable), `model` (nullable), `serial_number` (nullable), `status` (enum `available`, `assigned`, `maintenance`, `retired`), `purchased_at` (nullable date), `notes` (nullable). An asset with status `assigned` must have an assignee; an asset with no assignee must not be `assigned`.

S3. `email_accounts` registers a corporate email address. Fields: `team_id`, `employee_id` (nullable), `address`, `type` (enum `corporate`, `alias`, `shared`), `status` (enum `active`, `suspended`, `retired`), `notes` (nullable). A `shared` mailbox may have no owner; a `corporate` or `alias` account requires one. Addresses are unique per team.

S4. Every model carries `team_id` and every query in the axis is scoped to the current team. Reading or writing a record that belongs to another team returns 404, never 403, so the response does not confirm that the record exists.

S5. Every cross-record reference is validated against the current team: an asset may only be assigned to an employee of the same team, an email account may only belong to an employee of the same team, and `store_id` must be a store of the same team. A rejected request writes nothing.

S6. The axis is a CRUD plus a dashboard. The dashboard answers, for the current team only: total equipment, how many is available and how many is assigned, total employees, and total email accounts. The list view supports filtering by asset status, asset type, store, employee, and a text search over the serial number, brand and model.

S7. Routes live under the existing `current_team` prefix and reuse the `EnsureTeamMembership` middleware, exactly like `branches` and `tickets`. The navigation gains an "Inventario" entry pointing at the axis index.

S8. Deleting an employee does not delete the equipment or email accounts that reference them: those references become null, so the inventory keeps its history instead of losing the record of what was handed out. Deleting a store behaves the same way for the assets and employees that point at it.

S9. The new axis does not modify any existing behaviour. The ticket contract, the kanban board and the branches module are untouched; the diff adds files and adds navigation entries only.

## Tasks

- [ ] T1 — inline: feature document (this file) and the Engram mirror.
- [ ] T2 — delegated direct: data layer. Migrations, enums, models, relations and factories for `employees`, `computer_assets` and `email_accounts`.
- [ ] T3 — delegated direct: backend. Form requests, service, controller and routes for the inventory axis.
- [ ] T4 — delegated direct: frontend. Inertia pages for the inventory index and the detail views, plus the navigation entry.
- [ ] T5 — delegated direct: tests. Feature tests for the CRUD, the dashboard, the team isolation matrix and the reference integrity rules.
- [ ] T6 — inline: parent seam check. Full PHP suite, frontend suite, TypeScript, build, and the review of every worker diff against its declared surface.

## Log

L1 — 2026-11-11 — "quisiera agregar otro eje para inventariar equipos de Computo, usuarios, y correos"

L2 — 2026-11-11 — Decisions taken with the user: "usuario" in this axis means a NEW employee entity, not an app account, so employees without a helpdesk login are inventoriable. The optional `user_id` link covers the case where that employee does have an account. Delivery scope is the CRUD plus the dashboard; the ticket integration is a follow-up.

L3 — 2026-11-11 — Three tables, each with `team_id`, following the `tickets`/`stores` isolation pattern. `email_accounts` is a separate table because one employee may hold several addresses and a shared mailbox belongs to nobody.

Prior decisions carried over from this repo: the team is part of the resource identity, so cross-team access answers 404 rather than 403; every mutation validates its cross-record references against the current team before writing; the frontend renders Inertia pages, never a separate REST API; explanatory comments in test files are neutral/professional Spanish while identifiers stay in English.
