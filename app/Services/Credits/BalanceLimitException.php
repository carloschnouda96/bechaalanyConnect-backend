<?php

namespace App\Services\Credits;

use RuntimeException;

/** A credit that would take a balance past what `users.credits_balance` can hold. */
class BalanceLimitException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This would take the balance above ' . number_format(CreditLedger::MAX_BALANCE, 3)
            . ', the largest amount the system holds. Check the amount.');
    }
}
