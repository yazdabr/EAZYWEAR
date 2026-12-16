<?php

namespace Tests\Support;

use App\Services\Traffic\Contracts\CountryResolver;

class FakeCountryResolver implements CountryResolver
{
    /**
     * @param  array<string, string>  $map
     */
    public function __construct(
        private readonly array $map = [],
        private readonly bool $available = true
    ) {}

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function resolve(string $ip): ?string
    {
        return $this->map[$ip] ?? null;
    }

    public function version(): string
    {
        return 'fake:'.($this->available ? 'available' : 'unavailable');
    }
}
