<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** 403 missing scope or ownership. Surface requiredScope() to the user. */
class PermissionException extends ApiException
{
    public function requiredScope(): ?string
    {
        $scope = $this->details()['requiredScope'] ?? null;

        return is_string($scope) ? $scope : null;
    }
}
