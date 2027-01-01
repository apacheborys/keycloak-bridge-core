<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakConflictException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Closure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Moves an app's users into Keycloak, one at a time (keycloak-cluster ADR 0019, TDD-010 §4.1). For each user without
 * a Keycloak id:
 *
 * 1. look it up by its local id attribute: one match is linked, two are a conflict;
 * 2. otherwise create it, with its hash, or without one and with UPDATE_PASSWORD; a 409 is a conflict;
 * 3. write the id back, only if the user's hash is unchanged. If the app changed the password meanwhile, the user
 *    just created is deleted, and the user stays pending for the next run, with its new hash.
 *
 * Keycloak calls are retried on 429, 5xx and lost connections; the write-back on any error. A user still failing
 * after that is reported, and the run goes on. Pending users are those without a Keycloak id, so a run resumes where
 * the last one stopped. Runs of one class are kept apart by the job lock.
 *
 * The migration only writes to Keycloak and to its own app (TDD-010 §4.0): the other apps learn of the users from
 * Keycloak's events.
 */
final readonly class UserMigrator
{
    public const string NOT_UNIQUE = 'more than one Keycloak user holds its local id';
    public const string PASSWORD_CHANGED = 'password changed during the export';
    public const string UNKNOWN_ID = 'Keycloak has no user with its Keycloak id';

    private const int REASON_LENGTH = 300;

    public function __construct(
        private KeycloakServiceInterface $keycloak,
        private MigrationUserSourceInterface $source,
        private JobRunner $runner,
        private Retry $retry = new Retry(),
        private ?ClockInterface $clock = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param ?Closure(MigrationResult): void $onResult each user's line, for the report file
     * @param ?Closure(MigrationProgress): void $onProgress after each batch
     *
     * @return ?MigrationReport null when another run of the class holds the lock
     */
    public function run(
        MigrationOptions $options,
        ?Closure $onResult = null,
        ?Closure $onProgress = null,
    ): ?MigrationReport {
        $report = new MigrationReport();
        $run = $this->runner->run(
            JobRunner::MIGRATION,
            $options->className,
            function () use ($options, $report, $onResult, $onProgress): array {
                $record = static function (MigrationResult $result) use ($report, $onResult): void {
                    $report->add($result);
                    if ($onResult !== null) {
                        $onResult($result);
                    }
                };
                if ($options->verify) {
                    $this->verify($options, $record);
                }

                $this->migrate($options, $record, $onProgress);

                return $report->counts();
            },
        );

        return $run->ran ? $report : null;
    }

    /**
     * @param Closure(MigrationResult): void $record
     * @param ?Closure(MigrationProgress): void $onProgress
     */
    private function migrate(MigrationOptions $options, Closure $record, ?Closure $onProgress): void
    {
        $total = $this->source->countPending($options->className);
        if ($options->limit !== null) {
            $total = min($total, $options->limit);
        }

        $started = $this->seconds();
        $done = 0;
        $cursor = $options->afterKey;
        while ($options->limit === null || $done < $options->limit) {
            $size = $options->limit === null ? $options->batch : min($options->batch, $options->limit - $done);
            $seen = 0;
            foreach ($this->source->pending($options->className, $cursor, $size) as $candidate) {
                $record($this->migrateOne($candidate, $options));
                $cursor = $candidate->key;
                ++$seen;
                ++$done;
            }

            if ($onProgress !== null && $seen > 0) {
                $onProgress(new MigrationProgress($done, max($total, $done), $this->seconds() - $started));
            }

            if ($seen < $size) {
                return;
            }
        }
    }

    private function migrateOne(MigrationCandidate $candidate, MigrationOptions $options): MigrationResult
    {
        try {
            $matches = $this->keycloakCall(fn(): array => $this->keycloak->findUsersByLocalId($candidate->user));
            if (count($matches) > 1) {
                return $this->result($candidate, MigrationOutcome::Conflict, null, self::NOT_UNIQUE);
            }

            if (count($matches) === 1) {
                $id = $matches[0]->getId()->toString();

                return $options->dryRun
                    ? $this->result($candidate, MigrationOutcome::WouldLink, $id)
                    : $this->writeBack($candidate, $id, MigrationOutcome::Linked, false);
            }

            if ($candidate->password === null && $options->refuseWithoutHash) {
                return $this->result($candidate, MigrationOutcome::Refused, null, $candidate->noPasswordReason);
            }

            if ($options->dryRun) {
                return $this->result($candidate, MigrationOutcome::WouldCreate, null, $candidate->noPasswordReason);
            }

            return $this->create($candidate);
        } catch (Throwable $e) {
            return $this->result($candidate, MigrationOutcome::Failed, null, self::describe($e));
        }
    }

    private function create(MigrationCandidate $candidate): MigrationResult
    {
        $password = $candidate->password;
        try {
            $created = $this->keycloakCall(fn(): KeycloakUser => $password === null
                ? $this->keycloak->createUserWithoutPassword($candidate->user)
                : $this->keycloak->createUser($candidate->user, $password));
        } catch (KeycloakConflictException $e) {
            // A 409: another Keycloak user has its username or email. Never linked by email (ADR 0019).
            $reason = 'Keycloak refused it: ' . self::describe($e);

            return $this->result($candidate, MigrationOutcome::Conflict, null, $reason);
        }

        return $this->writeBack(
            $candidate,
            $created->getId()->toString(),
            $password === null ? MigrationOutcome::CreatedPasswordToSet : MigrationOutcome::Created,
            true,
        );
    }

    private function writeBack(
        MigrationCandidate $candidate,
        string $keycloakId,
        MigrationOutcome $outcome,
        bool $created,
    ): MigrationResult {
        try {
            // The app's database: retried on any error (the owner's rule, 2026-12-31).
            $written = $this->retry->call(
                fn(): bool => $this->source->markMigrated($candidate, $keycloakId),
                static fn(): bool => true,
            );
        } catch (Throwable $e) {
            // The Keycloak user stays: the next run finds it by its local id and links it.
            $reason = 'the id was not written back: ' . self::describe($e);

            return $this->result($candidate, MigrationOutcome::Failed, $keycloakId, $reason);
        }

        if ($written) {
            return $this->result(
                $candidate,
                $outcome,
                $keycloakId,
                $outcome === MigrationOutcome::CreatedPasswordToSet ? $candidate->noPasswordReason : null,
            );
        }

        if (!$created) {
            // Linked to a user of an earlier run: it is not ours to delete. The next run links it again.
            return $this->result($candidate, MigrationOutcome::Retried, $keycloakId, self::PASSWORD_CHANGED);
        }

        try {
            // The local user has no Keycloak id yet, so the client deletes by its local id: look first, as the
            // client refuses a delete that finds no user.
            $matches = $this->keycloakCall(fn(): array => $this->keycloak->findUsersByLocalId($candidate->user));
            if (count($matches) > 1) {
                return $this->result($candidate, MigrationOutcome::Conflict, $keycloakId, self::NOT_UNIQUE);
            }

            if ($matches !== []) {
                $this->keycloakCall(function () use ($candidate): void {
                    $this->keycloak->deleteUser($candidate->user);
                });
            }
        } catch (KeycloakNotFoundException) {
            // Gone between the look and the delete: nothing to undo.
        } catch (Throwable $e) {
            return $this->result(
                $candidate,
                MigrationOutcome::Failed,
                $keycloakId,
                self::PASSWORD_CHANGED . ', and the created user could not be deleted: ' . self::describe($e),
            );
        }

        return $this->result($candidate, MigrationOutcome::Retried, null, self::PASSWORD_CHANGED);
    }

    /**
     * @param Closure(MigrationResult): void $record
     */
    private function verify(MigrationOptions $options, Closure $record): void
    {
        $cursor = null;
        do {
            $seen = 0;
            foreach ($this->source->migrated($options->className, $cursor, $options->batch) as $candidate) {
                $record($this->verifyOne($candidate));
                $cursor = $candidate->key;
                ++$seen;
            }
        } while ($seen === $options->batch);
    }

    private function verifyOne(MigrationCandidate $candidate): MigrationResult
    {
        $id = $candidate->user->getKeycloakId();
        if ($id === null || !Uuid::isValid($id)) {
            return $this->result($candidate, MigrationOutcome::Conflict, $id, 'its Keycloak id is not a UUID');
        }

        try {
            $this->keycloakCall(fn(): KeycloakUser => $this->keycloak->findUser($candidate->user));
        } catch (KeycloakNotFoundException) {
            return $this->result($candidate, MigrationOutcome::Conflict, $id, self::UNKNOWN_ID);
        } catch (Throwable $e) {
            return $this->result($candidate, MigrationOutcome::Failed, $id, self::describe($e));
        }

        return $this->result($candidate, MigrationOutcome::Skipped, $id);
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function keycloakCall(Closure $call): mixed
    {
        return $this->retry->call($call, Retry::isTransientKeycloakError(...));
    }

    private function result(
        MigrationCandidate $candidate,
        MigrationOutcome $outcome,
        ?string $keycloakId,
        ?string $reason = null,
    ): MigrationResult {
        if ($outcome->isProblem()) {
            $this->logger->warning('Keycloak migration: user {key} {outcome}: {reason}', [
                'key' => $candidate->key,
                'outcome' => $outcome->value,
                'reason' => $reason,
            ]);
        }

        return new MigrationResult($candidate->key, $outcome, $keycloakId, $reason);
    }

    private static function describe(Throwable $e): string
    {
        // The client's messages name the request and Keycloak's error, never a request body, so never a hash.
        $text = $e::class . ': ' . $e->getMessage();

        return preg_match('/^.{0,' . self::REASON_LENGTH . '}/su', $text, $m) === 1
            ? $m[0]
            : substr($text, 0, self::REASON_LENGTH);
    }

    private function seconds(): float
    {
        return $this->clock === null
            ? microtime(true)
            : (float) $this->clock->now()->format('U.u');
    }
}
