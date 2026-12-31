<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOutcome;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationProgress;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReportWriter;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The report, its file, the progress line, and the checks of the run's inputs (TDD-010 §4.1, §4.2). */
final class MigrationValuesTest extends TestCase
{
    public function testTheReportCountsPerOutcomeInTheEnumsOrder(): void
    {
        $report = new MigrationReport();
        $outcomes = [
            MigrationOutcome::Failed,
            MigrationOutcome::Created,
            MigrationOutcome::Created,
            MigrationOutcome::Linked,
        ];
        foreach ($outcomes as $o) {
            $report->add(new MigrationResult('k', $o));
        }

        self::assertSame(['created' => 2, 'linked' => 1, 'failed' => 1], $report->counts());
        self::assertSame(4, $report->total());
        self::assertSame(0, $report->count(MigrationOutcome::Skipped));
        self::assertSame('created 2, linked 1, failed 1', $report->summary());
        self::assertFalse($report->isClean());
    }

    public function testOnlyAConflictOrAFailureMakesTheReportUnclean(): void
    {
        foreach (MigrationOutcome::cases() as $outcome) {
            $report = new MigrationReport();
            $report->add(new MigrationResult('k', $outcome));
            $problem = $outcome === MigrationOutcome::Conflict || $outcome === MigrationOutcome::Failed;

            self::assertSame(!$problem, $report->isClean(), $outcome->value);
            self::assertSame($problem, $outcome->isProblem(), $outcome->value);
        }

        $conflict = new MigrationReport();
        $conflict->add(new MigrationResult('k', MigrationOutcome::Conflict));
        self::assertFalse($conflict->isClean());
    }

    public function testJsonLinesHoldEachResult(): void
    {
        $stream = self::stream();
        $writer = MigrationReportWriter::open($stream, 'jsonl');
        $writer->write(new MigrationResult('anna.weber', MigrationOutcome::Created, 'id-1'));
        $writer->write(new MigrationResult('a/b', MigrationOutcome::Failed, null, 'down'));

        self::assertSame(
            '{"key":"anna.weber","outcome":"created","keycloak_id":"id-1","reason":null}' . "\n"
            . '{"key":"a/b","outcome":"failed","keycloak_id":null,"reason":"down"}' . "\n",
            self::contents($stream),
        );
    }

    public function testCsvHasAHeaderAndQuotesFormulas(): void
    {
        $stream = self::stream();
        $writer = MigrationReportWriter::open($stream, 'csv');
        $writer->write(new MigrationResult('=cmd()', MigrationOutcome::Conflict, null, 'a, b'));
        $writer->write(new MigrationResult('+1', MigrationOutcome::Created, 'id', '-x'));
        $writer->write(new MigrationResult('@a', MigrationOutcome::Created, null, "\tb"));
        $writer->write(new MigrationResult('anna-maria=1', MigrationOutcome::Created));

        self::assertSame(
            "key,outcome,keycloak_id,reason\n"
            . "'=cmd(),conflict,,\"a, b\"\n"
            . "'+1,created,id,'-x\n"
            . "'@a,created,,\"'\tb\"\n"
            . "anna-maria=1,created,,\n",
            self::contents($stream),
        );
    }

    public function testTheFormatFollowsTheFileName(): void
    {
        self::assertSame('csv', MigrationReportWriter::formatOf('/tmp/report.CSV'));
        self::assertSame('jsonl', MigrationReportWriter::formatOf('/tmp/report.jsonl'));
        self::assertSame('jsonl', MigrationReportWriter::formatOf('/tmp/csv'));
    }

