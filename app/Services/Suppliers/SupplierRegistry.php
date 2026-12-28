<?php

namespace App\Services\Suppliers;

use App\Services\Suppliers\Connectors\AlloSharejleConnector;
use App\Services\Suppliers\Connectors\BycelConnector;
use App\Services\Suppliers\Connectors\OneXPanelConnector;
use App\Services\Suppliers\Connectors\SwiftConnector;
use App\Services\Suppliers\Connectors\TopupappConnector;
use App\Services\Suppliers\Connectors\UmanageConnector;
use App\Services\Suppliers\Connectors\UsharezConnector;
use App\Services\Suppliers\Connectors\UsharezMobileZoneConnector;
use App\Services\Suppliers\Connectors\YassenConnector;
use App\Services\Suppliers\Contracts\SupplierConnector;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves a product/order's `external_source` key to its SupplierConnector.
 * Connectors are built through the container so their own dependencies (HTTP
 * clients) are injected. Bound as a singleton in AppServiceProvider.
 */
class SupplierRegistry
{
    /** @var array<string, class-string<SupplierConnector>> */
    private const MAP = [
        YassenConnector::KEY => YassenConnector::class,
        SwiftConnector::KEY => SwiftConnector::class,
        OneXPanelConnector::KEY => OneXPanelConnector::class,
        UsharezConnector::KEY => UsharezConnector::class,
        UmanageConnector::KEY => UmanageConnector::class,
        BycelConnector::KEY => BycelConnector::class,
        AlloSharejleConnector::KEY => AlloSharejleConnector::class,
        TopupappConnector::KEY => TopupappConnector::class,
        UsharezMobileZoneConnector::KEY => UsharezMobileZoneConnector::class,
    ];

    /**
     * Source keys whose connector is the Yassen platform (Yassen, Allo Sharejle, any future
     * tenant). They send `quantity x {KEY}_QTY_MULTIPLIER`, so the supplier's min/max/step are
     * converted back to our units. Derived from the class, so a new tenant cannot be forgotten.
     *
     * @return string[]
     */
    public static function qtyMultiplierSources(): array
    {
        static $keys = null;

        return $keys ??= array_keys(array_filter(
            self::MAP,
            fn (string $class) => is_a($class, YassenConnector::class, true)
        ));
    }

    public function __construct(private Container $container)
    {
    }

    public function has(string $key): bool
    {
        return isset(self::MAP[$key]);
    }

    /**
     * Every registered source key.
     *
     * @return string[]
     */
    public static function keys(): array
    {
        return array_keys(self::MAP);
    }

    public function get(?string $key): ?SupplierConnector
    {
        if ($key === null || !isset(self::MAP[$key])) {
            return null;
        }
        return $this->container->make(self::MAP[$key]);
    }

    /**
     * Every registered connector.
     *
     * @return SupplierConnector[]
     */
    public function all(): array
    {
        return array_map(fn ($class) => $this->container->make($class), array_values(self::MAP));
    }

    /**
     * Connectors whose sync is both enabled and configured.
     *
     * @return SupplierConnector[]
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (SupplierConnector $c) => $c->isEnabled() && $c->isConfigured()
        ));
    }

    /**
     * Suppliers that are switched off but still hold open orders: pending at the supplier, or
     * approved and never sent. Their orders are still followed and still shown to staff. Nothing
     * new is bought from them.
     *
     * @return SupplierConnector[]
     */
    public function switchedOffHoldingOrders(): array
    {
        $holding = \App\Order::withoutGlobalScope('cms_draft_flag')
            ->whereNotNull('external_source')
            ->where(fn ($q) => $q
                ->where('external_status', SupplierOrderResult::PENDING)
                ->orWhere(fn ($u) => $u->where('statuses_id', \App\Order::STATUS_APPROVED)->whereNull('external_order_id')))
            ->distinct()
            ->pluck('external_source')
            ->all();

        return array_values(array_filter(
            $this->all(),
            fn (SupplierConnector $c) => !$c->isEnabled() && in_array($c->key(), $holding, true)
        ));
    }
}
