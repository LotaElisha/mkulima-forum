<?php

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AuditLog> */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    public function definition(): array
    {
        return [
            'auditable_type' => User::class,
            'auditable_id' => User::factory(),
            'event' => 'updated',
            'before' => null,
            'after' => ['status' => 'active'],
            'source' => 'web',
            'occurred_at' => now(),
        ];
    }
}
