<?php

namespace App\Logging;

use App\Support\PiiRedactor;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * Redacts the finished line. A processor alone is not enough: an exception is
 * still an object at that stage, and a failed query's message quotes the
 * values it was given.
 */
final class RedactingFormatter implements FormatterInterface
{
    public function __construct(private readonly FormatterInterface $inner) {}

    public function format(LogRecord $record): mixed
    {
        $line = $this->inner->format($record);

        return is_string($line) ? PiiRedactor::text($line) : (is_array($line) ? PiiRedactor::array($line) : $line);
    }

    public function formatBatch(array $records): mixed
    {
        return implode('', array_map(fn (LogRecord $r) => $this->format($r), $records));
    }
}
