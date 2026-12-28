<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The homepage banner can have background images and videos. Adds the video, lets a slide have
 * no image (the banner is then plain red), and tells staff in the form what is shown when.
 */
return new class extends Migration
{
    private const VIDEO = [
        'name' => 'video',
        'migration_type' => 'string',
        'form_field' => 'file',
        'form_field_additionals_1' => null,
        'form_field_additionals_2' => null,
        'description' => 'Optional. Shown instead of the image, always without sound. MP4 (H.264) or WebM, at most 20 MB. Keep it short and under 5 MB if you can: phones download the whole file. Add an image too: it shows while the video loads and to visitors who turned animations off.',
        'hide_index' => 0,
        'hide_create' => 0,
        'hide_edit' => 0,
        'hide_show' => 0,
        'nullable' => '1',
        'unique' => '0',
    ];

    private const IMAGE_HINT = 'Background of the homepage banner. Best size 1920 x 1080, at most 5 MB. With two or more slides the banner moves by itself, with one it stays still, and with no image or video it is plain red.';

    private const TITLE_HINT = 'The homepage shows the title, subtitle and description of the first slide only. On the other slides the title is just a name for this list.';

    public function up(): void
    {
        if (!Schema::hasColumn('banner_swiper', 'video')) {
            Schema::table('banner_swiper', fn (Blueprint $table) => $table->string('video')->nullable()->after('image'));
        }

        // Registered, or the next CMS page save drops the column.
        $this->editFields('fields', function (array $fields) {
            $fields = $this->merge($fields, 'image', ['nullable' => '1', 'description' => self::IMAGE_HINT]);

            return in_array('video', array_column($fields, 'name'), true) ? $fields : [...$fields, self::VIDEO];
        });
        $this->editFields('translatable_fields', fn (array $fields) => $this->merge(
            $this->merge($fields, 'title', ['description' => self::TITLE_HINT]),
            'subtitle',
            ['nullable' => '1']
        ));
    }

    public function down(): void
    {
        $this->editFields('fields', fn (array $fields) => array_values(array_filter(
            $this->merge($fields, 'image', ['nullable' => '0', 'description' => null]),
            fn ($field) => $field['name'] !== 'video'
        )));
        $this->editFields('translatable_fields', fn (array $fields) => $this->merge(
            $this->merge($fields, 'title', ['description' => null]),
            'subtitle',
            ['nullable' => '0']
        ));

        if (Schema::hasColumn('banner_swiper', 'video')) {
            Schema::table('banner_swiper', fn (Blueprint $table) => $table->dropColumn('video'));
        }
    }

    private function merge(array $fields, string $name, array $values): array
    {
        return array_map(fn ($field) => $field['name'] === $name ? array_merge($field, $values) : $field, $fields);
    }

    private function editFields(string $column, callable $edit): void
    {
        $page = DB::table('cms_pages')->where('route', 'banner-swiper')->first();
        if ($page) {
            DB::table('cms_pages')->where('id', $page->id)->update([$column => json_encode($edit(json_decode($page->{$column}, true) ?: []))]);
        }
    }
};
