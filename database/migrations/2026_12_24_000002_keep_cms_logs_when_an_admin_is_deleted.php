<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The CMS log is the record of who edited which order, top-up or price. Two foreign keys
 * erased it in one click:
 *
 *  - cms_logs.admin_id       ON DELETE CASCADE: deleting an admin deleted everything they did;
 *  - admins.admin_role_id    ON DELETE CASCADE: deleting a role deleted every admin in it, and
 *                            through the first key their history too.
 *
 * cms_logs loses its key to admins (like admin_two_factor_events, the trail must outlive the
 * account) and gains admin_email, filled when the admin is deleted so the row still names
 * someone. A role with admins can no longer be deleted at all: RESTRICT here, and a clear
 * refusal in Cms\AdminRolesController before it gets this far.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->hasForeignKey('cms_logs', 'cms_logs_admin_id_foreign')) {
            Schema::table('cms_logs', fn (Blueprint $table) => $table->dropForeign('cms_logs_admin_id_foreign'));
        }
        if (! Schema::hasColumn('cms_logs', 'admin_email')) {
            Schema::table('cms_logs', fn (Blueprint $table) => $table->string('admin_email')->nullable()->after('admin_id'));
        }

        if ($this->deleteRule('admins', 'admins_admin_role_id_foreign') !== 'RESTRICT') {
            if ($this->hasForeignKey('admins', 'admins_admin_role_id_foreign')) {
                Schema::table('admins', fn (Blueprint $table) => $table->dropForeign('admins_admin_role_id_foreign'));
            }
            Schema::table('admins', fn (Blueprint $table) => $table->foreign('admin_role_id', 'admins_admin_role_id_foreign')
                ->references('id')->on('admin_roles')->onDelete('restrict'));
        }
    }

    public function down(): void
    {
        // The log rows of deleted admins cannot satisfy the old key, so it is not put back.
        if ($this->deleteRule('admins', 'admins_admin_role_id_foreign') === 'RESTRICT') {
            Schema::table('admins', fn (Blueprint $table) => $table->dropForeign('admins_admin_role_id_foreign'));
            Schema::table('admins', fn (Blueprint $table) => $table->foreign('admin_role_id', 'admins_admin_role_id_foreign')
                ->references('id')->on('admin_roles')->onDelete('cascade'));
        }
    }

    private function hasForeignKey(string $table, string $name): bool
    {
        return $this->deleteRule($table, $name) !== null;
    }

    private function deleteRule(string $table, string $name): ?string
    {
        return DB::selectOne(
            'SELECT DELETE_RULE AS r FROM information_schema.REFERENTIAL_CONSTRAINTS
              WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $name]
        )?->r;
    }
};
