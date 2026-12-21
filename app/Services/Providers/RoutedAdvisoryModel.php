<?php

namespace App\Services\Providers;

use App\Contracts\AdvisoryModelInterface;
use App\Contracts\ImageDiagnosisInterface;
use App\Exceptions\ProviderNotConfiguredException;
use App\Services\AI\AIService;
use App\Services\AI\DTO\AIResponse;

/** Both model contracts, over the provider chosen in the admin panel. */
class RoutedAdvisoryModel implements AdvisoryModelInterface, ImageDiagnosisInterface
{
    public function __construct(private readonly AIService $ai) {}

    public function name(): string
    {
        return 'advisory_model';
    }

    public function isConfigured(): bool
    {
        return $this->ai->configuredApiKey() !== '';
    }

    public function generate(string $feature, array $messages, array $options = [], ?int $userId = null): AIResponse
    {
        $this->ensureConfigured();

        return $this->ai->generateText($feature, $messages, $options, $userId);
    }

    public function diagnose(string $imagePath, string $prompt, array $options = [], ?int $userId = null): AIResponse
    {
        $this->ensureConfigured();

        return $this->ai->analyzeImage('crop_diagnosis', $imagePath, $prompt, $options, $userId);
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new ProviderNotConfiguredException($this->name());
        }
    }
}
