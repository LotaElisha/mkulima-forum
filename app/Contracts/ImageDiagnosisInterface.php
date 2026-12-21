<?php

namespace App\Contracts;

use App\Exceptions\ProviderNotConfiguredException;
use App\Services\AI\DTO\AIResponse;

/**
 * Suggests what a crop photo may show.
 */
interface ImageDiagnosisInterface extends ExternalProvider
{
    /**
     * @param  array<string, mixed>  $options
     *
     * @throws ProviderNotConfiguredException
     */
    public function diagnose(string $imagePath, string $prompt, array $options = [], ?int $userId = null): AIResponse;
}
