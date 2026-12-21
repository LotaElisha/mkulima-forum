<?php

namespace App\Services\Providers;

use App\Contracts\PaymentGatewayInterface;
use App\Exceptions\ProviderNotConfiguredException;

/** Stands in until a real one is agreed. It never pretends to work. */
class UnconfiguredPaymentGateway implements PaymentGatewayInterface
{
    public function name(): string
    {
        return 'payments';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function requestPayment(string $phone, int $amountTzs, string $reference): string
    {
        throw new ProviderNotConfiguredException($this->name());
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return false;
    }
}
