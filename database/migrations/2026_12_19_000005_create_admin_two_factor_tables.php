<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mandatory two-factor for CMS admins (task 14). App-owned tables, never `cms_pages` data tables
 * and never columns on `admins` (CmsAdminMiddleware serialises every `admins` column into the views).
 * No foreign key to `admins`: the role cascade and the vendor destroy bypass Eloquent, and the
 * event trail must outlive a deleted admin.
 */
return new class extends Migration
{
    private const ROUTE = 'admin-security';

    public function up(): void
    {
        if (!Schema::hasTable('admin_two_factor')) {
            Schema::create('admin_two_factor', function (Blueprint $table) {
                $table->unsignedInteger('admin_id')->primary();
                $table->text('secret');
                $table->text('recovery_codes')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->unsignedBigInteger('last_used_timestep')->nullable();
                $table->timestamp('recovery_codes_generated_at')->nullable();
                $table->unsignedInteger('session_epoch')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('admin_two_factor_events')) {
            Schema::create('admin_two_factor_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('admin_id')->index();
                $table->string('admin_email', 191)->nullable();
                $table->unsignedInteger('actor_admin_id')->nullable();
                $table->string('actor_type', 16)->default('self');
                $table->string('event', 40);
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Super-admin-only page: `hidden` zeroes a role admin's permissions on it.
        if (!DB::table('cms_pages')->where('route', self::ROUTE)->exists()) {
            $after = DB::table('cms_pages')->where('route', 'logs')->first();
            $position = $after ? (int) $after->ht_pos + 1 : (int) DB::table('cms_pages')->max('ht_pos') + 1;
            DB::table('cms_pages')->where('ht_pos', '>=', $position)->increment('ht_pos');
            DB::table('cms_pages')->insert([
                'icon' => 'fa-shield',
                'display_name' => 'Admin security',
                'display_name_plural' => 'Admin security',
                'route' => self::ROUTE,
                'custom_page' => 1,
                'hidden' => 1,
                'parent_title' => $after->parent_title ?? null,
                'parent_icon' => $after->parent_icon ?? null,
                'ht_pos' => $position,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $row = DB::table('cms_pages')->where('route', self::ROUTE)->first();
        if ($row) {
            DB::table('cms_pages')->where('route', self::ROUTE)->delete();
            DB::table('cms_pages')->where('ht_pos', '>', $row->ht_pos)->decrement('ht_pos');
        }
        Schema::dropIfExists('admin_two_factor_events');
        Schema::dropIfExists('admin_two_factor');
    }
};
