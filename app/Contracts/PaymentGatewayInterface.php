<?php

namespace App\Contracts;

use App\Exceptions\ProviderNotConfiguredException;

/**
 * A licensed aggregator that collects a payment and settles it to the dealer.
 * The platform never holds the money.
 */
interface PaymentGatewayInterface extends ExternalProvider
{
    /**
     * Ask the payer's phone to approve a payment.
     *
     * @param  int  $amountTzs  Whole shillings.
     * @param  string  $reference  Ours, unique per attempt; a retry reuses it.
     * @return string The gateway's own transaction id.
     *
     * @throws ProviderNotConfiguredException
     */
    public function requestPayment(string $phone, int $amountTzs, string $reference): string;

    /** Whether a webhook really came from the gateway. Checked on the raw body. */
    public function verifyWebhook(string $rawBody, array $headers): bool;
}
