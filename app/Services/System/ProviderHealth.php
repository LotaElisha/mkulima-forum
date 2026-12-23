<?php

namespace App\Services\System;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Remembers whether the last real call to each outside service worked.
 *
 * The health endpoint reads this and does not call anyone: a public URL that
 * spent AI or SMS credit on every hit would be a way to drain it.
 */
class ProviderHealth
{
    private const REMEMBER_HOURS = 24;

    public function succeeded(string $service): void
    {
        $this->remember($service, true);
    }

    public function failed(string $service): void
    {
        $this->remember($service, false);
    }

    /** @return array{ok: bool, at: string}|null */
    public function last(string $service): ?array
    {
        return Cache::get($this->key($service));
    }

    private function remember(string $service, bool $ok): void
    {
        try {
            Cache::put($this->key($service), ['ok' => $ok, 'at' => now()->toIso8601String()], now()->addHours(self::REMEMBER_HOURS));
        } catch (Throwable) {
            // Bookkeeping must never break the call it is about.
        }
    }

    private function key(string $service): string
    {
        return 'provider-health:'.$service;
    }
}
