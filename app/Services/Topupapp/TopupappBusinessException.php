<?php

namespace App\Services\Topupapp;

use RuntimeException;

/** Top Up understood the request and refused it (a 400/404/422): nothing was bought, so the order can be refunded. */
class TopupappBusinessException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
