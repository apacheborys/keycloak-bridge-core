<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The loop of the Symfony bundle's EventsReconcileCommand (0.6.0); its tests' cases that are not about options.
 */
final class EventsReconcilerTest extends TestCase
{
    private RecordingDispatcher $dispatcher;

    /** @var list<SearchUsersDto> */
    private array $searches = [];

    public function testDispatchesEveryUserAcrossPages(): void
    {
        $users = [];
        for ($i = 0; $i < 250; ++$i) {
            $users[] = self::user(sprintf('00000000-0000-4000-8000-%012d', $i), 1_700_000_000_000 + $i);
        }

        $result = $this->reconciler($users)->run('demo');

        self::assertSame(250, $result->getReconciled());
        self::assertSame(0, $result->getMissing());
        self::assertFalse($result->areLocalUsersChecked());
        self::assertCount(250, $this->dispatcher->events);
        self::assertInstanceOf(KeycloakUserReconciled::class, $this->dispatcher->events[0]);
        self::assertSame('demo', $this->dispatcher->events[0]->getRealm());
        $last = $this->dispatcher->events[149];
        self::assertInstanceOf(KeycloakUserReconciled::class, $last);
        self::assertSame('00000000-0000-4000-8000-000000000149', $last->getUser()->getKeycloakId());
        $offsets = array_map(static fn(SearchUsersDto $d): mixed => $d->getQueryParameters()['first'], $this->searches);
        self::assertSame([0, 100, 200], $offsets);
        self::assertSame('demo', $this->searches[0]->getRealm());
    }

    public function testAFullLastPageAsksOnceMore(): void
    {
        $users = [];
        for ($i = 0; $i < 100; ++$i) {
            $users[] = self::user(sprintf('00000000-0000-4000-8000-%012d', $i), 1);
        }

        self::assertSame(100, $this->reconciler($users)->run('demo')->getReconciled());
        self::assertCount(2, $this->searches);
    }

    public function testLimitsToUsersCreatedSinceADate(): void
    {
        $result = $this->reconciler([
            self::user('00000000-0000-4000-8000-000000000001', 1_700_000_000_000),
            self::user('00000000-0000-4000-8000-000000000002', 1_800_000_000_000),
            self::user('00000000-0000-4000-8000-000000000003', 1_735_689_600_000),
        ])->run('x', new DateTimeImmutable('2025-01-01T00:00:00Z'));

        self::assertSame(2, $result->getReconciled());
        self::assertCount(2, $this->dispatcher->events);
        self::assertSame('x', $this->searches[0]->getRealm());
    }

    public function testReportsLocalUsersThatKeycloakNoLongerHas(): void
    {
        $present = '00000000-0000-4000-8000-000000000001';
        $skippedByPaging = '00000000-0000-4000-8000-000000000002';
        $gone = '00000000-0000-4000-8000-000000000003';
        $local = new readonly class ([$present, $skippedByPaging, $gone, 'f:ldap:jdoe']) implements
            LocalUserIteratorInterface {
            /** @param list<string> $ids */
            public function __construct(private array $ids) {}

            public function keycloakUserIds(string $realm): iterable
            {
                return $this->ids;
            }
        };

        $result = $this->reconciler(
            [self::user($present, 1)],
            [$skippedByPaging => self::user($skippedByPaging, 1)],
            $local,
        )->run('demo');

        $missing = array_values(array_filter(
            $this->dispatcher->events,
            static fn(object $e): bool => $e instanceof KeycloakUserMissing,
        ));
        self::assertCount(1, $missing);
        self::assertSame($gone, $missing[0]->getUserId());
        self::assertSame('demo', $missing[0]->getRealm());
        self::assertSame(
            [1, 1, true],
            [$result->getReconciled(), $result->getMissing(), $result->areLocalUsersChecked()],
        );
        self::assertSame(['reconciled' => 1, 'missing' => 1], $result->toCounts());
    }

    /**
     * @param list<KeycloakUser> $users
     * @param array<string, KeycloakUser> $byId users found by id although the walk did not list them
     */
    private function reconciler(
        array $users,
        array $byId = [],
        ?LocalUserIteratorInterface $local = null,
    ): EventsReconciler {
        $this->dispatcher = new RecordingDispatcher();
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturnCallback(function (SearchUsersDto $dto) use ($users): array {
            $this->searches[] = $dto;
            $query = $dto->getQueryParameters();

            return array_slice($users, (int) $query['first'], (int) $query['max']);
        });
        $keycloak->method(
            'getUserById',
        )->willReturnCallback(static fn(GetUserByIdDto $dto): KeycloakUser => $byId[$dto->getUserId()->toString()]
            ?? throw new KeycloakNotFoundException(new KeycloakErrorContext('GET', '/users', 404)));

        return new EventsReconciler(
            $keycloak,
            new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($this->dispatcher)),
            $local,
        );
    }

    private static function user(string $id, int $createdMs): KeycloakUser
    {
        return KeycloakUser::fromArray(
            ['id' => $id, 'username' => 'user-' . substr($id, -3), 'createdTimestamp' => $createdMs],
        );
    }
}
