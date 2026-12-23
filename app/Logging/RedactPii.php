<?php

namespace App\Logging;

use App\Support\PiiRedactor;
use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;

/** The "tap" for every log channel that writes somewhere. */
final class RedactPii
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof Monolog) {
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            // On the handler, so it runs after everything the logger adds.
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(fn (LogRecord $record): LogRecord => $record->with(
                    context: PiiRedactor::array($record->context),
                    extra: PiiRedactor::array($record->extra),
                ));
            }

            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new RedactingFormatter($handler->getFormatter()));
            }
        }
    }
}
