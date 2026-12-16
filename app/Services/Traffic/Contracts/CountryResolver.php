<?php

namespace App\Services\Traffic\Contracts;

interface CountryResolver
{
    public function isAvailable(): bool;

    public function resolve(string $ip): ?string;

    public function version(): string;
}
