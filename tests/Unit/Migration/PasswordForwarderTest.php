<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\ForwardOutcome;
use Apacheborys\KeycloakBridgeCore\Migration\ForwardRunResult;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\FixedClock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryForwardStore;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/** keycloak-cluster ADR 0020, TDD-010 §4.4: the app forwards its own change; nothing else. */
final class PasswordForwarderTest extends TestCase
{
    private const string KEYCLOAK_ID = '5d9f44d8-a86e-4028-a237-8fe2e5ecdb44';

    private InMemoryForwardStore $store;
    private InMemoryLogger $logger;
    private FixedClock $clock;

    /** @var list<SetUserPasswordDto> */
    private array $sent = [];

    /** @var list<?Throwable> per call: the error, or null to succeed */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryForwardStore();
        $this->logger = new InMemoryLogger();
        $this->clock = new FixedClock();
    }

    public function testAMigratedUsersChangeIsKeptForTheWorker(): void
    {
        $forward = $this->forwarder()->forward(new LocalUser(keycloakId: self::KEYCLOAK_ID), 'New-Secret-1');

        self::assertNotNull($forward);
        self::assertSame([$forward->id => $forward], $this->store->forwards);
        self::assertSame('users', $forward->realm);
        self::assertSame(self::KEYCLOAK_ID, $forward->keycloakId);
        self::assertSame('New-Secret-1', $forward->plainPassword);
        self::assertSame($this->clock->now, $forward->createdAt);
        self::assertSame(0, $forward->attempts);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $forward->id,
            'a random UUID',
        );
        self::assertSame([], $this->sent, 'nothing is sent by the app itself');
    }

    public function testAUserNotYetMigratedForwardsNothing(): void
    {
        foreach ([null, ''] as $keycloakId) {
            self::assertNull($this->forwarder()->forward(new LocalUser(keycloakId: $keycloakId), 'New-Secret-1'));
        }

        self::assertSame([], $this->store->forwards);
    }

    public function testSendSetsThePasswordByIdNotTemporary(): void
    {
        self::assertSame(ForwardOutcome::Sent, $this->forwarder()->send($this->forward()));

        self::assertCount(1, $this->sent);
        self::assertSame('users', $this->sent[0]->getRealm());
        self::assertSame(self::KEYCLOAK_ID, $this->sent[0]->getUserId()->toString());
        self::assertSame('New-Secret-1', $this->sent[0]->getPassword());
        self::assertFalse($this->sent[0]->isTemporary());
    }

    /**
     * @return iterable<string, array{Throwable, ForwardOutcome}>
     */
    public static function outcomeProvider(): iterable
    {
        $c = new KeycloakErrorContext('PUT', 'http://keycloak.test/users');
        yield 'user deleted' => [new KeycloakNotFoundException($c), ForwardOutcome::Gone];
        yield 'password policy' => [self::badRequest(), ForwardOutcome::Rejected];
        yield 'password policy, as the client reports it' => [
            new KeycloakTransportException(new KeycloakErrorContext('PUT', 'http://keycloak.test/users', 400)),
            ForwardOutcome::Rejected,
        ];
        yield '429' => [new KeycloakRateLimitException($c), ForwardOutcome::Failed];
        yield '5xx' => [new KeycloakServerException($c), ForwardOutcome::Failed];
        yield 'lost connection' => [new KeycloakTransportException($c), ForwardOutcome::Failed];
    }

    #[DataProvider('outcomeProvider')]
    public function testSendNamesWhatKeycloakAnswered(Throwable $error, ForwardOutcome $expected): void
    {
        $this->answers = [$error];

        self::assertSame($expected, $this->forwarder()->send($this->forward()));
        self::assertSame(
            $expected === ForwardOutcome::Rejected ? ['warning'] : [],
            array_column($this->logger->records, 'level'),
        );
    }

    public function testARefusalIsLoggedWithoutThePassword(): void
    {
        $this->answers = [self::badRequest()];
        $forward = $this->forward();

        $this->forwarder()->send($forward);

        $record = $this->logger->records[0];
        self::assertSame($forward->id, $record['context']['id']);
        self::assertSame(self::KEYCLOAK_ID, $record['context']['user']);
        self::assertStringNotContainsString('New-Secret-1', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
    }

    public function testAKeycloakIdThatIsNotAUuidIsRejectedWithoutARequest(): void
    {
        $forward = new PasswordForward('f-1', 'users', 'not-a-uuid', 'New-Secret-1', new DateTimeImmutable());

        self::assertSame(ForwardOutcome::Rejected, $this->forwarder()->send($forward));
        self::assertSame([], $this->sent);
        self::assertSame(['id' => 'f-1'], $this->logger->records[0]['context']);
    }

    public function testSendPendingRemovesWhatIsDoneAndCountsTheRest(): void
    {
        $c = new KeycloakErrorContext('PUT', 'http://keycloak.test/users');
        foreach (['a', 'b', 'c', 'd'] as $i => $id) {
            $this->store->add($this->forward($id, keycloakId: self::userId($i)));
        }
        $this->store->add($this->forward('e', attempts: 4));
        $this->answers = [
            null,
            new KeycloakNotFoundException($c),
            self::badRequest(),
            new KeycloakServerException($c),
            new KeycloakServerException($c),
        ];

        $result = $this->forwarder()->sendPending(10);

        self::assertEquals(new ForwardRunResult(sent: 1, gone: 1, rejected: 1, retrying: 1, givenUp: 1), $result);
        self::assertSame(['d'], array_keys($this->store->forwards));
        self::assertSame(1, $this->store->forwards['d']->attempts);
        self::assertSame([10], $this->store->limits);
        self::assertSame(
            ['id' => 'e', 'user' => self::KEYCLOAK_ID, 'attempts' => 5],
            $this->logger->records[count($this->logger->records) - 1]['context'] ?? null,
        );
    }

    public function testTheDefaultLimitIsAHundredAndTheCountsAreForTheStatus(): void
    {
        self::assertSame(
            ['sent' => 0, 'gone' => 0, 'rejected' => 0, 'retrying' => 0, 'given_up' => 0, 'superseded' => 0],
            $this->forwarder()->sendPending()->toCounts(),
        );
        self::assertSame([100], $this->store->limits);
        self::assertSame(5, PasswordForwarder::MAX_ATTEMPTS);
    }

    public function testOnlyTheLatestPasswordOfAUserIsSent(): void
    {
        $old = new PasswordForward('old', 'users', self::KEYCLOAK_ID, 'Old-Secret', new DateTimeImmutable('@100'), 2);
        $new = new PasswordForward('new', 'users', self::KEYCLOAK_ID, 'New-Secret', new DateTimeImmutable('@200'));
        $other = new PasswordForward('other', 'users', self::userId(0), 'Other', new DateTimeImmutable('@50'));
        foreach ([$old, $other, $new] as $f) {
            $this->store->push($f);
        }

        $result = $this->forwarder()->sendPending();

        self::assertSame(1, $result->superseded);
        self::assertSame(2, $result->sent);
        self::assertSame(['Other', 'New-Secret'], $this->sentPasswords());
        self::assertSame([], $this->store->forwards);
    }

    public function testTheSameMomentKeepsTheLaterForward(): void
    {
        $at = new DateTimeImmutable('@100');
        $this->store->push(new PasswordForward('first', 'users', self::KEYCLOAK_ID, 'First', $at));
        $this->store->push(new PasswordForward('second', 'users', self::KEYCLOAK_ID, 'Second', $at));

        $this->forwarder()->sendPending();

        self::assertSame(['Second'], $this->sentPasswords());
    }

    public function testAStoreKeepsOneForwardPerUser(): void
    {
        $forwarder = $this->forwarder();
        $forwarder->forward(new LocalUser(keycloakId: self::KEYCLOAK_ID), 'First');
        $second = $forwarder->forward(new LocalUser(keycloakId: self::KEYCLOAK_ID), 'Second');

        self::assertSame([$second?->id], array_keys($this->store->forwards));
    }

    public function testOneAttemptGivesUpAtTheFirstFailure(): void
    {
        $this->store->add($this->forward('a'));
        $this->answers = [new KeycloakServerException(new KeycloakErrorContext('PUT', 'http://keycloak.test/users'))];

        self::assertSame(1, $this->forwarder(maxAttempts: 1)->sendPending()->givenUp);
        self::assertSame([], $this->store->forwards);
    }

    public function testAtLeastOneAttempt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->forwarder(maxAttempts: 0);
    }

    public function testAForwardNeverShowsItsPassword(): void
    {
        $forward = $this->forward();
        $dump = $forward->__debugInfo();

        self::assertSame('***', $dump['plainPassword']);
        self::assertSame(self::KEYCLOAK_ID, $dump['keycloakId']);
        self::assertSame(['id', 'realm', 'keycloakId', 'plainPassword', 'createdAt', 'attempts'], array_keys($dump));
        self::assertSame([$forward->id, $forward->realm, $forward->createdAt, 0], [
            $dump['id'],
            $dump['realm'],
            $dump['createdAt'],
            $dump['attempts'],
        ]);
    }

    /**
     * @return iterable<string, array{string, string, string, string, int}>
     */
    public static function invalidForwardProvider(): iterable
    {
        yield 'no id' => ['', 'users', self::KEYCLOAK_ID, 'p', 0];
        yield 'no realm' => ['f', '', self::KEYCLOAK_ID, 'p', 0];
        yield 'no Keycloak id' => ['f', 'users', '', 'p', 0];
        yield 'no password' => ['f', 'users', self::KEYCLOAK_ID, '', 0];
        yield 'negative attempts' => ['f', 'users', self::KEYCLOAK_ID, 'p', -1];
    }

    #[DataProvider('invalidForwardProvider')]
    public function testAnIncompleteForwardIsRefused(
        string $id,
        string $realm,
        string $kc,
        string $password,
        int $attempts,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        new PasswordForward($id, $realm, $kc, $password, new DateTimeImmutable(), $attempts);
    }

    private static function badRequest(): KeycloakException
    {
        return new KeycloakException(new KeycloakErrorContext('PUT', 'http://keycloak.test/users', 400));
    }

    private function forward(
        string $id = 'f-1',
        int $attempts = 0,
        string $keycloakId = self::KEYCLOAK_ID,
    ): PasswordForward {
        return new PasswordForward($id, 'users', $keycloakId, 'New-Secret-1', new DateTimeImmutable(), $attempts);
    }

    /**
     * @return list<string>
     */
    private function sentPasswords(): array
    {
        return array_map(static fn(SetUserPasswordDto $d): string => $d->getPassword(), $this->sent);
    }

    private static function userId(int $i): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $i + 1);
    }

    private function forwarder(int $maxAttempts = PasswordForwarder::MAX_ATTEMPTS): PasswordForwarder
    {
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('setPassword')->willReturnCallback(function (SetUserPasswordDto $dto): void {
            $this->sent[] = $dto;
            $error = array_shift($this->answers);
            if ($error !== null) {
                throw $error;
            }
        });

        return new PasswordForwarder(
            $keycloak,
            $this->store,
            static fn(KeycloakUserInterface $u): string => 'users',
            $this->clock,
            $this->logger,
            $maxAttempts,
        );
    }
}
