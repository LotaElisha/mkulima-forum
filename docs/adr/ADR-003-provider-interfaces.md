# ADR-003: Provider interfaces

Status: proposed, for approval at G0 · 2026-12-21

## Context

Every outside service can be missing, down or replaced. The audit found code that hid this: SMS reported as sent when nothing was sent, prices read out that nobody had recorded, and provider types with no adapter being sent to another vendor.

## Decision

| Contract | Bound to today |
|---|---|
| `AdvisoryModelInterface`, `ImageDiagnosisInterface` | `RoutedAdvisoryModel`, over the provider chosen in the admin panel |
| `WeatherProviderInterface` | `ForecastWeatherProvider`, over the existing `WeatherService` |
| `EmbeddingInterface`, `PaymentGatewayInterface`, `WhatsAppGatewayInterface` | an `Unconfigured*` class |
| `SmsProvider` (already existed) | `SmsProviderManager`, from `services.sms.provider` |

- Bindings are in `config/providers.php` and are registered by `ProviderServiceProvider`.
- Each contract has `name()` and `isConfigured()`. A call without credentials throws `ProviderNotConfiguredException`.
- Each has a `Fake*` in `tests/Fakes` that carries the `TestDouble` marker. The folder is loaded only with development dependencies. With `APP_ENV=production` the application refuses to start if a fake is in the configuration, and refuses to hand one out if it is bound later.
- `ProviderHealth` remembers the result of the last real call. `/health` reads that and never calls a provider itself, because a public URL that spent credit on each hit could be used to drain it.

## Consequences

- Changing vendor is one class and one line.
- `/health` says "ok" for a configured provider that has not been called yet.
- `MpesaService` and `TigoPesaService` are not wrapped as a `PaymentGatewayInterface`. The first is written for Kenya's Daraja API and the second has no callback route, so neither is the licensed aggregator R2 needs.

## Alternatives

- **Rename `SmsProvider` to `SmsProviderInterface`.** Changes every caller and improves nothing.
- **Return null when a provider is missing.** Callers forget to check, which is how the false successes began.
