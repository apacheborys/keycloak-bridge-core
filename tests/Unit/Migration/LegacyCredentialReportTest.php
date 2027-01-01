<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyReportResult;
use Apacheborys\KeycloakBridgeCore\Migration\Retry;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryMigrationSource;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserCredentialsDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use PHPUnit\Framework\TestCase;
use Throwable;

/** TDD-010 §4.5: a legacy algorithm means the user has not logged in to Keycloak since the export. */
final class LegacyCredentialReportTest extends TestCase
{
    /** @var array<string, list<list<KeycloakUserCredential>|Throwable>> Keycloak id => an answer per call */
    private array $credentials = [];

    /** @var list<GetUserCredentialsDto> */
    private array $asked = [];

    public function testCountsEachMigratedUserByThePasswordAlgorithm(): void
    {
        $source = new InMemoryMigrationSource();
        $users = [
            'a' => self::password('argon2'),
            'b' => self::password('php-bcrypt'),
            'c' => self::password('pbkdf2-sha512'),
            'd' => self::password('symfony-message-digest'),
            'e' => [self::credential('otp', null)],
            'f' => new KeycloakNotFoundException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 404)),
            'g' => new KeycloakException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 403)),
            'h' => [self::credential('password', null)],
        ];
        $i = 0;
        foreach ($users as $key => $answer) {
            $id = sprintf('00000000-0000-4000-8000-%012d', ++$i);
            $source->add($key, keycloakId: $id);
            $this->credentials[$id] = [$answer];
        }
        $source->add('not-a-uuid', keycloakId: 'legacy-id');
        $source->add('pending');
        $legacy = [];

        $onLegacy = static function (string $key, string $id, string $algorithm) use (&$legacy): void {
            $legacy[] = [$key, $algorithm];
        };

        $result = $this->report($source)->run(LocalUser::class, 3, $onLegacy);

        self::assertEquals(
            new LegacyReportResult(
                users: 9,
                done: 3,
                legacy: 2,
                withoutPassword: 1,
                missing: 2,
                failed: 1,
                byAlgorithm: [
                    '(unknown)' => 1,
                    'argon2' => 1,
                    'pbkdf2-sha512' => 1,
                    'php-bcrypt' => 1,
                    'symfony-message-digest' => 1,
                ],
            ),
            $result,
        );
        self::assertSame(
            ['(unknown)', 'argon2', 'pbkdf2-sha512', 'php-bcrypt', 'symfony-message-digest'],
            array_keys($result->byAlgorithm),
            'sorted by algorithm',
        );
        self::assertSame([['b', 'php-bcrypt'], ['d', 'symfony-message-digest']], $legacy);
        self::assertFalse($result->isDone());
        self::assertSame('users', $this->asked[0]->getRealm());
        self::assertSame('00000000-0000-4000-8000-000000000001', $this->asked[0]->getUserId()->toString());
        self::assertSame(
            [['migrated', null, 3], ['migrated', 'c', 3], ['migrated', 'f', 3], ['migrated', 'not-a-uuid', 3]],
            $source->reads,
        );
    }

    public function testATransientErrorIsRetried(): void
    {
        $source = new InMemoryMigrationSource();
        $source->add('a', keycloakId: '00000000-0000-4000-8000-000000000001');
        $this->credentials['00000000-0000-4000-8000-000000000001'] = [
            new KeycloakServerException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 503)),
            self::password('argon2'),
        ];

        $result = $this->report($source)->run(LocalUser::class);

        self::assertSame(1, $result->done);
        self::assertTrue($result->isDone());
        self::assertCount(2, $this->asked);
        self::assertSame([['migrated', null, 100]], $source->reads, 'a batch of 100 by default');
    }

    public function testDoneMeansNoLegacyHashAndNoFailure(): void
    {
        self::assertTrue(new LegacyReportResult(users: 2, done: 1, withoutPassword: 1, missing: 0)->isDone());
        self::assertFalse(new LegacyReportResult(legacy: 1)->isDone());
        self::assertSame(
            ['users' => 0, 'done' => 0, 'legacy' => 0, 'without_password' => 0, 'missing' => 0, 'failed' => 0],
            new LegacyReportResult()->toCounts(),
        );
        self::assertSame([], new LegacyReportResult()->byAlgorithm);
        self::assertFalse(new LegacyReportResult(failed: 1)->isDone());
        self::assertSame(
            ['users' => 6, 'done' => 1, 'legacy' => 2, 'without_password' => 3, 'missing' => 4, 'failed' => 5],
            new LegacyReportResult(6, 1, 2, 3, 4, 5)->toCounts(),
        );
    }

    public function testTheLegacyIdsAreThoseOfTheProvider(): void
    {
        self::assertSame(
            [
                'php-argon2',
                'php-bcrypt',
                'symfony-message-digest',
                'symfony-pbkdf2',
                'md5',
                'argon',
                'argon2i',
                'argon2id',
                'bcrypt',
            ],
            LegacyCredentialReport::LEGACY_ALGORITHMS,
        );
    }

    private function report(InMemoryMigrationSource $source): LegacyCredentialReport
    {
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUserCredentials')->willReturnCallback(function (GetUserCredentialsDto $dto): array {
            $this->asked[] = $dto;
            $answer = array_shift($this->credentials[$dto->getUserId()->toString()]) ?? [];
            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer;
        });

        return new LegacyCredentialReport(
            $keycloak,
            $source,
            static fn(string $className): string => 'users',
            new Retry(3, 0, 0, static function (): void {}),
        );
    }

    /**
     * @return list<KeycloakUserCredential>
     */
    private static function password(string $algorithm): array
    {
        return [self::credential('otp', null), self::credential('password', $algorithm)];
    }

    private static function credential(string $type, ?string $algorithm): KeycloakUserCredential
    {
        return KeycloakUserCredential::fromArray([
            'id' => 'c-' . $type,
            'type' => $type,
            'credentialData' => json_encode(
                $algorithm === null ? [] : ['algorithm' => $algorithm],
                JSON_THROW_ON_ERROR,
            ),
        ]);
    }
}
