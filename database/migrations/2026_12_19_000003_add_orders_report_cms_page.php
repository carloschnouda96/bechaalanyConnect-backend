<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registers the Sales report page (task 07). The cms_pages row is required: without it
 * CmsAdminMiddleware 403s every role admin (super admins skip the check). Slotted into the Sales
 * section after credits-transfer; no role gets a permission row by default — cost, profit and
 * customer details are more sensitive than the Orders list, so a super admin grants it per role.
 */
return new class extends Migration
{
    private const ROUTE = 'orders-report';

    public function up(): void
    {
        if (DB::table('cms_pages')->where('route', self::ROUTE)->exists()) {
            return;
        }

        $after = DB::table('cms_pages')->where('route', 'credits-transfer')->first()
            ?? DB::table('cms_pages')->where('route', 'orders')->first();
        $position = $after ? (int) $after->ht_pos + 1 : (int) DB::table('cms_pages')->max('ht_pos') + 1;

        DB::table('cms_pages')->where('ht_pos', '>=', $position)->increment('ht_pos');

        DB::table('cms_pages')->insert([
            'icon' => 'fa-print',
            'display_name' => 'Sales report',
            'display_name_plural' => 'Sales report',
            'route' => self::ROUTE,
            'custom_page' => 1,
            'hidden' => 0,
            'parent_title' => $after->parent_title ?? 'Sales',
            'parent_icon' => $after->parent_icon ?? 'fa-shopping-cart',
            'ht_pos' => $position,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('cms_pages')->where('route', self::ROUTE)->first();
        if (!$row) {
            return;
        }
        DB::table('cms_pages')->where('route', self::ROUTE)->delete();
        DB::table('cms_pages')->where('ht_pos', '>', $row->ht_pos)->decrement('ht_pos');
    }
};
