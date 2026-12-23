<?php

namespace App\Services\Providers;

use App\Contracts\WhatsAppGatewayInterface;
use App\Exceptions\ProviderNotConfiguredException;

/** Stands in until a real one is agreed. It never pretends to work. */
class UnconfiguredWhatsAppGateway implements WhatsAppGatewayInterface
{
    public function name(): string
    {
        return 'whatsapp';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function sendText(string $to, string $text): string
    {
        throw new ProviderNotConfiguredException($this->name());
    }

    public function sendTemplate(string $to, string $template, string $language, array $parameters = []): string
    {
        throw new ProviderNotConfiguredException($this->name());
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return false;
    }
}
