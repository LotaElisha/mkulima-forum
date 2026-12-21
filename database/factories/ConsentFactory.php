<?php

namespace Database\Factories;

use App\Models\Consent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Consent> */
class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'purpose' => Consent::ADVISORY,
            'granted' => true,
            'policy_version' => '2026-01',
            'channel' => 'app',
            'recorded_at' => now(),
        ];
    }
}
