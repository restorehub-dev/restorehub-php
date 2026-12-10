<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** 429 rate limit or cooldown, after the client's own retries ran out. */
class RateLimitException extends PlanLimitException
{
}
