<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\AuthorizationService;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires d'AuthorizationService : matrice claims/groupes/emails
 * (pur, sans kernel — issue #3, point 4), masquage d'identité.
 */
final class AuthorizationServiceTest extends TestCase
{
    private AuthorizationService $service;

    protected function setUp(): void
    {
        $this->service = new AuthorizationService();
    }

    // ------------------------------------------------------------ isAllowed

    public function testNoListsMeansAnyoneAuthenticated(): void
    {
        // listes vides des deux côtés : pas de contrainte d'appartenance
        self::assertTrue($this->service->isAllowed([], [], 'groups', ['sub' => 'u1']));
    }

    public function testMemberOfAllowedGroup(): void
    {
        $claims = ['sub' => 'u1', 'groups' => ['dev', 'ops']];

        self::assertTrue($this->service->isAllowed(['dev'], [], 'groups', $claims));
        self::assertTrue($this->service->isAllowed(['ops', 'security'], [], 'groups', $claims));
    }

    public function testNotMemberOfAnyGroup(): void
    {
        $claims = ['sub' => 'u1', 'groups' => ['guest']];

        self::assertFalse($this->service->isAllowed(['dev', 'ops'], [], 'groups', $claims));
    }

    public function testEmailFallback(): void
    {
        $claims = ['sub' => 'u1', 'email' => 'alice@example.com'];

        self::assertTrue($this->service->isAllowed([], ['alice@example.com'], 'groups', $claims));
        self::assertFalse($this->service->isAllowed([], ['bob@example.com'], 'groups', $claims));
    }

    public function testGroupsOrEmailsEitherSuffices(): void
    {
        $claims = ['sub' => 'u1', 'groups' => ['guest'], 'email' => 'alice@example.com'];

        // groupe non autorisé mais email autorisé → autorisé
        self::assertTrue($this->service->isAllowed(['dev'], ['alice@example.com'], 'groups', $claims));
        // groupe autorisé, email pas dans la liste → autorisé (OU, pas ET)
        self::assertTrue($this->service->isAllowed(['guest'], ['bob@example.com'], 'groups', $claims));
    }

    public function testCustomGroupClaim(): void
    {
        $claims = ['sub' => 'u1', 'memberOf' => ['admins']];

        self::assertTrue($this->service->isAllowed(['admins'], [], 'memberOf', $claims));
        self::assertFalse($this->service->isAllowed(['admins'], [], 'groups', $claims));
    }

    public function testMissingClaimsAreTreatedAsEmpty(): void
    {
        // claim groups absent, email absent : aucune correspondance
        self::assertFalse($this->service->isAllowed(['dev'], ['alice@example.com'], 'groups', ['sub' => 'u1']));
        // groups d'un type inattendu : liste vide, jamais d'erreur
        self::assertFalse($this->service->isAllowed(['dev'], [], 'groups', ['sub' => 'u1', 'groups' => 'not-an-array']));
    }

    public function testEmailAsList(): void
    {
        $claims = ['sub' => 'u1', 'email' => ['alice@example.com', 'alice@work.example.com']];

        self::assertTrue($this->service->isAllowed([], ['alice@work.example.com'], 'groups', $claims));
    }

    // ------------------------------------------------------------ groupsOf / emailsOf

    public function testGroupsOf(): void
    {
        self::assertSame(['dev', 'ops'], $this->service->groupsOf(['groups' => ['dev', 'ops']]));
        self::assertSame([], $this->service->groupsOf([]));
        self::assertSame([], $this->service->groupsOf(['groups' => 'string']));
        self::assertSame(['dev'], $this->service->groupsOf(['groups' => [' dev ', 'dev', '']]));
    }

    public function testEmailsOf(): void
    {
        self::assertSame(['a@x.com'], $this->service->emailsOf(['email' => 'a@x.com']));
        self::assertSame(['a@x.com', 'b@x.com'], $this->service->emailsOf(['email' => ['a@x.com', 'b@x.com']]));
        self::assertSame([], $this->service->emailsOf([]));
        self::assertSame([], $this->service->emailsOf(['email' => 42]));
    }

    // ------------------------------------------------------------------ mask

    public function testMask(): void
    {
        self::assertSame('…last', AuthorizationService::mask('abcdefgh-last'));
        self::assertSame('…', AuthorizationService::mask('abc'));
        self::assertSame('…', AuthorizationService::mask(''));
    }
}