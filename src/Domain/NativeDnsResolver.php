<?php

declare(strict_types=1);

namespace LunvexMail\Domain;

/**
 * Read-only PHP dns_get_record adapter with bounded socket timeout.
 */
final class NativeDnsResolver implements DnsResolverInterface
{
    public function __construct(private readonly int $timeoutSeconds = 3)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function queryRecords(string $hostname, int $type): array
    {
        $prevTimeout = ini_get('default_socket_timeout');
        @ini_set('default_socket_timeout', (string) max(1, min(5, $this->timeoutSeconds)));
        try {
            $rows = @dns_get_record($hostname, $type);
            return is_array($rows) ? array_values($rows) : [];
        } finally {
            if (is_string($prevTimeout) && $prevTimeout !== '') {
                @ini_set('default_socket_timeout', $prevTimeout);
            }
        }
    }
}
