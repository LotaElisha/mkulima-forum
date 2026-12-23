<?php

namespace Database\Factories;

use App\Models\AiUsageLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiUsageLog> */
class AiUsageLogFactory extends Factory
{
    protected $model = AiUsageLog::class;

    public function definition(): array
    {
        return [
            'tenant_id' => 1,
            'user_id' => User::factory(),
            'feature' => 'advisory',
            'provider_type' => 'test',
            'model' => 'test-model',
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
            'latency_ms' => 800,
            'status' => 'success',
            'channel' => 'app',
            'prompt_version' => 'v1',
            'cost_tzs' => 1.25,
        ];
    }
}
