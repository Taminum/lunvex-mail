<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use InvalidArgumentException;
use LunvexMail\Address\CollectionRepository;
use LunvexMail\Backup\BackupService;
use PDO;
use PHPUnit\Framework\TestCase;

final class CollectionValidationUnitTest extends TestCase
{
    private function makeRepo(): CollectionRepository
    {
        $nullPdo = new class extends PDO {
            public function __construct()
            {
            }
        };

        return new CollectionRepository($nullPdo);
    }

    public function testValidateAndNormalizeNameTrimsAndAcceptsUtf8(): void
    {
        $repo = $this->makeRepo();
        $res = $repo->validateAndNormalizeName("  Hosting   &   Cloud \t ");

        self::assertSame('Hosting & Cloud', $res['name']);
        self::assertSame('hosting & cloud', $res['normalized']);

        $ru = $repo->validateAndNormalizeName('  Покупки  ');
        self::assertSame('Покупки', $ru['name']);
        self::assertSame('покупки', $ru['normalized']);
    }

    public function testRejectsEmptyControlCharsAndOverlongNames(): void
    {
        $repo = $this->makeRepo();

        foreach (['', '   ', "bad\nname", "bad\x00name", str_repeat('a', CollectionRepository::MAX_NAME_LENGTH + 1)] as $bad) {
            try {
                $repo->validateAndNormalizeName($bad);
                self::fail('Expected InvalidArgumentException for collection name.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBackupManifestV5IncludesPermissionsAndCollectionsBeforeAddresses(): void
    {
        self::assertSame(5, BackupService::CURRENT_MANIFEST_VERSION);
        $tables = BackupService::REQUIRED_DURABLE_TABLES;
        $colPos = array_search('address_collections', $tables, true);
        $addrPos = array_search('mail_addresses', $tables, true);
        $permPos = array_search('owner_domain_permissions', $tables, true);

        self::assertIsInt($colPos);
        self::assertIsInt($addrPos);
        self::assertIsInt($permPos);
        self::assertLessThan($addrPos, $colPos);
    }
}
