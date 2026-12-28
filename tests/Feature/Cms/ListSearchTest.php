<?php

namespace Tests\Feature\Cms;

use App\CreditsTransfer;
use App\Models\User;
use App\Order;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * The list search looks at the columns of its own table only, so it could not find an order by
 * its number or customer, nor a product by its name. And a deleted customer showed as nobody.
 */
class ListSearchTest extends TestCase
{
    use ActsAsCmsAdmin;
    use CreatesCatalog;

    private function customer(): User
    {
        return User::create([
            'username' => 'ls_' . uniqid(), 'email' => 'mail_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'),
            'email_verified' => 1, 'credits_balance' => 0, 'total_purchases' => 0, 'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function order(?User $user = null, array $more = []): Order
    {
        $order = new Order();
        $order->forceFill($more + [
            'users_id' => ($user ?? $this->customer())->id, 'product_variation_id' => $this->createVariation(5)->id, 'quantity' => 1, 'total_price' => 5,
            'statuses_id' => Order::STATUS_PENDING, 'credits_applied_status' => Order::STATUS_PENDING, 'recipient_user' => 'r' . uniqid(),
        ])->save();

        return $order;
    }

    private function topUp(User $user): CreditsTransfer
    {
        $type = DB::table('credits_types')->value('id') ?? DB::table('credits_types')->insertGetId(['slug' => 'ct-' . uniqid(), 'cms_draft_flag' => 0]);
        $transfer = new CreditsTransfer();
        $transfer->forceFill(['users_id' => $user->id, 'credits_types_id' => $type, 'amount' => 7, 'receipt_image' => 'receipts/a.png', 'statuses_id' => 3, 'credits_applied_status' => 3])->save();

        return $transfer;
    }

    /** @return int[] the ids on the page, in the order shown */
    private function found(string $page, string $term, array $query = [], ?array $rights = null): array
    {
        $response = $this->actingAs($this->cmsAdmin($rights), 'admin')->get($this->cmsUrl($page) . '?' . http_build_query(['custom_search' => $term] + $query))->assertOk();
        $this->assertStringContainsString('name="custom_search" value="' . e($term) . '"', $response->getContent());

        return collect($response->viewData('rows')->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_an_order_is_found_by_its_number_first(): void
    {
        $order = $this->order();
        // More rows than a page holds, each with the number somewhere else.
        for ($i = 0; $i < 12; $i++) {
            $this->order(null, ['recipient_user' => 'x' . $order->id . 'y' . $i]);
        }

        $this->assertSame($order->id, $this->found('orders', (string) $order->id)[0]);
        $this->assertSame([$order->id], $this->found('orders', '#' . $order->id));
        $this->assertContains($order->id, $this->found('orders', (string) $order->id, [], ['orders' => ['browse']]));
    }

    public function test_orders_and_top_ups_are_found_by_customer(): void
    {
        $user = $this->customer();
        $order = $this->order($user);
        $transfer = $this->topUp($user);
        $this->order();
        $this->topUp($this->customer());

        foreach ([$user->username, $user->email] as $term) {
            $this->assertSame([$order->id], $this->found('orders', $term));
            $this->assertSame([$transfer->id], $this->found('credits-transfer', $term));
        }

        $user->delete();
        $this->assertSame([$order->id], $this->found('orders', $user->username));
    }

    /** The list shows a role the username and not the address, so the search must not confirm one. */
    public function test_a_role_finds_a_customer_by_username_but_not_by_email(): void
    {
        $user = $this->customer();
        $order = $this->order($user);

        $this->assertSame([$order->id], $this->found('orders', $user->username, [], ['orders' => ['browse']]));
        $this->assertSame([], $this->found('orders', $user->email, [], ['orders' => ['browse']]));
    }

    #[DataProvider('names')]
    public function test_products_and_variations_are_found_by_name(string $locale, string $name): void
    {
        $variation = $this->createVariation(5);
        $this->createVariation(5);
        foreach ([$variation, $variation->product] as $row) {
            $row->translateOrNew($locale)->name = $name;
            $row->save();
        }

        foreach ([null, ['products' => ['browse'], 'products-variations' => ['browse']]] as $rights) {
            $this->assertSame([$variation->product_id], $this->found('products', $name, [], $rights));
            $this->assertSame([$variation->id], $this->found('products-variations', $name, [], $rights));
        }
    }

    public static function names(): array
    {
        return ['english' => ['en', 'Zebra Coins Pack'], 'arabic' => ['ar', 'حزمة زرافة ذهبية']];
    }

    public function test_the_search_still_looks_at_the_other_columns(): void
    {
        $order = $this->order(null, ['recipient_user' => 'recipientqq' . uniqid()]);
        $variation = $this->createVariation(5);

        $this->assertSame([$order->id], $this->found('orders', $order->recipient_user));
        $this->assertSame([$variation->id], $this->found('products-variations', $variation->slug));
    }

    /** The added matches must not escape a filter, or bring back a deleted order. */
    public function test_a_filter_and_a_deleted_order_still_hold(): void
    {
        $user = $this->customer();
        $pending = $this->order($user);
        $rejected = $this->order($user, ['statuses_id' => Order::STATUS_REJECTED, 'credits_applied_status' => Order::STATUS_REJECTED]);
        $deleted = $this->order($user);
        $deleted->delete();
        $filter = ['custom_validation' => [['constraint' => 'whereIn', 'table' => 'statuses', 'value' => ['statuses_id', [Order::STATUS_REJECTED]]]]];

        $this->assertSame([$rejected->id], $this->found('orders', $user->username, $filter));
        $this->assertEqualsCanonicalizing([$pending->id, $rejected->id], $this->found('orders', $user->username));
        $this->assertSame([], $this->found('orders', '#' . $deleted->id));
    }

    public function test_a_search_can_be_sorted_by_customer(): void
    {
        $user = $this->customer();
        $order = $this->order($user);

        $this->assertSame([$order->id], $this->found('orders', $user->username, ['sort_by' => 'users_id', 'sort_by_direction' => 'asc']));
    }

    /** The product filter lists every product whatever was searched for. */
    public function test_the_search_does_not_shorten_the_filter_lists(): void
    {
        $variation = $this->createVariation(5);
        $view = $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl('products') . '?custom_search=nothing-' . uniqid());

        $this->assertTrue($view->viewData('extra_variables')['products']->contains('id', $variation->product_id));
    }

    // --- CMS-013 ---

    public function test_orders_and_top_ups_of_a_deleted_customer_still_name_them(): void
    {
        $user = $this->customer();
        $order = $this->order($user);
        $transfer = $this->topUp($user);
        $user->delete();
        $name = $user->username . ' (deleted)';
        $admin = $this->cmsAdmin();

        foreach (['orders', 'credits-transfer', "orders/{$order->id}", "credits-transfer/{$transfer->id}", "orders/{$order->id}/edit", "credits-transfer/{$transfer->id}/edit"] as $path) {
            $html = $this->actingAs($admin, 'admin')->get($this->cmsUrl($path))->assertOk()->getContent();
            $this->assertStringContainsString($name, $html, $path);
        }

        $form = $this->actingAs($admin, 'admin')->get($this->cmsUrl("credits-transfer/{$transfer->id}/edit"))->getContent();
        $this->assertStringContainsString('value="' . $user->id . '" selected>' . $name, $form);

        $this->actingAs($admin, 'admin')->putJson($this->cmsUrl("credits-transfer/{$transfer->id}"), [
            'users_id' => $user->id, 'credits_types_id' => $transfer->credits_types_id, 'amount' => 7, 'statuses_id' => 2, 'rejected_reason' => 'no',
        ])->assertOk();
        $this->assertSame(2, (int) $transfer->fresh()->statuses_id);
    }

    public function test_a_customer_who_is_not_deleted_is_shown_as_before(): void
    {
        $order = $this->order($user = $this->customer());

        $html = $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl('orders'))->getContent();
        $this->assertStringContainsString($user->username, $html);
        $this->assertStringNotContainsString($user->username . ' (deleted)', $html);
    }
}
