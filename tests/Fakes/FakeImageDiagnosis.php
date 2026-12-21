<?php

namespace Tests\Fakes;

use App\Contracts\ImageDiagnosisInterface;
use App\Contracts\TestDouble;
use App\Services\AI\DTO\AIResponse;

class FakeImageDiagnosis implements ImageDiagnosisInterface, TestDouble
{
    public function __construct(private readonly array $result = ['label' => 'test', 'confidence' => 0.5]) {}

    public function diagnose(string $imagePath, string $prompt, array $options = [], ?int $userId = null): AIResponse
    {
        return new AIResponse(structuredData: $this->result, model: 'fake', provider: 'fake');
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
