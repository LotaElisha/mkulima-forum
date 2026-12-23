# R0 audit report

2026-12-21 · base commit `015ffb76` · scope: Laravel API and web, Filament admin, legacy React admin, Flutter app, CI and deployment files

Line numbers under "Where" refer to the base commit, before the fixes. This repository is public, so findings are described without a way to repeat them.

## Result

| | Found | Fixed in this PR | Left |
|---|---|---|---|
| P0 | 5 | 5 in code | 1 action for the owner: revoke the exposed key |
| P1 | 29 | 29 | none known |
| P2 | 6 groups | none, as asked | 6 patches proposed |
| P3 | 8 items | none, as asked | 1 patch proposed |

The test suite went from 249 to 327 tests. Of the 54 tests written for these findings, 50 fail on the base commit. The other 4 guard behaviour that already worked. A further 24 cover the new foundations and the AI findings (P1-15, P1-22).

## P0: blocks launch

| # | Where | What was wrong | Effect | Fix | Test |
|---|---|---|---|---|---|
| P0-1 | `tests/Feature/AiProviderManagementTest.php:44,63` | A provider API key was committed in a test | Treat it as exposed: the repository is public and history keeps it | Replaced with a value that is plainly not a key. **The owner must revoke the old one.** | Repository scan |
| P0-2 | `Api/Admin/AdminController.php:162,519`; `Admin/HrController.php:125` | Any admin could grant staff roles and any permission, or change a superadmin | One admin account was as good as a superadmin | `User::canManageAccount()`, `canGrantRole()`, `authorizePermissionGrant()` on every such path, with permission changes audited | `StaffAccessTest` |
| P0-3 | `app/Services/OtpService.php:25,53` | The counters used `Cache::increment()`, which does nothing for a missing key on the `database` store used in production | The limits on login codes never took effect | `RateLimiter`; a code is also claimed once, atomically | `AuthHardeningTest::test_code_guessing_is_limited_on_the_database_cache_store` |
| P0-4 | `Http/Middleware/AdminMiddleware.php:13` | The admin API did not ask for the second factor the panel requires | The second factor could be avoided | Staff who need a second factor get a token without admin ability until they prove it | `AuthHardeningTest` |
| P0-5 | `Api/MarketplaceController.php:217` | The order query was corrupted text | Nobody could place an order | Query repaired; stock row locked; clear errors in both languages | `MarketplaceSafetyTest::test_a_buyer_can_place_an_order` |

## P1: before public launch

### Accounts and access

| # | Where | What was wrong | Fix | Test |
|---|---|---|---|---|
| P1-1 | `User` model, Sanctum | A suspended account kept working until its token expired | Suspension deletes tokens, and Sanctum refuses any that remain | `test_suspension_ends_sessions_already_open` |
| P1-2 | `Api/AuthController.php:340` | A phone number typed at registration counted as proof of ownership | An unproven claim is released when the real holder proves the number. Accounts are still never merged. | `test_an_unproven_phone_claim_does_not_capture_the_real_owner` |
| P1-3 | `Api/AuthController.php:146` | Social sign-in joined an account whose email had never been confirmed, and left its password working | Old password and sessions are removed on that first proven sign-in | `test_social_sign_in_evicts_...` |
| P1-4 | `Api/AuthController.php:348` | A reset code for an unknown number caused a server error | 404 | `test_a_reset_code_for_an_unknown_number_...` |
| P1-5 | `Admin/AdminProfileController.php:51` | Staff email could change with no password and no confirmation | Needs the current password, and the new address has to confirm | `test_a_staff_email_change_needs_...` |
| P1-6 | `Admin/AiProviderController.php:54` | An admin could point a stored key at a new address | Superadmin only. A new address needs the key typed again, over https. | `test_provider_keys_are_superadmin_only_...` |
| P1-7 | `AI/Providers/GeminiProvider.php:87` | The key was in the URL, which error messages quote | Sent as a header | `test_the_provider_key_is_not_in_the_request_url` |
| P1-8 | `app/Models/User.php:219` | Choosing "agronomist" at registration made someone an expert | Only `is_verified_expert` counts | `test_choosing_the_agronomist_role_...` |
| P1-9 | `Api/MarketplaceController.php:113,165` | Choosing "agrodealer" was enough to list goods, and sellers could undo a takedown | Listing needs an approved application or a checked identity; a suspended product stays suspended | `test_choosing_the_agrodealer_role_...`, `test_a_seller_cannot_undo_a_takedown` |

### Privacy

