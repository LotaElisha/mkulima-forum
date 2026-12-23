# P2-01: Identity documents

Proposed in R0, not applied.

**Finding.** `users.kyc_documents` is JSON-encoded twice and stored in clear text. Uploaded documents sit with other files, there is no record of who opened one, and nothing deletes them. Service-booking photos are on the public disk.

**Change**

1. Add `kyc_documents` to the casts as `encrypted:array`, after a command that decodes and re-saves each row in chunks.
2. Store new files on the `local` disk under `kyc/{user uuid}/`, and move old ones the way `mkulima:privatise-evidence` does.
3. Add `GET /api/admin/kyc/{uuid}/documents/{n}`: policy check, `AuditTrail::record($user, 'kyc.document_viewed')`, then stream with `no-store`.
4. Delete rejected documents after 90 days, once the retention policy is agreed.
5. Move `service_bookings` media to the private disk with 10-minute signed URLs.

**Test.** The raw column holds no ID number; a non-admin gets 403; each view leaves an audit row; running the command twice changes nothing.

**Risk.** Encrypted rows cannot be read without `APP_KEY`. Check that the backup includes it, kept separately.
