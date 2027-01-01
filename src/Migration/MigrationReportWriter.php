<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use InvalidArgumentException;
use RuntimeException;

/**
 * Writes the report's lines to a stream, as JSON lines or CSV (--report=<file>). A line never holds a hash.
 */
final readonly class MigrationReportWriter
{
    public const string JSON_LINES = 'jsonl';
    public const string CSV = 'csv';

    /**
     * @param resource $stream
     */
    private function __construct(
        private mixed $stream,
        private string $format,
    ) {}

    /**
     * @param resource $stream
     */
    public static function open(mixed $stream, string $format): self
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('The report needs an open stream.');
        }

        if ($format !== self::JSON_LINES && $format !== self::CSV) {
            throw new InvalidArgumentException(sprintf('The report format must be jsonl or csv, got "%s".', $format));
        }

        $writer = new self($stream, $format);
        if ($format === self::CSV) {
            $writer->csvLine(['key', 'outcome', 'keycloak_id', 'reason']);
        }

        return $writer;
    }

    /**
     * The format a report file's name asks for: csv for *.csv, JSON lines otherwise.
     */
    public static function formatOf(string $path): string
    {
        return str_ends_with(strtolower($path), '.csv') ? self::CSV : self::JSON_LINES;
    }

    public function write(MigrationResult $result): void
    {
        if ($this->format === self::CSV) {
            $this->csvLine(array_values($result->toArray()));

            return;
        }

        $this->put(json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * @param list<?string> $fields
     */
    private function csvLine(array $fields): void
    {
        // A field starting with = + - @ would run as a formula in a spreadsheet: quote it as text.
        $safe = array_map(
            static fn(?string $field): string => $field !== null && preg_match('/^[=+\-@\t\r]/', $field) === 1
                ? "'" . $field
                : (string) $field,
            $fields,
        );
        if (fputcsv($this->stream, $safe, ',', '"', '') === false) {
            throw new RuntimeException('The migration report could not be written.');
        }
    }

    private function put(string $line): void
    {
        if (fwrite($this->stream, $line) === false) {
            throw new RuntimeException('The migration report could not be written.');
        }
    }
}