| # | Where | What was wrong | Fix | Test |
|---|---|---|---|---|
| P1-10 | `Api/SellerController.php:47,104` | Sellers received the buyer's whole record, including identity documents | Name and phone only; those fields are now hidden by default | `test_a_seller_does_not_see_...` |
| P1-11 | `Verify/EscalationEngine.php:45`, `CounterfeitReportService.php:45`, `Api/InputVerificationController.php:193` | Counterfeit evidence was on the public disk | Private disk, and an admin route to view it. `mkulima:privatise-evidence` moves old files. | `test_counterfeit_evidence_...`, `test_existing_public_evidence_can_be_moved` |
| P1-12 | `Admin/Verify/AdminVerifyController` | Staff could see who sent an anonymous report | Hidden | `test_an_anonymous_reporter_is_not_named_to_staff` |
| P1-13 | `app/Services/SmsService.php:56` | Login codes were kept in `sms_logs` | Logged as `[verification code]` | `test_a_login_code_is_not_kept_...` |
| P1-14 | `Spine/ConfigRegistry.php:34` | Changing a secret wrote the old one to the audit log | Masked, and a migration masks existing rows | `test_rotating_a_secret_...`, `test_secrets_already_in_the_audit_log_are_masked` |
| P1-15 | `app/Services/AI/AIService.php` | Farmers' phone numbers and emails reached the AI provider | Removed before the call | `test_personal_details_are_taken_out_...` |
| P1-16 | `Api/ForumController.php:95` | Forum uploads accepted any file type | `UploadRules::raster`, five at most | `test_forum_media_is_limited_to_photos` |

### Answers that were not true

| # | Where | What was wrong | Fix | Test |
|---|---|---|---|---|
| P1-17 | `Verify/VerificationEngine.php:47` | Part of a name, or a wildcard, matched a registered product | Whole number or whole name only | `test_a_fragment_or_wildcard_never_verifies_...` |
| P1-18 | same file | Suspended or expired registrations, and expired batches, read as fine; the text said "Safe to use" | Only a registration in force passes. The text says a match does not prove the pack is genuine. | three tests in `HonestAnswersTest` |
| P1-19 | `Api/SmsController.php:33`, `Spine/ChannelBus.php:64,93`, `Verify/AdvisoryService.php:66` | Messages were recorded as sent or delivered when nothing was sent | Real sends; `not_configured` where no transport exists; recipient counts are real | four tests in `HonestAnswersTest` |
| P1-20 | `app/Services/SmsService.php:56` | Every SMS crashed: a required column was never set | Set in the model | `test_a_login_code_is_not_kept_...` |
| P1-21 | `Api/IvrController.php:61` | The phone menu read out invented prices and weather | Recorded prices from the last 14 days and real weather, or "not available" | `test_the_phone_menu_reads_recorded_prices_...` |
| P1-22 | `Api/AgronomistController.php:183` | Every AI answer claimed high confidence, and a failure was returned as an answer | No confidence is claimed; a failure is a 503 | `test_advice_...` (two) |
| P1-23 | `app/Services/WeatherService.php:439` | Masika and Vuli were swapped, so planting advice was for the wrong season | Corrected | `test_the_long_rains_are_masika_...` |
| P1-24 | `Admin/HrController.php:125,143`, `VendorController.php:170`, `ReportController.php:161`, `CatalogController.php:71`, `AdminController.php:340` | Staff actions reported success and changed nothing, or always failed (suspend, terminate, moderate, reject KYC) | They take effect; KYC rejection has its missing column | five tests in `StaffAccessTest` |
| P1-29 | `Spine/QrService.php:13`, `app/Traits/BelongsToTenant.php:28` | The community QR code was a fixed drawing that no phone could read, and asking for one crashed. A missing import also broke `tenant()` on tenant-owned records. | A real code; imports added | `test_the_community_qr_code_can_be_scanned`, `test_a_tenant_owned_record_can_load_its_tenant` |

### Money and supply chain

| # | Where | What was wrong | Fix | Test |
|---|---|---|---|---|
| P1-25 | `Payments/EscrowService.php`, `PaymentController.php:128` | A buyer could refund themselves after delivery; two requests could both act on one escrow; an unpaid escrow could be "refunded" | A buyer opens a dispute and staff decide; row locks; an unpaid one is cancelled. A payment for a closed escrow is logged as critical for a person to reconcile. | three tests in `MarketplaceSafetyTest` |
| P1-26 | `PaymentController.php:195` | Any signed-in user could read platform payment totals | Own totals only, except staff | `test_payment_totals_are_the_callers_own` |
| P1-27 | `composer.lock` | The locked packages had over 100 published advisories, some high (framework, HTTP and YAML components, admin panel); React Router in the legacy admin had two | Updated within the same major versions; none remain | `composer audit`, full suite |

| P1-28 | `migrations/2026_06_04_122934_*.php` | An old migration could not be rolled back | `down()` corrected | Every migration rolled back and applied again |

### Behaviour that changes for people

- A superadmin, or an admin who has enrolled, now needs a code at `/api/auth/login` (`code` field).
- A dealer who only picked the role can no longer list products until approved.
- "Refund" on a paid order opens a dispute.
- A reactivated vendor's products stay suspended until each is reviewed.
- Self-registered agronomists lose the expert mark until staff verify them.

