<?php

namespace Tests\Fakes;

use App\Contracts\PaymentGatewayInterface;
use App\Contracts\TestDouble;

class FakePaymentGateway implements PaymentGatewayInterface, TestDouble
{
    /** @var array<string, array{phone: string, amount: int}> */
    public array $requests = [];

    public function requestPayment(string $phone, int $amountTzs, string $reference): string
    {
        $this->requests[$reference] = ['phone' => $phone, 'amount' => $amountTzs];

        return 'fake-'.$reference;
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return ($headers['x-fake-signature'] ?? null) === 'valid';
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
