<?php

namespace App\Contracts;

/**
 * Weather for a named place.
 */
interface WeatherProviderInterface extends ExternalProvider
{
    /** @return array<string, mixed> `available` is false when there is no reading. */
    public function current(string $location): array;

    /** @return array<string, mixed> */
    public function forecast(string $location): array;
}
