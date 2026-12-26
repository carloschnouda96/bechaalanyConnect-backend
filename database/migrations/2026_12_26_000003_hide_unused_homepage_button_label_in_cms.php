<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "View all button label" was a required field on Homepage settings that no page prints.
 * Hidden, never unregistered: a CMS page save drops any column missing from cms_pages.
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
        $page = DB::table('cms_pages')->where('route', 'homepage-settings')->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->translatable_fields, true);
        foreach ($fields as $i => $field) {
            if ($field['name'] === 'view_all_button_label') {
                $fields[$i]['hide_edit'] = $hidden;
                $fields[$i]['hide_create'] = $hidden;
            }
        }

        DB::table('cms_pages')->where('id', $page->id)->update(['translatable_fields' => json_encode($fields)]);
    }
};
