<?php

declare(strict_types=1);

namespace LunvexMail\Tests\Unit;

use InvalidArgumentException;
use LunvexMail\Integration\ApiScopes;
use PHPUnit\Framework\TestCase;

final class ApiTokenAndScopesUnitTest extends TestCase
{
    public function testScopeNormalizationPreservesCanonicalOrderAndRejectsEmptyOrUnknown(): void
    {
        $normalized = ApiScopes::normalize(['codes:read', 'addresses:read', 'CODES:READ', 'profile:read']);
        self::assertSame(['profile:read', 'addresses:read', 'codes:read'], $normalized);

        self::assertTrue(ApiScopes::allows($normalized, ApiScopes::CODES_READ));
        self::assertFalse(ApiScopes::allows($normalized, ApiScopes::ADDRESSES_CREATE));
    }

    public function testRejectsEmptyScopeList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiScopes::normalize([]);
    }

    public function testRejectsAdminAndBodyAndMutatingScopes(): void
    {
        foreach (['admin:all', 'messages:html', 'messages:delete', 'messages:mark_read', 'attachments:read'] as $bad) {
            $threw = false;
            try {
                ApiScopes::normalize([$bad]);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            self::assertTrue($threw, "Scope {$bad} must be rejected.");
        }
    }
}
