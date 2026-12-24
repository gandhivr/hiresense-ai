<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * The AI service refused the input itself (a scanned PDF, too many pages…). Retrying won't
 * help. The message comes from the service's error body and is safe to show the candidate.
 */
class AiRequestRejected extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
