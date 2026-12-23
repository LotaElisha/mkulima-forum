<?php

namespace App\Services\AI;

use App\Exceptions\ProviderNotConfiguredException;
use App\Models\AiFeatureRoute;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\Contracts\AIProviderInterface;
use App\Services\AI\DTO\AIResponse;
use App\Services\AI\Providers\GeminiProvider;
use App\Services\AI\Providers\OpenAIProvider;
use App\Services\AI\Secrets\SecretManagerServiceInterface;
use App\Services\System\ProviderHealth;
use App\Support\PiiRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AIService
{
    /** Provider types with a real adapter. */
    public const SUPPORTED_TYPES = ['gemini', 'openai'];

    protected SecretManagerServiceInterface $secretManager;

    public function __construct(SecretManagerServiceInterface $secretManager)
    {
        $this->secretManager = $secretManager;
    }

    /**
     * Farmers type phone numbers and addresses into questions. None of that
     * helps answer them, so it does not leave the platform (ADR-004).
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function withoutPii(array $messages): array
    {
        return array_map(function (array $message) {
            if (is_string($message['content'] ?? null)) {
                $message['content'] = PiiRedactor::text($message['content']);
            }

            return $message;
        }, $messages);
    }

    /**
     * Generate text using feature routing or default AI provider.
     */
    public function generateText(string $featureKey, array $messages, array $options = [], ?int $userId = null): AIResponse
    {
        $startTime = microtime(true);
        $provider = $this->getProviderForFeature($featureKey);

        try {
            $response = $provider->generateText($this->withoutPii($messages), $options);
            $this->logUsage($provider, $featureKey, $response, $userId, 'success');

            return $response;
        } catch (\Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startTime) * 1000);
            $this->logError($provider, $featureKey, $e->getMessage(), $latencyMs, $userId);
            throw $e;
        }
    }

    /**
     * Generate structured JSON output using feature routing or default AI provider.
     */
    public function generateStructuredData(string $featureKey, array $messages, array $schema = [], array $options = [], ?int $userId = null): AIResponse
    {
        $startTime = microtime(true);
        $provider = $this->getProviderForFeature($featureKey);

        try {
            $response = $provider->generateStructuredData($this->withoutPii($messages), $schema, $options);
            $this->logUsage($provider, $featureKey, $response, $userId, 'success');

            return $response;
        } catch (\Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startTime) * 1000);
            $this->logError($provider, $featureKey, $e->getMessage(), $latencyMs, $userId);
            throw $e;
        }
    }

    /**
     * Analyze image using feature routing or default AI provider.
     */
    public function analyzeImage(string $featureKey, string $imagePath, string $prompt, array $options = [], ?int $userId = null): AIResponse
    {
        $startTime = microtime(true);
        $provider = $this->getProviderForFeature($featureKey);

        try {
            $response = $provider->analyzeImage($imagePath, PiiRedactor::text($prompt), $options);
            $this->logUsage($provider, $featureKey, $response, $userId, 'success');

            return $response;
        } catch (\Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startTime) * 1000);
            $this->logError($provider, $featureKey, $e->getMessage(), $latencyMs, $userId);
            throw $e;
        }
    }

    /**
     * Resolve provider for a specific feature key, falling back to default provider or env config.
     */
    public function getProviderForFeature(string $featureKey, int $tenantId = 1): AIProviderInterface
    {
        $cacheKey = "ai_feature_route_{$tenantId}_{$featureKey}";

        $providerId = Cache::remember($cacheKey, 300, function () use ($featureKey) {
            $route = AiFeatureRoute::where('feature_key', $featureKey)
                ->where('is_active', true)
                ->first();

            return $route?->ai_provider_id;
        });

        if ($providerId) {
            $providerModel = $this->getProviderModelById($providerId);
            if ($providerModel && $providerModel->status === 'active') {
                return $this->createProviderAdapter($providerModel);
            }
        }

        return $this->getDefaultProvider($tenantId);
    }

    /**
     * The key generateText would actually send. An active database provider
     * wins over the environment, matching getDefaultProvider().
     */
    public function configuredApiKey(): string
    {
        try {
            $providerId = AiProvider::withoutGlobalScopes()
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->value('id');

            if ($providerId) {
                return trim((string) ($this->secretManager->getSecret($providerId) ?? ''));
            }
        } catch (\Throwable) {
            // Provider storage is unavailable. Fall through to the env key.
        }

        return trim((string) config('services.gemini.api_key', ''));
    }

    /**
     * Get the default AI provider, or fallback to env Gemini provider.
     */
    public function getDefaultProvider(int $tenantId = 1): AIProviderInterface
    {
        $cacheKey = "ai_default_provider_{$tenantId}";

        $providerId = Cache::remember($cacheKey, 300, function () {
            return AiProvider::withoutGlobalScopes()
                ->where('status', 'active')
                ->where('is_default', true)
                ->value('id');
        });

        if ($providerId) {
            $providerModel = $this->getProviderModelById($providerId);
            if ($providerModel && $providerModel->status === 'active') {
                return $this->createProviderAdapter($providerModel);
            }
        }

        // Fallback to active DB provider if non-default exists
        $fallbackProvider = AiProvider::withoutGlobalScopes()
            ->where('status', 'active')
            ->first();

        if ($fallbackProvider) {
            return $this->createProviderAdapter($fallbackProvider);
        }

        // Environment variable fallback for backward compatibility
        return $this->createEnvFallbackProvider();
    }

    /**
     * Instantiate AIProviderInterface adapter for a given AiProvider Eloquent model.
     */
    public function createProviderAdapter(AiProvider $providerModel): AIProviderInterface
    {
        $apiKey = $this->secretManager->getSecret($providerModel->id) ?? '';

        $config = [
            'api_key' => $apiKey,
            'model' => $providerModel->model,
            'base_url' => $providerModel->base_url,
            'temperature' => $providerModel->temperature ?? 0.7,
            'max_tokens' => $providerModel->max_tokens ?? 2048,
            'timeout' => $providerModel->timeout ?? 30,
            'organization_id' => $providerModel->organization_id,
            'project_id' => $providerModel->project_id,
        ];

        return match ($providerModel->provider_type) {
            'gemini' => new GeminiProvider($config),
            'openai' => new OpenAIProvider($config),
            // This used to fall through to the Gemini adapter, which sent
            // another vendor's key to Google and reported the wrong error.
            default => throw new ProviderNotConfiguredException('ai', "No adapter for provider type [{$providerModel->provider_type}]."),
        };
    }

    /**
     * Create fallback provider using .env configuration.
     */
    protected function createEnvFallbackProvider(): AIProviderInterface
    {
        return new GeminiProvider([
            'api_key' => config('services.gemini.api_key', ''),
            'model' => config('services.gemini.model', 'gemini-2.0-flash'),
            'temperature' => 0.7,
            'max_tokens' => 2048,
            'timeout' => 30,
        ]);
    }

    /**
     * Fetch AiProvider model by ID with caching.
     */
    protected function getProviderModelById(int $id): ?AiProvider
    {
        return Cache::remember("ai_provider_model_{$id}", 300, function () use ($id) {
            return AiProvider::withoutGlobalScopes()->find($id);
        });
    }

    /**
     * Clear all cached AI provider resolutions.
     */
    public function clearCache(int $tenantId = 1): void
    {
        Cache::forget("ai_default_provider_{$tenantId}");

        $features = ['farmer_chat', 'plant_diagnosis', 'input_label_check', 'agronomist_kb', 'market_analysis', 'document_analysis'];
        foreach ($features as $f) {
            Cache::forget("ai_feature_route_{$tenantId}_{$f}");
        }

        $providers = AiProvider::withoutGlobalScopes()->pluck('id');
        foreach ($providers as $id) {
            Cache::forget("ai_provider_model_{$id}");
        }
    }

    /**
     * Record successful API call in ai_usage_logs.
     */

    /**
     * The tenant this log row belongs to.
     *
     * Both loggers hardcoded `'tenant_id' => 1`. On any installation whose
     * first tenant is not id 1 - and in the test suite, which runs against an
     * empty in-memory database - every insert failed the foreign key and was
     * swallowed by the catch below as
     *
     *   Failed to log AI error usage: FOREIGN KEY constraint failed
     *
     * The effect was that AI failures went unrecorded precisely when
     * something was wrong, which is when the record matters. Falling back to
     * null rather than a guessed id keeps the row insertable if the column is
     * nullable and fails loudly in the log if it is not.
     */
    protected function resolveTenantId(?int $userId): ?int
    {
        if ($userId !== null) {
            $tenantId = User::whereKey($userId)->value('tenant_id');
            if ($tenantId !== null) {
                return (int) $tenantId;
            }
        }

        return Tenant::query()->orderBy('id')->value('id');
    }

    protected function logUsage(AIProviderInterface $providerAdapter, string $feature, AIResponse $response, ?int $userId, string $status): void
    {
        app(ProviderHealth::class)->succeeded('advisory_model');

        $this->writeUsageLog(function () use ($providerAdapter, $feature, $response, $userId) {
            AiUsageLog::create([
                'tenant_id' => $this->resolveTenantId($userId),
                'user_id' => $userId,
                'feature' => $feature,
                'provider_type' => $providerAdapter->getProviderType(),
                'model' => $response->model,
                'prompt_tokens' => $response->promptTokens,
                'completion_tokens' => $response->completionTokens,
                'total_tokens' => $response->totalTokens,
                'latency_ms' => $response->latencyMs,
                'status' => 'success',
                'channel' => Context::get('channel'),
            ]);
        }, 'Failed to log AI usage: ');
    }

    /**
     * Record failed API call in ai_usage_logs.
     */
    protected function logError(AIProviderInterface $providerAdapter, string $feature, string $errorMessage, int $latencyMs, ?int $userId): void
    {
        app(ProviderHealth::class)->failed('advisory_model');

        $this->writeUsageLog(function () use ($providerAdapter, $feature, $errorMessage, $latencyMs, $userId) {
            AiUsageLog::create([
                'tenant_id' => $this->resolveTenantId($userId),
                'user_id' => $userId,
                'feature' => $feature,
                'provider_type' => $providerAdapter->getProviderType(),
                'model' => 'unknown',
                'latency_ms' => $latencyMs,
                'status' => 'error',
                'channel' => Context::get('channel'),
                'error_type' => substr($errorMessage, 0, 250),
            ]);
        }, 'Failed to log AI error usage: ');
    }

    /**
     * Postgres aborts the surrounding transaction when a statement fails.
     * A usage-log insert that has no tenant must not take the request with it,
     * so the write gets its own transaction (a savepoint when one is already open).
     */
    private function writeUsageLog(callable $write, string $prefix): void
    {
        try {
            DB::transaction($write);
        } catch (\Throwable $e) {
            Log::warning($prefix.$e->getMessage());
        }
    }
}
