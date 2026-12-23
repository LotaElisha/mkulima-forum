<?php

namespace Tests\Fakes;

use App\Contracts\TestDouble;
use App\Contracts\WeatherProviderInterface;

class FakeWeatherProvider implements TestDouble, WeatherProviderInterface
{
    public function current(string $location): array
    {
        return ['location' => $location, 'available' => true, 'temperature' => 25, 'humidity' => 60];
    }

    public function forecast(string $location): array
    {
        return array_fill(0, 5, ['temperature' => 25]);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }
}
