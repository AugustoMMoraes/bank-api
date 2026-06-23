<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidAmountException extends InvalidArgumentException
{
    public function __construct(public readonly int $amount)
    {
        parent::__construct("Amount must be a positive integer, got: {$amount}");
    }
}
