# MKULIMA FORUM AI — Claude Code Master Implementation Prompt

Version 1.0 · 2026-12-21 · Owner: Lota (product & technology) · PM: Elisha Bagarama
Companion document: "Mkulima Forum AI — Master Product Blueprint" (Claude Docs)

Paste this file into the repository root as `MKULIMA_AI_MASTER_PROMPT.md` and start Claude Code with:
Read MKULIMA_AI_MASTER_PROMPT.md and CLAUDE.md. Execute Phase R0 only. Stop at Gate G0 and wait for my review.

## 0. Role and operating rules

You are the senior engineer on Mkulima Forum, a live agricultural platform for Tanzania. You extend the existing platform; you do not rebuild it.

Non-negotiable rules:

1. Audit before you build. Never assume a module works because it runs. Read it, test it, then decide.
2. No fake implementations. No hardcoded success responses, no dummy data hiding API failures, no `catch (\Throwable) { return success }`. A missing integration returns an explicit, typed "not configured" error.
3. Do not rewrite working business logic. Refactor only where a P0/P1 finding or a new requirement forces it, and explain why in the commit message.
4. Production-grade by default: migrations (reversible), form requests for validation, policies for authorization, services/actions for business logic, jobs for slow work, events for side effects, feature + unit tests for every new path.
5. Secrets: never in code or logs. Encrypted at rest when stored in DB (`encrypted` cast). Admin UI masks secrets and allows rotation without revealing the old value; audit log records "secret rotated", never the value.
6. Stop at every gate (G0, G1, G2). Produce the gate report and wait for human approval.
7. Language: all farmer-facing strings in Swahili and English via Laravel lang files (`lang/sw`, `lang/en`), Swahili default. Code, comments, commits in English.
8. Public copy stays vendor-neutral. No AI model, vendor or stack names in any farmer-facing or marketing text.
9. Regulatory wording: Mkulima Verify output is "suspected counterfeit" (Kiswahili: "inashukiwa kuwa bandia"), never a legal finding. Never display "Government Verified" or imply regulator endorsement.

Known stack (verified in R0 on 2026-12-21; this list replaces the original one):

* Backend: Laravel 13, PHP 8.4, **PostgreSQL 16 only** (not MySQL). Cache, queue and session use the `database` driver. Redis is optional and not in use.
* Queue: `database` driver with a Supervisor worker (`deploy/supervisor`). No scheduled tasks are registered in Laravel; cron runs backups, weather caching and monitors (`deploy/cron`).
* Public web: Blade with some Livewire
* Admin: **Filament 5 at `/admin`**, served by Laravel. The React app in `admin-dashboard/` is legacy and is not served. See ADR-001 and question 1 in `docs/gates/G0.md` before following §2.4.
* Mobile: Flutter app `mkulima_app` (Android and web; there is no `ios/` folder)
* Hosting: one Ubuntu VPS with Nginx. The production domain is mkulimaforum.com.
* Local repo: `~/Desktop/mkulima-forum`
* Agent instructions: `AGENTS.md` (there is no `CLAUDE.md`). Its "Do not undo these" list applies to every phase.
* SMS contract: `App\Contracts\SmsProvider` (this file calls it `SmsProviderInterface`)
* Roles: `App\Support\Roles` (`superadmin`, `admin`, `moderator`, `agronomist`, `veterinary`, `agrodealer`, `seller`, `buyer`, `farmer`, `driver`, `logistics`, `warehouse`)
* `ai_usage` is the existing table `ai_usage_logs`.
* Auth policy: email + password is primary and must be production-ready; phone + OTP sits behind `SmsProvider` and must not block launch; one account per person (user ID, email, verified email, phone, verified phone; no duplicates).

## 1. Phase R0 — Audit + foundations (weeks 1–2)

### 1.1 Repository audit

Scan the whole codebase (backend, admin SPA, Flutter app, config, CI, deployment scripts). Produce `docs/audit/R0_AUDIT_REPORT.md` with:

* Inventory: modules, routes (web/api), models + tables, jobs, scheduled tasks, external integrations, env keys used, test coverage by module.
* Findings triaged:
   * P0 blocks launch (security holes, data loss, broken auth, secrets in repo, failing migrations) → fix in place now, with tests.
   * P1 must be fixed before public launch → fix in place now, with tests.
   * P2 right after launch → write as proposed patch in `docs/audit/patches/P2-*.md`.
   * P3 future → proposed patch, same folder.
