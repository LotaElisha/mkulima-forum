<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IvrLog;
use App\Models\MarketPrice;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IvrController extends Controller
{
    public function handleIncoming(Request $request): JsonResponse
    {
        $request->validate([
            'sessionId' => ['required', 'string'],
            'phoneNumber' => ['required', 'string'],
            'text' => ['nullable', 'string'],
            'isActive' => ['required', 'boolean'],
        ]);

        $sessionId = $request->input('sessionId');
        $phone = $request->input('phoneNumber');
        $input = $request->input('text', '');

        // Log the call
        IvrLog::create([
            'session_id' => $sessionId,
            'phone' => $phone,
            'input' => $input,
            'action' => 'incoming',
        ]);

        // Build IVR response
        $response = $this->buildIvrResponse((string) $sessionId, (string) $input);

        return response()->json($response);
    }

    public function handleCallback(Request $request): JsonResponse
    {
        $request->validate([
            'sessionId' => ['required', 'string'],
            'phoneNumber' => ['required', 'string'],
            'status' => ['required', 'string'],
        ]);

        IvrLog::create([
            'session_id' => $request->input('sessionId'),
            'phone' => $request->input('phoneNumber'),
            'action' => 'callback',
            'status' => $request->input('status'),
        ]);

        return response()->json(['status' => 'ok']);
    }

    private function buildIvrResponse(string $sessionId, string $input): array
    {
        $menu = match ($input) {
            '' => [
                'say' => $this->line('welcome'),
                'play' => null,
                'getDigits' => [
                    'numDigits' => 1,
                    'timeout' => 10,
                    'finishOnKey' => '#',
                ],
            ],
            '1' => $this->sayAndListen($this->spokenPrices()),
            '2' => $this->sayAndListen($this->spokenWeather()),
            '3' => [
                'say' => $this->line('connecting'),
                'play' => null,
                'dial' => [
                    'phoneNumbers' => '+255714524007',
                    'record' => true,
                ],
            ],
            '10', '0' => [
                'say' => $this->line('goodbye'),
                'play' => null,
            ],
            default => [
                'say' => $this->line('invalid'),
                'play' => null,
                'getDigits' => [
                    'numDigits' => 1,
                    'timeout' => 10,
                ],
            ],
        };

        return [
            'sessionId' => $sessionId,
            'action' => $menu,
        ];
    }

    /** Recorded prices only. This used to read out invented ones. */
    private function spokenPrices(): string
    {
        $prices = MarketPrice::query()
            ->whereIn('id', fn ($q) => $q->selectRaw('max(id)')->from('market_prices')->groupBy('commodity'))
            ->where('price_date', '>=', now()->subDays(14)->toDateString())
            ->orderByDesc('price_date')
            ->limit(3)
            ->get();

        if ($prices->isEmpty()) {
            return $this->line('prices_unavailable');
        }

        return $this->line('prices_intro').' '.$prices->map(fn (MarketPrice $p) => $this->line('price_line', [
            'commodity' => $p->commodity,
            'market' => $p->market,
            'price' => number_format((float) $p->avg_price, 0, '', ''),
            'unit' => $p->unit,
            'date' => $p->price_date->format('d/m'),
        ]))->implode(' ');
    }

    private function spokenWeather(): string
    {
        $weather = app(WeatherService::class)->getCurrentWeather('Dar es Salaam');

        if (($weather['available'] ?? true) === false || ($weather['is_stale'] ?? false)) {
            return $this->line('weather_unavailable');
        }

        return $this->line('weather', [
            'location' => $weather['location'],
            'temperature' => round((float) $weather['temperature']),
            'humidity' => round((float) $weather['humidity']),
        ]);
    }

    private function sayAndListen(string $text): array
    {
        return [
            'say' => $text.' '.$this->line('back'),
            'play' => null,
            'getDigits' => ['numDigits' => 2, 'timeout' => 10],
        ];
    }

    /** Always Swahili: the menu has no language choice yet, and callers expect it. */
    private function line(string $key, array $replace = []): string
    {
        return __("ivr.{$key}", $replace, 'sw');
    }
}
