<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional storefront two-factor (task 13). App-owned tables, deliberately NOT columns on `users`:
 * `users` is a CMS page, and a page-schema save drops or retypes any column it does not know.
 * Neither table is CMS-registered. Both cascade with the user, so a hard purge cleans up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('user_two_factor')) {
            Schema::create('user_two_factor', function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
                $table->text('secret');
                $table->text('recovery_codes')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->unsignedBigInteger('last_used_timestep')->nullable();
                $table->timestamp('recovery_codes_generated_at')->nullable();
                $table->timestamps();

                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('user_two_factor_devices')) {
            Schema::create('user_two_factor_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('user_id');
                $table->char('token_hash', 64)->unique();
                $table->string('user_agent', 191)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('created_at')->nullable();

                $table->index('user_id');
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_two_factor_devices');
        Schema::dropIfExists('user_two_factor');
    }
};
