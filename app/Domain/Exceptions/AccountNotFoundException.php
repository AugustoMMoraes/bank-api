<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use RuntimeException;

final class AccountNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $accountId)
    {
        parent::__construct("Account not found: {$accountId}");
    }
}
