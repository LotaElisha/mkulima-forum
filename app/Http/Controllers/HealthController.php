<?php

namespace App\Http\Controllers;

use App\Services\System\HealthCheck;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(HealthCheck $health): JsonResponse
    {
        $result = $health->run();

        return response()
            ->json($result, $result['status'] === HealthCheck::OK ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
