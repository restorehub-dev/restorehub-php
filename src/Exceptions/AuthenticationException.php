<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** 401 missing or invalid API key; do not retry */
class AuthenticationException extends ApiException
{
}
