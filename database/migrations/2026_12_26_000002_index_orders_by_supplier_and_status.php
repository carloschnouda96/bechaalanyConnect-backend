<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier status poll runs every 5 minutes for each supplier and read every order ever
 * placed, as did the counts on Supplier health.
 */
return new class extends Migration
{
    private const INDEX = 'orders_external_source_status_index';

    public function up(): void
    {
        // schema.sql already holds it on a database built from the dump.
        if (!$this->exists()) {
            Schema::table('orders', fn (Blueprint $table) => $table->index(['external_source', 'external_status'], self::INDEX));
        }
    }

    public function down(): void
    {
        if ($this->exists()) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }

    private function exists(): bool
    {
        return DB::select('SHOW INDEX FROM orders WHERE Key_name = ?', [self::INDEX]) !== [];
    }
};