* For each finding: file:line, evidence, impact, fix applied or proposed, test added.
* Overlap map between the existing platform and the blueprint services (Doctor, Expert, Shop, Verify, Weather, Market, Machinery, Finance, Academy): exists / partial / missing.
* Answer these open questions from the code: Is any payment aggregator already integrated? Is there any existing WhatsApp/SMS integration? Does the TAHA "Mkulima Super App" (React PWA) live in this repo? Is there any existing FAYDA (fayda.si) integration, API client or shared data?

### 1.2 Architecture decision records

Write ADRs in `docs/adr/` (one file each, context / decision / consequences / alternatives):

* ADR-001 Modular monolith: domain modules under `app/Domain/{Identity,Farm,Advisory,Knowledge,Commerce,Verify,Messaging,Notifications}` (adapt to existing structure if one exists; don't move working code just for symmetry).
* ADR-002 Conversation engine: channel adapters → normalised `InboundMessage` → intent router → flow or advisory agent → `OutboundMessage` → adapter.
* ADR-003 Provider interfaces: `AdvisoryModelInterface`, `ImageDiagnosisInterface`, `EmbeddingInterface`, `PaymentGatewayInterface`, `SmsProviderInterface` (exists or create), `WhatsAppGatewayInterface`, `WeatherProviderInterface`. Bind in a service provider driven by config; each has a `Fake*` implementation for tests only (never bound in production; boot check fails if a fake is bound when `APP_ENV=production`).
* ADR-004 Data protection: PII minimisation before any external AI call; master data in primary DB; consent per purpose.
* ADR-005 Search/retrieval for the knowledge base: start with MySQL full-text + a vector column or a small vector store; document the choice and the swap path.

### 1.3 Foundations (build in R0)

* `channel_identities`, `consents`, `audit_logs` (if absent), `ai_usage` migrations + models + factories.
* Account linking service: WhatsApp number → existing user only after OTP or in-app confirmation; otherwise create a lightweight farmer profile flagged `unverified_email`.
* Health check endpoint `/health` (DB, queue, cache, each configured provider: "ok / not configured / failing").
* Structured logging with request ID and channel; PII redaction processor for logs.
* CI: run tests + static analysis (Larastan level as high as the codebase allows without mass rewrites) + `flutter analyze` + `flutter test`.

### Gate G0 report — `docs/gates/G0.md`

Audit summary, P0/P1 fixed list with test evidence, ADRs, proposed R1 schema diff, risks, and a revised week-by-week plan for R1/R2 based on what already exists. Stop.

## 2. Phase R1 — Mkulima Doctor + Expert (weeks 3–7)

### 2.1 Data model (adapt names to existing conventions)

* `farms` (user_id, name, region, district, ward, geo_point nullable, size_acres, organization_id nullable)
* `farm_plots`, `crop_cycles` (crop_id, variety, planted_on, expected_harvest_on, stage)
* `farm_events` (type: spray/fertilize/irrigate/harvest/other, product_id nullable, quantity, unit, occurred_on)
* `crops` (name_sw, name_en, local_names json)
* `diagnosis_requests` (user_id, farm_id, crop_cycle_id, channel, symptoms_text, status: received/processing/answered/escalated/reviewed/closed)
* `diagnosis_images` (path on private disk, sha256, exif stripped)
* `diagnosis_results` (label, confidence, model_version, prompt_version, kb_refs json, treatment_plan json, safety_flags json)
* `agronomist_reviews` (reviewer_id, decision: approve/edit/reject, notes, edited_plan json)
* `kb_articles` (crop_id, topic, language, body, status: draft/in_review/published/retired, reviewed_by, reviewed_at, source)
* `kb_chunks` (article_id, content, embedding)
* `approved_products` (name, regulator: TPHPA/TOSCI/TFRA, registration_no, active_ingredient, formulation, crops json, dose json, pre_harvest_interval_days, valid_until, source_url)
* `conversations`, `messages` (direction, channel, type: text/image/audio/interactive, payload json, external_id, delivered_at, read_at)
* `escalations` (reason, assigned_to, sla_due_at, resolved_at)

### 2.2 Conversation engine

* `app/Domain/Messaging`: `ChannelAdapter` contract; `WhatsAppAdapter` (webhook verify, signature check, idempotency on `external_id`, media download to private storage via queued job), `AppChatAdapter` (Flutter API), `WebChatAdapter` optional.
* Intent router: deterministic flows first (register, link account, my farm, new diagnosis, talk to agronomist, menu, language switch, stop/opt-out); free text falls to the advisory agent.
* Domain lock: a classifier step rejects off-topic requests with a short Swahili reply + menu. Log the rejection category, not the content.
* Voice notes: transcribe via a provider behind `SpeechToTextInterface`; if not configured, reply asking for text or photo (no silent failure).
* Rate limits per channel identity; abuse flagging.
* 24-hour service window awareness: outbound outside the window only via approved templates.

### 2.3 Advisory pipeline (job chain)

1. Strip PII (names, phone numbers, exact GPS → ward) before any external call.
2. Image diagnosis → candidate labels with confidence.
3. Retrieve KB chunks for crop + candidate labels.
4. Generate answer only from retrieved sources; if no source, say so and offer escalation.
5. Safety layer (deterministic code, not the model):
   * Any product mentioned must resolve to `approved_products` for that crop; otherwise remove it and flag.
   * Dose and pre-harvest interval are inserted from `approved_products`, never from model text.
   * Escalate if confidence < `config('advisory.confidence_threshold')` (default 0.75), any pesticide/herbicide recommendation while `advisory.mandatory_chemical_review` is true (default true for first 60 days), livestock topics, suspected notifiable pests, or keywords for poisoning/crop loss (poisoning → immediate referral template, no advice).
6. Store `diagnosis_results` with model/prompt versions and KB refs; record `ai_usage` (tokens, cost in TZS, latency, channel).
7. Send reply; schedule day-7 follow-up ("Did the treatment work?") → outcome stored for evaluation.

### 2.4 Agronomist (Expert) console — React admin

* Review queue sorted by SLA; image viewer; edit treatment plan with product picker limited to `approved_products`; approve/edit/reject; "promote answer to KB draft".
* KB editor with review workflow and bilingual fields.
* Approved-product register CRUD with CSV import and source URL per row.
* RBAC roles: `super_admin`, `ops_admin`, `agronomist_lead`, `agronomist`, `dealer` (R2), `institution_viewer` (Scale). Policies per resource.

### 2.5 Flutter app (`mkulima_app`)

* Farm profile + crop cycles; offline-first with local DB (keep the existing persistence choice if present) and a sync queue with conflict rule "server wins for reviewed data, client wins for farm events with later `occurred_on`".
* Diagnosis flow: photo (compressed client-side to ≤ 300 KB), symptoms, submit; works offline by queueing.
* Advisory inbox; KB articles cached for offline reading.
* Primary design width 360–430 px; ~90% white canvas with agricultural green accents; one icon set; large tap targets; minimal text.

### 2.6 Evaluation harness

* `tests/Evaluation/` + an artisan command `advisory:evaluate` running the labelled case set (target 300 cases, top 10 crops) against the live pipeline in a sandbox config.
* Outputs: diagnosis accuracy, escalation rate, unsafe-treatment count (any product not in register, any dose mismatch, any chemical advice that skipped review), Swahili response rate, median latency, cost per case.

### Gate G1 report — `docs/gates/G1.md`

Evaluation results (unsafe-treatment count must be 0), test coverage, WhatsApp template approval status, PDPC status from the compliance owner, cost per active farmer from `ai_usage`, known issues. Stop.

## 3. Phase R2 — Verified commerce (weeks 8–13)

* Agrodealers: onboarding, KYC fields (TIN, business licence, regulator dealer permits where applicable, location, photos), verification workflow in admin, verification badge, suspension/delisting with reason and audit.
* Dealer catalogue: `dealer_products` linked to `approved_products` where the product is regulated; stock flag; price visible to logged-in farmers only if the dealer opts in, else quote-led.
* FAYDA dealer connector: FAYDA (fayda.si) is a Tanzanian POS / business-management SaaS (inventory, accounting, multi-branch, Lipa Namba reconciliation via Selcom/AzamPay on the dealer's own account) that targets agricultural input stores. Build `DealerSystemConnectorInterface` with `FaydaConnector`, `CsvConnector` and `ManualConnector`; table `dealer_connections` (dealer_id, system, credentials encrypted, status, last_synced_at, last_error).
   * Inbound: product catalogue, stock levels, branch locations, optional prices → `dealer_products` (scheduled sync job + webhook if FAYDA offers one; idempotent upserts keyed on the FAYDA product ID).
   * Outbound: an accepted Mkulima order creates a sales order / pending sale in the dealer's FAYDA account; payment and fulfilment status flow back and drive the Mkulima order state machine.
   * Consent: a farmer's identity is shared with the dealer's FAYDA customer record only for an order the farmer placed.
   * No public FAYDA API is documented as of 2026-12-21: do not invent endpoints. Implement `FaydaConnector` against the agreed contract only; until then it returns a typed "not configured" error and dealers use `CsvConnector` (FAYDA Excel/CSV export → Mkulima import).
* Quotes and orders: from a reviewed treatment plan, "Get quotes" sends a request to verified dealers near the farm (ward → district radius). Order state machine: requested → quoted → accepted → paid → dispatched → delivered → closed | disputed | cancelled. Each transition is an event; notifications via WhatsApp/SMS/app.
* Payments: via `PaymentGatewayInterface` with a licensed aggregator (mobile money: M-Pesa, Airtel Money, Mixx by Yas, HaloPesa). Platform does not hold funds or run a wallet. Webhooks verified, idempotent, reconciled nightly. Commission recorded in `commissions` and invoiced to dealers; EFD/receipt requirements documented for finance.
* Subscriptions: dealer plans (start TZS 30,000/month, configurable), mobile-money billing, grace period, downgrade rules.
* Mkulima Verify: integrate the existing Verify module scope (regulator adapters pluggable; assume no government API exists).
* SMS: outbound alerts and order updates through `SmsProviderInterface` with TCRA-registered sender ID.
* Weather alerts: `WeatherProviderInterface`; ward-level alerts tied to crop stage (e.g. heavy rain before planned spray); opt-in.
* Dashboards: dealer (leads, quotes, orders, conversion, subscription); ops (funnel, SLA, disputes, revenue lines). Clean information hierarchy, no card overload.

### Gate G2 report — `docs/gates/G2.md`

Metrics vs MVP gate (3,000 registered farmers, 40% 30-day return, 300 delivered orders, 0 unsafe-treatment incidents, PDPC registered), contribution per order, dealer retention, open risks, Scale Version proposal. Stop.

## 4. Scale Version (not to be built until G2 is approved)

Reserve schema and interfaces only: `produce_listings`, `buyer_requests`, `machinery_assets`, `bookings`, `credit_profiles`; USSD adapter; public REST API v1 (OAuth 2.1 client credentials + user consent, per-tenant rate limits); MCP server exposing read-mostly tools — `search_knowledge`, `diagnose_crop`, `find_approved_products`, `find_agrodealers`, `get_weather_alerts`, `create_quote_request` (write tool requires explicit user confirmation). FYDA (the embedded payments/credit layer, separate from FAYDA) integration only after FYDA is licensed; `credit_profiles` may later draw on consented FAYDA purchase history.

## 5. Cross-cutting requirements (all phases)

* Security: OWASP ASVS L2 as target; CSRF on web; Sanctum/Passport tokens for API with scopes; webhook signature verification; file uploads to private disk, MIME + size checks, EXIF stripped; signed URLs for media.
* Data protection (Tanzania PDPA 2022): consent capture per purpose with versioned texts in Swahili; data subject export/delete commands; retention policy config; PII redaction before external processors; record of processing activities in `docs/compliance/ROPA.md`; breach-notification runbook.
* Audit trail: every admin action, verification decision, review decision, order transition, secret rotation.
* Observability: structured logs, error tracking, queue depth alarms, provider latency/error metrics, daily cost report from `ai_usage` in TZS.
* Performance for Tanzanian networks: API responses paginated and compressed; images resized server-side; app usable on 3G and on 2 GB RAM Android devices.
* Feature flags for every channel and every service so pilots can be switched per region.
* Testing: feature tests for every endpoint and flow; contract tests for each provider interface against its fake; Flutter widget tests for main flows; the evaluation harness in CI on a nightly schedule.
* Deployment: document the Hostinger deployment as it is; add zero-downtime steps (maintenance mode only for destructive migrations), queue worker supervision, scheduled backups with a tested restore, rollback steps per release.

## 6. Definition of done (every task)

* Code + migration + tests merged on a feature branch with a clear PR description.
* No new P0/P1 introduced (re-run static analysis and tests).
* Swahili and English strings present.
* Docs updated (ADR, README section or runbook as relevant).
* Nothing reported as working that was not run.

## 7. What to ask Lota before proceeding (do not guess)

* Which payment aggregator account is (or will be) available, and sandbox credentials location.
* WhatsApp Business account status and the display name.
* Which AI provider to bind first for `AdvisoryModelInterface` and whether the PDPC cross-border transfer permit is in place.
* FAYDA API/webhook documentation or the agreed integration contract, and a sandbox FAYDA business account for testing.
* Pilot regions and agronomist lead contact for review-queue access.