    public function testAnUnknownFormatIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The report format must be jsonl or csv, got "xml".');
        MigrationReportWriter::open(self::stream(), 'xml');
    }

    public function testAClosedStreamIsRefused(): void
    {
        $stream = self::stream();
        fclose($stream);

        $this->expectException(InvalidArgumentException::class);
        MigrationReportWriter::open($stream, 'jsonl');
    }

    public function testAStreamThatCannotBeWrittenFails(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'report');
        $stream = fopen($path, 'r');
        self::assertIsResource($stream);

        // PHP warns on the failed write; the writer's exception is what this test checks.
        set_error_handler(static fn(): bool => true);
        foreach (['jsonl', 'csv'] as $format) {
            try {
                $writer = MigrationReportWriter::open($stream, $format);
                $writer->write(new MigrationResult('k', MigrationOutcome::Created));
                self::fail('no exception for ' . $format);
            } catch (\RuntimeException $e) {
                self::assertSame('The migration report could not be written.', $e->getMessage());
            }
        }

        restore_error_handler();
        fclose($stream);
        unlink($path);
    }

    public function testTheProgressLine(): void
    {
        self::assertSame('0 of 10 users, 0.0/s, ? left', new MigrationProgress(0, 10, 0.0)->line());
        self::assertSame('50 of 100 users, 10.0/s, 00m 05s left', new MigrationProgress(50, 100, 5.0)->line());
        self::assertSame('1 of 7201 users, 1.0/s, 2h 00m left', new MigrationProgress(1, 7201, 1.0)->line());
        self::assertSame(0, new MigrationProgress(10, 5, 1.0)->secondsLeft());
        self::assertSame(0, new MigrationProgress(10, 5, 20.0)->secondsLeft());
        self::assertSame('1 of 3601 users, 1.0/s, 1h 00m left', new MigrationProgress(1, 3601, 1.0)->line());
        self::assertSame('1 of 3600 users, 1.0/s, 59m 59s left', new MigrationProgress(1, 3600, 1.0)->line());
        self::assertSame(3, new MigrationProgress(2, 5, 1.5)->secondsLeft());
        self::assertNull(new MigrationProgress(5, 10, 0.0)->secondsLeft());
        self::assertSame(0.0, new MigrationProgress(0, 10, 2.0)->perSecond());
        self::assertNull(new MigrationProgress(0, 10, 2.0)->secondsLeft());
    }

    public function testACandidateWithoutAPasswordNeedsAReason(): void
    {
        $user = new LocalUser();
        self::assertSame('k', new MigrationCandidate($user, 'k', new PasswordDto(plainPassword: 'p'))->key);
        self::assertSame('no password', new MigrationCandidate($user, 'k', null, 'no password')->noPasswordReason);

        foreach ([null, ''] as $reason) {
            try {
                new MigrationCandidate($user, 'k', null, $reason);
                self::fail('no exception');
            } catch (InvalidArgumentException $e) {
                self::assertSame('The migration candidate k has no password: give the reason.', $e->getMessage());
            }
        }
    }

    public function testACandidateNeedsAKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MigrationCandidate(new LocalUser(), '', new PasswordDto(plainPassword: 'p'));
    }

    /**
     * @return iterable<string, array{string, int, ?int, string}>
     */
    public static function invalidOptionsProvider(): iterable
    {
        yield 'no class' => ['', 100, null, 'The migration needs a user class.'];
        yield 'batch 0' => [LocalUser::class, 0, null, 'The batch must be from 1 to 1000.'];
        yield 'batch over the maximum' => [LocalUser::class, 1001, null, 'The batch must be from 1 to 1000.'];
        yield 'limit 0' => [LocalUser::class, 100, 0, 'The limit must be at least 1.'];
    }

    /**
     * @param class-string|'' $className
     */
    #[DataProvider('invalidOptionsProvider')]
    public function testInvalidOptionsAreRefused(string $className, int $batch, ?int $limit, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);
        // @phpstan-ignore argument.type (the empty class name is the case under test)
        new MigrationOptions($className, $batch, $limit);
    }

    public function testTheBoundsOfTheOptionsAreAccepted(): void
    {
        self::assertSame(1, new MigrationOptions(LocalUser::class, 1, 1)->batch);
        self::assertSame(1000, new MigrationOptions(LocalUser::class, 1000)->batch);
    }

    /**
     * @return resource
     */
    private static function stream(): mixed
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function contents(mixed $stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
