# P3-01: Unused and duplicate code

Proposed in R0, not applied.

None of this affects a farmer. Do each one when the area is next touched.

1. `App\Services\Notifications\SmsService` duplicates `SmsService` and has no caller.
2. `PushNotificationService` uses a retired push API and a model that does not exist. Replace it when push is built.
3. `admin-dashboard/`: remove once its last screens exist in Filament (G0, question 1).
4. The wallet logic is in both a service and a controller, without row locks. Waits for the wallet decision at G0.
5. `BelongsToTenant` is applied unevenly. Decide whether the platform is still multi-country, then make it consistent.
6. HR fields (salary, department, start date) have no table. The API now refuses them; add a table or remove the form.
7. Turn on `Model::shouldBeStrict()` outside production.
8. Reduce `phpstan-baseline.neon` and raise the level.
