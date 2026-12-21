<?php

namespace App\Services\System;

use App\Contracts\AdvisoryModelInterface;
use App\Contracts\EmbeddingInterface;
use App\Contracts\ExternalProvider;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\WeatherProviderInterface;
use App\Contracts\WhatsAppGatewayInterface;
use App\Services\SmsService;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Public, so it answers with words from a fixed list: no vendor, host, version
 * or error text. The reason for a failure goes to the log.
 */
class HealthCheck
{
    public const OK = 'ok';

    public const NOT_CONFIGURED = 'not configured';

    public const FAILING = 'failing';

    /** A job due longer ago than this means no worker is taking them. */
    private const QUEUE_STALL_MINUTES = 10;

    private const PROVIDERS = [
        AdvisoryModelInterface::class,
        EmbeddingInterface::class,
        PaymentGatewayInterface::class,
        WhatsAppGatewayInterface::class,
        WeatherProviderInterface::class,
    ];

    public function __construct(private readonly ProviderHealth $history) {}

    /** @return array{status: string, checks: array<string, string>, providers: array<string, string>} */
    public function run(): array
    {
        $checks = [
            'database' => $this->attempt('database', fn () => DB::select('select 1') !== []),
            'cache' => $this->attempt('cache', $this->cacheWorks(...)),
            'queue' => $this->attempt('queue', $this->queueMoves(...)),
        ];

        $providers = ['sms' => $this->provider('sms', fn () => app(SmsService::class)->isConfigured())];
        foreach (self::PROVIDERS as $contract) {
            try {
                /** @var ExternalProvider $provider */
                $provider = app($contract);
                $providers[$provider->name()] = $this->provider($provider->name(), $provider->isConfigured(...));
            } catch (Throwable $e) {
                Log::error('Health check could not build a provider', ['contract' => $contract, 'exception' => $e]);
                $providers[class_basename($contract)] = self::FAILING;
            }
        }

        return [
            'status' => in_array(self::FAILING, $checks, true) ? self::FAILING : self::OK,
            'checks' => $checks,
            'providers' => $providers,
        ];
    }

    private function attempt(string $name, Closure $check): string
    {
        try {
            return $check() ? self::OK : self::FAILING;
        } catch (Throwable $e) {
            try {
                Log::error("Health check failed: {$name}", ['exception' => $e]);
            } catch (Throwable) {
                // A full disk must not turn the health answer into a 500.
            }

            return self::FAILING;
        }
    }

    /** "ok" means configured, and the last real call, if there was one, worked. */
    private function provider(string $name, Closure $configured): string
    {
        return $this->attempt($name, function () use ($name, $configured) {
            if (! $configured()) {
                return true;
            }

            return $this->history->last($name)['ok'] ?? true;
        }) === self::FAILING ? self::FAILING : ($this->isConfigured($configured) ? self::OK : self::NOT_CONFIGURED);
    }

    private function isConfigured(Closure $configured): bool
    {
        try {
            return (bool) $configured();
        } catch (Throwable) {
            return false;
        }
    }

    private function cacheWorks(): bool
    {
        $key = 'health:'.Str::random(12);
        Cache::put($key, 'ok', 10);

        return Cache::pull($key) === 'ok';
    }

    private function queueMoves(): bool
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'database') {
            return Queue::size() >= 0;
        }

        return ! DB::table(config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->where('available_at', '<', now()->subMinutes(self::QUEUE_STALL_MINUTES)->getTimestamp())
            ->exists();
    }
}
