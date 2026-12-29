<?php
declare(strict_types=1);

namespace JCIT\jobqueue\exceptions;

use RuntimeException;

/**
 * Throw this from a handler when the job can safely be handled again later, i.e. when an external service is unavailable.
 */
class RetryException extends RuntimeException
{
    /**
     * @param int $delay seconds to wait before the next attempt
     * @param int $maxAttempts total number of attempts, after that the job is buried
     */
    public function __construct(
        string $message = '',
        private readonly int $delay = 60,
        private readonly int $maxAttempts = 5,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getDelay(): int
    {
        return $this->delay;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }
}
