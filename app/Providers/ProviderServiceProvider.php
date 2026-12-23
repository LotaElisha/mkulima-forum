<?php

namespace App\Providers;

use App\Contracts\TestDouble;
use Illuminate\Support\ServiceProvider;
use LogicException;

class ProviderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ((array) config('providers.bindings', []) as $contract => $implementation) {
            $this->app->bind($contract, $implementation);
        }
    }

    /**
     * Production does not start with a fake provider in its configuration, and
     * does not hand one out if something binds it later.
     */
    public function boot(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        foreach ((array) config('providers.bindings', []) as $contract => $implementation) {
            if (is_subclass_of($implementation, TestDouble::class)) {
                $this->refuse($contract, $implementation);
            }
        }

        $this->app->resolving(TestDouble::class, fn (TestDouble $fake) => $this->refuse('a contract', $fake::class));
    }

    private function refuse(string $contract, string $implementation): never
    {
        throw new LogicException("Fake provider [{$implementation}] is bound to [{$contract}] in production.");
    }
}
