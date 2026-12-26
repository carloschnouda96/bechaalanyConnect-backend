<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A receipt is the customer's proof of payment, so staff see it on the top-up form
 * (credits-transfer/form.blade.php) and cannot replace or remove it. The vendor's upload
 * also put a replacement on the public disk, readable without signing in. Hidden from the
 * edit form, never unregistered: a CMS page save drops any column missing from
 * cms_pages.fields.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setHidden(1);
    }

    public function down(): void
    {
        $this->setHidden(0);
    }

    private function setHidden(int $hidden): void
    {
        $page = DB::table('cms_pages')->where('route', 'credits-transfer')->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->fields, true);
        foreach ($fields as $i => $field) {
            if ($field['name'] === 'receipt_image') {
                $fields[$i]['hide_edit'] = $hidden;
            }
        }

        DB::table('cms_pages')->where('id', $page->id)->update(['fields' => json_encode($fields)]);
    }
};
