<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\DropLocalPasswordHash;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryLocalPasswordHashes;
use Apacheborys\KeycloakPhpClient\Event\EventOrigin;
use Apacheborys\KeycloakPhpClient\Event\EventOriginKind;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** ADR 0020, TDD-010 §4.0: every app empties its own local hash on any password change, whoever made it. */
final class DropLocalPasswordHashTest extends TestCase
{
    private const string USER = '5d9f44d8-a86e-4028-a237-8fe2e5ecdb44';

    public function testEmptiesTheHashOfTheUserWithThatKeycloakId(): void
    {
        $hashes = new InMemoryLocalPasswordHashes([self::USER]);
        $logger = new InMemoryLogger();

        $listener = new DropLocalPasswordHash($hashes, $logger);
        $listener(self::event(self::USER, EventOriginKind::Admin));

        self::assertSame([self::USER], $hashes->forgotten);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame(['user' => self::USER, 'event' => 'ev-1'], $logger->records[0]['context']);
    }

    public function testAUserTheAppDoesNotKnowIsNotAnError(): void
    {
        $hashes = new InMemoryLocalPasswordHashes([]);
        $logger = new InMemoryLogger();

        $listener = new DropLocalPasswordHash($hashes, $logger);
        $listener(self::event('00000000-0000-4000-8000-000000000001', EventOriginKind::User));

        self::assertSame(['00000000-0000-4000-8000-000000000001'], $hashes->asked);
        self::assertSame([], $logger->records);
    }

    public function testAnEventWithoutAUserIsIgnored(): void
    {
        $hashes = new InMemoryLocalPasswordHashes([]);
        foreach ([null, ''] as $userId) {
            new DropLocalPasswordHash($hashes)(self::event($userId, EventOriginKind::User));
        }

        self::assertSame([], $hashes->asked);
    }

    private static function event(?string $userId, EventOriginKind $kind): UserPasswordChanged
    {
        $origin = new EventOrigin($kind, 'UPDATE_PASSWORD');

        return new UserPasswordChanged('ev-1', 'users', new DateTimeImmutable(), $userId, $origin);
    }
}
