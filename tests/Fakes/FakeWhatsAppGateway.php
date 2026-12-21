<?php

namespace Tests\Fakes;

use App\Contracts\TestDouble;
use App\Contracts\WhatsAppGatewayInterface;

class FakeWhatsAppGateway implements TestDouble, WhatsAppGatewayInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $sent = [];

    public function sendText(string $to, string $text): string
    {
        $this->sent[] = compact('to', 'text');

        return 'fake-'.count($this->sent);
    }

    public function sendTemplate(string $to, string $template, string $language, array $parameters = []): string
    {
        $this->sent[] = compact('to', 'template', 'language', 'parameters');

        return 'fake-'.count($this->sent);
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
