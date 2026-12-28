<?php

namespace App\Services\Cms;

/**
 * Declarative record of the schema facts the hellotree CMS cannot preserve.
 *
 * The CMS rebuilds a table from `cms_pages.fields` on every page-schema save. Two
 * of the things it does are impossible to express through that field list:
 *
 *   - the column TYPE is re-asserted from an argument-less Blueprint call
 *     (CmsPagesController.php:382-390), so `decimal` always means `decimal(8,2)`
 *     and there is no way to say `decimal(20,8)`;
 *   - the column is forced NULLable regardless of the `nullable` flag (:388,
 *     `? 'nullable' : 'nullable'` — a vendor typo), so `NOT NULL` never survives.
 *
 * Indexes and foreign keys are NOT rebuilt or dropped by the CMS (editDatabase
 * issues no dropIndex/dropForeign); they only die as collateral when their column
 * is dropped. They are listed here anyway so that `cms:repair-schema --check` can
 * act as a standing regression net after any schema work.
 *
 * This file is the single source of truth: both SchemaGuard and the migrations that
 * introduce these facts read from it, so the two cannot drift apart.
 */
class SchemaManifest
{
    /**
     * @return array<string, array{
     *     columns?: array<string, array{type: string, null?: bool, default?: string|null, collation?: string}>,
     *     indexes?: array<string, array{columns: array<int,string>, unique?: bool}>,
     * }>
     */
    public static function tables(): array
    {
        return [
            'users' => [
                'columns' => [
                    // All three were DOUBLE(8,2) and NULLable with no default. The
                    // cumulative ones especially need headroom beyond the CMS's
                    // implicit decimal(8,2).
                    'credits_balance' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                    'total_purchases' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                    'received_amount' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                ],
            ],

            'credits_transfer' => [
                'columns' => [
                    // Was INT: a $10.50 top-up was stored and credited as $10.
                    'amount' => ['type' => 'decimal(12,2)', 'null' => false, 'default' => '0.00'],
                    'credits_applied_status' => ['type' => 'tinyint(3) unsigned', 'null' => true],
                ],
            ],

            'product_price_variations' => [
                'columns' => [
                    'price' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                    'profit_percentage' => ['type' => 'decimal(8,3)', 'null' => true],
                ],
                'indexes' => [
                    // One price per (variation, user type): the Price matrix upserts on it,
                    // and a second row would be silently ignored by firstWhere().
                    'product_price_variations_variation_user_type_unique' => [
                        'columns' => ['products_variations_id', 'user_types_id'],
                        'unique' => true,
                    ],
                ],
            ],

            'products_variations' => [
                'columns' => [
                    'input_fields' => ['type' => 'json', 'null' => true],
                    'price' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                    'profit_percentage' => ['type' => 'decimal(8,3)', 'null' => true],
                    // cost_price is deliberately absent: it stays DOUBLE so sub-cent
                    // Perfect-Panel unit costs are not rounded to zero.
                    // The supplier unit cost of record. `decimal` in cms_pages would
                    // narrow this to (8,2); a Perfect-Panel Default service priced at
                    // rate/1000 is legitimately sub-cent, and rounding it to 0.00
                    // makes computeSellingPrice() publish the product for free.
                    // Registered as `double` in cms_pages to survive the type loop
                    // without that rounding; restored to exact decimal here.
                    'external_price' => ['type' => 'decimal(20,8)', 'null' => true],
                    // supplier_status needs no entry here: it's a nullable string
                    // with no default to protect, and `string` round-trips to
                    // varchar(191) cleanly through the CMS's type loop.
                ],
                'indexes' => [
                    'products_variations_external_id_index' => ['columns' => ['external_id']],
                    // The sync's (source, external_id) variation lookup, now that a
                    // supplier variation can sit under an admin-made product.
                    'products_variations_external_source_id_index' => ['columns' => ['external_source', 'external_id']],
                ],
            ],

            'fixed_settings' => [
                'columns' => [
                    // LBP→USD divisors. Registered as `decimal` in cms_pages, which
                    // would narrow them to (8,2) — silently changing the exchange rate
                    // used to price two entire supplier catalogues.
                    'lbp_per_usd' => ['type' => 'decimal(20,4)', 'null' => true],
                    'usharez_lbp_per_usd' => ['type' => 'decimal(20,4)', 'null' => true],
                    'default_profit_percentage' => ['type' => 'decimal(8,3)', 'null' => false, 'default' => '0.000'],
                    // Accounting rate for the sales report; registered as `double`.
                    'report_lbp_per_usd' => ['type' => 'decimal(20,4)', 'null' => true],
                ],
            ],

            'products' => [
                'indexes' => [
                    'products_external_source_id_index' => ['columns' => ['external_source', 'external_id']],
                ],
            ],

            'orders' => [
                'columns' => [
                    'external_response' => ['type' => 'json', 'null' => true],
                    'recipient_inputs' => ['type' => 'json', 'null' => true],
                    // Money. The CMS can only express `decimal`, which means
                    // decimal(8,2) — a $999,999.99 ceiling. Restored to the real
                    // width here after every page save.
                    'total_price' => ['type' => 'decimal(12,3)', 'null' => false, 'default' => '0.000'],
                    'credits_applied_status' => ['type' => 'tinyint(3) unsigned', 'null' => true],
                    // Task 07 cost snapshot. Registered as `double`, which the vendor round-trips
                    // without narrowing; the real width is restored here.
                    'cost_total' => ['type' => 'decimal(16,6)', 'null' => true],
                    // Compared exactly: "SHOP-a1" and "SHOP-A1" are two orders. The CMS
                    // rebuilds the column with the table's case-insensitive collation.
                    'client_order_id' => ['type' => 'varchar(191)', 'null' => true, 'collation' => 'utf8mb4_bin'],
                ],
                'indexes' => [
                    // Period scans for the sales report (the (users_id, created_at) index cannot serve an all-customer range).
                    'orders_created_at_index' => ['columns' => ['created_at'], 'unique' => false],
                    // The status poll (every 5 minutes, per supplier) and the Supplier health counts.
                    'orders_external_source_status_index' => ['columns' => ['external_source', 'external_status'], 'unique' => false],
                    // The fulfillment re-entry guard. Losing this unique constraint
                    // would allow a retried job to place a duplicate supplier order.
                    'orders_external_order_uuid_unique' => ['columns' => ['external_order_uuid'], 'unique' => true],
                    // The reseller API's retry guard: a repeated POST /v1/orders with the
                    // same client_order_id must find the first order, never debit twice.
                    'orders_user_client_order_unique' => ['columns' => ['users_id', 'client_order_id'], 'unique' => true],
                ],
            ],

            'supplier_categories' => [
                'columns' => [
                    'source' => ['type' => 'varchar(191)', 'null' => false, 'default' => 'yassen'],
                    'import_enabled' => ['type' => 'tinyint(1)', 'null' => true, 'default' => '0'],
                    // The DEFAULT is what matters here. The CMS strips NOT NULL from
                    // every registered column, so an admin ticking nothing must still
                    // mean "not grouped" — a lost default would leave NULL, and a
                    // future non-boolean-cast read of NULL is the kind of thing that
                    // quietly changes how a whole category imports.
                    'group_as_single_product' => ['type' => 'tinyint(1)', 'null' => true, 'default' => '0'],
                ],
                'indexes' => [
                    'supplier_categories_source_external_unique' => [
                        'columns' => ['source', 'external_id'],
                        'unique' => true,
                    ],
                ],
            ],
        ];
    }

    /** Tables this manifest knows about. */
    public static function tableNames(): array
    {
        return array_keys(self::tables());
    }

    /** @return array<string, mixed>|null */
    public static function for(string $table): ?array
    {
        return self::tables()[$table] ?? null;
    }
}
