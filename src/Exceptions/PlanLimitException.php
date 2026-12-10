<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** 403/429 plan or limit gate (PlanError envelope). Surface upgradeUrl() to the user. */
class PlanLimitException extends ApiException
{
    public function plan(): ?string
    {
        return $this->str('plan');
    }

    public function planSource(): ?string
    {
        return $this->str('planSource');
    }

    public function requiredPlan(): ?string
    {
        return $this->str('requiredPlan');
    }

    public function upgradeUrl(): ?string
    {
        return $this->str('upgradeUrl');
    }

    /** @return array{name?: string, value?: int|float, current?: int|float}|null */
    public function limit(): ?array
    {
        return is_array($this->body['limit'] ?? null) ? $this->body['limit'] : null;
    }

    /** Seconds to wait, from the Retry-After header or the body's retryAfter. */
    public function retryAfter(): ?int
    {
        foreach ($this->headers as $name => $values) {
            if (strcasecmp($name, 'Retry-After') === 0 && is_numeric($values[0] ?? null)) {
                return (int) $values[0];
            }
        }

        return is_numeric($this->body['retryAfter'] ?? null) ? (int) $this->body['retryAfter'] : null;
    }

    private function str(string $key): ?string
    {
        return is_string($this->body[$key] ?? null) ? $this->body[$key] : null;
    }
}
