<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `orders.client_order_id` is the reseller's own reference (and the storefront's checkout
 * key). It was compared with the table's case- and accent-insensitive collation, so
 * "SHOP-a1", "SHOP-A1" and "SHOP-Á1" were one order: the second and third calls answered 200
 * with the first order and nothing new was placed.
 *
 * A binary collation makes both the lookup and UNIQUE (users_id, client_order_id) exact. It
 * can only tell apart rows that were equal before, so the unique index stays valid and no row
 * changes. The CMS rebuilds the column with the table collation on a page save; SchemaManifest
 * (`collation`) is what puts it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'client_order_id')) {
            DB::statement('ALTER TABLE `orders` MODIFY COLUMN `client_order_id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL');
        }
    }

    public function down(): void
    {
        // Fails, on purpose, if two references of one customer now differ only by case or
        // accent: going back would merge two real orders under one reference.
        if (Schema::hasColumn('orders', 'client_order_id')) {
            DB::statement('ALTER TABLE `orders` MODIFY COLUMN `client_order_id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL');
        }
    }
};
