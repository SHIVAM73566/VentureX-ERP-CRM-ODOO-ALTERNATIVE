# VentureX AI Brain and AERO X Integration

Status: implemented in the application code and covered by offline automated
tests; **live third-party provider connectivity has not been asserted in this
environment** because no provider keys were used or printed. See
"Verification status" below for the exact evidence boundary.

## Request flow

```text
User request
  -> HTTP controller / agent action
  -> AiGateway::chat()               app/Services/Ai/AiGateway.php
  -> SuperBrainShield::sanitizePrompt()   secret/PII redaction + injection guard
  -> AiQuotaService / AiRateLimitService  per-user, per-company limits
  -> AiRouter::resolve()             exactly one provider per request
  -> ProviderAdapter                Gemini / NVIDIA / Claude / OpenAI-compatible
  -> usage + cost recording, cache, fallback
  -> audited business action        (AgenticEngine, RAG, domain services)
```

The browser never calls a model provider directly. Provider keys stay in the
server environment and are never returned to the client.

## Components

| Layer | File | Responsibility |
|---|---|---|
| Model router | `app/Services/Ai/AiRouter.php` | Task-based provider selection, company override, health circuit breaker |
| Decision engine | `app/Services/Ai/AiDecisionEngine.php` | Escalates only high-value complex tasks to the premium provider |
| Gateway | `app/Services/Ai/AiGateway.php` | Sanitisation, quota, rate limit, cache, retries, fallback, usage/cost |
| Security shield | `app/Services/Ai/SuperBrainShield.php` | Secret/PII redaction and prompt-injection blocking |
| Provider adapters | `app/Services/Ai/Adapters/*` | Gemini, NVIDIA, Claude, generic OpenAI-compatible |
| Quota / limits | `AiQuotaService`, `AiRateLimitService` | Daily/weekly quota, hourly/daily/monthly request ceilings |
| Usage monitor | `AiUsageMonitor`, `AiUsageService` | Token, latency, cost and provider-health telemetry |
| Agentic engine | `app/Services/Ai/AgenticEngine.php` | Auditable, transactional business rules with rollback |
| RAG | `app/Services/Rag/*` | Tenant-scoped document ingestion, retrieval and ACL checks |
| Local intelligence | `app/Services/Ai/AiLocalIntelligence.php` | Deterministic fallback when no provider is configured |

## Supported providers

Configured in `config/ai.php` and the admin AI settings screen:

- Google Gemini
- NVIDIA (OpenAI-compatible endpoint)
- Anthropic Claude (gated to high-impact complex tasks)
- Any OpenAI-compatible endpoint (for example self-hosted inference)
- Disabled legacy entries remain in configuration but are not used.

Required environment variables are documented in `.env.example`. Keys are
never hardcoded, logged or shipped in release archives.

## Behaviour when a provider fails or is absent

1. Repeated failures mark a provider unhealthy for a bounded window and the
   router skips it.
2. The gateway tries the configured fallback order, one provider per request.
3. If nothing is configured, the gateway raises a clear
   "connect an AI provider in Settings" error instead of pretending to answer.
4. Deterministic local intelligence and database-backed insights remain
   available for non-generative features.

## Human control and safety

- Financial transfers, irreversible data operations, permission changes and
  production-code deployment are not autonomous.
- Agent actions run through transactional execution with rollback on failure
  and are written to audit logs.
- RAG retrieval is tenant-scoped and permission-checked; one tenant's documents
  are never used to answer another tenant's query.
- The verified incident knowledge base in `ai-trainer/` records only resolved
  issues with a root cause, verified fix, regression test and human approver.

## Verification status

Offline automated coverage (PHPUnit):

- `tests/Feature/AiGatewayFeatureTest.php`
- `tests/Feature/AiProviderOnboardingTest.php`
- `tests/Feature/AgenticEngineTest.php`
- `tests/Feature/SuperBrainShieldTest.php`
- `tests/Feature/Phase1AeroXWipeTest.php`
- `tests/Feature/RagPipelineTest.php`
- `tests/Feature/RagAclTest.php`
- `tests/Feature/Phase5VerificationTest.php` (provider health/reset)

Python trainer coverage:

- `ai-trainer/test_venturex_trainer.py` (deterministic self-learning,
  self-healing, incident knowledge and redaction).

Not verified here:

- Live HTTP calls to Gemini, NVIDIA, Claude or any external model.
- Live vector-database connectivity for a hosted RAG backend.

Those require operator-supplied credentials and network access. They are not
claimed as working until the operator configures keys and runs the provider
smoke checks in Settings.
