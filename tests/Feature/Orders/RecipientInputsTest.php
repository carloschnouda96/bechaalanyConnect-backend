<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Orders\InputSpec;
use App\Services\Orders\RecipientInputs;
use App\Support\PhoneNumber;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * What checkout asks for: the product type decides unless the supplier declared inputs for
 * the variation ("every Swift product asks for a WhatsApp number"), and the order records
 * what it asked and what was answered.
 */
class RecipientInputsTest extends TestCase
{
    use CreatesCatalog;

    private function buyer(): User
    {
        return User::create([
            'username' => 'inputs_' . uniqid(),
            'email' => 'inputs_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function whatsappVariation(): ProductsVariation
    {
        $variation = $this->createVariation(2.00, Product::TYPE_USER_ID);
        $variation->update(['input_fields' => [['key' => 'recipient_user', 'kind' => 'whatsapp', 'required' => true]]]);

        return $variation->refresh();
    }

    private function order(User $user, ProductsVariation $variation, array $extra = [])
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/en/save-order', array_merge([
            'product_variation_id' => $variation->id,
            'quantity' => 1,
        ], $extra));
    }

    public function test_phone_numbers_normalise(): void
    {
        $this->assertSame('+9613123456', PhoneNumber::toE164('03123456'));
        $this->assertSame('+9613123456', PhoneNumber::toE164('+961 3 123 456'));
        $this->assertSame('+9613123456', PhoneNumber::toE164('00961 3 123456'));
        $this->assertSame('+9613123456', PhoneNumber::toE164('3123456'));
        $this->assertSame('+441234567890', PhoneNumber::toE164('+44 1234 567890'));
        $this->assertNull(PhoneNumber::toE164('abc'));
        $this->assertNull(PhoneNumber::toE164('123'));
        $this->assertSame('03123456', PhoneNumber::toLebaneseNational('+961 3 123456'));
        $this->assertSame('3123456', PhoneNumber::toLebaneseNational('03123456', 'strip_leading_zero'));
    }

    public function test_the_product_type_decides_when_the_supplier_declares_nothing(): void
    {
        $kinds = fn (int $type) => array_map(fn ($s) => $s->kind, RecipientInputs::forType($type));

        $this->assertSame(['phone'], $kinds(Product::TYPE_PHONE));
        $this->assertSame(['user_id'], $kinds(Product::TYPE_USER_ID));
        $this->assertSame(['user_id'], $kinds(Product::TYPE_COIN));
        $this->assertSame(['link'], $kinds(Product::TYPE_SOCIAL));
        $this->assertSame([], $kinds(Product::TYPE_CODE));
    }

    public function test_a_declared_input_wins_over_the_product_type(): void
    {
        $specs = RecipientInputs::for($this->whatsappVariation()->load('product'));

        $this->assertCount(1, $specs);
        $this->assertSame('whatsapp', $specs[0]->kind);
    }

    public function test_a_whatsapp_number_is_required_and_stored_normalised(): void
    {
        $variation = $this->whatsappVariation();
        $user = $this->buyer();

        $this->order($user, $variation)->assertStatus(422)->assertJsonPath('code', 'recipient_user_required');
        $this->order($user, $variation, ['recipient_user' => 'not a number'])->assertStatus(422)->assertJsonPath('code', 'recipient_invalid')->assertJsonPath('field', 'recipient_user')->assertJsonPath('kind', 'whatsapp');
        $this->assertSame(0, Order::where('users_id', $user->id)->count());
        $this->assertEquals(100, $user->fresh()->credits_balance, 'a refused input must not debit');

        $this->order($user, $variation, ['recipient_user' => '03 123 456'])->assertCreated();

        $order = Order::where('users_id', $user->id)->firstOrFail();
        $this->assertSame('+9613123456', $order->recipient_user);
        $this->assertNull($order->recipient_phone_number);
        $this->assertSame('whatsapp', $order->recipient_inputs[0]['kind']);
        $this->assertSame('+9613123456', $order->recipient_inputs[0]['value']);
    }

    public function test_only_the_column_the_type_uses_is_stored(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_USER_ID);
        $user = $this->buyer();

        $this->order($user, $variation, ['recipient_user' => 'player-1', 'recipient_phone_number' => '+96171123456'])->assertCreated();

        $order = Order::where('users_id', $user->id)->firstOrFail();
        $this->assertSame('player-1', $order->recipient_user);
        $this->assertNull($order->recipient_phone_number, 'a stale phone from another form state must not reach the order');
    }

    public function test_a_code_product_needs_no_input_and_stores_none(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_CODE);
        $user = $this->buyer();

        $this->order($user, $variation, ['recipient_user' => 'ignored'])->assertCreated();

        $order = Order::where('users_id', $user->id)->firstOrFail();
        $this->assertNull($order->recipient_user);
        $this->assertNull($order->recipient_inputs);
    }

    public function test_extra_declared_fields_are_validated_and_snapshotted(): void
    {
        $variation = $this->createVariation(2.00, Product::TYPE_USER_ID);
        $variation->update(['input_fields' => [
            ['key' => 'recipient_user', 'kind' => 'user_id', 'required' => true],
            ['key' => 'server', 'kind' => 'select', 'required' => true, 'label' => ['en' => 'Server', 'ar' => 'الخادم'],
                'options' => [['value' => 'eu', 'label' => ['en' => 'Europe', 'ar' => 'أوروبا']], ['value' => 'us', 'label' => ['en' => 'US', 'ar' => 'أمريكا']]]],
        ]]);
        $user = $this->buyer();

        $this->order($user, $variation, ['recipient_user' => 'p1'])->assertStatus(422)->assertJsonPath('code', 'recipient_field_required')->assertJsonPath('field', 'server');
        $this->order($user, $variation, ['recipient_user' => 'p1', 'recipient_fields' => ['server' => 'moon']])->assertStatus(422)->assertJsonPath('code', 'recipient_invalid');
        $this->order($user, $variation, ['recipient_user' => 'p1', 'recipient_fields' => ['server' => 'eu']])->assertCreated();

        $order = Order::where('users_id', $user->id)->firstOrFail();
        $lines = RecipientInputs::displayLines($order, 'ar');
        $this->assertSame('الخادم', $lines[1]['label']);
        $this->assertSame('eu', $lines[1]['value']);
    }

    public function test_an_old_order_still_displays_from_its_legacy_columns(): void
    {
        $order = new Order(['recipient_user' => 'abc', 'recipient_phone_number' => null]);

        $this->assertSame([['label' => 'User ID', 'value' => 'abc']], RecipientInputs::displayLines($order, 'en'));
        $this->assertSame('معرف المستخدم', RecipientInputs::displayLines($order, 'ar')[0]['label']);
    }

    public function test_a_malformed_supplier_declaration_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        InputSpec::normaliseList([['key' => 'Bad Key', 'kind' => 'text']]);
    }

    public function test_the_reseller_catalog_lists_the_inputs(): void
    {
        $variation = $this->whatsappVariation();
        $inputs = array_map(fn ($s) => $s->toArray(), RecipientInputs::for($variation->load('product')));

        $this->assertSame([['key' => 'recipient_user', 'kind' => 'whatsapp', 'required' => true]], $inputs);
    }

    /** The number a customer reads on their screen is the one the supplier must receive (SF-006). */
    public function test_a_user_id_typed_in_arabic_or_persian_digits_is_stored_in_plain_digits(): void
    {
        foreach (['١٢٣٤٥٦٧٨٩' => '123456789', '۵۵۵۱۲۳۴' => '5551234', 'Player_٧ أحمد' => 'Player_7 أحمد'] as $typed => $stored) {
            $user = $this->buyer();
            $this->order($user, $this->createVariation(2.00, Product::TYPE_USER_ID), ['recipient_user' => $typed])->assertCreated();

            $order = Order::where('users_id', $user->id)->firstOrFail();
            $this->assertSame($stored, $order->recipient_user);
            $this->assertSame($stored, $order->recipient_inputs[0]['value']);
        }
    }

    public function test_a_link_keeps_the_digits_as_typed(): void
    {
        $user = $this->buyer();
        $link = 'https://example.test/صفحة-١٢';
        $variation = $this->createVariation(2.00, Product::TYPE_SOCIAL);

        $this->order($user, $variation, ['recipient_user' => $link])->assertCreated();

        $this->assertSame($link, Order::where('users_id', $user->id)->firstOrFail()->recipient_user);
    }

    /** Typed with the country code and the 0 as well, it was stored and sent with one digit too many. */
    public function test_a_lebanese_number_with_country_code_and_zero_is_the_same_number(): void
    {
        foreach (['+961 03 480 757', '+961 (0)3 480 757', '0096103480757', '96103480757', '+٩٦١ ٠٣ ٤٨٠ ٧٥٧'] as $typed) {
            $this->assertSame('+9613480757', PhoneNumber::toE164($typed), $typed);
        }
        $this->assertSame('+96171123456', PhoneNumber::toE164('+961 071 123 456'));
        $this->assertSame('+390612345678', PhoneNumber::toE164('+39 06 1234 5678'), 'an Italian number keeps its 0');
        $this->assertNull(PhoneNumber::toE164('+961 0000 123'), 'too short once the zeros are gone');

        $user = $this->buyer();
        $this->order($user, $this->whatsappVariation(), ['recipient_user' => '+961 03 480 757'])->assertCreated();
        $this->assertSame('+9613480757', Order::latest('id')->first()->recipient_user);
    }
}