## P2 and P3

Proposed, not applied. Each file in [`patches/`](patches/) has the change and how to test it.

| Patch | Subject |
|---|---|
| [P2-01](patches/P2-01-identity-documents.md) | Identity documents: private storage, encryption, access log |
| [P2-02](patches/P2-02-input-validation.md) | List parameters, id lookups and error text |
| [P2-03](patches/P2-03-counter-sales.md) | The counter-sales (POS) and catalogue code that does not match the schema |
| [P2-04](patches/P2-04-swahili-and-public-copy.md) | Swahili by default; vendor names in public text |
| [P2-05](patches/P2-05-search-and-prices.md) | Case-insensitive search, latest prices, cache growth |
| [P2-06](patches/P2-06-operations.md) | Error tracking, CI gaps, a test that calls production |
| [P3-01](patches/P3-01-clean-up.md) | Unused and duplicate code |

## Inventory

| Area | What there is |
|---|---|
| Routes | 359: 38 under `/api/v1`, 260 under `/api`, the rest web and Filament. `/health` is new. |
| Models | 83, with 2 new. Tables on PostgreSQL 16. |
| Admin | Filament 5: agronomists, community channels, equipment, landing settings, market prices, system configuration. `admin-dashboard/` (React 18) is not served. |
| Mobile | Flutter, about 38 screens, Drift for local storage. Android and web. |
| Queue jobs | No job classes. Notifications and mail use the `database` queue with a Supervisor worker. |
| Scheduled tasks | None in Laravel. Server cron: backup, restore check, weather cache, certificate and uptime monitors. |
| Commands | AI check, weather cache, AI provider setup, content census, create admin, export landing page, preflight, market price sync, and `mkulima:privatise-evidence` (new) |
| Outside services | AI (Gemini, OpenAI adapters), weather (Open-Meteo, OpenWeather), SMS (Africa's Talking, Twilio), IVR webhook, M-Pesa (Kenya API), Tigo Pesa, RATIN prices (off), Google Drive, Google and Apple sign-in, Meilisearch client (no server) |
| Settings | Names are in `.env.example`. Operational ones are edited in the admin panel (`docs/CONFIGURATION.md`). |

Test coverage: 44 feature test files covering accounts, admin, marketplace, payments, wallet, forum, logistics, farms, Verify, weather, AI, settings, the public site and R0 itself. No test covers counter sales (POS) or Tigo Pesa.

## The platform against the blueprint

| Service | State | Notes |
|---|---|---|
| Doctor | partial | Photo scan and disease library exist. No case record, safety layer or review. |
| Expert | partial | Agronomist profiles and forum answers exist. No review queue. |
| Shop | partial | Catalogue, orders, seller applications. No quotes. Ordering was broken until this PR. |
| Verify | partial | Register, batches, scans, reports, recalls, escalation files. No live regulator link. |
| Weather | exists | Current, forecast and advice. No ward alerts. |
| Market | partial | Prices entered by staff; automatic source is off. |
| Machinery | partial | Equipment, drone and transport listings with booking requests. |
| Finance | partial | Wallet and escrow code, which conflicts with the "no wallet" rule. See G0. |
| Academy | missing | Only knowledge-base documents. |

## The open questions

- **Is a payment aggregator integrated?** No. There is direct M-Pesa code for Kenya's Daraja API and an unfinished Tigo Pesa service. Deposits and withdrawals answer 503 in production.
- **WhatsApp or SMS?** SMS yes, through `SmsProvider` (Africa's Talking or Twilio), with inbound SMS and voice webhooks. WhatsApp no: only links to community groups.
- **Is the TAHA "Mkulima Super App" (React PWA) here?** No. `REDESIGN.md` mentions it once. There is no service worker or PWA build.
- **Is there any FAYDA integration?** No reference anywhere in the code.

## Checks run

| Check | Result |
|---|---|
| Test suite on the base commit | 249 tests: 247 passed, 2 skipped |
| Test suite now, on the updated packages | 327 tests: 325 passed, 2 skipped (payment sandboxes that need credentials) |
| New finding tests on the base commit | 54 tests: 50 fail, 4 pass |
| Every migration applied, rolled back and applied again | Passes, after correcting P1-28 |
| Larastan, level 5 | No new errors; 280 existing ones are in the baseline |
| Pint | Passes |
| `flutter analyze`, `flutter test` | No issues; 26 tests passed |
| `admin-dashboard` build and tests | Builds; 4 tests passed |
| `composer audit`, `npm audit` (production packages) | No advisories left |
| App started locally, `/health` requested | 200 when well; 503 with the database unreachable |
| Secret scan of the tree and history | The key in P0-1, and one old environment file with a database password |

## Not checked

- The production server's files, database and settings. Only public pages were read: `/up`, `/api/health`, `/api/features/status`, `/health` (404 there until this is deployed) and `/admin`.
- Real SMS, email, payment and AI calls.
- The app on a phone.
