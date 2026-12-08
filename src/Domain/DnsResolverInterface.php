<?php

declare(strict_types=1);

namespace LunvexMail\Domain;

/**
 * Abstraction for bounded read-only DNS record queries (injectable for deterministic testing).
 */
interface DnsResolverInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function queryRecords(string $hostname, int $type): array;
}
