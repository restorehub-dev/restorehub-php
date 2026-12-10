<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** Network failure before a response arrived. Re-fetch state before retrying a write. */
class TransportException extends \RuntimeException implements RestoreHubException
{
}
