<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use LunvexMail\Config\AppConfig;
use LunvexMail\Domain\DnsDiagnosticService;
use LunvexMail\Domain\DnsResolverInterface;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class DnsDiagnosticServiceUnitTest extends TestCase
{
    private function createFakeDnsPdo(): PDO
    {
        $row = [
            'id' => 1,
            'domain' => 'alt.example.test',
            'dns_last_checked_at' => null,
            'dns_last_status' => null,
            'dns_last_summary_json' => null,
        ];

        $pdo = new class ($row) extends PDO {
            /** @param array<string, mixed> $row */
            public function __construct(public array $row)
            {
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return new class ($this, $query) extends PDOStatement {
                    private ?array $boundParams = null;

                    public function __construct(private $pdoRef, private string $sql)
                    {
                    }

                    public function execute(?array $params = null): bool
                    {
                        $this->boundParams = $params ?? [];
                        if (stripos($this->sql, 'UPDATE mail_domains') !== false) {
                            $this->pdoRef->row['dns_last_checked_at'] = $this->boundParams['checked_at'] ?? null;
                            $this->pdoRef->row['dns_last_status'] = $this->boundParams['status'] ?? null;
                            $this->pdoRef->row['dns_last_summary_json'] = $this->boundParams['summary'] ?? null;
                        }
                        return true;
                    }

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        if (stripos($this->sql, 'SELECT ') !== false) {
                            $id = (int) ($this->boundParams['id'] ?? 0);
                            return $id === 1 ? $this->pdoRef->row : false;
                        }
                        return false;
                    }
                };
            }
        };

        return $pdo;
    }

    private function createConfig(bool $ipv6Enabled): AppConfig
    {
        return AppConfig::fromArray([
            'APP_ENV' => 'testing',
            'APP_SECRET' => str_repeat('s', 64),
            'APP_URL' => 'https://mail.example.test',
            'MAIL_PRIMARY_DOMAIN' => 'example.test',
            'MAIL_HOST' => 'mail.example.test',
            'MAIL_HOST_IPV6_ENABLED' => $ipv6Enabled ? 'true' : 'false',
            'DB_HOST' => '127.0.0.1',
            'DB_NAME' => 'lunvex_test',
            'DB_USER' => 'lunvex_app',
            'DB_PASSWORD' => 'secret',
            'STORAGE_PATH' => sys_get_temp_dir(),
            'BACKUPS_PATH' => sys_get_temp_dir(),
        ]);
    }

    public function testIpv4OnlyHostDoesNotRequireOrRecommendAaaa(): void
    {
        $pdo = $this->createFakeDnsPdo();
        $calls = 0;
        $resolver = new class ($calls) implements DnsResolverInterface {
            public function __construct(private int &$calls)
            {
            }

            public function queryRecords(string $hostname, int $type): array
            {
                $this->calls++;
                if ($hostname === 'alt.example.test' && $type === DNS_MX) {
                    return [['pri' => 10, 'target' => 'mail.example.test']];
                }
                if ($hostname === 'mail.example.test' && $type === DNS_A) {
                    return [['ip' => '203.0.113.10']];
                }
                return [];
            }
        };

        $now = 1765180000;
        $svc = new DnsDiagnosticService($pdo, $this->createConfig(false), $resolver, 5, static function () use (&$now): int {
            return $now;
        });

        $report = $svc->checkDomain(1);
        self::assertSame('ok', $report['status']);
        self::assertFalse($report['rateLimited']);
        self::assertFalse($report['ipv6Enabled']);
        self::assertFalse($report['instructions']['ipv6Recommended']);
        self::assertSame([], $report['errors']);
        self::assertSame([], $report['warnings']);
        self::assertSame(3, $calls);

        // Second check within cooldown uses bounded cache instead of hitting DNS resolver again
        $now += 2;
        $cached = $svc->checkDomain(1);
        self::assertTrue($cached['rateLimited']);
        self::assertSame(3, $cached['retryAfterSeconds']);
        self::assertSame(3, $calls);
    }

    public function testIpv6EnabledHostWarnsWhenAaaaMissingAndErrorsOnWrongMx(): void
    {
        $pdo = $this->createFakeDnsPdo();
        $resolver = new class implements DnsResolverInterface {
            public function queryRecords(string $hostname, int $type): array
            {
                if ($hostname === 'alt.example.test' && $type === DNS_MX) {
                    return [['pri' => 10, 'target' => 'wrong-mx.example.org']];
                }
                if ($hostname === 'mail.example.test' && $type === DNS_A) {
                    return [['ip' => '203.0.113.10']];
                }
                return [];
            }
        };

        $svc = new DnsDiagnosticService($pdo, $this->createConfig(true), $resolver, 0);
        $report = $svc->checkDomain(1);
        self::assertSame('error', $report['status']);
        self::assertTrue($report['instructions']['ipv6Recommended']);
        self::assertNotEmpty($report['errors']);
        self::assertNotEmpty($report['warnings']);
    }
}
