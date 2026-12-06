<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Decorates the logger of the test kernel: every line any service logs, with the exceptions of its context written out, traces included.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function __construct(private readonly LoggerInterface $inner)
    {
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->inner->log($level, $message, $context);

        array_walk_recursive($context, static function (mixed &$value): void {
            if ($value instanceof \Throwable) {
                for ($text = '', $e = $value; null !== $e; $e = $e->getPrevious()) {
                    $text .= $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
                }
                $value = $text;
            } elseif (\is_object($value)) {
                $value = print_r($value, true);
            }
        });
        $this->lines[] = $level . ' ' . $message . ' ' . json_encode($context, \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
