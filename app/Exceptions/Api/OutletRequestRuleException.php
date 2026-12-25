<?php

namespace App\Exceptions\Api;

/**
 * A request refused by an outlet lifecycle rule (invalid transition, duplicate
 * code, last active point, stale data). `data.reason` is the code clients branch on.
 */
class OutletRequestRuleException extends ApiException
{
    protected int $statusCode = 422;

    public static function because(string $reason, string $message, array $data = [], int $status = 422): self
    {
        $exception = new self($message, ['reason' => $reason, ...$data]);
        $exception->statusCode = $status;

        return $exception;
    }

    public function reason(): ?string
    {
        return $this->errorData['reason'] ?? null;
    }

    protected function getDefaultMessage(): string
    {
        return 'Pengajuan outlet tidak dapat diproses';
    }
}
