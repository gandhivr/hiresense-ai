<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * The AI service couldn't be reached or answered with a server error. Worth retrying:
 * queued jobs let this bubble up so the queue retries them with backoff.
 */
class AiServiceUnavailable extends RuntimeException {}
