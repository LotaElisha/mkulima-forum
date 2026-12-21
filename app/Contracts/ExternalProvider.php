<?php

namespace App\Contracts;

/** Anything outside the platform that can be missing, down or swapped (ADR-003). */
interface ExternalProvider
{
    /** Stable internal key for logs and health checks. Not shown to the public. */
    public function name(): string;

    /** Whether every credential needed for a real call is present. */
    public function isConfigured(): bool;
}
