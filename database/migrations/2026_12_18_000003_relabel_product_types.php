<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Direct Recharge" (type 1) asks the customer for a user / player ID, but it is also the
 * phrase everyone uses for an Alfa or touch top-up, which is a PHONE product (type 3). An
 * admin creating "Alfa Direct Recharge" naturally picked it, and the storefront then asked
 * for a User ID instead of a phone number. The select now says what each type asks for.
 *
 * Titles only: ids and slugs are untouched, and no code reads the title (it branches on ids).
 * A title an admin has since edited is left alone.
 */
return new class extends Migration
{
    private const LABELS = [
        1 => ['Direct Recharge', 'Direct Recharge: user / player ID'],
        2 => ['Recharge By Code', 'Recharge By Code: no input, a code is delivered'],
        3 => ['Telecommunication Charge', 'Telecom Recharge: phone number'],
        4 => ['Coin Recharge', 'Coin Recharge: player ID + coin amount'],
        5 => ['Social Media Service', 'Social Media Service: link + amount'],
    ];

    public function up(): void
    {
        foreach (self::LABELS as $id => [$old, $new]) {
            DB::table('product_type')->where('id', $id)->where('title', $old)->update(['title' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::LABELS as $id => [$old, $new]) {
            DB::table('product_type')->where('id', $id)->where('title', $new)->update(['title' => $old, 'updated_at' => now()]);
        }
    }
};
