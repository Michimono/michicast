<?php

namespace App\Support;

interface HostAddressResolver
{
    /**
     * Addresses a hostname currently resolves to. IP literals are handled by
     * the caller. An empty list means the name could not be resolved.
     *
     * @return list<string>
     */
    public function addresses(string $host): array;
}
