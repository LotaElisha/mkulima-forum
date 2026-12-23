<?php

namespace Database\Factories;

use App\Models\ChannelIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChannelIdentity> */
class ChannelIdentityFactory extends Factory
{
    protected $model = ChannelIdentity::class;

    public function definition(): array
    {
        return [
            'tenant_id' => 1,
            'user_id' => User::factory(),
            'channel' => ChannelIdentity::WHATSAPP,
            'external_id' => '2557'.fake()->unique()->numerify('########'),
            'display_name' => fake()->name(),
            'link_method' => 'new_profile',
            'linked_at' => now(),
        ];
    }
}
