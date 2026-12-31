<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOutcome;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationProgress;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Migration\Retry;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\FixedClock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\InMemoryJobLock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\FakeKeycloakUsers;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryMigrationSource;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use DateInterval;
use PHPUnit\Framework\TestCase;

/** keycloak-cluster ADR 0019, TDD-010 §4.1: one user at a time, resumable, nothing lost or doubled. */
final class UserMigratorTest extends TestCase
{
    private const string CLASS_NAME = LocalUser::class;

    private InMemoryMigrationSource $source;
    private FakeKeycloakUsers $keycloak;
    private InMemoryJobLock $lock;
    private CacheJobStatusStore $status;
    private FixedClock $clock;
    private InMemoryLogger $logger;

    /** @var list<int> */
    private array $sleeps = [];

    /** @var list<MigrationResult> */
    private array $lines = [];

    protected function setUp(): void
    {
        $this->source = new InMemoryMigrationSource();
        $this->keycloak = new FakeKeycloakUsers();
        $this->lock = new InMemoryJobLock();
        $this->status = new CacheJobStatusStore(new InMemoryCachePool());
        $this->clock = new FixedClock();
        $this->logger = new InMemoryLogger();
    }

    public function testCreatesEachUserWithItsHashAndWritesItsIdBack(): void
    {
        $this->source->add('anna.weber');
        $this->source->add('jonas.keller');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['created' => 2], $report->counts());
        self::assertTrue($report->isClean());
        self::assertSame(['anna.weber', 'jonas.keller'], array_column($this->source->marked, 0));
        foreach ($this->source->marked as [$key, $id]) {
            self::assertSame($key, $this->keycloak->users[$id]['localId']);
            self::assertSame('Secret-' . $key, $this->keycloak->users[$id]['password']?->getPlainPassword());
        }
        self::assertSame(['anna.weber', 'jonas.keller'], $this->keys());
        self::assertSame($this->source->marked[0][1], $this->lines[0]->keycloakId);
        self::assertNull($this->lines[0]->reason);
        self::assertSame([], $this->sleeps);
    }

    public function testAUserWithoutAnExportableHashIsCreatedToSetAPasswordWithTheReason(): void
    {
        $this->source->add('lena.fischer', reason: 'the hasher md5-custom cannot be exported');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(1, $report->count(MigrationOutcome::CreatedPasswordToSet));
        self::assertSame(['findUsersByLocalId', 'createUserWithoutPassword'], $this->keycloak->calls);
        self::assertSame('the hasher md5-custom cannot be exported', $this->lines[0]->reason);
        self::assertCount(1, $this->source->marked);
    }

    public function testRefuseWithoutHashLeavesSuchAUserAloneAndTheRunClean(): void
    {
        $this->source->add('lena.fischer', reason: 'no password');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, refuseWithoutHash: true));

        self::assertSame(['refused' => 1], $report->counts());
        self::assertTrue($report->isClean());
        self::assertSame('no password', $this->lines[0]->reason);
        self::assertSame(['findUsersByLocalId'], $this->keycloak->calls);
        self::assertSame([], $this->source->marked);
    }

    public function testOneKeycloakUserWithTheLocalIdIsLinkedNotCreatedAgain(): void
    {
        $id = $this->keycloak->add('anna.weber');
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['linked' => 1], $report->counts());
        self::assertSame([['anna.weber', $id]], $this->source->marked);
        self::assertSame(['findUsersByLocalId'], $this->keycloak->calls);
    }

    public function testTwoKeycloakUsersWithTheLocalIdAreAConflictAndTheRunGoesOn(): void
    {
        $this->keycloak->add('anna.weber');
        $this->keycloak->add('anna.weber');
        $this->source->add('anna.weber');
        $this->source->add('jonas.keller');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['created' => 1, 'conflict' => 1], $report->counts());
        self::assertFalse($report->isClean());
        self::assertSame(UserMigrator::NOT_UNIQUE, $this->lines[0]->reason);
        self::assertSame([['jonas.keller', $this->lines[1]->keycloakId]], $this->source->marked);
        $warning = $this->logger->records[0];
        self::assertSame('warning', $warning['level']);
        self::assertSame(
            ['key' => 'anna.weber', 'outcome' => 'conflict', 'reason' => UserMigrator::NOT_UNIQUE],
            $warning['context'],
        );
    }

    public function testA409IsAConflictNeverALink(): void
    {
        $this->keycloak->taken['anna.weber'] = true;
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['conflict' => 1], $report->counts());
        self::assertStringStartsWith('Keycloak refused it: ', (string) $this->lines[0]->reason);
        self::assertStringContainsString('409', (string) $this->lines[0]->reason);
        self::assertSame([], $this->source->marked);
        self::assertSame([], $this->sleeps, 'a 409 is not retried');
    }

    public function testATransientKeycloakErrorIsRetried(): void
    {
        $this->keycloak->errors['createUser'] = [self::serverError(), self::serverError()];
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['created' => 1], $report->counts());
        self::assertCount(2, $this->sleeps);
        self::assertSame(['findUsersByLocalId', 'createUser', 'createUser', 'createUser'], $this->keycloak->calls);
    }

    public function testAUserStillFailingAfterTheRetriesIsFailedAndTheNextOneIsMigrated(): void
    {
        $this->keycloak->errors['createUser'] = array_fill(0, 3, self::serverError());
        $this->source->add('anna.weber');
        $this->source->add('jonas.keller');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME), new Retry(3, 0, 0, $this->sleeper()));

        self::assertSame(['created' => 1, 'failed' => 1], $report->counts());
        self::assertStringStartsWith(KeycloakServerException::class . ': ', (string) $this->lines[0]->reason);
        self::assertNull($this->lines[0]->keycloakId);
        self::assertSame('jonas.keller', $this->lines[1]->key);
    }

    public function testAKeycloakErrorThatIsNotTransientFailsAtOnce(): void
    {
        $this->keycloak->errors['findUsersByLocalId'] = [
            new KeycloakException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 400)),
        ];
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['failed' => 1], $report->counts());
        self::assertSame([], $this->sleeps);
    }

    public function testTheWriteBackIsRetriedOnAnyError(): void
    {
        $this->source->markFailures['anna.weber'] = 2;
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['created' => 1], $report->counts());
        self::assertCount(2, $this->sleeps);
    }

    public function testALostWriteBackIsHealedByTheNextRunWhichLinksTheUser(): void
    {
        $this->source->markFailures['anna.weber'] = 5;
        $this->source->add('anna.weber');

        $first = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['failed' => 1], $first->counts());
        self::assertStringStartsWith('the id was not written back: ', (string) $this->lines[0]->reason);
        $createdId = (string) $this->lines[0]->keycloakId;
        self::assertArrayHasKey($createdId, $this->keycloak->users, 'the Keycloak user stays');

        $second = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['linked' => 1], $second->counts());
        self::assertSame([['anna.weber', $createdId]], $this->source->marked);
        self::assertCount(1, $this->keycloak->users);
    }

    public function testAReasonNamesTheErrorAndIsCutTo300Characters(): void
    {
        $this->source->markFailures['anna.weber'] = 5;
        $this->source->add('anna.weber');
        $this->source->markFailures['jonas.keller'] = 5;
        $this->source->add('jonas.keller');
        $this->source->failureMessages = [
            'anna.weber' => str_repeat('é', 400),
            'jonas.keller' => str_repeat("\xff", 400),
        ];

        $this->migrate(new MigrationOptions(self::CLASS_NAME));

        $prefix = 'the id was not written back: RuntimeException: ';
        self::assertSame(
            'the id was not written back: RuntimeException: ' . str_repeat('é', 300 - 18),
            $this->lines[0]->reason,
            'cut by characters',
        );
        self::assertSame(
            'the id was not written back: ' . substr('RuntimeException: ' . str_repeat("\xff", 400), 0, 300),
            $this->lines[1]->reason,
            'invalid UTF-8 is cut by bytes',
        );
        self::assertStringStartsWith($prefix, (string) $this->lines[0]->reason);
    }

    public function testAPasswordChangedDuringTheExportDeletesTheCreatedUserAndTheNextRunExportsTheNewHash(): void
    {
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->source->add('anna.weber');

        $first = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['retried' => 1], $first->counts());
        self::assertTrue($first->isClean());
        self::assertSame(UserMigrator::PASSWORD_CHANGED, $this->lines[0]->reason);
        self::assertNull($this->lines[0]->keycloakId);
        self::assertSame([], $this->keycloak->users);

        $second = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['created' => 1], $second->counts());
        self::assertSame(['Changed-anna.weber'], $this->keycloak->plainPasswords());
    }

    public function testAPasswordChangedWhileLinkingKeepsTheKeycloakUserOfTheEarlierRun(): void
    {
        $id = $this->keycloak->add('anna.weber');
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['retried' => 1], $report->counts());
        self::assertSame($id, $this->lines[0]->keycloakId);
        self::assertArrayHasKey($id, $this->keycloak->users);
        self::assertNotContains('deleteUser', $this->keycloak->calls);
    }

    public function testACreatedUserGoneBeforeTheDeleteIsNotDeletedAgain(): void
    {
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->source->add('anna.weber');
        $keycloak = $this->keycloak;
        $migrator = $this->migrator(beforeFind: static function () use ($keycloak): void {
            if (in_array('createUser', $keycloak->calls, true)) {
                $keycloak->users = [];
            }
        });

        $report = $migrator->run(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['retried' => 1], $report?->counts());
        self::assertNotContains('deleteUser', $this->keycloak->calls);
    }

    public function testTwoKeycloakUsersFoundForTheDeleteAreAConflict(): void
    {
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->source->add('anna.weber');
        $keycloak = $this->keycloak;
        $migrator = $this->migrator(onCreate: static function () use ($keycloak): void {
            $keycloak->add('anna.weber');
        });

        $report = $migrator->run(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['conflict' => 1], $report?->counts());
        self::assertNotContains('deleteUser', $this->keycloak->calls);
    }

    public function testACreatedUserThatCannotBeDeletedIsFailedWithItsId(): void
    {
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->keycloak->errors['deleteUser'] = array_fill(0, 5, self::serverError());
        $this->source->add('anna.weber');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['failed' => 1], $report->counts());
        self::assertNotNull($this->lines[0]->keycloakId);
        self::assertSame(
            UserMigrator::PASSWORD_CHANGED . ', and the created user could not be deleted: '
            . KeycloakServerException::class . ': ' . self::serverError()->getMessage(),
            $this->lines[0]->reason,
        );
    }

    public function testACreatedUserAlreadyGoneCountsAsUndone(): void
    {
        $this->source->changedDuringExport['anna.weber'] = true;
        $this->source->add('anna.weber');
        $keycloak = $this->keycloak;
        // Someone else removed it between the look and the delete.
        $migrator = $this->migrator(beforeDelete: static function () use ($keycloak): void {
            $keycloak->users = [];
        });

        $report = $migrator->run(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(['retried' => 1], $report?->counts());
    }

    public function testADryRunWritesNothing(): void
    {
        $this->keycloak->add('anna.weber');
        $this->source->add('anna.weber');
        $this->source->add('jonas.keller');
        $this->source->add('lena.fischer', reason: 'no password');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, dryRun: true));

        self::assertSame(['would-create' => 2, 'would-link' => 1], $report->counts());
        self::assertSame('no password', $this->lines[2]->reason);
        self::assertNotNull($this->lines[0]->keycloakId);
        self::assertSame([], $this->source->marked);
        self::assertSame(['findUsersByLocalId', 'findUsersByLocalId', 'findUsersByLocalId'], $this->keycloak->calls);
    }

    public function testBatchesFollowTheCursorAndTheLimitStopsTheRun(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
            $this->source->add($key);
        }

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, batch: 2, limit: 3));

        self::assertSame(3, $report->total());
        self::assertSame([['pending', null, 2], ['pending', 'b', 1]], $this->source->reads);
    }

    public function testTheRunEndsOnAShortBatch(): void
    {
        foreach (['a', 'b', 'c'] as $key) {
            $this->source->add($key);
        }

        $this->migrate(new MigrationOptions(self::CLASS_NAME, batch: 2));

        self::assertSame([['pending', null, 2], ['pending', 'b', 2]], $this->source->reads);
    }

    public function testAConflictStaysPendingAndTheCursorMovesPastIt(): void
    {
        $this->keycloak->taken['a'] = true;
        foreach (['a', 'b', 'c'] as $key) {
            $this->source->add($key);
        }

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, batch: 1));

        self::assertSame(['created' => 2, 'conflict' => 1], $report->counts());
        self::assertSame(
            [['pending', null, 1], ['pending', 'a', 1], ['pending', 'b', 1], ['pending', 'c', 1]],
            $this->source->reads,
        );
    }

    public function testAfterSkipsTheUsersBeforeTheKey(): void
    {
        $this->source->add('a');
        $this->source->add('b');

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, afterKey: 'a'));

        self::assertSame(['b'], $this->keys());
        self::assertSame(1, $report->total());
    }

    public function testProgressComesAfterEachBatchWithTheTotal(): void
    {
        foreach (['a', 'b', 'c'] as $key) {
            $this->source->add($key);
        }
        $progress = [];
        $clock = $this->clock;
        $migrator = $this->migrator(onCreate: static function () use ($clock): void {
            $clock->now = $clock->now->add(new DateInterval('PT1S'));
        });

        $migrator->run(
            new MigrationOptions(self::CLASS_NAME, batch: 2),
            onProgress: static function (MigrationProgress $p) use (&$progress): void {
                $progress[] = [$p->done, $p->total, $p->elapsedSeconds];
            },
        );

        self::assertSame([[2, 3, 2.0], [3, 3, 3.0]], $progress);
    }

    public function testNoProgressForAnEmptyRun(): void
    {
        $called = false;
        $report = $this->migrator()->run(
            new MigrationOptions(self::CLASS_NAME),
            onProgress: static function () use (&$called): void {
                $called = true;
            },
        );

        self::assertFalse($called);
        self::assertSame('no users to migrate', $report?->summary());
    }

    public function testVerifyReadsBackTheUsersThatHaveAKeycloakId(): void
    {
        $known = $this->keycloak->add('a');
        $this->source->add('a', keycloakId: $known);
        $this->source->add('b', keycloakId: '00000000-0000-4000-8000-999999999999');
        $this->source->add('c', keycloakId: 'not-a-uuid');
        $this->source->add('d', keycloakId: '00000000-0000-4000-8000-888888888888');
        $this->source->add('e');
        $this->keycloak->errors['findUser'] = [null, null, self::fatal()];

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME, batch: 2, verify: true));

        self::assertSame(['created' => 1, 'skipped' => 1, 'conflict' => 2, 'failed' => 1], $report->counts());
        self::assertSame(
            ['a' => 'skipped', 'b' => 'conflict', 'c' => 'conflict', 'd' => 'failed', 'e' => 'created'],
            array_combine(
                $this->keys(),
                array_map(static fn(MigrationResult $r): string => $r->outcome->value, $this->lines),
            ),
        );
        self::assertSame(UserMigrator::UNKNOWN_ID, $this->lines[1]->reason);
        self::assertSame('its Keycloak id is not a UUID', $this->lines[2]->reason);
        self::assertSame(
            [['migrated', null, 2], ['migrated', 'b', 2], ['migrated', 'd', 2], ['pending', null, 2]],
            $this->source->reads,
        );
    }

    public function testWithoutVerifyMigratedUsersAreNotRead(): void
    {
        $this->source->add('a', keycloakId: $this->keycloak->add('a'));

        $report = $this->migrate(new MigrationOptions(self::CLASS_NAME));

        self::assertSame(0, $report->total());
        self::assertSame([['pending', null, 100]], $this->source->reads);
    }

    public function testASecondRunOfTheClassIsRefusedWhileOneHoldsTheLock(): void
    {
        $this->source->add('a');
        $lease = $this->lock->acquire('keycloak_bridge.lock.migration.' . hash('sha256', self::CLASS_NAME), 60);

        self::assertNotNull($lease);
        self::assertNull($this->migrator()->run(new MigrationOptions(self::CLASS_NAME)));
        self::assertSame([], $this->keycloak->calls);
    }

    public function testTheRunIsRecordedAsTheMigrationJobOfTheClass(): void
    {
        $this->source->add('a');

        $this->migrate(new MigrationOptions(self::CLASS_NAME));

        $status = $this->status->last(JobRunner::MIGRATION, self::CLASS_NAME);
        self::assertSame(['created' => 1], $status?->counts);
        self::assertSame([], $this->lock->held, 'the lock is released');
    }

    /**
     * @return list<string> the keys of the report's lines, in order
     */
    private function keys(): array
    {
        return array_map(static fn(MigrationResult $r): string => $r->key, $this->lines);
    }

    private function migrate(MigrationOptions $options, ?Retry $retry = null): MigrationReport
    {
        $report = $this->migrator($retry)->run($options, function (MigrationResult $r): void {
            $this->lines[] = $r;
        });
        self::assertNotNull($report);

        return $report;
    }

    /**
     * @param ?\Closure(): void $onCreate
     * @param ?\Closure(): void $beforeDelete
     */
    private function migrator(
        ?Retry $retry = null,
        ?\Closure $onCreate = null,
        ?\Closure $beforeDelete = null,
        ?\Closure $beforeFind = null,
    ): UserMigrator {
        $fake = $this->keycloak;
        $service = self::createStub(KeycloakServiceInterface::class);
        $service->method('findUsersByLocalId')->willReturnCallback(
            static function (KeycloakUserInterface $u) use ($fake, $beforeFind): array {
                if ($beforeFind !== null) {
                    $beforeFind();
                }

                return $fake->findUsersByLocalId($u);
            },
        );
        $service->method('createUser')->willReturnCallback(
            static function (KeycloakUserInterface $u, PasswordDto $p) use ($fake, $onCreate): KeycloakUser {
                if ($onCreate !== null) {
                    $onCreate();
                }

                return $fake->create($u, $p, 'createUser');
            },
        );
        $service->method('createUserWithoutPassword')->willReturnCallback(
            static fn(KeycloakUserInterface $u): KeycloakUser => $fake->create($u, null, 'createUserWithoutPassword'),
        );
        $service->method('deleteUser')->willReturnCallback(
            static function (KeycloakUserInterface $u) use ($fake, $beforeDelete): void {
                if ($beforeDelete !== null) {
                    $beforeDelete();
                }

                $fake->delete($u);
            },
        );
        $service->method('findUser')->willReturnCallback(
            static fn(KeycloakUserInterface $u): KeycloakUser => $fake->find($u),
        );

        return new UserMigrator(
            $service,
            $this->source,
            new JobRunner($this->status, $this->lock, 600, $this->clock, $this->logger),
            $retry ?? new Retry(5, 1, 30_000, $this->sleeper(), static fn(int $max): int => 0),
            $this->clock,
            $this->logger,
        );
    }

    /**
     * @return \Closure(int): void
     */
    private function sleeper(): \Closure
    {
        return function (int $ms): void {
            $this->sleeps[] = $ms;
        };
    }

    private static function serverError(): KeycloakServerException
    {
        return new KeycloakServerException(new KeycloakErrorContext('POST', 'http://keycloak.test/users', 503));
    }

    private static function fatal(): KeycloakException
    {
        return new KeycloakException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 403));
    }
}
