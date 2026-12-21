<?php

namespace Tests\Fakes;

use App\Contracts\AdvisoryModelInterface;
use App\Contracts\TestDouble;
use App\Services\AI\DTO\AIResponse;

class FakeAdvisoryModel implements AdvisoryModelInterface, TestDouble
{
    /** @var array<int, array<string, mixed>> */
    public array $calls = [];

    public function __construct(private readonly string $answer = 'Jibu la majaribio') {}

    public function generate(string $feature, array $messages, array $options = [], ?int $userId = null): AIResponse
    {
        $this->calls[] = compact('feature', 'messages', 'options', 'userId');

        return new AIResponse(text: $this->answer, model: 'fake', provider: 'fake');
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
