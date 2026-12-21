<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Tenant;
use App\Models\WeatherCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WeatherApiTest extends TestCase
{
    use RefreshDatabase;

    protected function fakeOpenWeatherSuccess(mixed $gemini = null): void
    {
        config(['services.weather.use_open_meteo' => false, 'services.openweather.api_key' => 'test-key']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => $gemini ?? Http::response(['error' => 'should not be called'], 403),
            'api.openweathermap.org/data/2.5/weather*' => Http::response([
                'name' => 'Dodoma',
                'coord' => ['lat' => -6.17, 'lon' => 35.74],
                'main' => ['temp' => 27.4, 'feels_like' => 28.1, 'humidity' => 61, 'pressure' => 1013],
                'wind' => ['speed' => 4.2, 'deg' => 120],
                'weather' => [['description' => 'scattered clouds', 'icon' => '03d']],
                'visibility' => 10000,
                'clouds' => ['all' => 40],
                'sys' => ['sunrise' => 1600000000, 'sunset' => 1600040000],
            ], 200),
            'api.openweathermap.org/data/2.5/forecast*' => Http::response([
                'list' => [
                    [
                        'dt' => now()->addDay()->timestamp,
                        'main' => ['temp_min' => 21.0, 'temp_max' => 29.0, 'humidity' => 65],
                        'wind' => ['speed' => 5.0],
                        'weather' => [['description' => 'light rain', 'icon' => '10d']],
                        'pop' => 0.4,
                    ],
                ],
            ], 200),
        ]);
    }

    public function test_current_returns_real_upstream_data(): void
    {
        $this->fakeOpenWeatherSuccess();

        $response = $this->getJson('/api/weather/current?location=Dodoma');

        $response->assertOk()
            ->assertJsonPath('current.location', 'Dodoma')
            ->assertJsonPath('current.temperature', 27.4)
            ->assertJsonPath('current.humidity', 61)
            ->assertJsonPath('is_stale', false)
            ->assertJsonPath('available', true);
    }

    public function test_upstream_failure_serves_stale_cache_flagged(): void
    {
        config(['services.weather.use_open_meteo' => false, 'services.openweather.api_key' => 'test-key']);
        WeatherCache::create([
            'location' => 'Mbeya',
            'lat' => -8.9,
            'lon' => 33.45,
            'current_data' => [
                'location' => 'Mbeya',
                'temperature' => 19.2,
                'humidity' => 80,
                'description' => 'overcast clouds',
            ],
            'expires_at' => now()->subHour(), // expired => stale
        ]);

        Http::fake(['api.openweathermap.org/*' => Http::response(null, 500)]);

        $response = $this->getJson('/api/weather/current?location=Mbeya');

        $response->assertOk()
            ->assertJsonPath('current.temperature', 19.2)
            ->assertJsonPath('current.is_stale', true)
            ->assertJsonPath('is_stale', true);
    }

    public function test_no_data_is_honest_not_fabricated(): void
    {
        config(['services.weather.use_open_meteo' => false, 'services.openweather.api_key' => 'test-key']);
        Http::fake(['api.openweathermap.org/*' => Http::response(null, 500)]);

        $response = $this->getJson('/api/weather/current?location=Kigoma');

        $response->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('current.available', false);

        $this->assertArrayNotHasKey('temperature', $response->json('current'));
    }

    public function test_full_report_bundles_current_forecast_advisory(): void
    {
        $this->fakeOpenWeatherSuccess();

        $response = $this->getJson('/api/weather/report?location=Dodoma');

        $response->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('current.temperature', 27.4)
            ->assertJsonStructure([
                'location', 'available', 'is_stale', 'current',
                'forecast' => [['date', 'temp_min', 'temp_max', 'rain_chance']],
                'advisory' => [['category', 'title', 'message', 'priority']],
            ]);
    }

    public function test_forecast_endpoint_resolves(): void
    {
        $this->fakeOpenWeatherSuccess();

        $this->getJson('/api/weather/forecast?location=Dodoma')
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonCount(1, 'forecast');
    }

    public function test_advisory_endpoint_resolves(): void
    {
        $this->fakeOpenWeatherSuccess();

        $this->getJson('/api/weather/advisory?location=Dodoma')
            ->assertOk()
            ->assertJsonPath('available', true);

        $this->assertNotEmpty($this->getJson('/api/weather/advisory?location=Dodoma')->json('advisory'));
    }

    public function test_the_weather_report_skips_gemini_when_nothing_is_configured(): void
    {
        config(['services.gemini.api_key' => null]);
        $this->fakeOpenWeatherSuccess();
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            if ($event->level === 'error' || str_contains(strtolower($event->message), 'gemini')) {
                $lines[] = $event->level.' '.$event->message;
            }
        });

        $report = $this->getJson('/api/weather/report?location=Dodoma');
        $advisory = $this->getJson('/api/weather/advisory?location=Dodoma');

        $report->assertOk()->assertJsonPath('available', true);
        $this->assertNotEmpty($report->json('advisory'));
        $advisory->assertOk();
        $this->assertNotEmpty($advisory->json('advisory'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
        $this->assertSame([], $lines);
    }

    public function test_an_active_provider_without_a_secret_does_not_call_gemini(): void
    {
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
        config(['services.gemini.api_key' => 'env-key-must-not-be-sent']);
        AiProvider::create([
            'tenant_id' => 1,
            'name' => 'Empty Gemini',
            'provider_type' => 'gemini',
            'model' => 'gemini-2.0-flash',
            'status' => 'active',
            'is_default' => true,
        ]);
        $this->fakeOpenWeatherSuccess();
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            if ($event->level === 'error' || str_contains(strtolower($event->message), 'gemini')) {
                $lines[] = $event->level.' '.$event->message;
            }
        });

        $this->getJson('/api/weather/report?location=Dodoma')
            ->assertOk()
            ->assertJsonPath('available', true);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
        $this->assertSame([], $lines);
    }

    public function test_the_weather_report_calls_gemini_when_a_key_is_configured(): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        $this->fakeOpenWeatherSuccess(Http::response([
            'candidates' => [[
                'content' => ['parts' => [[
                    'text' => '[{"category":"Mtihani","title":"Ushauri wa Gemini","message":"Panda mapema.","priority":"low","icon":"agriculture"}]',
                ]]],
            ]],
        ], 200));

        $this->getJson('/api/weather/report?location=Dodoma')
            ->assertOk()
            ->assertJsonPath('advisory.0.title', 'Ushauri wa Gemini');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com')
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && ! str_contains($request->url(), 'test-key'));
    }
}
