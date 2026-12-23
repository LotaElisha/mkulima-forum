# P2-06: Operations

Proposed in R0, not applied.

**Finding**

- There is no error tracking. A failure is known only to whoever reads the log.
- `AdminTokenCookie` replaces an explicit bearer token with the cookie.
- Security headers are set on web pages but not on the API.
- `features/status` is empty in production: the flags were never seeded.
- Admin user deletion is permanent and takes related rows with it.
- One Flutter test sends a request to the live website.
- `docs/CONFIGURATION.md` still describes the removed `User::can()` override, and `GO_LIVE_CHECKLIST.md` describes the old hosting.

**Change**

1. Add an error tracker behind the redacting log channel. Which one is the owner's choice: it is a new processor of data.
2. Set the cookie token only when there is no `Authorization` header.
3. Apply `SecurityHeaders` to the API group.
4. Seed feature flags in the deploy steps.
5. Replace deletion with deactivation and removal of personal fields, keeping orders and audit rows.
6. Use a fake HTTP client in the Flutter test.
7. Point the uptime monitor at `/health`, and alert when it answers 503.
