<?php

namespace App\Contracts;

use App\Exceptions\ProviderNotConfiguredException;
use App\Services\AI\DTO\AIResponse;

/**
 * Writes advice from sources it is given. It does not decide what is safe: the
 * deterministic safety layer does that afterwards (ADR-002, R1).
 */
interface AdvisoryModelInterface extends ExternalProvider
{
    /**
     * @param  array<int, array{role: string, content: string}>  $messages  No names, numbers or exact places.
     * @param  array<string, mixed>  $options
     *
     * @throws ProviderNotConfiguredException
     */
    public function generate(string $feature, array $messages, array $options = [], ?int $userId = null): AIResponse;
}
