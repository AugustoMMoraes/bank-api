<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use RuntimeException;

final class InsufficientFundsException extends RuntimeException
{
    public function __construct(public readonly string $accountId)
    {
        parent::__construct("Insufficient funds in account: {$accountId}");
    }
}
