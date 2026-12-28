<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SanitizeCmsListFilters;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The vendor list, with a search that also finds an order or top-up by its number or customer and
 * a product or variation by its name. The vendor looks at the columns of the page's own table
 * only, and a name lives in the translation table.
 *
 * Its search is bare orWhere()s, so nothing can be added to it: it is switched off for the query
 * and replaced by one group. A global scope for the reason given in SupplierImportsController.
 */
class ListSearchController extends Controller
{
    /** Where a translated name is stored: [table, foreign key]. */
    private const NAMES = [
        'products' => ['products_translations', 'product_id'],
        'products-variations' => ['products_variations_translations', 'products_variation_id'],
    ];

    public const PAGES = ['orders', 'credits-transfer', 'products', 'products-variations'];

    public function index(Request $request, CmsPageController $cms, string $route)
    {
        $term = $request->input('custom_search');
        if (!is_string($term) || trim($term) === '') {
            return $cms->index($route);
        }

        $page = CmsPage::where('route', $route)->firstOrFail();
        $model = 'App\\' . $page->model_name;
        // A role admin searches what the list shows them, or the search would confirm the rest.
        $isSuper = $request->attributes->get('admin')['admin_role_id'] === null;

        $active = true;
        $model::addGlobalScope('cms_list_search', function (Builder $query) use (&$active, $page, $term, $isSuper) {
            // The same model also fills the filter lists, which must stay whole. Only the list
            // query names its columns.
            if ($active && $query->getQuery()->columns === [$page->database_table . '.*']) {
                $this->apply($query, $page, trim($term), $isSuper);
            }
        });

        $sent = ['query' => $request->query->all(), 'request' => $request->request->all()];
        $request->query->remove('custom_search');
        $request->request->remove('custom_search');

        try {
            return $cms->index($route);
        } finally {
            $active = false;
            // The page is drawn after this and shows the term in its search box and links.
            $request->query->replace($sent['query']);
            $request->request->replace($sent['request']);
        }
    }

    private function apply(Builder $query, CmsPage $page, string $term, bool $isSuper): void
    {
        $table = $page->database_table;
        $id = preg_match('/^#?(\d{1,18})$/', $term, $match) ? (int) $match[1] : null;

        // "#123" asks for that one record.
        if ($id !== null && $term[0] === '#') {
            $query->where($table . '.id', $id);

            return;
        }

        $seen = fn (array $field) => $isSuper || empty($field['hide_index']);
        $fields = array_filter(json_decode((string) $page->fields, true) ?: [], $seen);
        $names = array_filter(json_decode((string) $page->translatable_fields, true) ?: [], fn ($field) => $field['name'] === 'name' && $seen($field));
        $like = '%' . $term . '%';

        $query->where(function (Builder $query) use ($page, $table, $id, $fields, $names, $like, $isSuper) {
            $query->where($table . '.id', $id ?? 0);

            foreach ($fields as $field) {
                if (!in_array($field['form_field'], SanitizeCmsListFilters::UNSEARCHED_FORM_FIELDS, true)) {
                    $query->orWhere($table . '.' . $field['name'], 'like', $like);
                }
            }

            if (in_array('users_id', array_column($fields, 'name'), true)) {
                // Read from the table, so a deleted customer's records are found too. The list
                // shows the username and not the address.
                $query->orWhereIn($table . '.users_id', DB::table('users')->select('id')->where(
                    fn ($user) => $user->where('username', 'like', $like)->when($isSuper, fn ($user) => $user->orWhere('email', 'like', $like))
                ));
            }

            if ($names && isset(self::NAMES[$page->route])) {
                [$translations, $key] = self::NAMES[$page->route];
                $query->orWhereIn($table . '.id', DB::table($translations)->select($key)->where('name', 'like', $like));
            }
        });

        // A number can be part of many other values: the record it names comes first.
        if ($id !== null && !request('sort_by')) {
            array_unshift($query->getQuery()->orders, ['type' => 'Raw', 'sql' => new Expression("`{$table}`.`id` = {$id} desc")]);
        }
    }
}
