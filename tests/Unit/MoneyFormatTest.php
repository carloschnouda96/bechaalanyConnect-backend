<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One way to print an amount for staff and in mail: never rounder than what was charged. */
class MoneyFormatTest extends TestCase
{
    public static function amounts(): array
    {
        return [
            'whole' => [10, '10.00'],
            'two decimals' => [4.5, '4.50'],
            'a third decimal is kept' => [1.426, '1.426'],
            'below a cent' => [0.004, '0.004'],
            'a trailing zero third decimal is dropped' => ['64.950', '64.95'],
            'thousands' => [1234.5, '1,234.50'],
            'negative' => [-0.638, '-0.638'],
            'null' => [null, '0.00'],
            'a float that is not exact' => [0.1 + 0.2, '0.30'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_an_amount_keeps_its_third_decimal_only_when_it_has_one($amount, string $expected): void
    {
        $this->assertSame($expected, Money::format($amount));
    }
}
