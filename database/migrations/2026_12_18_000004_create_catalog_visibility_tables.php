<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which user types may see a product or a variation.
 *
 * Four app-owned tables, deliberately NOT registered in cms_pages: a CMS page-schema save
 * drops and retypes the columns of every registered table, and the vendor drops a select-
 * multiple pivot together with its data when the field is unregistered. Unregistered tables
 * are out of its reach.
 *
 * Semantics: no row in *_visibility = visible to everyone (today's behaviour, so nothing
 * changes until an admin sets one). A row = restricted to its allow-list: `public` admits
 * guests and customers with no user type, each *_user_types row admits that type. Deleting a
 * user type removes only its allow row, so the item never silently becomes public.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_visibility')) {
            Schema::create('product_visibility', function (Blueprint $table) {
                $table->unsignedInteger('product_id')->primary();
                $table->boolean('public')->default(false);
                $table->timestamps();

                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('product_visibility_user_types')) {
            Schema::create('product_visibility_user_types', function (Blueprint $table) {
                $table->unsignedInteger('product_id');
                $table->unsignedInteger('user_types_id');

                $table->primary(['product_id', 'user_types_id']);
                $table->index('user_types_id');
                $table->foreign('product_id')->references('product_id')->on('product_visibility')->cascadeOnDelete();
                $table->foreign('user_types_id')->references('id')->on('user_types')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('variation_visibility')) {
            Schema::create('variation_visibility', function (Blueprint $table) {
                $table->unsignedInteger('products_variations_id')->primary();
                $table->boolean('public')->default(false);
                $table->timestamps();

                $table->foreign('products_variations_id')->references('id')->on('products_variations')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('variation_visibility_user_types')) {
            Schema::create('variation_visibility_user_types', function (Blueprint $table) {
                $table->unsignedInteger('products_variations_id');
                $table->unsignedInteger('user_types_id');

                $table->primary(['products_variations_id', 'user_types_id']);
                $table->index('user_types_id');
                $table->foreign('products_variations_id', 'vvut_variation_fk')->references('products_variations_id')->on('variation_visibility')->cascadeOnDelete();
                $table->foreign('user_types_id', 'vvut_user_type_fk')->references('id')->on('user_types')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('variation_visibility_user_types');
        Schema::dropIfExists('variation_visibility');
        Schema::dropIfExists('product_visibility_user_types');
        Schema::dropIfExists('product_visibility');
    }
};
