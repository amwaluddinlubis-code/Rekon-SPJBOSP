<?php

namespace App\Services\Siplah;

use RuntimeException;

class SiplahApiException extends RuntimeException
{
    public function __construct(string $message, private readonly int $upstreamStatus = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function upstreamStatus(): int
    {
        return $this->upstreamStatus;
    }
}
