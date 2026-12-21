<?php

namespace App\Contracts;

use App\Exceptions\ProviderNotConfiguredException;

/**
 * The WhatsApp Business API.
 */
interface WhatsAppGatewayInterface extends ExternalProvider
{
    /**
     * Free text. Only inside the 24 hours after the person last wrote.
     *
     * @return string The gateway's message id.
     *
     * @throws ProviderNotConfiguredException
     */
    public function sendText(string $to, string $text): string;

    /**
     * An approved template, for any message outside those 24 hours.
     *
     * @param  array<int, string>  $parameters
     *
     * @throws ProviderNotConfiguredException
     */
    public function sendTemplate(string $to, string $template, string $language, array $parameters = []): string;

    public function verifyWebhook(string $rawBody, array $headers): bool;
}
