# ADR-001: Modular monolith

Status: proposed, for approval at G0 · 2026-12-21

## Context

The platform is one Laravel application with 359 routes and about 80 models. Services are already grouped by subject under `app/Services` (AI, Auth, Community, Payments, Seller, Sms, Spine, Verify). It runs on one server and is maintained by a very small team.

## Decision

Stay with one deployable application. New work goes in `app/Domain/{Identity,Farm,Advisory,Knowledge,Commerce,Verify,Messaging,Notifications}`. A domain owns its services, jobs, events and value objects. Eloquent models stay in `app/Models` and contracts in `app/Contracts`, where Laravel, Filament and the existing code expect them.

Working code is not moved to match the new layout. `Domain/Identity` exists from R0 (account linking). `app/Services/Verify` becomes `Domain/Verify` only when R2 has to change it anyway.

A domain calls another through its service class or an event. It does not query the other domain's tables.

New admin screens are Filament resources, because Filament is what production serves and it already has the second factor, the policies and the audit hooks.

## Consequences

- One deploy, one database transaction, one place to debug.
- Two layouts exist side by side for a while.
- The React console in §2.4 of the master prompt becomes Filament. This needs the owner's agreement (question 1 at G0).

## Alternatives

- **Separate services.** More to run and to secure, with no team to run it.
- **Move everything into domains now.** A large change with no benefit to a farmer, and it would collide with five open pull requests.
- **Revive the React admin.** A second admin with its own sign-in. It has no field for a second-factor code today.
