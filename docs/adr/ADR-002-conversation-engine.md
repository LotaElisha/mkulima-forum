# ADR-002: Conversation engine

Status: proposed, for approval at G0 · 2026-12-21

## Context

R1 has to serve WhatsApp and the app with the same logic, and SMS later. Today there are three unconnected paths: `MkulimaBotController` (app chat), `SmsController` (keywords) and `IvrController`. `ChannelBus` sends outbound messages but has a working transport only for SMS.

## Decision

channel adapter -> InboundMessage -> intent router -> flow or advisory pipeline -> OutboundMessage -> channel adapter

- An adapter checks the signature, drops duplicates on `(channel, external_id)`, stores the message and returns 200 straight away. A queued job does the rest.
- The adapter asks `AccountLinkingService::identify()` who is writing. While the answer is `confirmation_required`, nothing from the matching account is shown.
- The router tries fixed flows first: menu, language, link account, my farm, new diagnosis, talk to an agronomist, stop. Only free text reaches the advisory pipeline.
- The safety layer is ordinary code that runs after the model and before the reply. No adapter can skip it.
- "STOP" sets `opted_out_at`. Every outbound path checks it.
- Replies go through `ChannelBus`, which gains one transport per adapter. A driver with no transport stays `not_configured`.

## Consequences

- A new channel is one adapter.
- Tests drive the engine with an `InboundMessage` and need no network.
- The work depends on the queue. A stopped worker means silence, so `/health` reports one that has stalled.
- `MkulimaBotController` moves behind the engine in R1 and keeps its API.

## Alternatives

- **Logic in each webhook controller.** This is how the three current paths drifted apart.
- **A hosted chatbot builder.** Farmers' messages would sit with another company, and the safety layer could not be enforced.
