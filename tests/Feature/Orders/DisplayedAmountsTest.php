<?php

namespace Tests\Feature\Orders;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A customer is told the amount they were charged, not a rounder one (QA OM-014). */
class DisplayedAmountsTest extends TestCase
{
    public static function mails(): array
    {
        return [['emails.order-completed'], ['emails.order-rejected'], ['emails.order-approved']];
    }

    #[DataProvider('mails')]
    public function test_an_order_mail_states_the_total_to_the_third_decimal_with_its_currency(string $view): void
    {
        $html = view($view, [
            'user' => ['username' => 'sam'],
            'order' => ['id' => 7, 'total_price' => '1.426'],
            'reason' => null,
        ])->render();

        $this->assertStringContainsString('$1.426', $html);
        $this->assertStringNotContainsString('1.43', $html);
    }

    #[DataProvider('mails')]
    public function test_an_ordinary_total_still_reads_with_two_decimals(string $view): void
    {
        $html = view($view, [
            'user' => ['username' => 'sam'],
            'order' => ['id' => 7, 'total_price' => '10.500'],
            'reason' => null,
        ])->render();

        $this->assertStringContainsString('$10.50', $html);
        $this->assertStringNotContainsString('10.500', $html);
    }
}
