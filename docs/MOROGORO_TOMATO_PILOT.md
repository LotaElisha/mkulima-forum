# Morogoro tomato pilot

One grower group, one crop, one review queue. Use existing Flutter, Laravel and PostgreSQL. The legacy scanner, AI providers, commerce and payments are unchanged. This slice does not require Gemini or Cloud Billing.

## Run only in local QA or private staging

1. Apply the patch to the current approved checkout. It was prepared on master 015ffb760053b129fc49390fc319a1f4f9bfed0b. Review the diff before enabling it.
2. Use a disposable PostgreSQL database and synthetic accounts/photos. Run php artisan migrate and php artisan test --filter=TomatoPilotTest using the repository setup instructions. Check the database target before either command.
3. For a separate staging app, set TOMATO_PILOT_ENABLED=true and set TOMATO_PILOT_FARMER_IDS and TOMATO_PILOT_REVIEWER_IDS to comma-separated IDs of the enrolled test accounts. All must belong to the intended tenant and be active. Reviewer accounts must also be verified experts. Keep the feature disabled in production. Configuration changes require refreshing any Laravel config cache.
4. Run flutter analyze and existing tests in mkulima_app. Build an internal Android test app with --dart-define=TOMATO_PILOT_BUILD=true and --dart-define=API_URL=https://YOUR-PRIVATE-STAGING-HOST/api. The pilot entry is on the scanner screen. You can use the reviewer icon from the same app in a separate reviewer account; the server enforces access.
5. Test one case on a physical Android device: save a JPG/PNG + Kiswahili description while offline; restart; reconnect; send the saved case. The app does not send automatically. Simulate a lost response and repeat the same submission ID; one review case must remain. Confirm that the reporter cannot see a reply before publication, an unlisted user cannot see the photo, an independent eligible reviewer can open the private photo, and only the case owner can see the published reply. Also test two simultaneous identical requests, and cannot-submit or upload-error states.
6. No first cohort until Android and API checks pass, the group and reviewer explicitly agree to participate, and privacy, retention and reviewer ownership are agreed. Current offline storage follows the app's SharedPreferences approach, is account-keyed but not separately encrypted, and is suitable only for synthetic QA until the real-data storage and retention design is approved. Server images are private and capped, but no automatic retention job is included. No farmer photo, personal records, precise GPS or AI-generated treatment suggestions are required for QA.

## Pilot scorecard

For a small first cohort, record aggregate counts: submitted cases, cases with usable photo and enough context for the first review, cases requiring more information, and cases with a published response. Report usable on first review as a count over all submitted cases; track median and range for time from server receipt to approved response, and separately record offline-to-submit failures. Set a response target with the participating reviewer before onboarding. Do not label projections or internal QA as farmer outcomes.

## Channel sequence

The first slice is app-only; WhatsApp is not connected. After the synthetic end-to-end test, decide how WhatsApp links a consenting farmer to the same approved account and routes one event ID to one case. Use verified webhooks, private photo storage, a retry-safe delivery record and the approved reply only. Verify current provider requirements and approval before connecting a number or messaging anyone. Keep marketplace, native AI-platform integrations, and FAYDA out of this pilot.
