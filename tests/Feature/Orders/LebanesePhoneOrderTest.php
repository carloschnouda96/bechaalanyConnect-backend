<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Order;
use App\Product;
use App\Services\Orders\RecipientInputs;
use App\Support\PhoneNumber;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Telecom recharges (Alfa, touch) are delivered to a phone number, so the number is asked
 * for, validated as a Lebanese mobile, and stored in one shape.
 */
class LebanesePhoneOrderTest extends TestCase
{
    use CreatesCatalog;

    private function buyer(): User
    {
        return User::create([
            'username' => 'lbphone_' . uniqid(),
            'email' => 'lbphone_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    #[DataProvider('accepted')]
    public function test_every_way_of_writing_a_lebanese_mobile_gives_one_canonical_number(string $typed, string $stored): void
    {
        $this->assertTrue(PhoneNumber::isLebaneseMobile($typed), $typed);
        $this->assertSame($stored, PhoneNumber::toLebaneseNational($typed));
    }

    public static function accepted(): array
    {
        return [
            'national' => ['03 123 456', '03123456'],
            'dashes' => ['03-123456', '03123456'],
            'plus code' => ['+961 3 123 456', '03123456'],
            'double zero' => ['00961 3 123456', '03123456'],
            'no plus' => ['9613123456', '03123456'],
            'missing trunk zero' => ['3123456', '03123456'],
            'code and trunk zero' => ['+961 03 123456', '03123456'],
            'eight digit' => ['71 123 456', '71123456'],
            'eight digit with code' => ['+961 71 123 456', '71123456'],
            'eight digit with trunk zero' => ['071123456', '71123456'],
            '81 range' => ['81 123 456', '81123456'],
            'arabic digits' => ['٠٣١٢٣٤٥٦', '03123456'],
            'persian digits' => ['۰۳۱۲۳۴۵۶', '03123456'],
        ];
    }

    #[DataProvider('refused')]
    public function test_landlines_foreign_and_malformed_numbers_are_refused(string $typed): void
    {
        $this->assertFalse(PhoneNumber::isLebaneseMobile($typed), $typed);
    }

    public static function refused(): array
    {
        return [
            'beirut landline' => ['01 234 567'],
            'mount lebanon landline' => ['05 123 456'],
            '762 is fixed line' => ['76 212 345'],
            '86 is not confirmed' => ['86 123 456'],
            'french' => ['+33 6 12 34 56 78'],
            'syrian' => ['+963 944 123 456'],
            'too short' => ['03 123'],
            'too long' => ['03 123 456 789'],
            'letters' => ['abc'],
            'code only' => ['961'],
            'empty' => [''],
        ];
    }

    public function test_an_extra_range_is_an_env_change_not_a_deploy(): void
    {
        $this->assertFalse(PhoneNumber::isLebaneseMobile('86 123 456'));

        config(['phone.lb_mobile_extra_prefixes' => ['86']]);

        $this->assertTrue(PhoneNumber::isLebaneseMobile('86 123 456'));
    }

    public function test_connector_formats(): void
    {
        $this->assertSame('3123456', PhoneNumber::toLebaneseNational('03 123 456', 'strip_leading_zero'));
        $this->assertSame('9613123456', PhoneNumber::toLebaneseNational('03 123 456', 'intl961'));
        $this->assertSame('+96171123456', PhoneNumber::toLebaneseNational('71 123 456', 'e164'));
        $this->assertSame('03 123 456', PhoneNumber::lebaneseDisplay('+961 3 123456'));
        $this->assertSame('71 123 456', PhoneNumber::lebaneseDisplay('71123456'));
    }

    public function test_a_telecom_order_stores_the_canonical_number_and_shows_it_formatted(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_PHONE);
        $user = $this->buyer();
        Sanctum::actingAs($user);

        $this->postJson('/api/en/save-order', [
            'product_variation_id' => $variation->id,
            'quantity' => 1,
            'recipient_phone_number' => '+961 3 123 456',
        ])->assertCreated();

        $order = Order::where('users_id', $user->id)->firstOrFail();
        $this->assertSame('03123456', $order->recipient_phone_number);
        $this->assertSame('03 123 456', RecipientInputs::displayLines($order, 'en')[0]['value']);
    }

    public function test_a_landline_is_refused_before_anything_is_charged(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_PHONE);
        $user = $this->buyer();
        Sanctum::actingAs($user);

        $this->postJson('/api/en/save-order', [
            'product_variation_id' => $variation->id,
            'quantity' => 1,
            'recipient_phone_number' => '01 234 567',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'recipient_invalid')
            ->assertJsonPath('field', 'recipient_phone_number')
            ->assertJsonPath('kind', 'phone');

        $this->assertSame(0, Order::where('users_id', $user->id)->count());
        $this->assertEquals(100, $user->fresh()->credits_balance);
    }

    public function test_a_phone_product_without_a_number_still_asks_for_one(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_PHONE);
        Sanctum::actingAs($this->buyer());

        $this->postJson('/api/en/save-order', ['product_variation_id' => $variation->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'recipient_phone_required');
    }
}
