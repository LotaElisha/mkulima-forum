# ADR-004: Data protection

Status: proposed, for approval at G0 · 2026-12-21

## Context

The Personal Data Protection Act 2022 applies. The platform holds names, phone numbers, farm locations and identity documents. Questions and photos go to an AI provider outside Tanzania. The audit found identity documents sent to sellers, evidence on a public disk, and login codes and old secrets kept in logs. All of these are fixed.

## Decision

1. **Less data out.** `AIService` passes every prompt through `PiiRedactor`, which removes phone numbers, emails, national ID numbers and exact coordinates. A redactor cannot recognise a name, so prompt builders must not include one. Location goes out as a ward, never as a point. EXIF data is stripped from photos before upload (R1).
2. **Master data stays home.** The primary database is the only source of truth. No provider holds the only copy of anything.
3. **Consent per purpose.** `consents` is append-only, with the policy version and the channel. No record means no. The purposes are `advisory`, `ai_processing`, `marketing`, `dealer_sharing` and `location`. From R1, `ai_processing` is checked before a photo or question leaves the platform.
4. **Logs.** Every log channel that writes is redacted, on the finished line, so a failed query cannot print the values it was given.
5. **Private by default.** Evidence, identity documents and crop photos live on the private disk. Staff read them through an authorised route.

## Consequences

- The transfer permit is a legal question the code cannot answer. Until it is settled and the R1 safety layer exists, AI features should stay unconfigured in production (G0, question 3).
- Redaction can remove a number that was not a phone number. That is the safer mistake.
- Still open: export and deletion commands, a retention policy and `docs/compliance/ROPA.md`. They are in the R1 plan.

## Alternatives

- **One consent for everything.** Not specific, so not valid.
- **Host a model ourselves.** The server cannot run one. The contract keeps this possible later.
