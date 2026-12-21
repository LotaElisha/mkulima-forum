<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An outside service has no credentials, or no adapter exists for it.
 *
 * Thrown in place of an invented answer. The message is for staff and logs;
 * a farmer sees the translated text of whichever screen caught it.
 */
class ProviderNotConfiguredException extends RuntimeException
{
    public function __construct(public readonly string $service, ?string $message = null)
    {
        parent::__construct($message ?? "The {$service} provider is not configured.");
    }
}
