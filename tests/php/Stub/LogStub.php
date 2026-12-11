<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use Psr\Log\AbstractLogger;
use SilverStripe\Dev\TestOnly;
use Stringable;

/**
 * Keeps what is logged as an error.
 */
class LogStub extends AbstractLogger implements TestOnly
{
    /** @var array<int, string> */
    public array $errors = [];

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'error') {
            $this->errors[] = (string) $message;
        }
    }
}
