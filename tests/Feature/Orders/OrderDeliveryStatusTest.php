<?php

namespace Tests\Feature\Orders;

use App\ApiKey;
use App\Models\User;
use App\Order;
use App\ProductsVariation;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * "Completed" and "Delivered" mean the customer has the goods. An approved supplier order
 * has only been handed to the supplier, so it is reported as still in progress until the
 * supplier confirms (QA SUP-F02, SUP-F03).
 */
class OrderDeliveryStatusTest extends TestCase
{
    use CreatesCatalog;

    private function customer(): User
    {
        $user = User::create([
            'username' => 'dlv_' . uniqid(),
            'email' => 'dlv_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 100,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['api_enabled' => 1])->save();

        return $user;
    }

    private function supplierVariation(): ProductsVariation
    {
        $variation = $this->createVariation(5);
        $variation->forceFill(['external_source' => 'yassen', 'external_id' => 'svc-' . uniqid()])->save();

        return $variation->refresh();
    }

    private function order(User $user, ProductsVariation $variation, int $status, array $extra = []): Order
    {
        return Order::create($extra + [
            'users_id' => $user->id,
            'product_variation_id' => $variation->id,
            'quantity' => 1,
            'total_price' => 5,
            'statuses_id' => $status,
            'credits_applied_status' => $status,
            'source' => 'api',
        ]);
    }

    /** @return array<string, array{0: bool, 1: int, 2: array, 3: string, 4: string}> */
    public static function cases(): array
    {
        return [
            'manual, waiting for an admin' => [false, Order::STATUS_PENDING, [], 'pending', 'pending'],
            'manual, approved' => [false, Order::STATUS_APPROVED, [], 'completed', 'delivered'],
            'manual, rejected' => [false, Order::STATUS_REJECTED, [], 'rejected', 'rejected'],
            'supplier, approved, not sent yet' => [true, Order::STATUS_APPROVED, [], 'pending', 'processing'],
            'supplier, approved, supplier still working' => [true, Order::STATUS_APPROVED, ['external_source' => 'yassen', 'external_order_id' => '77', 'external_status' => 'pending'], 'pending', 'processing'],
            'supplier, approved, outcome unknown' => [true, Order::STATUS_APPROVED, ['external_source' => 'yassen', 'external_order_id' => 'parked-x', 'external_status' => 'pending'], 'pending', 'processing'],
            'supplier, delivered' => [true, Order::STATUS_APPROVED, ['external_source' => 'yassen', 'external_order_id' => '77', 'external_status' => 'completed'], 'completed', 'delivered'],
            'supplier, refused and refunded' => [true, Order::STATUS_REJECTED, ['external_source' => 'yassen', 'external_order_id' => '77', 'external_status' => 'failed'], 'rejected', 'rejected'],
            'supplier, waiting for an admin' => [true, Order::STATUS_PENDING, [], 'pending', 'pending'],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_reseller_api_says_completed_only_when_delivered(bool $supplier, int $status, array $extra, string $apiStatus, string $delivery): void
    {
        $user = $this->customer();
        $order = $this->order($user, $supplier ? $this->supplierVariation() : $this->createVariation(5), $status, $extra);
        [, $key] = ApiKey::issue($user, 'test');

        $this->withHeader('Authorization', 'Bearer ' . $key)->getJson('/api/v1/orders/' . $order->id)
            ->assertOk()
            ->assertJsonPath('data.status', $apiStatus);
    }

    #[DataProvider('cases')]
    public function test_the_customer_order_carries_its_delivery_status(bool $supplier, int $status, array $extra, string $apiStatus, string $delivery): void
    {
        $user = $this->customer();
        $order = $this->order($user, $supplier ? $this->supplierVariation() : $this->createVariation(5), $status, $extra);
        Sanctum::actingAs($user);

        $this->getJson('/api/en/user/orders/' . $order->id)
            ->assertOk()
            ->assertJsonPath('delivery_status', $delivery);
    }

    public function test_codes_are_not_released_by_the_api_before_delivery(): void
    {
        $user = $this->customer();
        $order = $this->order($user, $this->supplierVariation(), Order::STATUS_APPROVED, [
            'external_source' => 'yassen', 'external_order_id' => '77', 'external_status' => 'pending',
            'code' => '<ul><li>EARLY-1</li></ul>',
        ]);
        [, $key] = ApiKey::issue($user, 'test');

        $this->withHeader('Authorization', 'Bearer ' . $key)->getJson('/api/v1/orders/' . $order->id)
            ->assertOk()
            ->assertJsonPath('data.codes', []);
    }

    public function test_the_api_status_filter_follows_the_reported_status(): void
    {
        $user = $this->customer();
        $waiting = $this->order($user, $this->supplierVariation(), Order::STATUS_APPROVED, ['external_source' => 'yassen', 'external_order_id' => '1', 'external_status' => 'pending']);
        $unsent = $this->order($user, $this->supplierVariation(), Order::STATUS_APPROVED);
        $delivered = $this->order($user, $this->supplierVariation(), Order::STATUS_APPROVED, ['external_source' => 'yassen', 'external_order_id' => '2', 'external_status' => 'completed']);
        $manual = $this->order($user, $this->createVariation(5), Order::STATUS_APPROVED);
        $review = $this->order($user, $this->createVariation(5), Order::STATUS_PENDING);
        [, $key] = ApiKey::issue($user, 'test');

        $ids = fn (string $status) => collect($this->withHeader('Authorization', 'Bearer ' . $key)
            ->getJson('/api/v1/orders?status=' . $status)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$delivered->id, $manual->id], $ids('completed'));
        $this->assertSame([$waiting->id, $unsent->id, $review->id], $ids('pending'));
    }
}
