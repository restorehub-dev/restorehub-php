<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** 400 validation error; see issues() */
class ValidationException extends ApiException
{
    /** @return array<mixed> */
    public function issues(): array
    {
        return is_array($this->details()['issues'] ?? null) ? $this->details()['issues'] : [];
    }
}
