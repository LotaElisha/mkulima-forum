<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketPrice;
use App\Models\SmsLog;
use App\Services\SmsService;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmsController extends Controller
{
    public function send(Request $request, SmsService $sms): JsonResponse
    {
        $request->validate([
            'phone' => ['required', 'string'],
            'message' => ['required', 'string', 'max:1600'],
            'type' => ['nullable', 'string', 'in:alert,otp,marketing,advisory'],
        ]);

        if (! $sms->isConfigured()) {
            return response()->json(['message' => 'The SMS gateway is not configured.'], 503);
        }

        $result = $sms->send(
            $request->input('phone'),
            $request->input('message'),
            $request->input('type', 'alert'),
            $request->user()->id
        );

        if (! ($result['success'] ?? false)) {
            return response()->json(['message' => 'The SMS gateway did not accept the message.'], 502);
        }

        return response()->json([
            'message' => 'SMS accepted by the gateway',
            'sms_id' => $result['log_uuid'] ?? null,
        ]);
    }

    public function getHistory(Request $request): JsonResponse
    {
        $user = $request->user();
        $logs = SmsLog::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'messages' => $logs->items(),
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    public function callback(Request $request): JsonResponse
    {
        // Africa's Talking posts id + status, Twilio MessageSid + MessageStatus.
        $messageId = (string) ($request->input('id') ?? $request->input('MessageSid') ?? '');
        $status = strtolower((string) ($request->input('status') ?? $request->input('MessageStatus') ?? ''));

        $state = match ($status) {
            'success', 'delivered' => 'delivered',
            'failed', 'rejected', 'undelivered', 'expired', 'absentsubscriber' => 'failed',
            default => null,
        };

        if ($messageId !== '' && $state) {
            SmsLog::where('message_id', $messageId)->update(['status' => $state]);
        }

        return response()->json([
            'status' => 'received',
        ]);
    }

    public function receive(Request $request): JsonResponse
    {
        // Webhook for receiving SMS
        $request->validate([
            'from' => ['required', 'string'],
            'text' => ['required', 'string'],
            'messageId' => ['nullable', 'string'],
        ]);

        // Process incoming SMS
        $from = $request->input('from');
        $text = strtolower(trim($request->input('text')));

        $response = match (true) {
            str_contains($text, 'bei') => $this->handlePriceQuery($from, $text),
            str_contains($text, 'hali') => $this->handleWeatherQuery($from, $text),
            str_contains($text, 'msaada') => $this->handleHelpQuery($from),
            default => 'Karibu MkulimaForum! Tumia: BEI [bidhaa], HALI [mkoa], au MSAADA',
        };

        return response()->json([
            'message' => $response,
        ]);
    }

    private function handlePriceQuery(string $phone, string $text): string
    {
        // "BEI <commodity>" — answer from real recorded market prices only.
        $parts = preg_split('/\s+/', trim($text));
        $commodity = $parts[1] ?? null;

        if (! $commodity) {
            return 'Tumia: BEI [zao], mfano: BEI mahindi';
        }

        $prices = MarketPrice::where('commodity', 'ilike', "%{$commodity}%")
            ->whereIn('id', function ($sub) {
                $sub->selectRaw('max(id)')->from('market_prices')->groupBy('market');
            })
            ->orderByDesc('price_date')
            ->limit(3)
            ->get();

        if ($prices->isEmpty()) {
            return "Samahani, hatuna bei za '{$commodity}' kwa sasa. "
                .'Angalia app: '.config('app.url');
        }

        $lines = $prices->map(fn ($p) => sprintf(
            '%s: TZS %s/%s (%s)',
            $p->market,
            number_format((float) $p->avg_price),
            $p->unit,
            $p->price_date->format('d/m')
        ))->implode("\n");

        return "Bei za {$prices->first()->commodity}:\n{$lines}\n"
            .'App: '.config('app.url');
    }

    private function handleWeatherQuery(string $phone, string $text): string
    {
        // "HALI [mkoa]" — answer from the real weather service; never fabricate.
        $parts = preg_split('/\s+/', trim($text));
        $location = $parts[1] ?? 'Dar es Salaam';

        $weather = app(WeatherService::class)->getCurrentWeather($location);

        if (($weather['available'] ?? true) === false) {
            return "Samahani, taarifa za hali ya hewa za {$location} hazipatikani kwa sasa.";
        }

        $stale = ($weather['is_stale'] ?? false) ? ' (taarifa za awali)' : '';

        return "Hali ya hewa {$weather['location']}{$stale}:\n"
            ."Joto: {$weather['temperature']}°C\n"
            ."Unyevu: {$weather['humidity']}%\n"
            ."Upepo: {$weather['wind_speed']} m/s\n"
            .ucfirst($weather['description'] ?? '');
    }

    private function handleHelpQuery(string $phone): string
    {
        return "MkulimaForum Msaada:\n"
            ."1. BEI [bidhaa] - Angalia bei\n"
            ."2. HALI - Hali ya hewa\n"
            ."3. MSAADA - Msaada huu\n"
            ."4. PIGA 0714524007\n"
            .'App: '.config('app.url');
    }
}
