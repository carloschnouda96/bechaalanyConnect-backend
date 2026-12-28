<?php

namespace App\Support;

/**
 * How an amount is printed for staff and in mail.
 *
 * Balances, prices and order totals are stored to three decimals. Printing them with two
 * showed 1.43 for an order charged 1.426, and 0.00 for a balance of 0.004 that could then not
 * be explained. Two decimals as usual, and the third only when it is not zero.
 */
final class Money
{
    public static function format($amount): string
    {
        $value = round((float) $amount, 3);
        $text = number_format($value, 3);

        return str_ends_with($text, '0') ? substr($text, 0, -1) : $text;
    }

    /** As the storefront prints it (utils/money.ts formatAmount): 5.00 is "5", 12.50 is "12.5". */
    public static function trimmed($amount): string
    {
        return rtrim(rtrim(number_format(round((float) $amount, 3), 3, '.', ''), '0'), '.');
    }
}
