<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

use Astrotomic\Translatable\Contracts\Translatable as TranslatableContract;
use Astrotomic\Translatable\Translatable;

class HomepageSetting extends Model  implements TranslatableContract
{
    use Translatable;

    protected $table = 'homepage_settings';

    protected $guarded = ['id'];

    protected $hidden = ['translations'];

    public $translatedAttributes = ["whatsapp_text", "categories_section_title", "view_all_button_label", "featured_products_section_title", "latest_products_section_title", "whatsapp_channel_button_text"];

    protected static function booted()
    {
        static::addGlobalScope('cms_draft_flag', function (Builder $builder) {
            $builder->where('homepage_settings.cms_draft_flag', '!=', 1);
        });
    }
    public function featured_products()
    {
        return $this->belongsToMany('App\Product', 'featured_product_homepage_setting', 'homepage_setting_id', 'product_id')->orderByRaw('featured_product_homepage_setting.ht_pos IS NULL')->orderBy('featured_product_homepage_setting.ht_pos');
    }
    public function homepage_categories() { return $this->belongsToMany('App\Category', 'homepage_category_homepage_setting', 'homepage_setting_id', 'category_id')->orderByRaw('homepage_category_homepage_setting.ht_pos IS NULL')->orderBy('homepage_category_homepage_setting.ht_pos'); }

    /* Start custom functions */

    // Below the marker so a hellotree CMS page-schema save cannot rewrite it away.
    public $with = ['featured_products'];



    /* End custom functions */
}
