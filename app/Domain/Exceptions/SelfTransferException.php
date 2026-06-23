<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use InvalidArgumentException;

final class SelfTransferException extends InvalidArgumentException
{
    public function __construct(public readonly string $accountId)
    {
        parent::__construct("Cannot transfer to the same account: {$accountId}");
    }
}
