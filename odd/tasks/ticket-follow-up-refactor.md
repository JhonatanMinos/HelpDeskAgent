# Ticket follow-up separation

Objective: separate ticket follow-up UI and form handling from the ticket detail page without changing behavior.
Scope: ticket detail page, a focused follow-up component, and frontend regression tests. Preserve existing Spanish UI and team-scoped routes.
Delivery: ask-on-risk; estimated 200–300 authored changed lines; branch `refactor/ticket-follow-up`; no publishing.

- [x] T1 — delegated direct: extracted follow-up presentation and comment submission in `2718d58`. Focused tests 8/91 assertions; full frontend 45/208; TypeScript and scoped formatting passed. Interaction tests mock Inertia; browser behavior not verified. RED showed the new module was missing, not a behavioral regression. Native assessment: medium, under budget, review not due.
