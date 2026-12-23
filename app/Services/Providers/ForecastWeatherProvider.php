<?php

namespace App\Services\Providers;

use App\Contracts\WeatherProviderInterface;
use App\Services\WeatherService;

class ForecastWeatherProvider implements WeatherProviderInterface
{
    public function __construct(private readonly WeatherService $weather) {}

    public function name(): string
    {
        return 'weather';
    }

    /** The default source needs no key; the alternative does. */
    public function isConfigured(): bool
    {
        return (bool) config('services.weather.use_open_meteo', true)
            || filled(config('services.openweather.api_key'));
    }

    public function current(string $location): array
    {
        return $this->weather->getCurrentWeather($location);
    }

    public function forecast(string $location): array
    {
        return $this->weather->getForecast($location);
    }
}
